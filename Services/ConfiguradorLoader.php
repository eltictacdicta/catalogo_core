<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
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
declare(strict_types=1);

namespace FSFramework\Plugins\catalogo_core\Services;

/**
 * Carga en lote los datos que necesita ConfiguradorEvaluador para un artículo
 * (configurador-opcionales CFG-01). Solo lee y lo hace con un número fijo de
 * consultas: artículo, grupos, miembros, sueltos, precios de la lista y los
 * flujos (FlujoResolver, también en lote). Nunca una consulta por opcional.
 *
 * El precio unitario replica `catalogo_opcional::precio_para_articulo()` con
 * los precios ya leídos (ese método consulta por opcional).
 */
final class ConfiguradorLoader
{
    private ?object $db;
    private FlujoResolver $flujos;

    public function __construct(?object $db = null, ?FlujoResolver $flujos = null)
    {
        $this->db = $db;
        $this->flujos = $flujos ?? new FlujoResolver();
    }

    /**
     * @param ?float $precioBase precio del artículo; null = el de la lista (CatalogoPriceResolver)
     * @return array<string, mixed> datos para ConfiguradorEvaluador::evaluar()
     */
    public function cargar(string $referencia, string $codlista, ?float $precioBase = null): array
    {
        $referencia = trim($referencia);
        $codlista = trim($codlista) !== '' ? trim($codlista) : $this->lista_por_defecto();
        $ref = $this->db()->var2str($referencia);

        $articulo = $this->rows('SELECT codfamilia FROM articulos WHERE referencia = ' . $ref . ';');
        $codfamilia = (string) ($articulo[0]['codfamilia'] ?? '');
        if ($precioBase === null) {
            require_once FS_FOLDER . '/plugins/catalogo_core/Services/CatalogoPriceResolver.php';
            $precioBase = (new CatalogoPriceResolver())->effective($referencia, $codlista) ?? 0.0;
        }

        $grupos = [];
        foreach ($this->rows(
            'SELECT g.*, ag.obligatorio AS obligatorio_en_articulo FROM catalogo_opcional_grupos g'
            . ' INNER JOIN catalogo_articulo_opcional_grupo ag ON g.id = ag.id_grupo'
            . ' WHERE ag.referencia = ' . $ref . ' AND g.activo = TRUE'
            . ' ORDER BY g.orden ASC, g.nombre ASC;'
        ) as $g) {
            $grupos[(int) $g['id']] = [
                'id' => (int) $g['id'],
                'codigo' => (string) $g['codigo'],
                'codigo_externo' => self::texto($g['codigo_externo'] ?? null),
                'nombre' => (string) $g['nombre'],
                'exclusivo' => self::bool($g['exclusivo'] ?? true),
                'obligatorio' => self::bool($g['obligatorio_en_articulo'] ?? false),
                'opcionales' => [],
            ];
        }

        $miembros = $grupos === [] ? [] : $this->rows(
            'SELECT r.id_grupo, r.codigo_externo AS rel_codigo_externo, o.* FROM catalogo_opcionales o'
            . ' INNER JOIN catalogo_opcional_grupo_rel r ON r.id_opcional = o.id'
            . ' WHERE r.id_grupo IN (' . implode(',', array_keys($grupos)) . ') AND o.activo = TRUE'
            . ' ORDER BY o.nombre ASC;'
        );
        $sueltos = $this->rows(
            'SELECT o.*, ao.obligatorio AS obligatorio_en_articulo, ao.cantidad_max AS cantidad_max_articulo'
            . ' FROM catalogo_opcionales o INNER JOIN catalogo_articulo_opcional ao ON o.id = ao.id_opcional'
            . ' WHERE ao.referencia = ' . $ref . ' AND o.activo = TRUE'
            . ' AND NOT EXISTS (SELECT 1 FROM catalogo_opcional_grupo_rel r WHERE r.id_opcional = o.id)'
            . ' ORDER BY o.nombre ASC;'
        );

        $ids = [];
        foreach (array_merge($miembros, $sueltos) as $o) {
            $ids[(int) $o['id']] = (int) $o['id'];
        }
        $precios = [];
        if ($ids !== []) {
            foreach ($this->rows(
                'SELECT id_opcional, precio, porcentaje FROM catalogo_opcional_precios'
                . ' WHERE codlista = ' . $this->db()->var2str($codlista)
                . ' AND id_opcional IN (' . implode(',', $ids) . ');'
            ) as $p) {
                $precios[(int) $p['id_opcional']] = $p;
            }
        }

        foreach ($miembros as $o) {
            $gid = (int) $o['id_grupo'];
            if (!isset($grupos[$gid])) {
                continue;
            }
            $grupos[$gid]['opcionales'][] = $this->opcional($o, $precios, $precioBase) + [
                'codigo_externo' => self::texto($o['rel_codigo_externo'] ?? null),
            ];
        }

        $listaSueltos = [];
        foreach ($sueltos as $o) {
            // El máximo de un suelto es el de su asignación al artículo (máximo por producto).
            $item = $this->opcional($o, $precios, $precioBase);
            $item['cantidad_max'] = max(1, (int) ($o['cantidad_max_articulo'] ?? $item['cantidad_max']));
            $item['obligatorio'] = self::bool($o['obligatorio_en_articulo'] ?? false);
            $item['codigo_externo'] = null;
            $listaSueltos[] = $item;
        }

        return [
            'referencia' => $referencia,
            'codfamilia' => $codfamilia,
            'codlista' => $codlista,
            'precio_base' => (float) $precioBase,
            'grupos' => array_values($grupos),
            'sueltos' => $listaSueltos,
            'flujos' => $this->flujos->get_aplicables($referencia, $codfamilia),
        ];
    }

