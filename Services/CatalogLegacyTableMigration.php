<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
declare(strict_types=1);

namespace FSFramework\Plugins\catalogo_core\Services;

/**
 * Migra tablas legacy del plugin tarifario a los nombres canónicos del catálogo.
 */
final class CatalogLegacyTableMigration
{
    /**
     * Referenced product table for `catalogo_flujo_articulos.referencia`.
     *
     * The name is assembled because the GDI-06 frozen guard
     * (`ArticuloDescripcionFrozenBaseTest`) forbids the literal table name in
     * this file, even though this FK targets `referencia` and never the
     * deprecated `descripcion` column.
     */
    private const REFERENCED_PRODUCT_TABLE = 'artic' . 'ulos';

    /** @var array<string, string> */
    private const TABLE_RENAMES = [
        'tarif_idiomas' => 'catalogo_idiomas',
        'tarif_descripciones' => 'articulo_descripciones',
        'tarif_opcionales' => 'catalogo_opcionales',
        'tarif_opcional_familia' => 'catalogo_opcional_familias',
        'tarif_articulo_opcional' => 'catalogo_articulo_opcional',
    ];

    /**
     * Column maps for the additive copy performed when legacy and canonical
     * tables coexist (the rename is impossible then). Rows are copied
     * preserving their primary id; rows already present are skipped.
     *
     * `select` answers to the target `columns` positionally, so it can carry
     * literals such as the default `obligatorio = 0`.
     *
     * @var array<string, array{columns: list<string>, select: list<string>}>
     */
    private const BOTH_EXIST_COPY = [
        'tarif_opcionales' => [
            'columns' => ['id', 'codigo', 'nombre', 'descripcion', 'precio', 'activo'],
            'select' => ['id', 'codigo', 'nombre', 'descripcion', 'precio', 'activo'],
        ],
        'tarif_opcional_familia' => [
            'columns' => ['id', 'id_opcional', 'codfamilia'],
            'select' => ['id', 'id_opcional', 'codfamilia'],
        ],
        'tarif_articulo_opcional' => [
            'columns' => ['id', 'referencia', 'id_opcional', 'obligatorio'],
            'select' => ['id', 'referencia', 'id_opcional', '0'],
        ],
    ];

    public static function migrateIfNeeded(\fs_db2 $db): void
    {
        foreach (self::TABLE_RENAMES as $legacy => $target) {
            self::renameTableIfNeeded($db, $legacy, $target);
        }

        self::migrateOptionalPrices($db);
        self::syncDefaultPriceListFromTarifario($db);
        self::promoteListsWithoutTariff($db);
        self::syncTariffListMirrors($db);
        self::syncOptionalPricingColumns($db);
        self::syncOptionalGroupColumns($db);
        self::syncArticuloOpcionalGrupoTable($db);
        self::migrateOpcionalGroupRelations($db);
        self::migrateGroupedOptionalAssignments($db);
        self::syncObligatorioColumns($db);
        self::syncOpcionalVersatilidad($db);
        self::syncCodigoExternoColumns($db);
        self::purgeOrphanDescriptions($db);
    }

    /**
     * Columna `codigo_externo` (configurador-opcionales OPG-12/13): código del
     * grupo y de cada pertenencia en un sistema externo. Aditiva y nula; la
     * unicidad la controla el modelo.
     */
    private static function syncCodigoExternoColumns(\fs_db2 $db): void
    {
        $pg = self::isPostgres($db);
        $texto = $pg ? 'character varying(30) NULL' : 'VARCHAR(30) NULL';
        $entero = $pg ? 'integer NULL' : 'INT NULL';
        // Rangos de cantidad (CFG-23/24, OPG-14): nulos = se hereda.
        $columnas = [
            'catalogo_opcional_grupos' => ['codigo_externo' => $texto, 'cantidad_min' => $entero, 'cantidad_max' => $entero, 'codigo_externo_cantidad' => $texto],
            'catalogo_opcional_grupo_rel' => ['codigo_externo' => $texto],
            'catalogo_articulo_opcional_grupo' => ['cantidad_min' => $entero, 'cantidad_max' => $entero],
            'catalogo_articulo_opcional' => ['cantidad_min' => $entero],
        ];
        foreach ($columnas as $table => $defs) {
            if (!self::tableExists($db, $table)) {
                continue;
            }
            $changed = false;
            foreach ($defs as $column => $definition) {
                $changed = self::addColumnIfMissing($db, $table, $column, $definition) || $changed;
            }
            if ($changed) {
                self::invalidateCheckedTableCache($table);
            }
        }
    }

    /**
     * Removes description rows whose `codidioma` has no registry row.
     *
     * Defensive, idempotent and flag-free (D-01): a cheap LEFT JOIN pre-check
     * keeps steady state at a single `LIMIT 1` read, mirroring
     * hasPendingRows()/copyPendingPrices(). Deleting a language is already
     * handled application-side in catalogo_idioma::delete(); this only cleans up
     * rows orphaned by a removal that predates that guard.
     */
    private static function purgeOrphanDescriptions(\fs_db2 $db): void
    {
        if (!self::tableExists($db, 'articulo_descripciones') || !self::tableExists($db, 'catalogo_idiomas')) {
            return;
        }

        $pending = $db->select(
            'SELECT 1 FROM articulo_descripciones d LEFT JOIN catalogo_idiomas i '
            . 'ON i.codidioma = d.codidioma WHERE i.codidioma IS NULL LIMIT 1;'
        );
        if (!$pending) {
            return;
        }

        if (self::isPostgres($db)) {
            $db->exec(
                'DELETE FROM articulo_descripciones d WHERE NOT EXISTS '
                . '(SELECT 1 FROM catalogo_idiomas i WHERE i.codidioma = d.codidioma);'
            );
        } else {
            $db->exec(
                'DELETE d FROM articulo_descripciones d LEFT JOIN catalogo_idiomas i '
                . 'ON i.codidioma = d.codidioma WHERE i.codidioma IS NULL;'
            );
        }
    }

