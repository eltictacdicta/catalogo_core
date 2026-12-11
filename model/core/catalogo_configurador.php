<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\model;

require_once __DIR__ . '/catalogo_opcional_grupo.php';
require_once __DIR__ . '/catalogo_opcional_grupo_rel.php';
require_once __DIR__ . '/catalogo_opcional.php';
require_once __DIR__ . '/catalogo_flujo.php';

/**
 * Configurador de opcionales (≈ clase de variantes de SAP), configurador-opcionales
 * CFG-14. Agrupa grupos, opcionales sueltos y reglas que comparten muchos
 * artículos; cada artículo usa como mucho uno (CFG-15) y lo recibe de forma
 * explícita, nunca por familia.
 *
 * Las relaciones viven en tablas propias; este modelo es su único escritor.
 * Rangos de cantidad nulos = se heredan (CFG-23).
 */
class catalogo_configurador extends \fs_model
{
    public const TABLE = 'catalogo_configuradores';
    public const T_GRUPOS = 'catalogo_configurador_grupos';
    public const T_OPCIONALES = 'catalogo_configurador_opcionales';
    public const T_FLUJOS = 'catalogo_configurador_flujos';
    public const T_ARTICULOS = 'catalogo_articulo_configurador';

    public $id;
    public $codigo;
    public $nombre;
    public $descripcion;
    public $codigo_externo;
    public $activo;

    private static bool $tablasHijas = false;

    public function __construct($data = false)
    {
        parent::__construct(self::TABLE);
        self::asegurar_tablas_hijas();

        if ($data) {
            $this->id = intval($data['id']);
            $this->codigo = $data['codigo'];
            $this->nombre = $data['nombre'];
            $this->descripcion = $data['descripcion'] ?? null;
            $this->codigo_externo = catalogo_opcional_grupo::normalizar_codigo_externo($data['codigo_externo'] ?? null);
            $this->activo = $this->str2bool($data['activo'] ?? true);
        } else {
            $this->id = null;
            $this->codigo = null;
            $this->nombre = '';
            $this->descripcion = null;
            $this->codigo_externo = null;
            $this->activo = true;
        }
    }

    protected function install()
    {
        return '';
    }

    /**
     * Las tablas hijas solo se crean al instanciar su modelo; Init::upgrade()
     * lo hace al cambiar de versión, pero este modelo escribe en ellas
     * directamente, así que las asegura una vez por petición.
     */
    private static function asegurar_tablas_hijas(): void
    {
        if (self::$tablasHijas) {
            return;
        }
        self::$tablasHijas = true;
        foreach (['catalogo_configurador_grupo', 'catalogo_configurador_opcional', 'catalogo_configurador_flujo', 'catalogo_articulo_configurador'] as $modelo) {
            require_once __DIR__ . '/' . $modelo . '.php';
            $fqcn = __NAMESPACE__ . '\\' . $modelo;
            new $fqcn();
        }
    }

    public function url()
    {
        return is_null($this->id)
            ? 'index.php?page=ventas_configuradores'
            : 'index.php?page=ventas_configuradores&id=' . urlencode((string) $this->id);
    }

    public function get($id)
    {
        $data = $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE id = ' . $this->intval($id) . ';');

        return $data ? new static($data[0]) : false;
    }

    public function get_by_codigo($codigo)
    {
        $data = $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE codigo = ' . $this->var2str($codigo) . ';');

        return $data ? new static($data[0]) : false;
    }

    public function get_by_codigo_externo(string $codigo)
    {
        $data = $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE codigo_externo = ' . $this->var2str($codigo) . ';');

        return $data ? new static($data[0]) : false;
    }

    /**
     * Configurador por código o, si no, por código externo, sin distinguir
     * mayúsculas (lo que se escribe en una celda o en un Excel).
     *
     * @return static|false
     */
    public function get_por_codigo_o_externo(string $texto)
    {
        $t = $this->var2str(mb_strtoupper(trim($texto)));
        foreach (['codigo', 'codigo_externo'] as $campo) {
            $data = $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE UPPER(' . $campo . ') = ' . $t . ' ORDER BY id ASC;');
            if ($data) {
                return new static($data[0]);
            }
        }

        return false;
    }

    /** @return list<static> */
    public function all(): array
    {
        $list = [];
        foreach ($this->rows('SELECT * FROM ' . $this->table_name . ' ORDER BY codigo ASC;') as $d) {
            $list[] = new static($d);
        }

        return $list;
    }

