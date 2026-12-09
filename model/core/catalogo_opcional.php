<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\model;

/**
 * Opcional del catálogo asociable a artículos y familias.
 */
class catalogo_opcional extends \fs_model
{
    public const TABLE = 'catalogo_opcionales';
    public const TIPO_PRECIO_FIJO = 'fijo';
    public const TIPO_PRECIO_PORCENTAJE = 'porcentaje';

    public $id;
    /** @var string|null Código interno, generado y no editable: lo usan las reglas (REF-04). */
    public $codigo;
    /** @var string|null REF / SKU visible: obligatoria, única, editable, 18 caracteres (REF-04). */
    public $referencia;
    public $nombre;
    public $descripcion;
    public $precio;
    public $tipo_precio;
    public $porcentaje;
    public $activo;
    /** @var int Mínimo de unidades seleccionables del opcional (>= 0; 0 = sin mínimo). */
    public $cantidad_min;
    /** @var int Máximo de unidades seleccionables del opcional (>= 1). */
    public $cantidad_max;
    /** @var string|null Nombre de fichero de la imagen (sin ruta), o null. */
    public $imagen;
    /** @var bool Solo relevante al cargar opcionales asignados a un artículo concreto. */
    public $obligatorio_en_articulo = false;

    public function __construct($data = false)
    {
        parent::__construct(self::TABLE);

        if ($data) {
            $this->id = isset($data['id']) ? intval($data['id']) : null;
            $this->codigo = $data['codigo'];
            $this->referencia = $data['referencia'] ?? null;
            $this->nombre = $data['nombre'];
            $this->descripcion = $data['descripcion'];
            $this->precio = floatval($data['precio']);
            $this->tipo_precio = $this->normalizeTipoPrecio($data['tipo_precio'] ?? self::TIPO_PRECIO_FIJO);
            $this->porcentaje = isset($data['porcentaje']) && $data['porcentaje'] !== ''
                ? floatval($data['porcentaje'])
                : null;
            $this->activo = $this->str2bool($data['activo']);
            $this->cantidad_min = isset($data['cantidad_min']) && $data['cantidad_min'] !== null && $data['cantidad_min'] !== ''
                ? intval($data['cantidad_min'])
                : 1;
            $this->cantidad_max = isset($data['cantidad_max']) && $data['cantidad_max'] !== null && $data['cantidad_max'] !== ''
                ? intval($data['cantidad_max'])
                : 1;
            $this->imagen = isset($data['imagen']) && $data['imagen'] !== '' ? $data['imagen'] : null;
            if (array_key_exists('obligatorio_en_articulo', $data)) {
                $this->obligatorio_en_articulo = $this->str2bool($data['obligatorio_en_articulo']);
            } elseif (array_key_exists('obligatorio', $data)) {
                $this->obligatorio_en_articulo = $this->str2bool($data['obligatorio']);
            }
        } else {
            $this->id = null;
            $this->codigo = null;
            $this->referencia = null;
            $this->nombre = '';
            $this->descripcion = '';
            $this->precio = 0.0;
            $this->tipo_precio = self::TIPO_PRECIO_FIJO;
            $this->porcentaje = null;
            $this->activo = true;
            $this->cantidad_min = 1;
            $this->cantidad_max = 1;
            $this->imagen = null;
        }
    }

    /**
     * Ruta relativa de la imagen del opcional, o cadena vacía si no tiene.
     * El valor persistido es un nombre de fichero desnudo, sin ruta ni URL.
     */
    public function imagen_url(): string
    {
        $imagen = trim((string) $this->imagen);
        if ($imagen === '') {
            return '';
        }

        return 'imgs/opcionales/' . basename(str_replace('\\', '/', $imagen));
    }

    /**
     * Child-table model seam for the per-language name/description rows.
     * Overridable so the read chain is unit-testable without a database.
     */
    protected function idioma_model()
    {
        return new catalogo_opcional_idioma();
    }

    /**
     * Language registry seam. Overridable so the fallback chain is
     * unit-testable without a database.
     */
    protected function language_registry()
    {
        return new catalogo_idioma();
    }

    /**
     * Nombre del opcional para un idioma (GDI-13 / AD-3).
     *
     * Un código ausente devuelve la columna base; si no, la fila del idioma
     * pedido; si no existe, la del idioma por defecto configurado; si tampoco,
     * la columna base. Todos los tramos son lecturas puras: no se materializa
     * ninguna fila.
     */
    public function get_nombre_idioma($codidioma = null): string
    {
        if ($codidioma === null || $codidioma === '') {
            return (string) $this->nombre;
        }

        return $this->resolveIdiomaValue((string) $codidioma, 'nombre', (string) $this->nombre);
    }

    /**
     * Descripción del opcional para un idioma (GDI-13 / AD-3). Misma cadena de
     * lectura que `get_nombre_idioma()`.
     */
    public function get_descripcion_idioma($codidioma = null): string
    {
        if ($codidioma === null || $codidioma === '') {
            return (string) $this->descripcion;
        }

        return $this->resolveIdiomaValue((string) $codidioma, 'descripcion', (string) $this->descripcion);
    }