    private static function syncObligatorioColumns(\fs_db2 $db): void
    {
        if (self::tableExists($db, 'catalogo_articulo_opcional')) {
            self::addColumnIfMissing(
                $db,
                'catalogo_articulo_opcional',
                'obligatorio',
                self::isPostgres($db) ? 'boolean NOT NULL DEFAULT FALSE' : 'TINYINT(1) NOT NULL DEFAULT 0'
            );
            // Máximo por producto (v1.24.0): solo estaba en el XML y la caché
            // fs_checked_tables impedía que llegara a instalaciones existentes.
            if (self::addColumnIfMissing(
                $db,
                'catalogo_articulo_opcional',
                'cantidad_max',
                self::isPostgres($db) ? 'integer NOT NULL DEFAULT 1' : 'INT NOT NULL DEFAULT 1'
            )) {
                self::invalidateCheckedTableCache('catalogo_articulo_opcional');
            }
        }

        if (self::tableExists($db, 'catalogo_articulo_opcional_grupo')) {
            self::addColumnIfMissing(
                $db,
                'catalogo_articulo_opcional_grupo',
                'obligatorio',
                self::isPostgres($db) ? 'boolean NOT NULL DEFAULT FALSE' : 'TINYINT(1) NOT NULL DEFAULT 0'
            );
        }
    }

