<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\model;

require_once __DIR__ . '/catalogo_opcional_grupo.php';

/**
 * Equivalencias externas de una pertenencia grupo ↔ opcional (CFG-27): la lista
 * ordenada de pares característica = valor que ese opcional representa en otro
 * sistema. Sirve cuando un opcional equivale a varias características a la vez
 * («380V/3ph/60Hz» = tensión + fases + frecuencia). Sin equivalencias manda el
 * par único grupo.codigo_externo = pertenencia.codigo_externo.
 */
class catalogo_opcional_grupo_equivalencia extends \fs_model
{
    public const TABLE = 'catalogo_opcional_grupo_equivalencias';

    public function __construct()
    {
        parent::__construct(self::TABLE);
    }

    protected function install()
    {
        return '';
    }

    /**
     * Texto `CAR=VAL; CAR2=VAL2` → pares. Separadores vacíos se ignoran; un
     * par mal formado, un código no válido o una característica repetida
     * rechazan el texto entero.
     *
     * @return array{0: list<array{caracteristica: string, valor: string}>, 1: string} [pares, error]
     */
    public static function parsear(string $texto): array
    {
        $pares = [];
        $vistas = [];
        foreach (explode(';', $texto) as $trozo) {
            $trozo = trim($trozo);
            if ($trozo === '') {
                continue;
            }
            $partes = explode('=', $trozo, 2);
            if (count($partes) !== 2) {
                return [[], 'Equivalencia sin "=": ' . $trozo];
            }
            $car = trim($partes[0]);
            $val = trim($partes[1]);
            if ($car === '' || $val === '') {
                return [[], 'Equivalencia incompleta: ' . $trozo];
            }
            foreach ([$car, $val] as $codigo) {
                $error = catalogo_opcional_grupo::validar_codigo_externo($codigo);
                if ($error !== '') {
                    return [[], $error . ' (' . $codigo . ')'];
                }
            }
            $clave = mb_strtoupper($car);
            if (isset($vistas[$clave])) {
                return [[], 'Característica repetida en las equivalencias: ' . $car];
            }
            $vistas[$clave] = true;
            $pares[] = ['caracteristica' => $car, 'valor' => $val];
        }

        return [$pares, ''];
    }

    /** @param list<array{caracteristica: string, valor: string}> $pares */
    public static function formatear(array $pares): string
    {
        return implode('; ', array_map(
            static fn (array $p): string => $p['caracteristica'] . '=' . $p['valor'],
            $pares
        ));
    }

    /**
     * Reemplaza las equivalencias de una pertenencia (lista vacía = quitarlas).
     *
     * @param list<array{caracteristica: string, valor: string}> $pares ya validados con parsear()
     */
    public function set_para(int $idGrupo, int $idOpcional, array $pares): bool
    {
        $ok = $this->delete_para($idGrupo, $idOpcional);
        foreach (array_values($pares) as $orden => $p) {
            $ok = $this->db->exec(
                'INSERT INTO ' . self::TABLE . ' (id_grupo, id_opcional, caracteristica, valor, orden) VALUES ('
                . (int) $idGrupo . ',' . (int) $idOpcional . ','
                . $this->var2str((string) $p['caracteristica']) . ',' . $this->var2str((string) $p['valor']) . ','
                . (int) $orden . ');'
            ) && $ok;
        }

        return $ok;
    }

    /**
     * Lectura en lote: una consulta para todos los grupos pedidos.
     *
     * @param list<int> $idGrupos
     * @return array<int, array<int, list<array{caracteristica: string, valor: string}>>> id_grupo => id_opcional => pares
     */
    public function para_grupos(array $idGrupos): array
    {
        $ids = [];
        foreach ($idGrupos as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }
        if ($ids === []) {
            return [];
        }

        $map = [];
        $data = $this->db->select(
            'SELECT id_grupo, id_opcional, caracteristica, valor FROM ' . self::TABLE
            . ' WHERE id_grupo IN (' . implode(',', $ids) . ') ORDER BY id_grupo ASC, id_opcional ASC, orden ASC, id ASC;'
        );
        foreach (is_array($data) ? $data : [] as $d) {
            $map[(int) $d['id_grupo']][(int) $d['id_opcional']][] = [
                'caracteristica' => (string) $d['caracteristica'],
                'valor' => (string) $d['valor'],
            ];
        }

        return $map;
    }

    public function delete_para(int $idGrupo, int $idOpcional): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . self::TABLE . ' WHERE id_grupo = ' . (int) $idGrupo
            . ' AND id_opcional = ' . (int) $idOpcional . ';');
    }

    public function delete_all_from_opcional(int $idOpcional): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . self::TABLE . ' WHERE id_opcional = ' . (int) $idOpcional . ';');
    }

    public function delete_all_from_grupo(int $idGrupo): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . self::TABLE . ' WHERE id_grupo = ' . (int) $idGrupo . ';');
    }

    public function exists()
    {
        return false;
    }

    public function save()
    {
        return false;
    }

    public function delete()
    {
        return false;
    }
}