    public function exists()
    {
        if (is_null($this->id)) {
            return false;
        }

        return (bool) $this->db->select('SELECT id FROM ' . $this->table_name . ' WHERE id = ' . $this->intval($this->id) . ';');
    }

    public function test()
    {
        $this->codigo = $this->no_html(trim((string) $this->codigo));
        $this->nombre = $this->no_html(trim((string) $this->nombre));
        $this->descripcion = $this->descripcion === null ? null : $this->no_html((string) $this->descripcion);

        if (mb_strlen($this->codigo) < 1 || mb_strlen($this->codigo) > 20) {
            $this->new_error_msg('Código de configurador no válido. Debe tener entre 1 y 20 caracteres.');
            return false;
        }
        if (mb_strlen($this->nombre) < 1 || mb_strlen($this->nombre) > 100) {
            $this->new_error_msg('Nombre de configurador no válido.');
            return false;
        }
        $otro = $this->get_by_codigo($this->codigo);
        if ($otro && $otro->id != $this->id) {
            $this->new_error_msg('Ya existe un configurador con el código: ' . $this->codigo);
            return false;
        }

        $this->codigo_externo = catalogo_opcional_grupo::normalizar_codigo_externo($this->codigo_externo);
        $error = catalogo_opcional_grupo::validar_codigo_externo($this->codigo_externo);
        if ($error !== '') {
            $this->new_error_msg($error);
            return false;
        }
        if ($this->codigo_externo !== null) {
            $otro = $this->get_by_codigo_externo($this->codigo_externo);
            if ($otro && $otro->id != $this->id) {
                $this->new_error_msg('Ya existe un configurador con el código externo: ' . $this->codigo_externo);
                return false;
            }
        }

        return true;
    }

    public function save()
    {
        if (!$this->test()) {
            return false;
        }

        $sql = $this->exists()
            ? 'UPDATE ' . $this->table_name . ' SET codigo = ' . $this->var2str($this->codigo)
                . ', nombre = ' . $this->var2str($this->nombre)
                . ', descripcion = ' . $this->var2str($this->descripcion)
                . ', codigo_externo = ' . $this->var2str($this->codigo_externo)
                . ', activo = ' . $this->var2str((bool) $this->activo)
                . ' WHERE id = ' . $this->intval($this->id) . ';'
            : 'INSERT INTO ' . $this->table_name . ' (codigo, nombre, descripcion, codigo_externo, activo) VALUES ('
                . $this->var2str($this->codigo) . ',' . $this->var2str($this->nombre) . ','
                . $this->var2str($this->descripcion) . ',' . $this->var2str($this->codigo_externo) . ','
                . $this->var2str((bool) $this->activo) . ');';

        if (!$this->db->exec($sql)) {
            return false;
        }
        if (is_null($this->id)) {
            $this->id = $this->db->lastval();
        }

        return true;
    }

    /** Borra el configurador, sus relaciones y sus asignaciones; nunca grupos, opcionales ni reglas (CFG-21). */
    public function delete()
    {
        if (!$this->id) {
            return false;
        }
        $id = $this->intval($this->id);
        foreach ([self::T_GRUPOS, self::T_OPCIONALES, self::T_FLUJOS, self::T_ARTICULOS] as $tabla) {
            $this->db->exec('DELETE FROM ' . $tabla . ' WHERE id_configurador = ' . $id . ';');
        }

        return (bool) $this->db->exec('DELETE FROM ' . $this->table_name . ' WHERE id = ' . $id . ';');
    }

    // ---- rangos ----

    /** '' si el rango es válido; nulos = se hereda (CFG-23). */
    public static function validar_rango(?int $min, ?int $max): string
    {
        if ($min !== null && $min < 0) {
            return 'El mínimo no puede ser negativo.';
        }
        if ($max !== null && $max < 1) {
            return 'El máximo debe ser al menos 1.';
        }
        if ($min !== null && $max !== null && $min > $max) {
            return 'El mínimo no puede ser mayor que el máximo.';
        }

        return '';
    }

    /** Campo de formulario → entero o null (vacío = se hereda). */
    public static function entero_o_nulo($valor): ?int
    {
        $valor = trim((string) $valor);

        return preg_match('/^-?\d{1,6}$/', $valor) === 1 ? (int) $valor : null;
    }

    // ---- grupos ----

    /** @return list<array<string, mixed>> grupos del configurador con su código y nombre */
    public function grupos(): array
    {
        return $this->rows('SELECT cg.*, g.codigo, g.nombre FROM ' . self::T_GRUPOS . ' cg'
            . ' INNER JOIN ' . catalogo_opcional_grupo::TABLE . ' g ON g.id = cg.id_grupo'
            . ' WHERE cg.id_configurador = ' . $this->intval($this->id) . ' ORDER BY cg.orden ASC, g.nombre ASC;');
    }

