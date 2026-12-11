<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\model;

require_once __DIR__ . '/catalogo_configurador.php';

/**
 * Grupo de opcionales (p. ej. Color con variantes Blanco, Rojo).
 */
class catalogo_opcional_grupo extends \fs_model
{
    public const TABLE = 'catalogo_opcional_grupos';

    public $id;
    public $codigo;
    public $nombre;
    public $exclusivo;
    public $activo;
    public $orden;
    /** @var string|null Código del grupo en un sistema externo (p. ej. característica ATNAM de SAP). */
    public $codigo_externo;
    /** @var int|null Unidades del grupo: mínimo y máximo de la suma de cantidades elegidas (CFG-24); null = sin rango. */
    public $cantidad_min;
    /** @var int|null */
    public $cantidad_max;
    /** @var string|null Código externo de la cantidad (≈ característica numérica de SAP, CFG-25). */
    public $codigo_externo_cantidad;
    /** @var bool Solo relevante al cargar grupos asignados a un artículo concreto. */
    public $obligatorio_en_articulo = false;

    public function __construct($data = false)
    {
        parent::__construct(self::TABLE);

        if ($data) {
            $this->id = intval($data['id']);
            $this->codigo = $data['codigo'];
            $this->nombre = $data['nombre'];
            $this->exclusivo = $this->str2bool($data['exclusivo'] ?? true);
            $this->activo = $this->str2bool($data['activo'] ?? true);
            $this->orden = intval($data['orden'] ?? 0);
            $this->codigo_externo = self::normalizar_codigo_externo($data['codigo_externo'] ?? null);
            $this->cantidad_min = isset($data['cantidad_min']) && $data['cantidad_min'] !== '' ? (int) $data['cantidad_min'] : null;
            $this->cantidad_max = isset($data['cantidad_max']) && $data['cantidad_max'] !== '' ? (int) $data['cantidad_max'] : null;
            $this->codigo_externo_cantidad = self::normalizar_codigo_externo($data['codigo_externo_cantidad'] ?? null);
            if (array_key_exists('obligatorio_en_articulo', $data)) {
                $this->obligatorio_en_articulo = $this->str2bool($data['obligatorio_en_articulo']);
            } elseif (array_key_exists('obligatorio', $data)) {
                $this->obligatorio_en_articulo = $this->str2bool($data['obligatorio']);
            }
        } else {
            $this->clear();
        }
    }