    private function resolveIdiomaValue(string $codidioma, string $field, string $base): string
    {
        $codidioma = catalogo_idioma::normalize_code($codidioma);
        if ($this->codigo === null || $this->codigo === '') {
            return $base;
        }

        $model = $this->idioma_model();

        // Mirror semantics: the configured default language IS the base column,
        // so it must resolve straight to the base and never read a (possibly
        // stale) default-language child row.
        $defaultCode = $this->effective_default_code();
        if ($defaultCode !== '' && $defaultCode === $codidioma) {
            return $base;
        }

        $row = $model->get_by_opcional_idioma($this->codigo, $codidioma);
        if ($row) {
            return (string) ($row->$field ?? '');
        }

        // A non-default language with no row falls back to the base (which
        // carries the configured default).
        return $base;
    }

    /**
     * Effective default language code, resolved through the overridable
     * registry seam so the mirror branch is unit-testable without a database.
     */
    private function effective_default_code(): string
    {
        return (string) $this->language_registry()->get_effective_default_code();
    }

    /**
     * Todas las filas de idioma de este opcional (GDI-13).
     *
     * @return array<int, catalogo_opcional_idioma>
     */
    public function get_idiomas(): array
    {
        if ($this->codigo === null || $this->codigo === '') {
            return [];
        }

        return $this->idioma_model()->all_from_opcional($this->codigo);
    }

    /**
     * Upsert del nombre/descripción de un idioma (GDI-13).
     *
     * Mirror semantics (maintainer-approved): the configured-default language is
     * stored in the base columns `nombre`/`descripcion`, not in a child row, so
     * `search()`, `ORDER BY nombre` and tpvmod name-based dedupe keep working.
     * Writing the effective default code mirrors into the base columns and
     * persists through `save()`; any other code upserts a child row.
     *
     * Un par vacío (nombre Y descripción vacíos) significa "ausente" y elimina
     * la fila a través de `catalogo_opcional_idioma::save()`; nunca se almacena
     * una fila totalmente vacía.
     */
    public function set_idioma($codidioma, $nombre, $descripcion): bool
    {
        $codidioma = catalogo_idioma::normalize_code($codidioma);
        if ($this->codigo === null || $this->codigo === '' || $codidioma === '') {
            return false;
        }

        if ($codidioma === $this->effective_default_code()) {
            return $this->mirror_default_idioma((string) $nombre, (string) $descripcion);
        }

        $row = $this->idioma_model()->get_by_opcional_idioma($this->codigo, $codidioma);
        if (!$row) {
            $row = $this->idioma_model();
            $row->codigo = $this->codigo;
            $row->codidioma = $codidioma;
        }

        $row->nombre = (string) $nombre;
        $row->descripcion = (string) $descripcion;

        return (bool) $row->save();
    }

    /**
     * Mirrors the default language into the base `nombre`/`descripcion` and
     * persists. `save()` -> `test()` owns the required non-empty name rule; when
     * the save is rejected the previous base values are restored so a failed
     * write never leaves the in-memory row ahead of the database.
     */
    private function mirror_default_idioma(string $nombre, string $descripcion): bool
    {
        $prevNombre = $this->nombre;
        $prevDescripcion = $this->descripcion;

        $this->nombre = $nombre;
        $this->descripcion = $descripcion;

        if ($this->save()) {
            return true;
        }

        $this->nombre = $prevNombre;
        $this->descripcion = $prevDescripcion;

        return false;
    }

    /**
     * Bridge-backed membership list, ordered by group `orden` then `nombre`.
     *
     * @return array<int, catalogo_opcional_grupo>
     */
    public function get_grupos(): array
    {
        if (!$this->id) {
            return [];
        }

        $list = [];
        $data = $this->db->select(
            'SELECT g.* FROM ' . catalogo_opcional_grupo::TABLE . ' g'
            . ' INNER JOIN ' . catalogo_opcional_grupo_rel::TABLE . ' r ON r.id_grupo = g.id'
            . ' WHERE r.id_opcional = ' . $this->intval($this->id)
            . ' ORDER BY g.orden ASC, g.nombre ASC;'
        );
        if ($data) {
            foreach ($data as $d) {
                $list[] = new catalogo_opcional_grupo($d);
            }
        }

        return $list;
    }

    /**
     * Bridge-backed group labels (multi-membership replacement for the removed
     * single-valued etiqueta_grupo()).
     *
     * @return list<string>
     */
    public function grupos_labels(): array
    {
        if (!$this->id) {
            return [];
        }

        $labels = [];
        $data = $this->db->select(
            'SELECT g.nombre FROM ' . catalogo_opcional_grupo::TABLE . ' g'
            . ' INNER JOIN ' . catalogo_opcional_grupo_rel::TABLE . ' r ON r.id_grupo = g.id'
            . ' WHERE r.id_opcional = ' . $this->intval($this->id)
            . ' ORDER BY g.orden ASC, g.nombre ASC;'
        );
        if ($data) {
            foreach ($data as $d) {
                $labels[] = (string) $d['nombre'];
            }
        }

        return $labels;
    }

    /**
     * @return list<int>
     */
    public function grupo_ids(): array
    {
        if (!$this->id) {
            return [];
        }

        return $this->grupo_rel_model()->group_ids_for_opcional((int) $this->id);
    }