    /** Añade o actualiza un grupo. Devuelve '' o el error. */
    public function set_grupo(int $idGrupo, bool $obligatorio, int $orden = 0, ?int $min = null, ?int $max = null): string
    {
        $error = self::validar_rango($min, $max);
        if ($error !== '') {
            return $error;
        }
        if (!$this->db->select('SELECT id FROM ' . catalogo_opcional_grupo::TABLE . ' WHERE id = ' . $this->intval($idGrupo) . ';')) {
            return 'Grupo no encontrado.';
        }

        $where = ' WHERE id_configurador = ' . $this->intval($this->id) . ' AND id_grupo = ' . $this->intval($idGrupo) . ';';
        $sql = $this->db->select('SELECT id FROM ' . self::T_GRUPOS . $where)
            ? 'UPDATE ' . self::T_GRUPOS . ' SET obligatorio = ' . $this->var2str($obligatorio)
                . ', orden = ' . $this->intval($orden) . ', cantidad_min = ' . $this->var2str($min)
                . ', cantidad_max = ' . $this->var2str($max) . $where
            : 'INSERT INTO ' . self::T_GRUPOS . ' (id_configurador, id_grupo, obligatorio, orden, cantidad_min, cantidad_max) VALUES ('
                . $this->intval($this->id) . ',' . $this->intval($idGrupo) . ',' . $this->var2str($obligatorio) . ','
                . $this->intval($orden) . ',' . $this->var2str($min) . ',' . $this->var2str($max) . ');';

        return $this->db->exec($sql) ? '' : 'No se pudo guardar el grupo.';
    }

    /** Posición para lo que se añade al final: grupos y sueltos comparten numeración (CFG-33). */
    public function siguiente_orden(): int
    {
        $maximo = 0;
        foreach ([self::T_GRUPOS, self::T_OPCIONALES] as $tabla) {
            $data = $this->db->select('SELECT MAX(orden) AS m FROM ' . $tabla . ' WHERE id_configurador = ' . $this->intval($this->id) . ';');
            $maximo = max($maximo, $data ? (int) ($data[0]['m'] ?? 0) : 0);
        }

        return $maximo + catalogo_opcional_grupo_rel::PASO_ORDEN;
    }

    /**
     * Guarda las posiciones de grupos y sueltos de este configurador. Los ids
     * que no son suyos se ignoran.
     *
     * @param array<int, int> $grupos id_grupo => posición
     * @param array<int, int> $sueltos id_opcional => posición
     */
    public function ordenar(array $grupos, array $sueltos): string
    {
        $ok = true;
        foreach ([[self::T_GRUPOS, 'id_grupo', $grupos], [self::T_OPCIONALES, 'id_opcional', $sueltos]] as [$tabla, $campo, $orden]) {
            foreach ($orden as $id => $n) {
                $ok = (bool) $this->db->exec('UPDATE ' . $tabla . ' SET orden = ' . $this->intval($n)
                    . ' WHERE id_configurador = ' . $this->intval($this->id) . ' AND ' . $campo . ' = ' . $this->intval($id) . ';') && $ok;
            }
        }

        return $ok ? '' : 'No se pudo guardar el orden.';
    }

