<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\model;

require_once __DIR__ . '/catalogo_opcional.php';
require_once __DIR__ . '/catalogo_opcional_grupo_rel.php';

/**
 * Relación muchos a muchos entre artículos y opcionales sueltos (sin grupo).
 */
class catalogo_articulo_opcional extends \fs_model
{
    public const TABLE = 'catalogo_articulo_opcional';

    public $id;
    public $referencia;
    public $id_opcional;
    public $obligatorio;
    /** Máximo de unidades del opcional por unidad de artículo (>= 1). */
    public $cantidad_max;

    public const CANTIDAD_MAX_DEFECTO = 1;

    /** Orden de los sueltos del artículo (CFG-36): su posición y, los que no la tienen, al final por nombre. */
    private const ORDEN_SQL = 'CASE WHEN ao.orden IS NULL THEN 1 ELSE 0 END ASC, ao.orden ASC, o.nombre ASC';

    /**
     * Subquery of the optional ids that reach an article of the given families,
     * directly or through a group assigned to the article. Replaces the retired
     * optional-family relation: "the optionals of family X" are those of its
     * articles.
     *
     * @param string $familiasSql already-escaped, comma-separated codfamilia list
     */
    public static function sql_ids_opcionales_de_familias(string $familiasSql): string
    {
        return 'SELECT ao.id_opcional FROM ' . self::TABLE . ' ao'
            . ' INNER JOIN articulos fa ON fa.referencia = ao.referencia'
            . ' WHERE fa.codfamilia IN (' . $familiasSql . ')'
            . ' UNION SELECT gr.id_opcional FROM catalogo_articulo_opcional_grupo ag'
            . ' INNER JOIN catalogo_opcional_grupo_rel gr ON gr.id_grupo = ag.id_grupo'
            . ' INNER JOIN articulos fg ON fg.referencia = ag.referencia'
            . ' WHERE fg.codfamilia IN (' . $familiasSql . ')';
    }

    /**
     * OPG-11: el opcional no le llega al artículo por un grupo, ni de su
     * configurador ni asignado al artículo. Un opcional agrupado sigue suelto
     * en el resto de artículos.
     *
     * @param string $refExpr expresión SQL con la referencia del artículo
     * @param string $idExpr expresión SQL con el id del opcional
     */
    public static function sql_no_cubierto_por_grupo(string $refExpr, string $idExpr): string
    {
        return 'NOT EXISTS (SELECT 1 FROM catalogo_opcional_grupo_rel gr_c WHERE gr_c.id_opcional = ' . $idExpr
            . ' AND (gr_c.id_grupo IN (SELECT ag_c.id_grupo FROM catalogo_articulo_opcional_grupo ag_c WHERE ag_c.referencia = ' . $refExpr . ')'
            . ' OR gr_c.id_grupo IN (SELECT cg_c.id_grupo FROM catalogo_configurador_grupos cg_c'
            . ' INNER JOIN catalogo_articulo_configurador ac_c ON ac_c.id_configurador = cg_c.id_configurador'
            . ' WHERE ac_c.referencia = ' . $refExpr . ')))';
    }

    public function __construct($data = false)
    {
        parent::__construct(self::TABLE);

        if ($data) {
            $this->id = intval($data['id']);
            $this->referencia = $data['referencia'];
            $this->id_opcional = intval($data['id_opcional']);
            $this->obligatorio = $this->str2bool($data['obligatorio'] ?? false);
            $this->cantidad_max = max(1, intval($data['cantidad_max'] ?? self::CANTIDAD_MAX_DEFECTO));
        } else {
            $this->id = null;
            $this->referencia = null;
            $this->id_opcional = null;
            $this->obligatorio = false;
            $this->cantidad_max = self::CANTIDAD_MAX_DEFECTO;
        }
    }

    protected function install()
    {
        return '';
    }

    /**
     * Article↔group bridge accessor. Overridable seam for the resolved-for-sale
     * read (tests inject a DB-free double); production behavior is unchanged.
     */
    protected function articulo_opcional_grupo_model(): catalogo_articulo_opcional_grupo
    {
        return new catalogo_articulo_opcional_grupo();
    }