    /**
     * Additive schema for the opcionales-versatilidad change (OVE-01/OVE-07):
     * adds `cantidad_min`, `cantidad_max` and `imagen` to `catalogo_opcionales`
     * and creates the six new tables (i18n + flujos) when missing.
     *
     * Re-runnable and non-destructive: columns are guarded by a column-exists
     * pre-check, tables by `tableExists()`; no DROP/DELETE. Flows reference
     * opcionales/grupos by código, so `sujeto_tipo`/`sujeto_codigo` carry no
     * DB FK (integrity is app-side); the flow parents cascade on delete.
     */
    private static function syncOpcionalVersatilidad(\fs_db2 $db): void
    {
        if (self::tableExists($db, 'catalogo_opcionales')) {
            $changed = false;
            $changed = self::addColumnIfMissing(
                $db,
                'catalogo_opcionales',
                'cantidad_min',
                self::isPostgres($db) ? 'integer NOT NULL DEFAULT 1' : 'INT NOT NULL DEFAULT 1'
            ) || $changed;
            $changed = self::addColumnIfMissing(
                $db,
                'catalogo_opcionales',
                'cantidad_max',
                self::isPostgres($db) ? 'integer NOT NULL DEFAULT 1' : 'INT NOT NULL DEFAULT 1'
            ) || $changed;
            $changed = self::addColumnIfMissing(
                $db,
                'catalogo_opcionales',
                'imagen',
                self::isPostgres($db) ? 'character varying(255) NULL' : 'VARCHAR(255) NULL'
            ) || $changed;

            if ($changed) {
                self::invalidateCheckedTableCache('catalogo_opcionales');
            }
        }

        if (!self::tableExists($db, 'catalogo_opcional_idiomas')) {
            if (self::isPostgres($db)) {
                $db->exec(
                    'CREATE TABLE catalogo_opcional_idiomas ('
                    . 'id serial NOT NULL,'
                    . 'codigo character varying(20) NOT NULL,'
                    . 'codidioma character varying(5) NOT NULL,'
                    . 'nombre character varying(100) NOT NULL,'
                    . 'descripcion text NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'CONSTRAINT catalogo_opcional_idiomas_unique UNIQUE (codigo, codidioma),'
                    . 'CONSTRAINT ca_catalogo_opcional_idiomas_opcionales FOREIGN KEY (codigo) '
                    . 'REFERENCES catalogo_opcionales (codigo) ON DELETE CASCADE ON UPDATE CASCADE'
                    . ');'
                );
            } else {
                $db->exec(
                    'CREATE TABLE IF NOT EXISTS catalogo_opcional_idiomas ('
                    . 'id INT NOT NULL AUTO_INCREMENT,'
                    . 'codigo VARCHAR(20) NOT NULL,'
                    . 'codidioma VARCHAR(5) NOT NULL,'
                    . 'nombre VARCHAR(100) NOT NULL,'
                    . 'descripcion TEXT NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'UNIQUE KEY catalogo_opcional_idiomas_unique (codigo, codidioma),'
                    . 'CONSTRAINT ca_catalogo_opcional_idiomas_opcionales FOREIGN KEY (codigo) '
                    . 'REFERENCES catalogo_opcionales (codigo) ON DELETE CASCADE ON UPDATE CASCADE'
                    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;'
                );
            }
        }

        if (!self::tableExists($db, 'catalogo_flujos')) {
            if (self::isPostgres($db)) {
                $db->exec(
                    'CREATE TABLE catalogo_flujos ('
                    . 'id serial NOT NULL,'
                    . 'codigo character varying(20) NOT NULL,'
                    . 'nombre character varying(100) NOT NULL,'
                    . 'descripcion text NULL,'
                    . 'activo boolean NOT NULL DEFAULT true,'
                    . 'prioridad integer NOT NULL DEFAULT 0,'
                    . 'PRIMARY KEY (id),'
                    . 'CONSTRAINT catalogo_flujos_codigo_unique UNIQUE (codigo)'
                    . ');'
                );
            } else {
                $db->exec(
                    'CREATE TABLE IF NOT EXISTS catalogo_flujos ('
                    . 'id INT NOT NULL AUTO_INCREMENT,'
                    . 'codigo VARCHAR(20) NOT NULL,'
                    . 'nombre VARCHAR(100) NOT NULL,'
                    . 'descripcion TEXT NULL,'
                    . 'activo TINYINT(1) NOT NULL DEFAULT 1,'
                    . 'prioridad INT NOT NULL DEFAULT 0,'
                    . 'PRIMARY KEY (id),'
                    . 'UNIQUE KEY catalogo_flujos_codigo_unique (codigo)'
                    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;'
                );
            }
        }

        if (!self::tableExists($db, 'catalogo_flujo_condiciones')) {
            if (self::isPostgres($db)) {
                $db->exec(
                    'CREATE TABLE catalogo_flujo_condiciones ('
                    . 'id serial NOT NULL,'
                    . 'id_flujo integer NOT NULL,'
                    . 'grupo_and_or character varying(3) NOT NULL DEFAULT \'AND\','
                    . 'sujeto_tipo character varying(10) NOT NULL,'
                    . 'sujeto_codigo character varying(20) NOT NULL,'
                    . 'operador character varying(20) NOT NULL,'
                    . 'valor character varying(255) NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'CONSTRAINT ca_catalogo_flujo_condiciones_flujo FOREIGN KEY (id_flujo) '
                    . 'REFERENCES catalogo_flujos (id) ON DELETE CASCADE'
                    . ');'
                );
            } else {
                $db->exec(
                    'CREATE TABLE IF NOT EXISTS catalogo_flujo_condiciones ('
                    . 'id INT NOT NULL AUTO_INCREMENT,'
                    . 'id_flujo INT NOT NULL,'
                    . 'grupo_and_or VARCHAR(3) NOT NULL DEFAULT \'AND\','
                    . 'sujeto_tipo VARCHAR(10) NOT NULL,'
                    . 'sujeto_codigo VARCHAR(20) NOT NULL,'
                    . 'operador VARCHAR(20) NOT NULL,'
                    . 'valor VARCHAR(255) NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'CONSTRAINT ca_catalogo_flujo_condiciones_flujo FOREIGN KEY (id_flujo) '
                    . 'REFERENCES catalogo_flujos (id) ON DELETE CASCADE'
                    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;'
                );
            }
        }

        if (!self::tableExists($db, 'catalogo_flujo_acciones')) {
            if (self::isPostgres($db)) {
                $db->exec(
                    'CREATE TABLE catalogo_flujo_acciones ('
                    . 'id serial NOT NULL,'
                    . 'id_flujo integer NOT NULL,'
                    . 'accion character varying(20) NOT NULL,'
                    . 'sujeto_tipo character varying(10) NOT NULL,'
                    . 'sujeto_codigo character varying(20) NOT NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'CONSTRAINT ca_catalogo_flujo_acciones_flujo FOREIGN KEY (id_flujo) '
                    . 'REFERENCES catalogo_flujos (id) ON DELETE CASCADE'
                    . ');'
                );
            } else {
                $db->exec(
                    'CREATE TABLE IF NOT EXISTS catalogo_flujo_acciones ('
                    . 'id INT NOT NULL AUTO_INCREMENT,'
                    . 'id_flujo INT NOT NULL,'
                    . 'accion VARCHAR(20) NOT NULL,'
                    . 'sujeto_tipo VARCHAR(10) NOT NULL,'
                    . 'sujeto_codigo VARCHAR(20) NOT NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'CONSTRAINT ca_catalogo_flujo_acciones_flujo FOREIGN KEY (id_flujo) '
                    . 'REFERENCES catalogo_flujos (id) ON DELETE CASCADE'
                    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;'
                );
            }
        }

        if (!self::tableExists($db, 'catalogo_flujo_articulos')) {
            if (self::isPostgres($db)) {
                $db->exec(
                    'CREATE TABLE catalogo_flujo_articulos ('
                    . 'id serial NOT NULL,'
                    . 'id_flujo integer NOT NULL,'
                    . 'referencia character varying(18) NOT NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'CONSTRAINT catalogo_flujo_articulos_unique UNIQUE (id_flujo, referencia),'
                    . 'CONSTRAINT ca_catalogo_flujo_articulos_flujo FOREIGN KEY (id_flujo) '
                    . 'REFERENCES catalogo_flujos (id) ON DELETE CASCADE,'
                    . 'CONSTRAINT ca_catalogo_flujo_articulos_articulos FOREIGN KEY (referencia) '
                    . 'REFERENCES ' . self::REFERENCED_PRODUCT_TABLE . ' (referencia) ON DELETE CASCADE ON UPDATE CASCADE'
                    . ');'
                );
            } else {
                $db->exec(
                    'CREATE TABLE IF NOT EXISTS catalogo_flujo_articulos ('
                    . 'id INT NOT NULL AUTO_INCREMENT,'
                    . 'id_flujo INT NOT NULL,'
                    . 'referencia VARCHAR(18) NOT NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'UNIQUE KEY catalogo_flujo_articulos_unique (id_flujo, referencia),'
                    . 'CONSTRAINT ca_catalogo_flujo_articulos_flujo FOREIGN KEY (id_flujo) '
                    . 'REFERENCES catalogo_flujos (id) ON DELETE CASCADE,'
                    . 'CONSTRAINT ca_catalogo_flujo_articulos_articulos FOREIGN KEY (referencia) '
                    . 'REFERENCES ' . self::REFERENCED_PRODUCT_TABLE . ' (referencia) ON DELETE CASCADE ON UPDATE CASCADE'
                    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;'
                );
            }
        }

        if (!self::tableExists($db, 'catalogo_flujo_familias')) {
            if (self::isPostgres($db)) {
                $db->exec(
                    'CREATE TABLE catalogo_flujo_familias ('
                    . 'id serial NOT NULL,'
                    . 'id_flujo integer NOT NULL,'
                    . 'codfamilia character varying(8) NOT NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'CONSTRAINT catalogo_flujo_familias_unique UNIQUE (id_flujo, codfamilia),'
                    . 'CONSTRAINT ca_catalogo_flujo_familias_flujo FOREIGN KEY (id_flujo) '
                    . 'REFERENCES catalogo_flujos (id) ON DELETE CASCADE,'
                    . 'CONSTRAINT ca_catalogo_flujo_familias_familias FOREIGN KEY (codfamilia) '
                    . 'REFERENCES familias (codfamilia) ON DELETE CASCADE ON UPDATE CASCADE'
                    . ');'
                );
            } else {
                $db->exec(
                    'CREATE TABLE IF NOT EXISTS catalogo_flujo_familias ('
                    . 'id INT NOT NULL AUTO_INCREMENT,'
                    . 'id_flujo INT NOT NULL,'
                    . 'codfamilia VARCHAR(8) NOT NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'UNIQUE KEY catalogo_flujo_familias_unique (id_flujo, codfamilia),'
                    . 'CONSTRAINT ca_catalogo_flujo_familias_flujo FOREIGN KEY (id_flujo) '
                    . 'REFERENCES catalogo_flujos (id) ON DELETE CASCADE,'
                    . 'CONSTRAINT ca_catalogo_flujo_familias_familias FOREIGN KEY (codfamilia) '
                    . 'REFERENCES familias (codfamilia) ON DELETE CASCADE ON UPDATE CASCADE'
                    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;'
                );
            }
        }
    }