    public function quitar_grupo(int $idGrupo): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . self::T_GRUPOS . ' WHERE id_configurador = '
            . $this->intval($this->id) . ' AND id_grupo = ' . $this->intval($idGrupo) . ';');
    }

    // ---- opcionales sueltos ----

    /** @return list<array<string, mixed>> */
    public function opcionales(): array
    {
        return $this->rows('SELECT co.*, o.codigo, o.nombre FROM ' . self::T_OPCIONALES . ' co'
            . ' INNER JOIN ' . catalogo_opcional::TABLE . ' o ON o.id = co.id_opcional'
            . ' WHERE co.id_configurador = ' . $this->intval($this->id)
            . ' ORDER BY CASE WHEN co.orden IS NULL THEN 1 ELSE 0 END ASC, co.orden ASC, o.nombre ASC;');
    }

    /**
     * Añade o actualiza un suelto; se rechaza si ya está en un grupo de este configurador (OPG-11).
     * `$orden` es el compartido con los grupos (CFG-33); null = no lo cambia (al crear, sin orden).
     */
    public function set_opcional(int $idOpcional, bool $obligatorio, ?int $min = null, ?int $max = null, ?int $orden = null): string
    {
        $error = self::validar_rango($min, $max);
        if ($error !== '') {
            return $error;
        }
        if (!$this->db->select('SELECT id FROM ' . catalogo_opcional::TABLE . ' WHERE id = ' . $this->intval($idOpcional) . ';')) {
            return 'Opcional no encontrado.';
        }
        if ($this->db->select('SELECT r.id FROM ' . catalogo_opcional_grupo_rel::TABLE . ' r INNER JOIN ' . self::T_GRUPOS
            . ' cg ON cg.id_grupo = r.id_grupo WHERE r.id_opcional = ' . $this->intval($idOpcional)
            . ' AND cg.id_configurador = ' . $this->intval($this->id) . ';')) {
            return 'Este opcional ya está en un grupo de este configurador.';
        }

        $where = ' WHERE id_configurador = ' . $this->intval($this->id) . ' AND id_opcional = ' . $this->intval($idOpcional) . ';';
        $sql = $this->db->select('SELECT id FROM ' . self::T_OPCIONALES . $where)
            ? 'UPDATE ' . self::T_OPCIONALES . ' SET obligatorio = ' . $this->var2str($obligatorio)
                . ', cantidad_min = ' . $this->var2str($min) . ', cantidad_max = ' . $this->var2str($max)
                . ($orden === null ? '' : ', orden = ' . $this->intval($orden)) . $where
            : 'INSERT INTO ' . self::T_OPCIONALES . ' (id_configurador, id_opcional, obligatorio, cantidad_min, cantidad_max, orden) VALUES ('
                . $this->intval($this->id) . ',' . $this->intval($idOpcional) . ',' . $this->var2str($obligatorio) . ','
                . $this->var2str($min) . ',' . $this->var2str($max) . ',' . $this->var2str($orden) . ');';

        return $this->db->exec($sql) ? '' : 'No se pudo guardar el opcional.';
    }

    public function quitar_opcional(int $idOpcional): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . self::T_OPCIONALES . ' WHERE id_configurador = '
            . $this->intval($this->id) . ' AND id_opcional = ' . $this->intval($idOpcional) . ';');
    }

    // ---- reglas ----

    /** @return list<array<string, mixed>> */
    public function flujos(): array
    {
        return $this->rows('SELECT f.id, f.codigo, f.nombre, f.activo FROM ' . self::T_FLUJOS . ' cf'
            . ' INNER JOIN ' . catalogo_flujo::TABLE . ' f ON f.id = cf.id_flujo'
            . ' WHERE cf.id_configurador = ' . $this->intval($this->id) . ' ORDER BY f.prioridad ASC, f.id ASC;');
    }

    public function add_flujo(int $idFlujo): string
    {
        if (!$this->db->select('SELECT id FROM ' . catalogo_flujo::TABLE . ' WHERE id = ' . $this->intval($idFlujo) . ';')) {
            return 'Regla no encontrada.';
        }
        $where = ' WHERE id_configurador = ' . $this->intval($this->id) . ' AND id_flujo = ' . $this->intval($idFlujo) . ';';
        if ($this->db->select('SELECT id FROM ' . self::T_FLUJOS . $where)) {
            return '';
        }

        return $this->db->exec('INSERT INTO ' . self::T_FLUJOS . ' (id_configurador, id_flujo) VALUES ('
            . $this->intval($this->id) . ',' . $this->intval($idFlujo) . ');') ? '' : 'No se pudo asignar la regla.';
    }

    public function quitar_flujo(int $idFlujo): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . self::T_FLUJOS . ' WHERE id_configurador = '
            . $this->intval($this->id) . ' AND id_flujo = ' . $this->intval($idFlujo) . ';');
    }

    /** @return list<array<string, mixed>> configuradores a los que pertenece una regla */
    public function de_flujo(int $idFlujo): array
    {
        return $this->rows('SELECT c.* FROM ' . self::TABLE . ' c INNER JOIN ' . self::T_FLUJOS . ' cf ON cf.id_configurador = c.id'
            . ' WHERE cf.id_flujo = ' . $this->intval($idFlujo) . ' ORDER BY c.codigo ASC;');
    }

    // ---- artículos (CFG-15) ----

    /** @return list<string> */
    public function articulos(): array
    {
        return array_map(
            static fn (array $r): string => (string) $r['referencia'],
            $this->rows('SELECT referencia FROM ' . self::T_ARTICULOS . ' WHERE id_configurador = '
                . $this->intval($this->id) . ' ORDER BY referencia ASC;')
        );
    }

    /** Configurador asignado a un artículo, o false. */
    public function de_articulo(string $referencia)
    {
        $data = $this->db->select('SELECT c.* FROM ' . self::TABLE . ' c INNER JOIN ' . self::T_ARTICULOS . ' a'
            . ' ON a.id_configurador = c.id WHERE a.referencia = ' . $this->var2str($referencia) . ';');

        return $data ? new static($data[0]) : false;
    }

    /**
     * Resumen del configurador de varios artículos en una sola consulta (vistas
     * que no editan, como la celda de opcionales de un catálogo).
     *
     * @param list<string> $referencias
     * @return array<string, array{id:int, codigo:string, nombre:string, activo:bool, grupos:int, opcionales:int}>
     */
    public function resumenes_de_articulos(array $referencias): array
    {
        $refs = array_values(array_unique(array_filter(array_map('strval', $referencias), static fn ($r) => $r !== '')));
        if ($refs === []) {
            return [];
        }

        $map = [];
        foreach ($this->rows('SELECT a.referencia, c.id, c.codigo, c.nombre, c.activo,'
            . ' (SELECT COUNT(*) FROM ' . self::T_GRUPOS . ' g WHERE g.id_configurador = c.id) AS grupos,'
            . ' (SELECT COUNT(*) FROM ' . self::T_OPCIONALES . ' o WHERE o.id_configurador = c.id) AS opcionales'
            . ' FROM ' . self::TABLE . ' c INNER JOIN ' . self::T_ARTICULOS . ' a ON a.id_configurador = c.id'
            . ' WHERE a.referencia IN (' . implode(',', array_map([$this, 'var2str'], $refs)) . ');') as $r) {
            $map[(string) $r['referencia']] = [
                'id' => (int) $r['id'],
                'codigo' => (string) $r['codigo'],
                'nombre' => (string) $r['nombre'],
                'activo' => $this->str2bool($r['activo']),
                'grupos' => (int) $r['grupos'],
                'opcionales' => (int) $r['opcionales'],
            ];
        }

        return $map;
    }

    /**
     * @param list<string> $referencias
     * @return array<string, int> referencia => id_configurador (solo las que tienen)
     */
    public function ids_de_articulos(array $referencias): array
    {
        $refs = array_values(array_unique(array_filter(array_map('strval', $referencias), static fn ($r) => $r !== '')));
        if ($refs === []) {
            return [];
        }
        $map = [];
        foreach ($this->rows('SELECT referencia, id_configurador FROM ' . self::T_ARTICULOS . ' WHERE referencia IN ('
            . implode(',', array_map([$this, 'var2str'], $refs)) . ');') as $r) {
            $map[(string) $r['referencia']] = (int) $r['id_configurador'];
        }

        return $map;
    }

    /** Fija (o quita con null) el configurador de un artículo. */
    public function set_de_articulo(string $referencia, ?int $idConfigurador): bool
    {
        $ref = $this->var2str($referencia);
        if ($idConfigurador === null) {
            return (bool) $this->db->exec('DELETE FROM ' . self::T_ARTICULOS . ' WHERE referencia = ' . $ref . ';');
        }

        $sql = $this->db->select('SELECT referencia FROM ' . self::T_ARTICULOS . ' WHERE referencia = ' . $ref . ';')
            ? 'UPDATE ' . self::T_ARTICULOS . ' SET id_configurador = ' . $this->intval($idConfigurador) . ' WHERE referencia = ' . $ref . ';'
            : 'INSERT INTO ' . self::T_ARTICULOS . ' (referencia, id_configurador) VALUES (' . $ref . ',' . $this->intval($idConfigurador) . ');';

        return (bool) $this->db->exec($sql);
    }

    // ---- cascadas (CFG-21) ----

    public function delete_all_from_grupo(int $idGrupo): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . self::T_GRUPOS . ' WHERE id_grupo = ' . $this->intval($idGrupo) . ';');
    }

    public function delete_all_from_opcional(int $idOpcional): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . self::T_OPCIONALES . ' WHERE id_opcional = ' . $this->intval($idOpcional) . ';');
    }

    public function delete_all_from_flujo(int $idFlujo): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . self::T_FLUJOS . ' WHERE id_flujo = ' . $this->intval($idFlujo) . ';');
    }

    public function delete_all_from_articulo(string $referencia): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . self::T_ARTICULOS . ' WHERE referencia = ' . $this->var2str($referencia) . ';');
    }

    /** @return list<array<string, mixed>> fs_db2::select() devuelve false sin filas */
    private function rows(string $sql): array
    {
        $data = $this->db->select($sql);

        return is_array($data) ? $data : [];
    }
}