    /**
     * Bridge membership test: grouped ⇔ at least one bridge row.
     */
    public function is_grouped(): bool
    {
        if (!$this->id) {
            return false;
        }

        return (bool) $this->db->select(
            'SELECT 1 FROM ' . catalogo_opcional_grupo_rel::TABLE
            . ' WHERE id_opcional = ' . $this->intval($this->id) . ' LIMIT 1;'
        );
    }

    public function es_precio_porcentaje(): bool
    {
        return $this->tipo_precio === self::TIPO_PRECIO_PORCENTAJE;
    }

    public function get_porcentaje($codlista = null)
    {
        if (!$this->es_precio_porcentaje()) {
            return null;
        }

        if ($codlista !== null && $codlista !== '') {
            $precioLista = $this->get_precio_lista($codlista);
            if ($precioLista && $precioLista->porcentaje !== null) {
                return floatval($precioLista->porcentaje);
            }
        }

        return $this->porcentaje !== null ? floatval($this->porcentaje) : null;
    }

    /**
     * Calcula el PVP del opcional en función del PVP del artículo cuando usa porcentaje.
     *
     * @param object|float $articulo Instancia articulo o PVP numérico
     */
    public function precio_para_articulo($articulo, $codlista = null): float
    {
        if ($this->es_precio_porcentaje()) {
            $porcentaje = $this->get_porcentaje($codlista);
            if ($porcentaje !== null) {
                $pvp = $this->resolveArticuloPvp($articulo);
                $decimals = defined('FS_NF0_ART') ? (int) FS_NF0_ART : 2;

                return bround($pvp * ($porcentaje / 100), $decimals);
            }
        }

        if (!$this->id) {
            return floatval($this->precio);
        }

        return $this->precio_en_lista($codlista);
    }

    public function etiqueta_precio_base(): string
    {
        if ($this->es_precio_porcentaje()) {
            $porcentaje = $this->porcentaje;
            if ($porcentaje === null) {
                return '-';
            }

            return rtrim(rtrim(number_format($porcentaje, 2, ',', '.'), '0'), ',') . '%';
        }

        return number_format($this->precio, 2, ',', '.');
    }

    public function etiqueta_precio_lista($codlista = null): string
    {
        if ($this->es_precio_porcentaje()) {
            $porcentaje = $this->get_porcentaje($codlista);
            if ($porcentaje === null) {
                return '-';
            }

            return rtrim(rtrim(number_format($porcentaje, 2, ',', '.'), '0'), ',') . '%';
        }

        return number_format($this->precio_en_lista($codlista), 2, ',', '.');
    }

    private function normalizeTipoPrecio($tipo): string
    {
        return $tipo === self::TIPO_PRECIO_PORCENTAJE
            ? self::TIPO_PRECIO_PORCENTAJE
            : self::TIPO_PRECIO_FIJO;
    }

    private function resolveArticuloPvp($articulo): float
    {
        if (is_object($articulo)) {
            if (isset($articulo->pvp)) {
                return floatval($articulo->pvp);
            }

            return floatval($articulo->precio ?? 0);
        }

        return floatval($articulo);
    }

    protected function install()
    {
        new catalogo_lista_precio();
        return '';
    }

    public function url()
    {
        if (is_null($this->id)) {
            return 'index.php?page=ventas_opcional';
        }

        return 'index.php?page=ventas_opcional&id=' . urlencode((string) $this->id);
    }

    public function url_nuevo_en_grupo(int $idGrupo): string
    {
        return 'index.php?page=ventas_opcional&id_grupo=' . urlencode((string) $idGrupo);
    }

    /**
     * Adds the opcional to a group through the bridge (idempotent). Its direct
     * article relations are kept (OPG-11).
     */
    public function add_to_grupo(int $idGrupo): bool
    {
        if (!$this->id || $idGrupo <= 0) {
            return false;
        }

        if (!$this->grupo_exists($idGrupo)) {
            $this->new_error_msg('Grupo no encontrado.');
            return false;
        }

        // OPG-11: agrupar no borra las asignaciones sueltas a artículos.
        return (bool) $this->grupo_rel_model()->add((int) $this->id, $idGrupo);
    }

    /**
     * Removes one bridge membership. Never restores direct article relations.
     */
    public function remove_from_grupo(int $idGrupo): bool
    {
        if (!$this->id || $idGrupo <= 0) {
            return false;
        }

        $this->grupo_rel_model()->remove((int) $this->id, $idGrupo);

        return true;
    }

    /**
     * Replaces the membership set with the normalized target set (`intval`,
     * `> 0`, `array_unique`). Direct article relations are kept (OPG-11).
     */
    public function set_grupos(array $idGrupos): bool
    {
        if (!$this->id) {
            return false;
        }

        $target = [];
        foreach ($idGrupos as $idGrupo) {
            $idGrupo = (int) $idGrupo;
            if ($idGrupo > 0) {
                $target[$idGrupo] = $idGrupo;
            }
        }

        $current = $this->grupo_ids();

        $rel = $this->grupo_rel_model();
        $ok = true;
        foreach ($target as $idGrupo) {
            if (!in_array($idGrupo, $current, true)) {
                $ok = $rel->add((int) $this->id, $idGrupo) && $ok;
            }
        }
        foreach ($current as $idGrupo) {
            if (!isset($target[$idGrupo])) {
                $ok = $rel->remove((int) $this->id, $idGrupo) && $ok;
            }
        }

        return $ok;
    }