    /**
     * Un opcional agrupado también puede asignarse suelto (OPG-11).
     *
     * @return true|string
     */
    public function validate_opcional_for_articulo(int $idOpcional)
    {
        $opcional = new catalogo_opcional();
        $item = $opcional->get($idOpcional);
        if (!$item) {
            return 'Opcional no encontrado.';
        }

        return true;
    }

    /**
     * Asigna el opcional al artículo. Si la relación ya existe se conserva
     * `obligatorio` salvo que se indique; `$cantidad_max` solo se toca cuando
     * llega un valor (null = no cambiar / 1 al crear).
     */
    public function add($referencia, $id_opcional, bool $obligatorio = false, ?int $cantidad_max = null)
    {
        $valid = $this->validate_opcional_for_articulo((int) $id_opcional);
        if ($valid !== true) {
            $this->new_error_msg((string) $valid);

            return false;
        }

        if ($this->exists_relation($referencia, $id_opcional)) {
            if ($cantidad_max !== null) {
                $this->set_cantidad_max((string) $referencia, (int) $id_opcional, $cantidad_max);
            }

            return $this->set_obligatorio($referencia, (int) $id_opcional, $obligatorio);
        }

        $sql = 'INSERT INTO ' . $this->table_name . ' (referencia, id_opcional, obligatorio, cantidad_max) VALUES ('
            . $this->var2str($referencia) . ','
            . $this->intval($id_opcional) . ','
            . $this->var2str($obligatorio) . ','
            . max(1, (int) ($cantidad_max ?? self::CANTIDAD_MAX_DEFECTO)) . ');';

        return $this->db->exec($sql);
    }

    public function set_obligatorio(string $referencia, int $idOpcional, bool $obligatorio): bool
    {
        return (bool) $this->db->exec(
            'UPDATE ' . $this->table_name
            . ' SET obligatorio = ' . $this->var2str($obligatorio)
            . ' WHERE referencia = ' . $this->var2str($referencia)
            . ' AND id_opcional = ' . $this->intval($idOpcional) . ';'
        );
    }

    public function set_cantidad_max(string $referencia, int $idOpcional, int $cantidadMax): bool
    {
        if ($cantidadMax < 1) {
            return false;
        }

        return (bool) $this->db->exec(
            'UPDATE ' . $this->table_name
            . ' SET cantidad_max = ' . $cantidadMax
            . ' WHERE referencia = ' . $this->var2str($referencia)
            . ' AND id_opcional = ' . $this->intval($idOpcional) . ';'
        );
    }

    /** Mínimo por producto; null = se hereda (CFG-23). */
    public function set_cantidad_min(string $referencia, int $idOpcional, ?int $cantidadMin): bool
    {
        if ($cantidadMin !== null && $cantidadMin < 0) {
            return false;
        }

        return (bool) $this->db->exec(
            'UPDATE ' . $this->table_name
            . ' SET cantidad_min = ' . $this->var2str($cantidadMin)
            . ' WHERE referencia = ' . $this->var2str($referencia)
            . ' AND id_opcional = ' . $this->intval($idOpcional) . ';'
        );
    }

    /**
     * Máximo por artículo de cada opcional asignado: [id_opcional => max].
     *
     * @return array<int, int>
     */
    public function get_cantidades_max_from_articulo(string $referencia): array
    {
        $map = [];
        $data = $this->db->select(
            'SELECT id_opcional, cantidad_max FROM ' . $this->table_name . ' WHERE referencia = ?;',
            [$referencia]
        );
        foreach ($data ?: [] as $d) {
            $map[(int) $d['id_opcional']] = max(1, (int) $d['cantidad_max']);
        }

        return $map;
    }