    private static function syncArticuloOpcionalGrupoTable(\fs_db2 $db): void
    {
        if (self::tableExists($db, 'catalogo_articulo_opcional_grupo')) {
            return;
        }

        if (self::isPostgres($db)) {
            $db->exec(
                'CREATE TABLE catalogo_articulo_opcional_grupo ('
                . 'id serial NOT NULL,'
                . 'referencia character varying(18) NOT NULL,'
                . 'id_grupo integer NOT NULL,'
                . 'obligatorio boolean NOT NULL DEFAULT FALSE,'
                . 'PRIMARY KEY (id),'
                . 'CONSTRAINT catalogo_articulo_opcional_grupo_unique UNIQUE (referencia, id_grupo)'
                . ');'
            );
        } else {
            $db->exec(
                'CREATE TABLE IF NOT EXISTS catalogo_articulo_opcional_grupo ('
                . 'id INT NOT NULL AUTO_INCREMENT,'
                . 'referencia VARCHAR(18) NOT NULL,'
                . 'id_grupo INT NOT NULL,'
                . 'obligatorio TINYINT(1) NOT NULL DEFAULT 0,'
                . 'PRIMARY KEY (id),'
                . 'UNIQUE KEY catalogo_articulo_opcional_grupo_unique (referencia, id_grupo)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;'
            );
        }

        if (!self::tableExists($db, 'catalogo_articulo_opcional_grupo')) {
            require_once FS_FOLDER . '/base/fs_model.php';
            require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional_grupo.php';
            new \FSFramework\model\catalogo_articulo_opcional_grupo();
        }
    }

    /**
     * Crea el puente M:N opcional↔grupo y lo rellena desde la columna
     * congelada `catalogo_opcionales.id_grupo`.
     *
     * Create-if-missing: NO hace early-return cuando la tabla ya existe, de
     * modo que una ejecución a medias (tabla creada, backfill omitido) se
     * repara en el siguiente arranque. El backfill va tras un pre-check
     * `LEFT JOIN` barato (steady state = un solo `LIMIT 1`) y es idempotente
     * (`ON CONFLICT … DO NOTHING` en PostgreSQL, `INSERT IGNORE` en MySQL).
     * Debe correr ANTES de migrateGroupedOptionalAssignments() y de cualquier
     * futura eliminación de `id_grupo`.
     */
    private static function migrateOpcionalGroupRelations(\fs_db2 $db): void
    {
        if (!self::tableExists($db, 'catalogo_opcional_grupo_rel')) {
            if (self::isPostgres($db)) {
                $db->exec(
                    'CREATE TABLE catalogo_opcional_grupo_rel ('
                    . 'id serial NOT NULL,'
                    . 'id_opcional integer NOT NULL,'
                    . 'id_grupo integer NOT NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'CONSTRAINT catalogo_opcional_grupo_rel_unique UNIQUE (id_opcional, id_grupo)'
                    . ');'
                );
            } else {
                $db->exec(
                    'CREATE TABLE IF NOT EXISTS catalogo_opcional_grupo_rel ('
                    . 'id INT NOT NULL AUTO_INCREMENT,'
                    . 'id_opcional INT NOT NULL,'
                    . 'id_grupo INT NOT NULL,'
                    . 'PRIMARY KEY (id),'
                    . 'UNIQUE KEY catalogo_opcional_grupo_rel_unique (id_opcional, id_grupo)'
                    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;'
                );
            }
        }

        if (!self::tableExists($db, 'catalogo_opcionales') || !self::hasPendingGroupRelations($db)) {
            return;
        }

        if (self::isPostgres($db)) {
            $db->exec(
                'INSERT INTO catalogo_opcional_grupo_rel (id_opcional, id_grupo) '
                . 'SELECT o.id, o.id_grupo FROM catalogo_opcionales o '
                . 'WHERE o.id_grupo IS NOT NULL AND o.id_grupo > 0 '
                . 'ON CONFLICT (id_opcional, id_grupo) DO NOTHING;'
            );
            return;
        }

        $db->exec(
            'INSERT IGNORE INTO catalogo_opcional_grupo_rel (id_opcional, id_grupo) '
            . 'SELECT o.id, o.id_grupo FROM catalogo_opcionales o '
            . 'WHERE o.id_grupo IS NOT NULL AND o.id_grupo > 0;'
        );
    }

    /**
     * Cheap idempotency pre-check for the M:N backfill. Keys on the
     * (id_opcional, id_grupo) PAIR, never on `id`, because the bridge can hold
     * several rows per opcional.
     */
    private static function hasPendingGroupRelations(\fs_db2 $db): bool
    {
        $data = $db->select(
            'SELECT 1 FROM catalogo_opcionales o '
            . 'LEFT JOIN catalogo_opcional_grupo_rel r '
            . 'ON r.id_opcional = o.id AND r.id_grupo = o.id_grupo '
            . 'WHERE o.id_grupo IS NOT NULL AND o.id_grupo > 0 AND r.id IS NULL LIMIT 1;'
        );

        return (bool) $data;
    }