    /**
     * Bridge model accessor. Overridable seam so membership writes are
     * unit-testable without a live database.
     */
    protected function grupo_rel_model(): catalogo_opcional_grupo_rel
    {
        return new catalogo_opcional_grupo_rel();
    }

    /**
     * Direct article↔opcional relation accessor. Overridable seam.
     */
    protected function articulo_opcional_model(): catalogo_articulo_opcional
    {
        return new catalogo_articulo_opcional();
    }

    /**
     * Flow-condition model accessor. Overridable seam so the FLC-09 cascade is
     * unit-testable without a live database.
     */
    protected function flujo_condicion_model()
    {
        return new catalogo_flujo_condicion();
    }

    /**
     * Flow-action model accessor. Overridable seam so the FLC-09 cascade is
     * unit-testable without a live database.
     */
    protected function flujo_accion_model()
    {
        return new catalogo_flujo_accion();
    }

    /**
     * FLC-09 app-side cascade: drop every flow condition and action that
     * references this opcional by (tipo, código). The flow models are
     * plugin-local; the availability guard keeps a missing class from fataling
     * the delete path.
     */
    private function deleteFlujoSubjectReferences(): void
    {
        $codigo = (string) $this->codigo;

        if (class_exists(catalogo_flujo_condicion::class)) {
            $this->flujo_condicion_model()->delete_all_from_sujeto('opcional', $codigo);
        }

        if (class_exists(catalogo_flujo_accion::class)) {
            $this->flujo_accion_model()->delete_all_from_sujeto('opcional', $codigo);
        }
    }

    private function grupo_exists(int $idGrupo): bool
    {
        return (bool) $this->db->select(
            'SELECT * FROM ' . catalogo_opcional_grupo::TABLE
            . ' WHERE id = ' . $this->intval($idGrupo) . ';'
        );
    }

    /**
     * Loose opcionales: no bridge row in any group (OPG-04).
     *
     * @return array<int, static>
     */
    public function all_sin_grupo(int $offset = 0, int $limit = FS_ITEM_LIMIT): array
    {
        $list = [];
        $data = $this->db->select_limit(
            'SELECT * FROM ' . $this->table_name . ' o'
            . ' WHERE NOT EXISTS (SELECT 1 FROM ' . catalogo_opcional_grupo_rel::TABLE . ' r WHERE r.id_opcional = o.id)'
            . ' ORDER BY o.nombre ASC',
            $limit,
            $offset
        );
        if ($data) {
            foreach ($data as $d) {
                $list[] = new static($d);
            }
        }

        return $list;
    }

    /**
     * Active loose opcionales (bridge anti-join). Used by the TPV available
     * list so grouped opcionales are never offered as loose.
     *
     * @return array<int, static>
     */
    public function all_activos_sin_grupo(int $offset = 0, int $limit = FS_ITEM_LIMIT): array
    {
        $list = [];
        $data = $this->db->select_limit(
            'SELECT * FROM ' . $this->table_name . ' o'
            . ' WHERE o.activo = TRUE AND NOT EXISTS (SELECT 1 FROM '
            . catalogo_opcional_grupo_rel::TABLE . ' r WHERE r.id_opcional = o.id)'
            . ' ORDER BY o.nombre ASC',
            $limit,
            $offset
        );
        if ($data) {
            foreach ($data as $d) {
                $list[] = new static($d);
            }
        }

        return $list;
    }

    /**
     * Available list for a group editor (OPG-07): every opcional not already
     * in this group, including members of other groups.
     *
     * @return array<int, static>
     */
    public function all_not_in_grupo(int $idGrupo, int $offset = 0, int $limit = FS_ITEM_LIMIT): array
    {
        $list = [];
        $data = $this->db->select_limit(
            'SELECT * FROM ' . $this->table_name . ' o'
            . ' WHERE NOT EXISTS (SELECT 1 FROM ' . catalogo_opcional_grupo_rel::TABLE . ' r'
            . ' WHERE r.id_opcional = o.id AND r.id_grupo = ' . $this->intval($idGrupo) . ')'
            . ' ORDER BY o.nombre ASC',
            $limit,
            $offset
        );
        if ($data) {
            foreach ($data as $d) {
                $list[] = new static($d);
            }
        }

        return $list;
    }

    public function get($id)
    {
        $data = $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE id = ' . $this->intval($id) . ';');
        if ($data) {
            return new static($data[0]);
        }

        return false;
    }

    public function get_by_codigo($codigo)
    {
        $data = $this->db->select('SELECT * FROM ' . $this->table_name
            . ' WHERE codigo = ' . $this->var2str($codigo) . ';');
        if ($data) {
            return new static($data[0]);
        }

        return false;
    }

    public function get_by_referencia($referencia)
    {
        $data = $this->db->select('SELECT * FROM ' . $this->table_name
            . ' WHERE referencia = ' . $this->var2str($referencia) . ';');
        if ($data) {
            return new static($data[0]);
        }

        return false;
    }

    /**
     * REF de un alta automática (alta rápida, importadores) que no la trae: el código si
     * cabe en 18 y está libre; si no, el código recortado con un sufijo -n libre.
     */
    private function referencia_automatica(): string
    {
        $base = mb_substr($this->codigo, 0, 14);
        $candidata = mb_strlen($this->codigo) <= 18 ? $this->codigo : $base;
        for ($n = 1; ($otro = $this->get_by_referencia($candidata)) && $otro->id != $this->id; $n++) {
            $candidata = $base . '-' . $n;
        }

        return $candidata;
    }