    /**
     * Mínimo por artículo de cada opcional asignado que lo tiene fijado:
     * [id_opcional => min]. Los que no aparecen heredan (CFG-23).
     *
     * @return array<int, int>
     */
    public function get_cantidades_min_from_articulo(string $referencia): array
    {
        $map = [];
        $data = $this->db->select(
            'SELECT id_opcional, cantidad_min FROM ' . $this->table_name
            . ' WHERE referencia = ? AND cantidad_min IS NOT NULL;',
            [$referencia]
        );
        foreach ($data ?: [] as $d) {
            if ($d['cantidad_min'] !== null && $d['cantidad_min'] !== '') {
                $map[(int) $d['id_opcional']] = max(0, (int) $d['cantidad_min']);
            }
        }

        return $map;
    }

    /**
     * Rango por artículo de cada opcional asignado, en una sola consulta:
     * [id_opcional => ['max' => int, 'min' => ?int]] (min null = se hereda).
     *
     * @return array<int, array{max:int, min:?int}>
     */
    public function get_rangos_from_articulo(string $referencia): array
    {
        $map = [];
        $data = $this->db->select(
            'SELECT id_opcional, cantidad_min, cantidad_max FROM ' . $this->table_name . ' WHERE referencia = ?;',
            [$referencia]
        );
        foreach ($data ?: [] as $d) {
            $min = $d['cantidad_min'] ?? null;
            $map[(int) $d['id_opcional']] = [
                'max' => max(1, (int) $d['cantidad_max']),
                'min' => $min === null || $min === '' ? null : max(0, (int) $min),
            ];
        }

        return $map;
    }

    /**
     * get_rangos_from_articulo() de varios artículos en una consulta.
     *
     * @param list<string> $referencias
     * @return array<string, array<int, array{max:int, min:?int}>> referencia => id_opcional => rango
     */
    public function get_rangos_from_articulos(array $referencias): array
    {
        $map = array_fill_keys(array_map('strval', $referencias), []);
        foreach (self::lotes_referencias($referencias, $this) as $in) {
            foreach ($this->db->select('SELECT referencia, id_opcional, cantidad_min, cantidad_max FROM ' . $this->table_name
                . ' WHERE referencia IN (' . $in . ');') ?: [] as $d) {
                $min = $d['cantidad_min'] ?? null;
                $map[(string) $d['referencia']][(int) $d['id_opcional']] = [
                    'max' => max(1, (int) $d['cantidad_max']),
                    'min' => $min === null || $min === '' ? null : max(0, (int) $min),
                ];
            }
        }

        return $map;
    }

    /**
     * get_opcionales_directos_from_articulo() de varios artículos en una
     * consulta, con el mismo filtro y el mismo orden por artículo.
     *
     * @param list<string> $referencias
     * @return array<string, list<tarif_opcional>> referencia => opcionales
     */
    public function get_opcionales_directos_from_articulos(array $referencias): array
    {
        $map = array_fill_keys(array_map('strval', $referencias), []);
        foreach (self::lotes_referencias($referencias, $this) as $in) {
            $data = $this->db->select('SELECT o.*, ao.referencia AS ao_referencia FROM ' . catalogo_opcional::TABLE . ' o'
                . ' INNER JOIN ' . $this->table_name . ' ao ON o.id = ao.id_opcional'
                . ' WHERE ao.referencia IN (' . $in . ')'
                . ' AND ' . self::sql_no_cubierto_por_grupo('ao.referencia', 'o.id')
                . ' ORDER BY ' . self::ORDEN_SQL . ';');
            foreach ($data ?: [] as $d) {
                $ref = (string) $d['ao_referencia'];
                unset($d['ao_referencia']);
                $map[$ref][] = new tarif_opcional($d);
            }
        }

        return $map;
    }

    /**
     * Referencias escapadas para un IN (...), en lotes de 500.
     *
     * @param list<string> $referencias
     * @return list<string>
     */
    private static function lotes_referencias(array $referencias, \fs_model $model): array
    {
        $lotes = [];
        foreach (array_chunk(array_values(array_unique(array_map('strval', $referencias))), 500) as $lote) {
            $lotes[] = implode(',', array_map([$model, 'var2str'], $lote));
        }

        return $lotes;
    }

