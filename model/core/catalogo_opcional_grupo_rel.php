<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\model;

require_once __DIR__ . '/catalogo_opcional_grupo.php';
require_once __DIR__ . '/catalogo_opcional_grupo_equivalencia.php';

/**
 * Relación opcional ↔ grupo de opcionales (M:N).
 *
 * Single source of truth for opcional group membership. Mirrors
 * catalogo_articulo_opcional_grupo: PRIMARY KEY (id) + UNIQUE
 * (id_opcional, id_grupo), no DB-level foreign key and an application-side
 * cascade (see catalogo_opcional::delete(), catalogo_opcional_grupo::delete()
 * and the tarifario bulk-delete paths).
 */
class catalogo_opcional_grupo_rel extends \fs_model
{
    public const TABLE = 'catalogo_opcional_grupo_rel';

    public $id;
    public $id_opcional;
    public $id_grupo;
    /** @var string|null Código del valor en un sistema externo (p. ej. ATWRT de SAP). */
    public $codigo_externo;

    public function __construct($data = false)
    {
        parent::__construct(self::TABLE);

        if ($data) {
            $this->id = intval($data['id']);
            $this->id_opcional = intval($data['id_opcional']);
            $this->id_grupo = intval($data['id_grupo']);
            $this->codigo_externo = catalogo_opcional_grupo::normalizar_codigo_externo($data['codigo_externo'] ?? null);
        } else {
            $this->id = null;
            $this->id_opcional = null;
            $this->id_grupo = null;
        }
    }

    protected function install()
    {
        return '';
    }

    /**
     * Inserts the (id_opcional, id_grupo) pair. Idempotent: an already stored
     * pair is a no-op, so callers never have to pre-check membership.
     */
    public function add(int $idOpcional, int $idGrupo): bool
    {
        if ($this->exists_relation($idOpcional, $idGrupo)) {
            return true;
        }

        return (bool) $this->db->exec(
            'INSERT INTO ' . $this->table_name . ' (id_opcional, id_grupo) VALUES ('
            . $this->intval($idOpcional) . ','
            . $this->intval($idGrupo) . ');'
        );
    }

    public function remove(int $idOpcional, int $idGrupo): bool
    {
        $this->borrar_equivalencias('id_grupo = ' . $this->intval($idGrupo) . ' AND id_opcional = ' . $this->intval($idOpcional));

        return (bool) $this->db->exec(
            'DELETE FROM ' . $this->table_name
            . ' WHERE id_opcional = ' . $this->intval($idOpcional)
            . ' AND id_grupo = ' . $this->intval($idGrupo) . ';'
        );
    }

    public function exists_relation(int $idOpcional, int $idGrupo): bool
    {
        $data = $this->db->select(
            'SELECT * FROM ' . $this->table_name
            . ' WHERE id_opcional = ' . $this->intval($idOpcional)
            . ' AND id_grupo = ' . $this->intval($idGrupo) . ';'
        );

        return (bool) ($data && count($data) > 0);
    }

    /**
     * @return list<int>
     */
    public function group_ids_for_opcional(int $idOpcional): array
    {
        $list = [];
        $data = $this->db->select(
            'SELECT id_grupo FROM ' . $this->table_name
            . ' WHERE id_opcional = ' . $this->intval($idOpcional)
            . ' ORDER BY id_grupo ASC;'
        );
        if ($data) {
            foreach ($data as $d) {
                $list[] = intval($d['id_grupo']);
            }
        }

        return $list;
    }

    /**
     * Batched membership reader: one query for every requested opcional.
     *
     * @param list<int> $idOpcionales
     * @return array<int, list<int>> map of id_opcional => list<int> id_grupo
     */
    public function map_for_opcionales(array $idOpcionales): array
    {
        $ids = [];
        foreach ($idOpcionales as $id) {
            $id = $this->intval($id);
            if ($id === null || $id <= 0) {
                continue;
            }
            $ids[$id] = $id;
        }

        if ($ids === []) {
            return [];
        }

        $data = $this->db->select(
            'SELECT id_opcional, id_grupo FROM ' . $this->table_name
            . ' WHERE id_opcional IN (' . implode(',', $ids) . ');'
        );

        $map = [];
        if ($data) {
            foreach ($data as $d) {
                $map[intval($d['id_opcional'])][] = intval($d['id_grupo']);
            }
        }

        return $map;
    }