    public function get_new_codigo()
    {
        $data = $this->db->select('SELECT MAX(id) as max_id FROM ' . $this->table_name . ';');
        $num = 1;
        if ($data && $data[0]['max_id']) {
            $num = intval($data[0]['max_id']) + 1;
        }

        return 'OPC' . str_pad((string) $num, 4, '0', STR_PAD_LEFT);
    }

    public function get_articulos()
    {
        $rel = new catalogo_articulo_opcional();
        return $rel->get_articulos_from_opcional($this->id);
    }

    /**
     * Assigns the optional to every article of the family (through its groups
     * when it is a group variant). There is no optional-family relation: the
     * family is only a way to reach its articles. Existing assignments are
     * skipped, so their `obligatorio` flag is kept.
     *
     * @return array{articulos: int, fallos: int}
     */
    public function add_familia($codfamilia): array
    {
        return $this->propagar_familia((string) $codfamilia, true);
    }

    /**
     * Removes the optional (or its groups) from every article of the family.
     *
     * @return array{articulos: int, fallos: int}
     */
    public function remove_familia($codfamilia): array
    {
        return $this->propagar_familia((string) $codfamilia, false);
    }

    /** @return array{articulos: int, fallos: int} */
    private function propagar_familia(string $codfamilia, bool $asignar): array
    {
        $result = ['articulos' => 0, 'fallos' => 0];
        if ($codfamilia === '' || $this->id === null) {
            return $result;
        }

        $referencias = [];
        foreach ($this->db->select('SELECT referencia FROM articulos WHERE codfamilia = '
            . $this->var2str($codfamilia) . ' ORDER BY referencia ASC;') ?: [] as $row) {
            $referencias[] = (string) $row['referencia'];
        }

        $grupoIds = $this->grupo_ids();
        if ($grupoIds !== []) {
            $grupoRel = new catalogo_articulo_opcional_grupo();
            foreach ($grupoIds as $idGrupo) {
                foreach ($referencias as $referencia) {
                    $ok = $asignar ? $grupoRel->add($referencia, (int) $idGrupo) : $grupoRel->remove($referencia, (int) $idGrupo);
                    $result[$ok ? 'articulos' : 'fallos']++;
                }
            }

            return $result;
        }

        $rel = $this->articulo_opcional_model();
        foreach ($referencias as $referencia) {
            if ($asignar && $rel->exists_relation($referencia, $this->id)) {
                continue;
            }
            $ok = $asignar ? $rel->add($referencia, $this->id) : $rel->remove($referencia, $this->id);
            $result[$ok ? 'articulos' : 'fallos']++;
        }

        return $result;
    }

    public function exists()
    {
        if (is_null($this->id)) {
            return false;
        }

        return $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE id = ' . $this->intval($this->id) . ';');
    }

    /**
     * Referencia tal como se escribe: sin espacios en los extremos y sin entidades
     * HTML (decodifica también las escapadas varias veces: «&amp;gt;» → «>»).
     */
    public static function referencia_sin_escapar(string $referencia): string
    {
        if (!class_exists(\FSFramework\Plugins\catalogo_core\Services\ReferenciasMigration::class)) {
            require_once __DIR__ . '/../../Services/ReferenciasMigration.php';
        }

        return \FSFramework\Plugins\catalogo_core\Services\ReferenciasMigration::referenciaSinEscapar($referencia);
    }