    public function remove($referencia, $id_opcional)
    {
        return $this->db->exec('DELETE FROM ' . $this->table_name
            . ' WHERE referencia = ' . $this->var2str($referencia)
            . ' AND id_opcional = ' . $this->intval($id_opcional) . ';');
    }

    public function exists_relation($referencia, $id_opcional)
    {
        $data = $this->db->select('SELECT * FROM ' . $this->table_name
            . ' WHERE referencia = ' . $this->var2str($referencia)
            . ' AND id_opcional = ' . $this->intval($id_opcional) . ';');

        return ($data && count($data) > 0);
    }

    /**
     * Opcionales sueltos asignados directamente al artículo (sin grupo).
     *
     * @return array<int, catalogo_opcional>
     */
    public function get_opcionales_sueltos_from_articulo($referencia)
    {
        $list = [];
        $data = $this->db->select('SELECT o.*, ao.obligatorio AS obligatorio_en_articulo FROM ' . catalogo_opcional::TABLE . ' o'
            . ' INNER JOIN ' . $this->table_name . ' ao ON o.id = ao.id_opcional'
            . ' WHERE ao.referencia = ' . $this->var2str($referencia)
            . ' AND ' . self::sql_no_cubierto_por_grupo('ao.referencia', 'o.id')
            . ' ORDER BY ' . self::ORDEN_SQL . ';');
        if ($data) {
            foreach ($data as $d) {
                $list[] = new catalogo_opcional($d);
            }
        }

        return $list;
    }

    /**
     * Opcionales resueltos para venta: sueltos directos + variantes de grupos asignados.
     *
     * @return array<int, catalogo_opcional>
     */
    public function get_opcionales_from_articulo($referencia)
    {
        $list = [];
        $seen = [];

        foreach ($this->get_opcionales_sueltos_from_articulo($referencia) as $opcional) {
            $id = (int) $opcional->id;
            if (!isset($seen[$id])) {
                $list[] = $opcional;
                $seen[$id] = true;
            }
        }

        $grupoRel = $this->articulo_opcional_grupo_model();
        foreach ($grupoRel->get_grupos_from_articulo($referencia) as $grupo) {
            foreach ($grupo->get_opcionales_activos() as $opcional) {
                $id = (int) $opcional->id;
                if (!isset($seen[$id])) {
                    $list[] = $opcional;
                    $seen[$id] = true;
                }
            }
        }

        usort($list, static function (catalogo_opcional $a, catalogo_opcional $b): int {
            return strcmp((string) $a->nombre, (string) $b->nombre);
        });

        return $list;
    }

    /**
     * Opcionales sueltos asignados directamente al artículo, hidratados como
     * tarif_opcional. Additive relocation read for the absorbed configurator
     * and tarifario consumers (design D4); the catalogo-typed variant stays
     * available through get_opcionales_sueltos_from_articulo().
     *
     * @return array<int, tarif_opcional>
     */
    public function get_opcionales_directos_from_articulo($referencia)
    {
        $list = [];
        $data = $this->db->select('SELECT o.* FROM ' . catalogo_opcional::TABLE . ' o'
            . ' INNER JOIN ' . $this->table_name . ' ao ON o.id = ao.id_opcional'
            . ' WHERE ao.referencia = ?'
            . ' AND ' . self::sql_no_cubierto_por_grupo('ao.referencia', 'o.id')
            . ' ORDER BY ' . self::ORDEN_SQL . ';', [$referencia]);
        if ($data) {
            foreach ($data as $d) {
                $list[] = new tarif_opcional($d);
            }
        }

        return $list;
    }

    public function get_articulos_from_opcional($id_opcional)
    {
        $list = [];
        $data = $this->db->select('SELECT a.* FROM articulos a'
            . ' INNER JOIN ' . $this->table_name . ' ao ON a.referencia = ao.referencia'
            . ' WHERE ao.id_opcional = ' . $this->intval($id_opcional)
            . ' ORDER BY a.referencia ASC;');
        if ($data) {
            foreach ($data as $d) {
                $list[] = new articulo($d);
            }
        }

        return $list;
    }