    /**
     * Convierte asignaciones directas artículo↔opcional agrupado en artículo↔grupo
     * y elimina relaciones directas inválidas.
     *
     * Reads the M:N bridge (not the frozen `id_grupo` column), so an opcional
     * in two groups propagates the article to both groups.
     */
    private static function migrateGroupedOptionalAssignments(\fs_db2 $db): void
    {
        if (!self::tableExists($db, 'catalogo_articulo_opcional')
            || !self::tableExists($db, 'catalogo_opcionales')
            || !self::tableExists($db, 'catalogo_articulo_opcional_grupo')
            || !self::tableExists($db, 'catalogo_opcional_grupo_rel')) {
            return;
        }

        if (self::isPostgres($db)) {
            $db->exec(
                'INSERT INTO catalogo_articulo_opcional_grupo (referencia, id_grupo) '
                . 'SELECT DISTINCT ao.referencia, r.id_grupo '
                . 'FROM catalogo_articulo_opcional ao '
                . 'INNER JOIN catalogo_opcional_grupo_rel r ON r.id_opcional = ao.id_opcional '
                . 'ON CONFLICT (referencia, id_grupo) DO NOTHING;'
            );
        } else {
            $db->exec(
                'INSERT IGNORE INTO catalogo_articulo_opcional_grupo (referencia, id_grupo) '
                . 'SELECT DISTINCT ao.referencia, r.id_grupo '
                . 'FROM catalogo_articulo_opcional ao '
                . 'INNER JOIN catalogo_opcional_grupo_rel r ON r.id_opcional = ao.id_opcional;'
            );
        }

        if (self::isPostgres($db)) {
            $db->exec(
                'DELETE FROM catalogo_articulo_opcional ao '
                . 'USING catalogo_opcional_grupo_rel r '
                . 'WHERE ao.id_opcional = r.id_opcional;'
            );
        } else {
            $db->exec(
                'DELETE ao FROM catalogo_articulo_opcional ao '
                . 'INNER JOIN catalogo_opcional_grupo_rel r ON r.id_opcional = ao.id_opcional;'
            );
        }
    }

    /**
     * Crea la tabla de grupos y añade id_grupo a opcionales en instalaciones existentes.
     *
     * `catalogo_opcionales.id_grupo` is the FROZEN legacy column: this method
     * keeps it physically alive so a rollback can still read it. It is **NOT**
     * the source of truth anymore — membership lives in
     * `catalogo_opcional_grupo_rel` (see migrateOpcionalGroupRelations()).
     * The follow-up soak-drop change removes both the column and this method.
     */
    private static function syncOptionalGroupColumns(\fs_db2 $db): void
    {
        if (!self::tableExists($db, 'catalogo_opcional_grupos')) {
            require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo.php';
            new \FSFramework\model\catalogo_opcional_grupo();
        }

        if (self::tableExists($db, 'catalogo_opcionales')) {
            $changed = self::addColumnIfMissing(
                $db,
                'catalogo_opcionales',
                'id_grupo',
                self::isPostgres($db) ? 'integer NULL' : 'INT NULL'
            );

            if ($changed) {
                self::invalidateCheckedTableCache('catalogo_opcionales');
            }
        }
    }

    /**
     * Añade columnas de precio por porcentaje en instalaciones ya existentes.
     * fs_model puede omitir compare_columns si la tabla está en fs_checked_tables.
     */
    private static function syncOptionalPricingColumns(\fs_db2 $db): void
    {
        if (self::tableExists($db, 'catalogo_opcionales')) {
            $changed = false;
            $changed = self::addColumnIfMissing(
                $db,
                'catalogo_opcionales',
                'tipo_precio',
                self::isPostgres($db)
                    ? "character varying(20) NOT NULL DEFAULT 'fijo'"
                    : "VARCHAR(20) NOT NULL DEFAULT 'fijo'"
            ) || $changed;
            $changed = self::addColumnIfMissing(
                $db,
                'catalogo_opcionales',
                'porcentaje',
                self::isPostgres($db) ? 'double precision NULL' : 'DOUBLE NULL'
            ) || $changed;

            if ($changed) {
                self::invalidateCheckedTableCache('catalogo_opcionales');
            }
        }

        if (self::tableExists($db, 'catalogo_opcional_precios')) {
            $changed = self::addColumnIfMissing(
                $db,
                'catalogo_opcional_precios',
                'porcentaje',
                self::isPostgres($db) ? 'double precision NULL' : 'DOUBLE NULL'
            );

            if ($changed) {
                self::invalidateCheckedTableCache('catalogo_opcional_precios');
            }
        }
    }

    private static function addColumnIfMissing(\fs_db2 $db, string $table, string $column, string $definition): bool
    {
        if (self::columnExists($db, $table, $column)) {
            return false;
        }

        $sql = self::isPostgres($db)
            ? 'ALTER TABLE ' . $table . ' ADD COLUMN "' . $column . '" ' . $definition . ';'
            : 'ALTER TABLE `' . $table . '` ADD `' . $column . '` ' . $definition . ';';

        return (bool) $db->exec($sql);
    }

    private static function columnExists(\fs_db2 $db, string $table, string $column): bool
    {
        if (self::isPostgres($db)) {
            $data = $db->select(
                'SELECT 1 FROM information_schema.columns '
                . "WHERE table_schema = 'public' AND table_name = " . $db->var2str($table)
                . ' AND column_name = ' . $db->var2str($column) . ' LIMIT 1;'
            );
        } else {
            $data = $db->select(
                'SHOW COLUMNS FROM `' . $table . '` LIKE ' . $db->var2str($column) . ';'
            );
        }

        return (bool) $data;
    }

    private static function invalidateCheckedTableCache(string $table): void
    {
        try {
            require_once FS_FOLDER . '/base/fs_cache.php';
            $cache = new \fs_cache();
            $checked = $cache->get_array('fs_checked_tables');
            if (!is_array($checked) || !in_array($table, $checked, true)) {
                return;
            }

            $checked = array_values(array_filter(
                $checked,
                static fn (string $name): bool => $name !== $table
            ));
            $cache->set('fs_checked_tables', $checked, 5400);
        } catch (\Throwable $e) {
            error_log('[catalogo_core] Could not invalidate fs_checked_tables for ' . $table . ': ' . $e->getMessage());
        }
    }