    public function url()
    {
        if (is_null($this->id)) {
            return 'index.php?page=ventas_opcional_grupo';
        }

        return 'index.php?page=ventas_opcional_grupo&id=' . urlencode((string) $this->id);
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

    public function get_by_codigo_externo(string $codigo)
    {
        $data = $this->db->select('SELECT * FROM ' . $this->table_name
            . ' WHERE codigo_externo = ' . $this->var2str($codigo) . ';');
        if ($data) {
            return new static($data[0]);
        }

        return false;
    }

    /** Recorta y convierte el vacío en NULL; respeta mayúsculas (cada sistema externo es distinto). */
    public static function normalizar_codigo_externo($codigo): ?string
    {
        $codigo = trim((string) $codigo);

        return $codigo === '' ? null : $codigo;
    }

    /** Devuelve '' si el código (ya normalizado) es válido o el motivo del rechazo. */
    public static function validar_codigo_externo(?string $codigo): string
    {
        if ($codigo === null) {
            return '';
        }
        if (mb_strlen($codigo) > 30) {
            return 'El código externo no puede superar 30 caracteres.';
        }
        if (preg_match('/[\s\x00-\x1F\x7F]/u', $codigo) === 1) {
            return 'El código externo no puede contener espacios ni caracteres de control.';
        }

        return '';
    }

    public function get_new_codigo()
    {
        $data = $this->db->select('SELECT MAX(id) as max_id FROM ' . $this->table_name . ';');
        $num = 1;
        if ($data && $data[0]['max_id']) {
            $num = intval($data[0]['max_id']) + 1;
        }

        return 'GRP' . str_pad((string) $num, 4, '0', STR_PAD_LEFT);
    }

    public function exists()
    {
        if (is_null($this->id)) {
            return false;
        }

        return $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE id = ' . $this->intval($this->id) . ';');
    }

    public function test()
    {
        $this->codigo = $this->no_html(trim((string) $this->codigo));
        $this->nombre = $this->no_html(trim((string) $this->nombre));
        $this->orden = intval($this->orden);

        if (mb_strlen($this->codigo) < 1 || mb_strlen($this->codigo) > 20) {
            $this->new_error_msg('Código de grupo no válido. Debe tener entre 1 y 20 caracteres.');
            return false;
        }

        if (mb_strlen($this->nombre) < 1 || mb_strlen($this->nombre) > 100) {
            $this->new_error_msg('Nombre de grupo no válido.');
            return false;
        }

        $existente = $this->get_by_codigo($this->codigo);
        if ($existente && $existente->id != $this->id) {
            $this->new_error_msg('Ya existe un grupo con el código: ' . $this->codigo);
            return false;
        }

        $this->codigo_externo = self::normalizar_codigo_externo($this->codigo_externo);
        $error = self::validar_codigo_externo($this->codigo_externo);
        if ($error !== '') {
            $this->new_error_msg($error);
            return false;
        }
        if ($this->codigo_externo !== null) {
            $existente = $this->get_by_codigo_externo($this->codigo_externo);
            if ($existente && $existente->id != $this->id) {
                $this->new_error_msg('Ya existe un grupo con el código externo: ' . $this->codigo_externo);
                return false;
            }
        }

        $this->cantidad_min = $this->cantidad_min === null || $this->cantidad_min === '' ? null : (int) $this->cantidad_min;
        $this->cantidad_max = $this->cantidad_max === null || $this->cantidad_max === '' ? null : (int) $this->cantidad_max;
        $error = catalogo_configurador::validar_rango($this->cantidad_min, $this->cantidad_max);
        if ($error !== '') {
            $this->new_error_msg($error);
            return false;
        }
        $this->codigo_externo_cantidad = self::normalizar_codigo_externo($this->codigo_externo_cantidad);
        $error = self::validar_codigo_externo($this->codigo_externo_cantidad);
        if ($error !== '') {
            $this->new_error_msg($error);
            return false;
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
                . ', nombre = ' . $this->var2str($this->nombre)
                . ', exclusivo = ' . $this->var2str($this->exclusivo)
                . ', activo = ' . $this->var2str($this->activo)
                . ', orden = ' . $this->var2str($this->orden)
                . ', codigo_externo = ' . $this->var2str($this->codigo_externo)
                . ', cantidad_min = ' . $this->var2str($this->cantidad_min)
                . ', cantidad_max = ' . $this->var2str($this->cantidad_max)
                . ', codigo_externo_cantidad = ' . $this->var2str($this->codigo_externo_cantidad)
                . ' WHERE id = ' . $this->intval($this->id) . ';';
        } else {
            $sql = 'INSERT INTO ' . $this->table_name . ' (codigo, nombre, exclusivo, activo, orden, codigo_externo, cantidad_min, cantidad_max, codigo_externo_cantidad) VALUES ('
                . $this->var2str($this->codigo) . ','
                . $this->var2str($this->nombre) . ','
                . $this->var2str($this->exclusivo) . ','
                . $this->var2str($this->activo) . ','
                . $this->var2str($this->orden) . ','
                . $this->var2str($this->codigo_externo) . ','
                . $this->var2str($this->cantidad_min) . ','
                . $this->var2str($this->cantidad_max) . ','
                . $this->var2str($this->codigo_externo_cantidad) . ');';
        }

        if ($this->db->exec($sql)) {
            if (is_null($this->id)) {
                $this->id = $this->db->lastval();
            }

            return true;
        }

        return false;
    }

    /**
     * Child-table model seam for the per-language names. Overridable so the
     * read chain is unit-testable without a database.
     */
    protected function idioma_model()
    {
        return new catalogo_opcional_grupo_idioma();
    }

    /**
     * Language registry seam. Overridable so the fallback chain is
     * unit-testable without a database.
     */
    protected function language_registry()
    {
        return new catalogo_idioma();
    }

    private function effective_default_code(): string
    {
        return (string) $this->language_registry()->get_effective_default_code();
    }

    /**
     * Nombre del grupo para un idioma.
     *
     * Sin código devuelve la columna base. Con código: el idioma por defecto
     * configurado ES la columna base (semántica espejo, igual que los
     * opcionales); otro idioma devuelve su fila y, si no existe, la base.
     * Lectura pura: nunca materializa filas.
     */
    public function get_nombre_idioma($codidioma = null): string
    {
        $base = (string) $this->nombre;
        if ($codidioma === null || $codidioma === '' || $this->codigo === null || $this->codigo === '') {
            return $base;
        }

        $codidioma = catalogo_idioma::normalize_code($codidioma);
        if ($codidioma === $this->effective_default_code()) {
            return $base;
        }

        $row = $this->idioma_model()->get_by_grupo_idioma($this->codigo, $codidioma);

        return $row ? (string) $row->nombre : $base;
    }

    /**
     * Filas de idioma (no por defecto) de este grupo.
     *
     * @return array<int, catalogo_opcional_grupo_idioma>
     */
    public function get_idiomas(): array
    {
        if ($this->codigo === null || $this->codigo === '') {
            return [];
        }

        return $this->idioma_model()->all_from_grupo($this->codigo);
    }

    /**
     * Upsert del nombre de un idioma. El idioma por defecto se refleja en la
     * columna base y se persiste con save(); cualquier otro va a la tabla hija
     * y un nombre vacío elimina la fila.
     */
    public function set_idioma($codidioma, $nombre): bool
    {
        $codidioma = catalogo_idioma::normalize_code($codidioma);
        if ($this->codigo === null || $this->codigo === '' || $codidioma === '') {
            return false;
        }

        if ($codidioma === $this->effective_default_code()) {
            $prev = $this->nombre;
            $this->nombre = (string) $nombre;
            if ($this->save()) {
                return true;
            }

            $this->nombre = $prev;

            return false;
        }

        $row = $this->idioma_model()->get_by_grupo_idioma($this->codigo, $codidioma);
        if (!$row) {
            $row = $this->idioma_model();
            $row->codigo = $this->codigo;
            $row->codidioma = $codidioma;
        }

        $row->nombre = (string) $nombre;

        return (bool) $row->save();
    }

    /**
     * Opcional↔group bridge accessor. Overridable seam for the AD-7 cascade.
     */
    protected function grupo_rel_model(): catalogo_opcional_grupo_rel
    {
        return new catalogo_opcional_grupo_rel();
    }

    /**
     * Article↔group bridge accessor. Overridable seam.
     */
    protected function articulo_opcional_grupo_model(): catalogo_articulo_opcional_grupo
    {
        return new catalogo_articulo_opcional_grupo();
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
     * references this group by (tipo, código). The flow models are plugin-local;
     * the availability guard keeps a missing class from fataling the delete
     * path.
     */
    private function deleteFlujoSubjectReferences(): void
    {
        $codigo = (string) $this->codigo;

        if (class_exists(catalogo_flujo_condicion::class)) {
            $this->flujo_condicion_model()->delete_all_from_sujeto('grupo', $codigo);
        }

        if (class_exists(catalogo_flujo_accion::class)) {
            $this->flujo_accion_model()->delete_all_from_sujeto('grupo', $codigo);
        }
    }

    public function delete()
    {
        if (!$this->id) {
            return false;
        }

        $this->grupo_rel_model()->delete_all_from_grupo((int) $this->id);
        $this->articulo_opcional_grupo_model()->delete_all_from_grupo((int) $this->id);

        if (!$this->db->exec('DELETE FROM ' . $this->table_name . ' WHERE id = ' . $this->intval($this->id) . ';')) {
            return false;
        }

        // FLC-09: only a successful owning DELETE may drop the flow references,
        // so a failed delete leaves the flow definitions intact.
        $this->deleteFlujoSubjectReferences();
        $this->configurador_model()?->delete_all_from_grupo((int) $this->id);

        return true;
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
     * Variants of this group, resolved through the membership bridge so an
     * opcional in several groups is returned for each of them (OPG-06).
     *
     * @return array<int, catalogo_opcional>
     */
    public function get_opcionales(): array
    {
        if (!$this->id) {
            return [];
        }

        $list = [];
        $data = $this->db->select('SELECT o.* FROM ' . catalogo_opcional::TABLE . ' o'
            . ' INNER JOIN ' . catalogo_opcional_grupo_rel::TABLE . ' r ON r.id_opcional = o.id'
            . ' WHERE r.id_grupo = ' . $this->intval($this->id)
            . ' ORDER BY ' . catalogo_opcional_grupo_rel::ORDEN_SQL . ';');
        if ($data) {
            foreach ($data as $d) {
                $list[] = new catalogo_opcional($d);
            }
        }

        return $list;
    }

    public function count_opcionales(): int
    {
        if (!$this->id) {
            return 0;
        }

        $data = $this->db->select('SELECT COUNT(*) as total FROM ' . catalogo_opcional_grupo_rel::TABLE
            . ' WHERE id_grupo = ' . $this->intval($this->id) . ';');
        if ($data) {
            return (int) $data[0]['total'];
        }

        return 0;
    }

    public function count_articulos(): int
    {
        if (!$this->id) {
            return 0;
        }

        $data = $this->db->select('SELECT COUNT(*) as total FROM ' . catalogo_articulo_opcional_grupo::TABLE
            . ' WHERE id_grupo = ' . $this->intval($this->id) . ';');
        if ($data) {
            return (int) $data[0]['total'];
        }

        return 0;
    }

    /**
     * Active variants of this group, resolved through the membership bridge so
     * an opcional in several groups is returned for each of them (OPG-06).
     *
     * @return array<int, catalogo_opcional>
     */
    public function get_opcionales_activos(): array
    {
        if (!$this->id) {
            return [];
        }

        $list = [];
        $data = $this->db->select('SELECT o.* FROM ' . catalogo_opcional::TABLE . ' o'
            . ' INNER JOIN ' . catalogo_opcional_grupo_rel::TABLE . ' r ON r.id_opcional = o.id'
            . ' WHERE r.id_grupo = ' . $this->intval($this->id)
            . ' AND o.activo = TRUE'
            . ' ORDER BY ' . catalogo_opcional_grupo_rel::ORDEN_SQL . ';');
        if ($data) {
            foreach ($data as $d) {
                $list[] = new catalogo_opcional($d);
            }
        }

        return $list;
    }

    public function all($offset = 0, $limit = FS_ITEM_LIMIT)
    {
        $list = [];
        $data = $this->db->select_limit(
            'SELECT * FROM ' . $this->table_name . ' ORDER BY orden ASC, nombre ASC',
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

    public function all_activos($offset = 0, $limit = FS_ITEM_LIMIT)
    {
        $list = [];
        $data = $this->db->select_limit(
            'SELECT * FROM ' . $this->table_name . ' WHERE activo = TRUE ORDER BY orden ASC, nombre ASC',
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

    public function search($query, $offset = 0, $limit = FS_ITEM_LIMIT)
    {
        $query = trim((string) $query);
        if ($query === '') {
            return $this->all($offset, $limit);
        }

        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $query) . '%';
        $list = [];
        $data = $this->db->select_limit(
            'SELECT * FROM ' . $this->table_name
            . ' WHERE codigo LIKE ' . $this->var2str($like)
            . ' OR nombre LIKE ' . $this->var2str($like)
            . ' OR EXISTS (SELECT 1 FROM ' . catalogo_opcional_grupo_idioma::TABLE . ' gi'
            . ' WHERE gi.codigo = ' . $this->table_name . '.codigo AND gi.nombre LIKE ' . $this->var2str($like) . ')'
            . ' ORDER BY orden ASC, nombre ASC',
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

    private function clear()
    {
        $this->id = null;
        $this->codigo = null;
        $this->nombre = '';
        $this->exclusivo = true;
        $this->activo = true;
        $this->orden = 0;
        $this->codigo_externo = null;
        $this->cantidad_min = null;
        $this->cantidad_max = null;
        $this->codigo_externo_cantidad = null;
    }
}