    public function test()
    {
        $this->codigo = $this->no_html(trim((string) $this->codigo));
        if ($this->codigo === '') {
            $this->codigo = $this->get_new_codigo();
        }
        // La referencia es un identificador (SKU), como la del artículo: se guarda tal
        // cual. no_html() la desfiguraba («>» → «&gt;», y otra vez en cada guardado) y
        // contaba el escape en el límite de 18. Lo que ya llegue escapado se decodifica.
        $this->referencia = self::referencia_sin_escapar((string) $this->referencia);
        if ($this->referencia === '') {
            $this->referencia = $this->referencia_automatica();
        }
        $this->nombre = $this->no_html($this->nombre);
        $this->descripcion = $this->no_html($this->descripcion);

        if (mb_strlen($this->codigo) < 1 || mb_strlen($this->codigo) > 20) {
            $this->new_error_msg('Código de opcional no válido. Debe tener entre 1 y 20 caracteres.');
            return false;
        }

        if (mb_strlen($this->nombre) < 1 || mb_strlen($this->nombre) > 100) {
            $this->new_error_msg('Nombre de opcional no válido.');
            return false;
        }

        $existente = $this->get_by_codigo($this->codigo);
        if ($existente && $existente->id != $this->id) {
            $this->new_error_msg('Ya existe un opcional con el código: ' . $this->codigo);
            return false;
        }

        if (mb_strlen($this->referencia) > 18) {
            $this->new_error_msg('Referencia de opcional no válida. Debe tener entre 1 y 18 caracteres.');
            return false;
        }

        $existente = $this->get_by_referencia($this->referencia);
        if ($existente && $existente->id != $this->id) {
            $this->new_error_msg('Ya existe un opcional con la referencia: ' . $this->referencia);
            return false;
        }

        $this->tipo_precio = $this->normalizeTipoPrecio($this->tipo_precio);

        if ($this->es_precio_porcentaje()) {
            if ($this->porcentaje === null || $this->porcentaje < 0) {
                $this->new_error_msg('El porcentaje del opcional no es válido.');
                return false;
            }
        }
        // A fixed price may be negative: an opcional can discount the base
        // price ("Sin puerta", "Descontar kit"). Only the percentage stays >= 0.

        if ($this->cantidad_min === null || $this->cantidad_min === '' || !is_numeric($this->cantidad_min)) {
            $this->cantidad_min = 1;
        }
        $this->cantidad_min = (int) $this->cantidad_min;
        if ($this->cantidad_min < 0) {
            $this->new_error_msg('La cantidad mínima del opcional no puede ser negativa.');
            return false;
        }

        if ($this->cantidad_max === null || $this->cantidad_max === '' || !is_numeric($this->cantidad_max)) {
            $this->cantidad_max = 1;
        }
        $this->cantidad_max = (int) $this->cantidad_max;
        if ($this->cantidad_max < 1) {
            $this->new_error_msg('La cantidad máxima del opcional debe ser mayor o igual a 1.');
            return false;
        }

        if ($this->cantidad_min > $this->cantidad_max) {
            $this->new_error_msg('La cantidad mínima del opcional no puede ser mayor que la máxima.');
            return false;
        }

        if ($this->imagen === null || trim((string) $this->imagen) === '') {
            $this->imagen = null;
        } else {
            $this->imagen = $this->no_html(basename(str_replace('\\', '/', (string) $this->imagen)));
        }

        return true;
    }