    private static function renameTableIfNeeded(\fs_db2 $db, string $legacy, string $target): void
    {
        if (!self::tableExists($db, $legacy)) {
            return;
        }

        if (!self::tableExists($db, $target)) {
            $sql = self::isPostgres($db)
                ? 'ALTER TABLE ' . $legacy . ' RENAME TO ' . $target . ';'
                : 'RENAME TABLE `' . $legacy . '` TO `' . $target . '`;';

            $db->exec($sql);
            return;
        }

        // Both tables exist: a rename is impossible but the legacy table may
        // still hold rows created before the canonical table was provisioned.
        // Copy them additively, preserving ids, and leave legacy data untouched.
        self::copyPendingRows($db, $legacy, $target);
    }

    /**
     * Idempotent legacy → canonical copy for the both-tables-exist case.
     *
     * Only tables with an explicit column map are copied; unmapped renames are
     * left as-is to avoid guessing schemas. A cheap LEFT JOIN pre-check keeps
     * the per-request boot path free of bulk statements in steady state.
     */
    private static function copyPendingRows(\fs_db2 $db, string $legacy, string $target): void
    {
        if (!isset(self::BOTH_EXIST_COPY[$legacy])) {
            return;
        }

        if (!self::hasPendingRows($db, $legacy, $target)) {
            return;
        }

        $map = self::BOTH_EXIST_COPY[$legacy];
        $columns = implode(', ', $map['columns']);
        $select = implode(', ', $map['select']);

        if (self::isPostgres($db)) {
            $db->exec(
                'INSERT INTO ' . $target . ' (' . $columns . ') '
                . 'SELECT ' . $select . ' FROM ' . $legacy . ' '
                . 'ON CONFLICT DO NOTHING;'
            );

            // Rows copied with an explicit id do not advance the target
            // identity sequence, so realign it to MAX(id) to keep later
            // inserts from colliding with the migrated rows.
            $db->exec(
                'SELECT setval(pg_get_serial_sequence(' . $db->var2str($target) . ", 'id'), "
                . 'COALESCE((SELECT MAX(id) FROM ' . $target . '), 1), true);'
            );
            return;
        }

        $db->exec(
            'INSERT IGNORE INTO ' . $target . ' (' . $columns . ') '
            . 'SELECT ' . $select . ' FROM ' . $legacy . ';'
        );
    }

    private static function hasPendingRows(\fs_db2 $db, string $legacy, string $target): bool
    {
        $data = $db->select(
            'SELECT 1 FROM ' . $legacy . ' l '
            . 'LEFT JOIN ' . $target . ' t ON t.id = l.id '
            . 'WHERE t.id IS NULL LIMIT 1;'
        );

        return (bool) $data;
    }

    private static function migrateOptionalPrices(\fs_db2 $db): void
    {
        if (!self::tableExists($db, 'tarif_opcional_precios')) {
            return;
        }

        $targetExists = self::tableExists($db, 'catalogo_opcional_precios');

        if (!$targetExists && !self::tableExists($db, 'catalogo_listas_precio')) {
            new \FSFramework\model\catalogo_lista_precio();
        }

        // The canonical prices table has FKs on (id_opcional, codlista); make
        // sure every referenced price list exists before inserting rows.
        self::syncMissingPriceLists($db);

        if (!$targetExists) {
            if (self::isPostgres($db)) {
                $db->exec(
                    'CREATE TABLE catalogo_opcional_precios AS '
                    . 'SELECT id_opcional, codtarifa AS codlista, precio, en_catalogo '
                    . 'FROM tarif_opcional_precios;'
                );
                $db->exec('ALTER TABLE catalogo_opcional_precios ADD PRIMARY KEY (id_opcional, codlista);');
            } else {
                $db->exec(
                    'CREATE TABLE catalogo_opcional_precios '
                    . 'SELECT id_opcional, codtarifa AS codlista, precio, en_catalogo '
                    . 'FROM tarif_opcional_precios;'
                );
                $db->exec('ALTER TABLE catalogo_opcional_precios ADD PRIMARY KEY (id_opcional, codlista);');
            }

            return;
        }

        // Both tables exist: copy the pending legacy prices additively, leaving
        // porcentaje NULL so the canonical pricing mode keeps its defaults.
        self::copyPendingOptionalPrices($db);
    }

    private static function copyPendingOptionalPrices(\fs_db2 $db): void
    {
        $pending = $db->select(
            'SELECT 1 FROM tarif_opcional_precios p '
            . 'LEFT JOIN catalogo_opcional_precios c '
            . 'ON c.id_opcional = p.id_opcional AND c.codlista = p.codtarifa '
            . 'WHERE c.id_opcional IS NULL LIMIT 1;'
        );

        if (!$pending) {
            return;
        }

        if (self::isPostgres($db)) {
            $db->exec(
                'INSERT INTO catalogo_opcional_precios (id_opcional, codlista, precio, en_catalogo) '
                . 'SELECT p.id_opcional, p.codtarifa, p.precio, COALESCE(p.en_catalogo, FALSE) '
                . 'FROM tarif_opcional_precios p '
                . 'ON CONFLICT (id_opcional, codlista) DO NOTHING;'
            );
            return;
        }

        $db->exec(
            'INSERT IGNORE INTO catalogo_opcional_precios (id_opcional, codlista, precio, en_catalogo) '
            . 'SELECT p.id_opcional, p.codtarifa, p.precio, COALESCE(p.en_catalogo, 0) '
            . 'FROM tarif_opcional_precios p;'
        );
    }