    /**
     * @param array<string, mixed> $o
     * @param array<int, array<string, mixed>> $precios
     * @return array<string, mixed>
     */
    private function opcional(array $o, array $precios, float $base): array
    {
        return [
            'id' => (int) $o['id'],
            'codigo' => (string) $o['codigo'],
            'nombre' => (string) $o['nombre'],
            'descripcion' => (string) ($o['descripcion'] ?? ''),
            'cantidad_min' => (int) ($o['cantidad_min'] ?? 1),
            'cantidad_max' => max(1, (int) ($o['cantidad_max'] ?? 1)),
            'precio_unitario' => self::precio_unitario($o, $precios[(int) $o['id']] ?? null, $base),
        ];
    }

    /**
     * Misma regla que catalogo_opcional::precio_para_articulo(): porcentaje de
     * la lista (o el del opcional) sobre la base; si no, precio de la lista o
     * el precio base del opcional.
     *
     * @param array<string, mixed> $o
     * @param ?array<string, mixed> $lista
     */
    public static function precio_unitario(array $o, ?array $lista, float $base): float
    {
        if (($o['tipo_precio'] ?? '') === 'porcentaje') {
            $porcentaje = ($lista !== null && $lista['porcentaje'] !== null && $lista['porcentaje'] !== '')
                ? $lista['porcentaje']
                : ($o['porcentaje'] ?? null);
            if ($porcentaje !== null && $porcentaje !== '') {
                return (float) bround($base * ((float) $porcentaje / 100), defined('FS_NF0_ART') ? (int) FS_NF0_ART : 2);
            }
        }

        return (float) ($lista !== null ? $lista['precio'] : ($o['precio'] ?? 0.0));
    }

    private function lista_por_defecto(): string
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_lista_precio.php';
        $default = (new \FSFramework\model\catalogo_lista_precio())->get_default();

        return $default ? (string) $default->codlista : \FSFramework\model\catalogo_lista_precio::DEFAULT_CODE;
    }

    private static function bool($v): bool
    {
        return in_array(strtolower(trim((string) $v)), ['1', 't', 'true', 'yes', 'si', 'sí'], true) || $v === true;
    }

    private static function texto($v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : $v;
    }

    /** fs_db2::select() devuelve false cuando no hay filas. @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $data = $this->db()->select($sql);

        return is_array($data) ? $data : [];
    }

    private function db(): object
    {
        if ($this->db === null) {
            $this->db = new \fs_db2();
        }

        return $this->db;
    }
}