    public function save()
    {
        if (!$this->test()) {
            return false;
        }

        if ($this->exists()) {
            $sql = 'UPDATE ' . $this->table_name . ' SET '
                . 'codigo = ' . $this->var2str($this->codigo)
                . ', referencia = ' . $this->var2str($this->referencia)
                . ', nombre = ' . $this->var2str($this->nombre)
                . ', descripcion = ' . $this->var2str($this->descripcion)
                . ', precio = ' . $this->var2str($this->precio)
                . ', tipo_precio = ' . $this->var2str($this->tipo_precio)
                . ', porcentaje = ' . $this->var2str($this->porcentaje)
                . ', activo = ' . $this->var2str($this->activo)
                . ', cantidad_min = ' . $this->var2str($this->cantidad_min)
                . ', cantidad_max = ' . $this->var2str($this->cantidad_max)
                . ', imagen = ' . $this->var2str($this->imagen)
                . ' WHERE id = ' . $this->intval($this->id) . ';';
        } else {
            $sql = 'INSERT INTO ' . $this->table_name . ' (codigo, referencia, nombre, descripcion, precio, tipo_precio, porcentaje, activo, cantidad_min, cantidad_max, imagen) VALUES ('
                . $this->var2str($this->codigo) . ','
                . $this->var2str($this->referencia) . ','
                . $this->var2str($this->nombre) . ','
                . $this->var2str($this->descripcion) . ','
                . $this->var2str($this->precio) . ','
                . $this->var2str($this->tipo_precio) . ','
                . $this->var2str($this->porcentaje) . ','
                . $this->var2str($this->activo) . ','
                . $this->var2str($this->cantidad_min) . ','
                . $this->var2str($this->cantidad_max) . ','
                . $this->var2str($this->imagen) . ');';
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
        if ($this->id) {
            $this->grupo_rel_model()->delete_all_from_opcional((int) $this->id);
            // OCO-02: su composición (lote o alternativa) va con él.
            $this->componente_model()?->delete_all_from_opcional((int) $this->id);
        }

        if (!$this->db->exec('DELETE FROM ' . $this->table_name . ' WHERE id = ' . $this->intval($this->id) . ';')) {
            return false;
        }

        // FLC-09: only a successful owning DELETE may drop the flow references,
        // so a failed delete leaves the flow definitions intact.
        $this->deleteFlujoSubjectReferences();
        $this->configurador_model()?->delete_all_from_opcional((int) $this->id);

        return true;
    }

    /**
     * Composición seam (OCO-02). Overridable so the delete cascade is
     * unit-testable without a database.
     */
    protected function componente_model(): ?catalogo_opcional_componente
    {
        require_once __DIR__ . '/catalogo_opcional_componente.php';

        return new catalogo_opcional_componente();
    }

    /**
     * Configurador seam (configurador-opcionales CFG-21). Overridable so the
     * delete cascade is unit-testable without a database.
     */
    protected function configurador_model(): ?catalogo_configurador
    {
        require_once __DIR__ . '/catalogo_configurador.php';

        return new catalogo_configurador();
    }

    /**
     * Tablas que dependen de un opcional por `id_opcional`. La mayoría tienen
     * FK con ON DELETE CASCADE, pero se vacían explícitamente para no dejar
     * filas huérfanas si alguna FK no llegó a crearse. catalogo_opcional_familias,
     * tarif_tarifa_opcional_familia y tarif_tarifa_opcional_etiqueta son tablas
     * retiradas (sin XML ni lectores) que se limpian mientras existan.
     */
    public const DEPENDENT_TABLES = [
        'catalogo_opcional_grupo_rel',
        'catalogo_opcional_componentes',
        'tarif_opcional_precio_historial',
        'catalogo_articulo_opcional',
        'catalogo_opcional_precios',
        'catalogo_opcional_familias',
        'tarif_opcional_ext',
        'tarif_tarifa_opcional',
        'tarif_tarifa_opcional_familia',
        'tarif_tarifa_opcional_etiqueta',
        'tarif_tarifa_articulo_opcional',
    ];

    /**
     * Lo que organiza y condiciona a los opcionales, que se borra con ellos para poder reimportar de
     * cero: grupos, reglas y configuradores con sus enlaces. Hijos antes que padres (claves foráneas).
     */
    public const CONFIGURACION_TABLES = [
        'catalogo_flujo_condiciones',
        'catalogo_flujo_acciones',
        'catalogo_flujo_articulos',
        'catalogo_flujo_familias',
        'catalogo_configurador_flujos',
        'catalogo_configurador_grupos',
        'catalogo_configurador_opcionales',
        'catalogo_articulo_configurador',
        'catalogo_articulo_opcional_grupo',
        'catalogo_opcional_grupo_idiomas',
        'catalogo_flujos',
        'catalogo_configuradores',
        'catalogo_opcional_grupos',
    ];

    public function count_all(): int
    {
        $data = $this->db->select('SELECT COUNT(*) AS total FROM ' . $this->table_name . ';');

        return $data ? (int) $data[0]['total'] : 0;
    }

    /**
     * Borra TODOS los opcionales y todo lo que cuelga de ellos: relaciones con
     * artículos, familias y grupos, precios por tarifa, idiomas, historial de
     * precios; y con ellos todos los grupos, reglas y configuradores (CONFIGURACION_TABLES).
     * Todo o nada: una sentencia fallida deshace el borrado.
     *
     * @return int|false opcionales borrados, o false si no se pudo
     */
    public function delete_all()
    {
        $total = $this->count_all();

        $sql = [];
        foreach (self::DEPENDENT_TABLES as $table) {
            if ($this->db->table_exists($table)) {
                $sql[] = 'DELETE FROM ' . $table . ';';
            }
        }
        if ($this->db->table_exists('catalogo_opcional_idiomas')) {
            $sql[] = 'DELETE FROM catalogo_opcional_idiomas;';
        }
        $sql[] = 'DELETE FROM ' . $this->table_name . ';';
        foreach (self::CONFIGURACION_TABLES as $table) {
            if ($this->db->table_exists($table)) {
                $sql[] = 'DELETE FROM ' . $table . ';';
            }
        }

        $this->db->begin_transaction();
        foreach ($sql as $statement) {
            if (!$this->db->exec($statement)) {
                $this->db->rollback();

                return false;
            }
        }
        $this->db->commit();

        return $total;
    }

    public function all($offset = 0, $limit = FS_ITEM_LIMIT)
    {
        $list = [];
        $data = $this->db->select_limit('SELECT * FROM ' . $this->table_name . ' ORDER BY nombre ASC', $limit, $offset);
        if ($data) {
            foreach ($data as $d) {
                $list[] = new static($d);
            }
        }

        return $list;
    }

    public function all_activos($offset = 0, $limit = FS_ITEM_LIMIT)
    {
        $list = [];
        $data = $this->db->select_limit('SELECT * FROM ' . $this->table_name
            . ' WHERE activo = TRUE ORDER BY nombre ASC', $limit, $offset);
        if ($data) {
            foreach ($data as $d) {
                $list[] = new static($d);
            }
        }

        return $list;
    }

    /**
     * Lists opcionales honoring the legacy filters plus an optional trailing
     * group filter (design AD-5/AD-6). `$id_grupo` is appended last so the
     * pre-existing positional callers stay valid.
     *
     * @param string $query
     * @param int    $offset
     * @param string $codfamilia
     * @param string $codlista
     * @param bool   $solo_activos
     * @param string $id_grupo    ''=all, '0'=Sin grupo, numeric=group id
     * @return array
     */
    public function search($query = '', $offset = 0, $codfamilia = '', $codlista = '', $solo_activos = false, $id_grupo = '')
    {
        $list = [];
        $query = $this->no_html(mb_strtolower($query, 'UTF8'));
        $where_conditions = [];
        $precioTable = catalogo_opcional_precio::TABLE;
        $grupo_condition = $this->where_id_grupo($id_grupo, 'o');

        if ($codfamilia != '' || ($codlista != '' && $solo_activos) || $grupo_condition !== '') {
            $sql = 'SELECT DISTINCT o.* FROM ' . $this->table_name . ' o';

            if ($codfamilia != '') {
                $where_conditions[] = 'o.id IN (' . catalogo_articulo_opcional::sql_ids_opcionales_de_familias($this->var2str($codfamilia)) . ')';
            }

            if ($codlista != '' && $solo_activos) {
                $sql .= ' INNER JOIN ' . $precioTable . ' op ON o.id = op.id_opcional';
                $where_conditions[] = 'op.codlista = ' . $this->var2str($codlista);
            }

            if ($grupo_condition !== '') {
                $where_conditions[] = $grupo_condition;
            }

            if ($query != '') {
                $where_conditions[] = "(lower(o.codigo) LIKE '%" . $query . "%' OR lower(o.referencia) LIKE '%" . $query . "%' OR lower(o.nombre) LIKE '%" . $query . "%' OR " . $this->nombre_idioma_match('o', $query) . ")";
            }

            if (count($where_conditions) > 0) {
                $sql .= ' WHERE ' . implode(' AND ', $where_conditions);
            }
            $sql .= ' ORDER BY o.nombre ASC';
        } else {
            $sql = 'SELECT * FROM ' . $this->table_name;
            if ($query != '') {
                $sql .= " WHERE lower(codigo) LIKE '%" . $query . "%'"
                    . " OR lower(referencia) LIKE '%" . $query . "%'"
                    . " OR lower(nombre) LIKE '%" . $query . "%'"
                    . ' OR ' . $this->nombre_idioma_match($this->table_name, $query);
            }
            $sql .= ' ORDER BY nombre ASC';
        }

        $data = $this->db->select_limit($sql, FS_ITEM_LIMIT, $offset);
        if ($data) {
            foreach ($data as $d) {
                $list[] = new static($d);
            }
        }

        return $list;
    }

    /**
     * Condición SQL: el opcional tiene un nombre traducido (cualquier idioma)
     * que contiene `$query`. Complementa la búsqueda sobre la columna base
     * (idioma por defecto) para que un opcional se encuentre también por su
     * nombre en los demás idiomas configurados.
     *
     * `$query` debe llegar ya normalizado (minúsculas + no_html), igual que en
     * el resto de condiciones de búsqueda.
     *
     * @param string $alias alias o nombre de tabla del opcional en la consulta externa
     */
    protected function nombre_idioma_match(string $alias, string $query): string
    {
        return 'EXISTS (SELECT 1 FROM ' . catalogo_opcional_idioma::TABLE . ' oi'
            . ' WHERE oi.codigo = ' . $alias . ".codigo AND lower(oi.nombre) LIKE '%" . $query . "%')";
    }

    /**
     * Builds the group WHERE condition shared by the search paths (design
     * AD-9): `''` disables the filter, `'0'` selects loose rows through the
     * bridge anti-join, a numeric value selects that group through `EXISTS`.
     * `intval()` keeps the id non-injectable.
     *
     * @param string $id_grupo
     * @param string $alias
     * @return string empty when no filter applies
     */
    protected function where_id_grupo($id_grupo, string $alias = 'o'): string
    {
        $id_grupo = trim((string) $id_grupo);
        if ($id_grupo === '') {
            return '';
        }

        $bridge = catalogo_opcional_grupo_rel::TABLE;
        if ($id_grupo === '0') {
            return 'NOT EXISTS (SELECT 1 FROM ' . $bridge . ' r WHERE r.id_opcional = ' . $alias . '.id)';
        }

        return 'EXISTS (SELECT 1 FROM ' . $bridge . ' r WHERE r.id_opcional = ' . $alias
            . '.id AND r.id_grupo = ' . intval($id_grupo) . ')';
    }

    public function count()
    {
        $data = $this->db->select('SELECT COUNT(*) as total FROM ' . $this->table_name . ';');
        if ($data) {
            return intval($data[0]['total']);
        }

        return 0;
    }

    public function get_precios_listas()
    {
        $precio_model = new catalogo_opcional_precio();
        return $precio_model->all_from_opcional($this->id);
    }

    public function get_precio_lista($codlista)
    {
        $precio_model = new catalogo_opcional_precio();
        return $precio_model->get($this->id, $codlista);
    }

    public function precio_en_lista($codlista = null)
    {
        if ($codlista === null || $codlista === '') {
            $default = (new catalogo_lista_precio())->get_default();
            $codlista = $default ? $default->codlista : catalogo_lista_precio::DEFAULT_CODE;
        }

        $precio = $this->get_precio_lista($codlista);
        if ($precio) {
            return $precio->precio;
        }

        return $this->precio;
    }

    public function set_precio_lista($codlista, $precio)
    {
        $precio_model = new catalogo_opcional_precio();
        $p = $precio_model->get($this->id, $codlista);

        if ($p) {
            $p->precio = floatval($precio);
            $p->porcentaje = null;
        } else {
            $p = new catalogo_opcional_precio();
            $p->id_opcional = $this->id;
            $p->codlista = $codlista;
            $p->precio = floatval($precio);
            $p->porcentaje = null;
        }

        return $p->save();
    }

    public function set_porcentaje_lista($codlista, $porcentaje)
    {
        $precio_model = new catalogo_opcional_precio();
        $p = $precio_model->get($this->id, $codlista);

        if ($p) {
            $p->porcentaje = floatval($porcentaje);
            $p->precio = 0.0;
        } else {
            $p = new catalogo_opcional_precio();
            $p->id_opcional = $this->id;
            $p->codlista = $codlista;
            $p->porcentaje = floatval($porcentaje);
            $p->precio = 0.0;
        }

        return $p->save();
    }

    public function delete_precio_lista($codlista)
    {
        $precio_model = new catalogo_opcional_precio();
        $p = $precio_model->get($this->id, $codlista);
        if ($p) {
            return $p->delete();
        }

        return true;
    }

    public function delete_precios_listas()
    {
        $precio_model = new catalogo_opcional_precio();
        return $precio_model->delete_from_opcional($this->id);
    }
}