    /**
     * Fija el código externo de una pertenencia (el «valor» de la característica).
     * Único dentro del grupo; vacío lo borra. Devuelve '' o el motivo del rechazo.
     */
    public function set_codigo_externo(int $idOpcional, int $idGrupo, ?string $codigo): string
    {
        $codigo = catalogo_opcional_grupo::normalizar_codigo_externo($codigo);
        $error = catalogo_opcional_grupo::validar_codigo_externo($codigo);
        if ($error !== '') {
            return $error;
        }
        if (!$this->exists_relation($idOpcional, $idGrupo)) {
            return 'El opcional no pertenece a ese grupo.';
        }
        if ($codigo !== null && $this->db->select(
            'SELECT id FROM ' . $this->table_name
            . ' WHERE id_grupo = ' . $this->intval($idGrupo)
            . ' AND codigo_externo = ' . $this->var2str($codigo)
            . ' AND id_opcional <> ' . $this->intval($idOpcional) . ';'
        )) {
            return 'Ya hay otro valor con el código externo ' . $codigo . ' en este grupo.';
        }

        $ok = $this->db->exec(
            'UPDATE ' . $this->table_name . ' SET codigo_externo = ' . $this->var2str($codigo)
            . ' WHERE id_opcional = ' . $this->intval($idOpcional)
            . ' AND id_grupo = ' . $this->intval($idGrupo) . ';'
        );

        return $ok ? '' : 'No se pudo guardar el código externo.';
    }

    /**
     * Lectura en lote de los códigos externos de los miembros de varios grupos.
     *
     * @param list<int> $idGrupos
     * @return array<int, array<int, string>> id_grupo => [id_opcional => codigo_externo]
     */
    public function codigos_externos_for_grupos(array $idGrupos): array
    {
        $ids = [];
        foreach ($idGrupos as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $map = [];
        $data = $this->db->select(
            'SELECT id_opcional, id_grupo, codigo_externo FROM ' . $this->table_name
            . ' WHERE id_grupo IN (' . implode(',', $ids) . ') AND codigo_externo IS NOT NULL;'
        );
        foreach (is_array($data) ? $data : [] as $d) {
            $map[(int) $d['id_grupo']][(int) $d['id_opcional']] = (string) $d['codigo_externo'];
        }

        return $map;
    }

    public function delete_all_from_opcional(int $idOpcional): bool
    {
        $this->borrar_equivalencias('id_opcional = ' . $this->intval($idOpcional));

        return (bool) $this->db->exec(
            'DELETE FROM ' . $this->table_name
            . ' WHERE id_opcional = ' . $this->intval($idOpcional) . ';'
        );
    }

    public function delete_all_from_grupo(int $idGrupo): bool
    {
        $this->borrar_equivalencias('id_grupo = ' . $this->intval($idGrupo));

        return (bool) $this->db->exec(
            'DELETE FROM ' . $this->table_name
            . ' WHERE id_grupo = ' . $this->intval($idGrupo) . ';'
        );
    }

    /** Cascada de aplicación de las equivalencias (CFG-27). */
    private function borrar_equivalencias(string $where): void
    {
        $this->db->exec('DELETE FROM ' . catalogo_opcional_grupo_equivalencia::TABLE . ' WHERE ' . $where . ';');
    }

    public function exists()
    {
        if (is_null($this->id)) {
            return false;
        }

        return $this->db->select(
            'SELECT * FROM ' . $this->table_name . ' WHERE id = ' . $this->intval($this->id) . ';'
        );
    }

    public function save()
    {
        if ($this->exists()) {
            $sql = 'UPDATE ' . $this->table_name . ' SET '
                . 'id_opcional = ' . $this->intval($this->id_opcional)
                . ', id_grupo = ' . $this->intval($this->id_grupo)
                . ' WHERE id = ' . $this->intval($this->id) . ';';
        } else {
            $sql = 'INSERT INTO ' . $this->table_name . ' (id_opcional, id_grupo) VALUES ('
                . $this->intval($this->id_opcional) . ','
                . $this->intval($this->id_grupo) . ');';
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
        return (bool) $this->db->exec(
            'DELETE FROM ' . $this->table_name . ' WHERE id = ' . $this->intval($this->id) . ';'
        );
    }
}