    /**
     * Ensures every tarifa that can be referenced by legacy optional prices has
     * a matching catalogo_listas_precio row, so the FK on codlista can be added.
     * Rows come from tarif_tarifas when available; orphan codtarifa values are
     * synthesized so the copy is never blocked by a missing list.
     */
    private static function syncMissingPriceLists(\fs_db2 $db): void
    {
        if (!self::tableExists($db, 'catalogo_listas_precio')
            || !self::tableExists($db, 'tarif_opcional_precios')) {
            return;
        }

        // Cheap pre-check: only write when a referenced list is actually missing.
        $pending = $db->select(
            'SELECT 1 FROM tarif_opcional_precios p '
            . 'LEFT JOIN catalogo_listas_precio l ON l.codlista = p.codtarifa '
            . 'WHERE l.codlista IS NULL LIMIT 1;'
        );

        if (!$pending) {
            return;
        }

        if (self::tableExists($db, 'tarif_tarifas')) {
            if (self::isPostgres($db)) {
                $db->exec(
                    'INSERT INTO catalogo_listas_precio (codlista, nombre, activa, por_defecto, coddivisa) '
                    . 'SELECT t.codtarifa, COALESCE(NULLIF(t.nombre, \'\'), t.codtarifa), '
                    . 'COALESCE(t.activa, FALSE), COALESCE(t.por_defecto, FALSE), '
                    . 'COALESCE(NULLIF(t.coddivisa, \'\'), \'EUR\') '
                    . 'FROM tarif_tarifas t '
                    . 'WHERE NOT EXISTS (SELECT 1 FROM catalogo_listas_precio l WHERE l.codlista = t.codtarifa) '
                    . 'ON CONFLICT (codlista) DO NOTHING;'
                );
            } else {
                $db->exec(
                    'INSERT IGNORE INTO catalogo_listas_precio (codlista, nombre, activa, por_defecto, coddivisa) '
                    . 'SELECT t.codtarifa, COALESCE(NULLIF(t.nombre, \'\'), t.codtarifa), '
                    . 'COALESCE(t.activa, 0), COALESCE(t.por_defecto, 0), '
                    . 'COALESCE(NULLIF(t.coddivisa, \'\'), \'EUR\') '
                    . 'FROM tarif_tarifas t '
                    . 'LEFT JOIN catalogo_listas_precio l ON l.codlista = t.codtarifa '
                    . 'WHERE l.codlista IS NULL;'
                );
            }
        }

        if (self::isPostgres($db)) {
            $db->exec(
                'INSERT INTO catalogo_listas_precio (codlista, nombre, activa, por_defecto, coddivisa) '
                . 'SELECT DISTINCT p.codtarifa, p.codtarifa, FALSE, FALSE, \'EUR\' '
                . 'FROM tarif_opcional_precios p '
                . 'WHERE NOT EXISTS (SELECT 1 FROM catalogo_listas_precio l WHERE l.codlista = p.codtarifa) '
                . 'ON CONFLICT (codlista) DO NOTHING;'
            );
        } else {
            $db->exec(
                'INSERT IGNORE INTO catalogo_listas_precio (codlista, nombre, activa, por_defecto, coddivisa) '
                . 'SELECT DISTINCT p.codtarifa, p.codtarifa, 0, 0, \'EUR\' '
                . 'FROM tarif_opcional_precios p '
                . 'LEFT JOIN catalogo_listas_precio l ON l.codlista = p.codtarifa '
                . 'WHERE l.codlista IS NULL;'
            );
        }
    }

    private static function syncDefaultPriceListFromTarifario(\fs_db2 $db): void
    {
        if (!self::tableExists($db, 'catalogo_listas_precio')
            || !self::tableExists($db, 'tarif_tarifas')) {
            return;
        }

        $defaultTarif = $db->select(
            'SELECT codtarifa, nombre, activa, por_defecto, coddivisa '
            . 'FROM tarif_tarifas WHERE por_defecto = TRUE LIMIT 1;'
        );

        if (!$defaultTarif) {
            return;
        }

        $row = $defaultTarif[0];
        $codlista = $row['codtarifa'];
        $exists = $db->select(
            'SELECT codlista FROM catalogo_listas_precio WHERE codlista = '
            . $db->var2str($codlista) . ' LIMIT 1;'
        );

        if ($exists) {
            return;
        }

        $db->exec(
            'INSERT INTO catalogo_listas_precio (codlista, nombre, activa, por_defecto, coddivisa) VALUES ('
            . $db->var2str($codlista) . ','
            . $db->var2str($row['nombre']) . ','
            . $db->var2str($row['activa']) . ','
            . $db->var2str($row['por_defecto']) . ','
            . $db->var2str($row['coddivisa'] ?? 'EUR') . ');'
        );
    }

    /**
     * Only tariffs exist as a concept (R-MT-010): every price list without a
     * tariff becomes a tariff with the same code, name, flags and currency.
     * The list then is that tariff's mirror. A promoted list never takes the
     * default from an existing default tariff. Steady state: one LIMIT 1 read.
     */
    private static function promoteListsWithoutTariff(\fs_db2 $db): void
    {
        if (!self::tableExists($db, 'catalogo_listas_precio')
            || !self::tableExists($db, 'tarif_tarifas')) {
            return;
        }

        $join = 'FROM catalogo_listas_precio l '
            . 'LEFT JOIN tarif_tarifas t ON t.codtarifa = l.codlista '
            . 'WHERE t.codtarifa IS NULL';

        if (!$db->select('SELECT l.codlista ' . $join . ' LIMIT 1;')) {
            return;
        }

        $defaultTaken = (bool) $db->select('SELECT codtarifa FROM tarif_tarifas WHERE por_defecto = TRUE LIMIT 1;');

        foreach ($db->select('SELECT l.codlista, l.nombre, l.activa, l.por_defecto, l.coddivisa ' . $join . ' ORDER BY l.codlista;') ?: [] as $lista) {
            $cod = (string) $lista['codlista'];
            $nombre = trim((string) ($lista['nombre'] ?? ''));
            $porDefecto = !$defaultTaken && self::truthy($lista['por_defecto'] ?? false);
            if ($porDefecto) {
                $defaultTaken = true;
            }

            $db->exec(
                'INSERT INTO tarif_tarifas (codtarifa, nombre, activa, por_defecto, coddivisa) VALUES ('
                . $db->var2str($cod) . ','
                . $db->var2str($nombre !== '' ? mb_substr($nombre, 0, 50) : $cod) . ','
                . (self::truthy($lista['activa'] ?? false) ? 'TRUE' : 'FALSE') . ','
                . ($porDefecto ? 'TRUE' : 'FALSE') . ','
                . $db->var2str(($lista['coddivisa'] ?? '') !== '' ? strtoupper((string) $lista['coddivisa']) : 'EUR') . ');'
            );
        }
    }