    /**
     * Optionals that reach at least one article of the family (directly or
     * through a group), ordered by name.
     *
     * @return array<int, tarif_opcional>
     */
    public function get_opcionales_from_familia($codfamilia)
    {
        $list = [];
        $data = $this->db->select('SELECT o.* FROM ' . catalogo_opcional::TABLE . ' o'
            . ' WHERE o.id IN (' . self::sql_ids_opcionales_de_familias($this->var2str($codfamilia)) . ')'
            . ' ORDER BY o.nombre ASC;');
        if ($data) {
            foreach ($data as $d) {
                $list[] = new tarif_opcional($d);
            }
        }

        return $list;
    }

    /**
     * Opcionales de los artículos dados, asignados directamente o por un grupo
     * de opcionales: la misma regla que get_opcionales_from_familia(), por
     * referencia en lugar de por familia. Cada opcional una vez.
     *
     * @param list<string> $referencias
     * @return array<int, tarif_opcional>
     */
    public function get_opcionales_from_referencias(array $referencias): array
    {
        $list = [];
        foreach (self::lotes_referencias($referencias, $this) as $in) {
            $data = $this->db->select('SELECT o.* FROM ' . catalogo_opcional::TABLE . ' o'
                . ' WHERE o.id IN (SELECT ao.id_opcional FROM ' . self::TABLE . ' ao WHERE ao.referencia IN (' . $in . ')'
                . ' UNION SELECT gr.id_opcional FROM catalogo_articulo_opcional_grupo ag'
                . ' INNER JOIN catalogo_opcional_grupo_rel gr ON gr.id_grupo = ag.id_grupo'
                . ' WHERE ag.referencia IN (' . $in . '))'
                . ' ORDER BY o.nombre ASC;');
            foreach ($data ?: [] as $d) {
                $list[(int) $d['id']] = new tarif_opcional($d);
            }
        }

        return array_values($list);
    }

    public function delete_all_from_articulo($referencia)
    {
        return $this->db->exec('DELETE FROM ' . $this->table_name
            . ' WHERE referencia = ' . $this->var2str($referencia) . ';');
    }

    public function delete_all_from_opcional($id_opcional)
    {
        return $this->db->exec('DELETE FROM ' . $this->table_name
            . ' WHERE id_opcional = ' . $this->intval($id_opcional) . ';');
    }

    public function count_articulos($id_opcional)
    {
        $data = $this->db->select('SELECT COUNT(*) as total FROM ' . $this->table_name
            . ' WHERE id_opcional = ' . $this->intval($id_opcional) . ';');
        if ($data) {
            return intval($data[0]['total']);
        }

        return 0;
    }

    public function exists()
    {
        if (is_null($this->id)) {
            return false;
        }

        return $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE id = ' . $this->intval($this->id) . ';');
    }

    public function save()
    {
        if ($this->exists()) {
            $sql = 'UPDATE ' . $this->table_name . ' SET '
                . 'referencia = ' . $this->var2str($this->referencia)
                . ', id_opcional = ' . $this->intval($this->id_opcional)
                . ', obligatorio = ' . $this->var2str($this->obligatorio)
                . ', cantidad_max = ' . max(1, (int) $this->cantidad_max)
                . ' WHERE id = ' . $this->intval($this->id) . ';';
        } else {
            $sql = 'INSERT INTO ' . $this->table_name . ' (referencia, id_opcional, obligatorio, cantidad_max) VALUES ('
                . $this->var2str($this->referencia) . ','
                . $this->intval($this->id_opcional) . ','
                . $this->var2str($this->obligatorio) . ','
                . max(1, (int) $this->cantidad_max) . ');';
        }

        if ($this->db->exec($sql)) {
            if (is_null($this->id)) {
                $this->id = $this->db->lastval();
            }
            return true;
        }

        return false;
    }

    public function delete()
    {
        return $this->db->exec('DELETE FROM ' . $this->table_name . ' WHERE id = ' . $this->intval($this->id) . ';');
    }
}
