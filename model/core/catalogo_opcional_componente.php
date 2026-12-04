<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */
namespace FSFramework\model;

/**
 * Composición de un opcional (OCO-01): de qué piezas está hecho.
 *
 * - `lote`: todas las piezas a la vez, cada una con su cantidad
 *   («705X16=2/705X17=2» = 2 ruedas sin freno + 2 con freno).
 * - `alternativa`: una de las piezas («506X209+506X210» = cerradura derecha o
 *   izquierda).
 *
 * La pieza (`referencia_pieza`) es un código de material, no un artículo: no se
 * renombra con las referencias de artículo (REF-02).
 *
 * La clave (clave()) no depende del orden ni de cómo se escribió el código, así
 * que identifica el mismo lote aunque cada fila de una tarifa lo escriba distinto.
 */
class catalogo_opcional_componente extends \fs_model
{
    public const TABLE = 'catalogo_opcional_componentes';

    public const LOTE = 'lote';
    public const ALTERNATIVA = 'alternativa';
    public const TIPOS = [self::LOTE, self::ALTERNATIVA];

    /** Igual que catalogo_opcionales.referencia. */
    public const MAX_REFERENCIA = 18;

    public function __construct()
    {
        parent::__construct(self::TABLE);
    }

    protected function install()
    {
        return '';
    }

    /**
     * @param list<array{referencia: string, cantidad: int}> $componentes
     * @return string motivo del rechazo, o '' si es válida
     */
    public static function validar(string $tipo, array $componentes): string
    {
        if (!in_array($tipo, self::TIPOS, true)) {
            return 'Tipo de composición desconocido: ' . $tipo;
        }
        $vistas = [];
        foreach ($componentes as $c) {
            $referencia = trim((string) ($c['referencia'] ?? ''));
            if ($referencia === '' || mb_strlen($referencia) > self::MAX_REFERENCIA) {
                return 'Referencia de componente vacía o de más de ' . self::MAX_REFERENCIA . ' caracteres: "' . $referencia . '"';
            }
            if ((int) ($c['cantidad'] ?? 0) < 1) {
                return 'La cantidad de ' . $referencia . ' debe ser 1 o más.';
            }
            $clave = mb_strtoupper($referencia);
            if (isset($vistas[$clave])) {
                return 'Componente repetido: ' . $referencia;
            }
            $vistas[$clave] = true;
        }

        return '';
    }

    /**
     * Clave independiente del orden: `lote:705X16*2,705X17*2`.
     *
     * @param list<array{referencia: string, cantidad: int}> $componentes
     */
    public static function clave(string $tipo, array $componentes): string
    {
        $partes = array_map(
            static fn (array $c): string => mb_strtoupper(trim((string) $c['referencia'])) . '*' . (int) $c['cantidad'],
            $componentes
        );
        sort($partes, SORT_STRING);

        return $tipo . ':' . implode(',', $partes);
    }

    /**
     * Reemplaza la composición del opcional (lista vacía = quitarla).
     *
     * @param list<array{referencia: string, cantidad: int}> $componentes
     */
    public function set_para(int $idOpcional, string $tipo, array $componentes): bool
    {
        if ($idOpcional <= 0 || ($componentes !== [] && self::validar($tipo, $componentes) !== '')) {
            return false;
        }
        $ok = $this->delete_all_from_opcional($idOpcional);
        foreach (array_values($componentes) as $orden => $c) {
            $ok = $this->db->exec(
                'INSERT INTO ' . self::TABLE . ' (id_opcional, tipo, referencia_pieza, cantidad, orden) VALUES ('
                . $idOpcional . ',' . $this->var2str($tipo) . ',' . $this->var2str(trim((string) $c['referencia'])) . ','
                . (int) $c['cantidad'] . ',' . (int) $orden . ');'
            ) && $ok;
        }

        return $ok;
    }

    /**
     * @return array{tipo: string, componentes: list<array{referencia: string, cantidad: int}>}|null
     */
    public function de_opcional(int $idOpcional): ?array
    {
        $data = $this->db->select('SELECT id_opcional, tipo, referencia_pieza, cantidad, orden FROM ' . self::TABLE
            . ' WHERE id_opcional = ' . $idOpcional . ' ORDER BY orden ASC, id ASC;');

        return self::agrupar(is_array($data) ? $data : [])[$idOpcional] ?? null;
    }

    /**
     * Lectura en lote: una consulta para todos los opcionales pedidos.
     *
     * @param list<int> $idOpcionales
     * @return array<int, array{tipo: string, componentes: list<array{referencia: string, cantidad: int}>}> solo los que tienen composición
     */
    public function para_opcionales(array $idOpcionales): array
    {
        $ids = [];
        foreach ($idOpcionales as $id) {
            if ((int) $id > 0) {
                $ids[(int) $id] = (int) $id;
            }
        }
        if ($ids === []) {
            return [];
        }
        $data = $this->db->select('SELECT id_opcional, tipo, referencia_pieza, cantidad, orden FROM ' . self::TABLE
            . ' WHERE id_opcional IN (' . implode(',', $ids) . ') ORDER BY id_opcional ASC, orden ASC, id ASC;');

        return self::agrupar(is_array($data) ? $data : []);
    }

    /**
     * Opcionales cuya composición tiene la misma clave. Una consulta fija: los
     * opcionales que contienen la primera pieza, comparados después por clave.
     *
     * @param list<array{referencia: string, cantidad: int}> $componentes
     * @return list<int> ids, de menor a mayor
     */
    public function opcionales_con_clave(string $tipo, array $componentes): array
    {
        if ($componentes === []) {
            return [];
        }
        $buscada = self::clave($tipo, $componentes);
        $pieza = mb_strtoupper(trim((string) $componentes[0]['referencia']));
        $data = $this->db->select('SELECT id_opcional, tipo, referencia_pieza, cantidad, orden FROM ' . self::TABLE
            . ' WHERE id_opcional IN (SELECT id_opcional FROM ' . self::TABLE . ' WHERE UPPER(referencia_pieza) = ' . $this->var2str($pieza) . ')'
            . ' ORDER BY id_opcional ASC, orden ASC;');

        $ids = [];
        foreach (self::agrupar(is_array($data) ? $data : []) as $id => $composicion) {
            if (self::clave($composicion['tipo'], $composicion['componentes']) === $buscada) {
                $ids[] = $id;
            }
        }
        sort($ids);

        return $ids;
    }

    public function delete_all_from_opcional(int $idOpcional): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . self::TABLE . ' WHERE id_opcional = ' . $idOpcional . ';');
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<int, array{tipo: string, componentes: list<array{referencia: string, cantidad: int}>}>
     */
    private static function agrupar(array $rows): array
    {
        $map = [];
        foreach ($rows as $r) {
            $id = (int) $r['id_opcional'];
            $map[$id]['tipo'] ??= (string) $r['tipo'];
            $map[$id]['componentes'][] = ['referencia' => (string) $r['referencia_pieza'], 'cantidad' => (int) $r['cantidad']];
        }

        return $map;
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