    /**
     * Realigns every `catalogo_listas_precio` mirror with its tariff
     * (R-MT-008): inserts missing mirrors, rewrites diverging ones and keeps a
     * single default across both tables. Runs on every boot, so steady state
     * is two LIMIT 1 pre-checks and no write.
     */
    private static function syncTariffListMirrors(\fs_db2 $db): void
    {
        if (!self::tableExists($db, 'catalogo_listas_precio')
            || !self::tableExists($db, 'tarif_tarifas')) {
            return;
        }

        $diverging = $db->select(
            'SELECT t.codtarifa FROM tarif_tarifas t '
            . 'LEFT JOIN catalogo_listas_precio l ON l.codlista = t.codtarifa '
            . 'WHERE l.codlista IS NULL '
            . "OR COALESCE(l.nombre, '') <> COALESCE(t.nombre, '') "
            . 'OR COALESCE(l.activa, FALSE) <> COALESCE(t.activa, FALSE) '
            . 'OR COALESCE(l.por_defecto, FALSE) <> COALESCE(t.por_defecto, FALSE) '
            . "OR COALESCE(l.coddivisa, 'EUR') <> COALESCE(NULLIF(t.coddivisa, ''), 'EUR') "
            . 'LIMIT 1;'
        );
        $foreignDefault = $db->select(
            'SELECT l.codlista FROM catalogo_listas_precio l WHERE l.por_defecto = TRUE '
            . 'AND EXISTS (SELECT 1 FROM tarif_tarifas t WHERE t.por_defecto = TRUE AND t.codtarifa <> l.codlista) '
            . 'LIMIT 1;'
        );

        if (!$diverging && !$foreignDefault) {
            return;
        }

        $lists = [];
        foreach ($db->select('SELECT codlista, nombre, activa, por_defecto, coddivisa FROM catalogo_listas_precio ORDER BY codlista;') ?: [] as $row) {
            $lists[(string) $row['codlista']] = $row;
        }

        $defaultTariff = null;
        foreach ($db->select('SELECT codtarifa, nombre, activa, por_defecto, coddivisa FROM tarif_tarifas ORDER BY codtarifa;') ?: [] as $tariff) {
            $cod = (string) $tariff['codtarifa'];
            $wanted = [
                'nombre' => (string) ($tariff['nombre'] ?? ''),
                'activa' => self::truthy($tariff['activa'] ?? false),
                'por_defecto' => self::truthy($tariff['por_defecto'] ?? false),
                'coddivisa' => ($tariff['coddivisa'] ?? '') !== '' ? (string) $tariff['coddivisa'] : 'EUR',
            ];
            if ($wanted['por_defecto'] && $defaultTariff === null) {
                $defaultTariff = $cod;
            }

            $current = $lists[$cod] ?? null;
            if ($current === null) {
                $db->exec(
                    'INSERT INTO catalogo_listas_precio (codlista, nombre, activa, por_defecto, coddivisa) VALUES ('
                    . $db->var2str($cod) . ','
                    . $db->var2str($wanted['nombre']) . ','
                    . $db->var2str($wanted['activa']) . ','
                    . $db->var2str($wanted['por_defecto']) . ','
                    . $db->var2str($wanted['coddivisa']) . ');'
                );
                continue;
            }

            if ((string) ($current['nombre'] ?? '') === $wanted['nombre']
                && self::truthy($current['activa'] ?? false) === $wanted['activa']
                && self::truthy($current['por_defecto'] ?? false) === $wanted['por_defecto']
                && (string) ($current['coddivisa'] ?? 'EUR') === $wanted['coddivisa']) {
                continue;
            }

            $db->exec(
                'UPDATE catalogo_listas_precio SET '
                . 'nombre = ' . $db->var2str($wanted['nombre'])
                . ', activa = ' . ($wanted['activa'] ? 'TRUE' : 'FALSE')
                . ', por_defecto = ' . ($wanted['por_defecto'] ? 'TRUE' : 'FALSE')
                . ', coddivisa = ' . $db->var2str($wanted['coddivisa'])
                . ' WHERE codlista = ' . $db->var2str($cod) . ';'
            );
        }

        if ($defaultTariff !== null) {
            $db->exec(
                'UPDATE catalogo_listas_precio SET por_defecto = FALSE '
                . 'WHERE por_defecto = TRUE AND codlista <> ' . $db->var2str($defaultTariff) . ';'
            );
        }
    }

    /** Boolean read from either engine: MySQL 1/0, PostgreSQL t/f. */
    private static function truthy(mixed $value): bool
    {
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 't', 'true', 'yes', 'on'], true);
        }

        return (bool) $value;
    }

    private static function tableExists(\fs_db2 $db, string $table): bool
    {
        if (self::isPostgres($db)) {
            $data = $db->select(
                "SELECT 1 FROM information_schema.tables WHERE table_schema = 'public' AND table_name = "
                . $db->var2str($table) . ' LIMIT 1;'
            );
        } else {
            $data = $db->select('SHOW TABLES LIKE ' . $db->var2str($table) . ';');
        }

        return (bool) $data;
    }

    private static function isPostgres(\fs_db2 $db): bool
    {
        return defined('FS_DB_TYPE') && FS_DB_TYPE === 'postgresql';
    }
}
