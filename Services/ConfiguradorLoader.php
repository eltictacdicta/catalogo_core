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
 * los precios ya leídos (ese método consulta por opcional); el precio del
 * opcional para el artículo (catalogo_articulo_opcional_precios, importe o %)
 * gana a todo.
 */
final class ConfiguradorLoader
{
    private ?object $db;
    private FlujoResolver $flujos;

    /** @var array<int, array{composicion: string, componentes: list<array{referencia: string, cantidad: int}>}> */
    private array $composiciones = [];

    public function __construct(?object $db = null, ?FlujoResolver $flujos = null)
    {
        if ($db === null) {
            // Producción: asegura las tablas del configurador antes de leerlas.
            require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';
            new \FSFramework\model\catalogo_configurador();
        }
        $this->db = $db;
        $this->flujos = $flujos ?? new FlujoResolver();
    }

    /**
     * Une el configurador del artículo (si está activo) con sus asignaciones
     * directas (CFG-17): lo directo gana en `obligatorio` y en los rangos, y
     * cada grupo o suelto lleva `origen`.
     *
     * @param ?float $precioBase precio del artículo; null = el de la lista (CatalogoPriceResolver)
     * @return array<string, mixed> datos para ConfiguradorEvaluador::evaluar()
     */
    public function cargar(string $referencia, string $codlista, ?float $precioBase = null): array
    {
        $referencia = trim($referencia);
        $codlista = trim($codlista) !== '' ? trim($codlista) : $this->lista_por_defecto();
        $ref = $this->db()->var2str($referencia);

        $articulo = $this->rows('SELECT a.codfamilia, ac.id_configurador, c.activo AS configurador_activo FROM articulos a'
            . ' LEFT JOIN catalogo_articulo_configurador ac ON ac.referencia = a.referencia'
            . ' LEFT JOIN catalogo_configuradores c ON c.id = ac.id_configurador'
            . ' WHERE a.referencia = ' . $ref . ';');
        $codfamilia = (string) ($articulo[0]['codfamilia'] ?? '');
        $idConfigurador = self::bool($articulo[0]['configurador_activo'] ?? false) ? (int) ($articulo[0]['id_configurador'] ?? 0) : 0;
        if ($precioBase === null) {
            require_once FS_FOLDER . '/plugins/catalogo_core/Services/CatalogoPriceResolver.php';
            $precioBase = (new CatalogoPriceResolver())->effective($referencia, $codlista) ?? 0.0;
        }

        // Grupos: primero los del configurador (en su orden), luego los directos que falten.
        $grupos = [];
        if ($idConfigurador > 0) {
            foreach ($this->rows(
                'SELECT g.*, cg.obligatorio AS obligatorio_cfg, cg.cantidad_min AS cmin_cfg, cg.cantidad_max AS cmax_cfg, cg.orden AS orden_cfg FROM catalogo_opcional_grupos g'
                . ' INNER JOIN catalogo_configurador_grupos cg ON g.id = cg.id_grupo'
                . ' WHERE cg.id_configurador = ' . $idConfigurador . ' AND g.activo = TRUE'
                . ' ORDER BY cg.orden ASC, g.nombre ASC;'
            ) as $g) {
                $grupos[(int) $g['id']] = $this->grupo($g, self::bool($g['obligatorio_cfg'] ?? false), 'configurador');
                $grupos[(int) $g['id']]['rango_cfg'] = [self::entero($g['cmin_cfg'] ?? null), self::entero($g['cmax_cfg'] ?? null)];
                // Orden del configurador, compartido con sus sueltos (CFG-33).
                $grupos[(int) $g['id']]['orden'] = self::entero($g['orden_cfg'] ?? null);
            }
        }
        foreach ($this->rows(
            'SELECT g.*, ag.obligatorio AS obligatorio_en_articulo, ag.cantidad_min AS cmin_art, ag.cantidad_max AS cmax_art, ag.orden AS orden_art FROM catalogo_opcional_grupos g'
            . ' INNER JOIN catalogo_articulo_opcional_grupo ag ON g.id = ag.id_grupo'
            . ' WHERE ag.referencia = ' . $ref . ' AND g.activo = TRUE'
            // Sin posición propia (CFG-36), el orden de alta, que es el del importador.
            . ' ORDER BY g.orden ASC, ag.id ASC;'
        ) as $g) {
            $obligatorio = self::bool($g['obligatorio_en_articulo'] ?? false);
            if (isset($grupos[(int) $g['id']])) {
                $grupos[(int) $g['id']]['obligatorio'] = $obligatorio;
                $grupos[(int) $g['id']]['origen'] = 'articulo';
            } else {
                $grupos[(int) $g['id']] = $this->grupo($g, $obligatorio, 'articulo');
                $grupos[(int) $g['id']]['orden'] = self::entero($g['orden_art'] ?? null);
            }
            $grupos[(int) $g['id']]['rango_art'] = [self::entero($g['cmin_art'] ?? null), self::entero($g['cmax_art'] ?? null)];
        }

        // Rango de unidades del grupo: artículo → configurador → grupo; todo nulo = sin rango (CFG-23/24).
        foreach ($grupos as $gid => $g) {
            $niveles = [$g['rango_art'] ?? [null, null], $g['rango_cfg'] ?? [null, null], $g['rango_base']];
            $informado = array_filter(array_merge(...$niveles), static fn ($v) => $v !== null) !== [];
            [$grupos[$gid]['cantidad_min'], $grupos[$gid]['cantidad_max']] = $informado ? self::resolver_rango(...$niveles) : [null, null];
            unset($grupos[$gid]['rango_art'], $grupos[$gid]['rango_cfg'], $grupos[$gid]['rango_base']);
        }

        $miembros = $grupos === [] ? [] : $this->rows(
            // Alias: o.* trae la columna congelada catalogo_opcionales.id_grupo, que pisaría a r.id_grupo.
            'SELECT o.*, r.id_grupo AS rel_id_grupo, r.codigo_externo AS rel_codigo_externo FROM catalogo_opcionales o'
            . ' INNER JOIN catalogo_opcional_grupo_rel r ON r.id_opcional = o.id'
            . ' WHERE r.id_grupo IN (' . implode(',', array_keys($grupos)) . ') AND o.activo = TRUE'
            // Orden de cada grupo (el del grupo, común a todos sus configuradores).
            . ' ORDER BY CASE WHEN r.orden IS NULL THEN 1 ELSE 0 END ASC, r.orden ASC, o.nombre ASC;'
        );
        // OPG-11: un suelto se omite solo si llega por uno de los grupos de este artículo (sale una vez).
        $noEnGrupos = $grupos === [] ? '' : ' AND NOT EXISTS (SELECT 1 FROM catalogo_opcional_grupo_rel r'
            . ' WHERE r.id_opcional = o.id AND r.id_grupo IN (' . implode(',', array_keys($grupos)) . '))';
        $sueltosCfg = $idConfigurador <= 0 ? [] : $this->rows(
            'SELECT o.*, co.obligatorio AS obligatorio_cfg, co.cantidad_min AS cantidad_min_cfg, co.cantidad_max AS cantidad_max_cfg, co.orden AS orden_cfg'
            . ' FROM catalogo_opcionales o INNER JOIN catalogo_configurador_opcionales co ON o.id = co.id_opcional'
            . ' WHERE co.id_configurador = ' . $idConfigurador . ' AND o.activo = TRUE' . $noEnGrupos
            . ' ORDER BY o.nombre ASC;'
        );
        $sueltosArt = $this->rows(
            'SELECT o.*, ao.obligatorio AS obligatorio_en_articulo, ao.cantidad_max AS cantidad_max_articulo, ao.cantidad_min AS cantidad_min_articulo, ao.orden AS orden_art'
            . ' FROM catalogo_opcionales o INNER JOIN catalogo_articulo_opcional ao ON o.id = ao.id_opcional'
            . ' WHERE ao.referencia = ' . $ref . ' AND o.activo = TRUE' . $noEnGrupos
            . ' ORDER BY o.nombre ASC;'
        );

        $ids = [];
        foreach (array_merge($miembros, $sueltosCfg, $sueltosArt) as $o) {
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
            // El precio del opcional para este artículo en la lista gana al de la lista.
            foreach ($this->rows(
                'SELECT id_opcional, precio, porcentaje FROM catalogo_articulo_opcional_precios'
                . ' WHERE referencia = ' . $this->db()->var2str($referencia)
                . ' AND codlista = ' . $this->db()->var2str($codlista)
                . ' AND id_opcional IN (' . implode(',', $ids) . ');'
            ) as $p) {
                $precios[(int) $p['id_opcional']] = ['precio' => $p['precio'], 'porcentaje' => $p['porcentaje'] ?? null, 'por_articulo' => true];
            }
        }

        // Composición (lote o alternativa) de cada opcional: una consulta (OCO-04).
        $composiciones = [];
        if ($ids !== []) {
            foreach ($this->rows(
                'SELECT id_opcional, tipo, referencia_pieza, cantidad FROM catalogo_opcional_componentes'
                . ' WHERE id_opcional IN (' . implode(',', $ids) . ') ORDER BY id_opcional ASC, orden ASC, id ASC;'
            ) as $c) {
                $id = (int) $c['id_opcional'];
                $composiciones[$id]['composicion'] = (string) $c['tipo'];
                $composiciones[$id]['componentes'][] = ['referencia' => (string) $c['referencia_pieza'], 'cantidad' => (int) $c['cantidad']];
            }
        }
        $this->composiciones = $composiciones;

        // Equivalencias externas de cada pertenencia: una consulta para todos los grupos (CFG-27).
        $equivalencias = [];
        if ($grupos !== []) {
            foreach ($this->rows(
                'SELECT id_grupo, id_opcional, caracteristica, valor FROM catalogo_opcional_grupo_equivalencias'
                . ' WHERE id_grupo IN (' . implode(',', array_keys($grupos)) . ')'
                . ' ORDER BY id_grupo ASC, id_opcional ASC, orden ASC, id ASC;'
            ) as $e) {
                $equivalencias[(int) $e['id_grupo']][(int) $e['id_opcional']][] = [
                    'caracteristica' => (string) $e['caracteristica'],
                    'valor' => (string) $e['valor'],
                ];
            }
        }

        foreach ($miembros as $o) {
            $gid = (int) $o['rel_id_grupo'];
            if (!isset($grupos[$gid])) {
                continue;
            }
            $grupos[$gid]['opcionales'][] = $this->opcional($o, $precios, $precioBase) + [
                'codigo_externo' => self::texto($o['rel_codigo_externo'] ?? null),
                'equivalencias' => $equivalencias[$gid][(int) $o['id']] ?? [],
            ];
        }

        $sueltos = [];
        foreach ($sueltosCfg as $o) {
            $item = $this->opcional($o, $precios, $precioBase);
            [$item['cantidad_min'], $item['cantidad_max']] = self::resolver_rango(
                [self::entero($o['cantidad_min_cfg'] ?? null), self::entero($o['cantidad_max_cfg'] ?? null)],
                [$item['cantidad_min'], $item['cantidad_max']]
            );
            $item['obligatorio'] = self::bool($o['obligatorio_cfg'] ?? false);
            $item['codigo_externo'] = null;
            $item['origen'] = 'configurador';
            $item['orden'] = self::entero($o['orden_cfg'] ?? null);
            $sueltos[(int) $o['id']] = $item;
        }
        foreach ($sueltosArt as $o) {
            $id = (int) $o['id'];
            // Solo del artículo: con su propia posición (CFG-36) o, sin ella, después de lo ordenado (CFG-33).
            $base = $sueltos[$id] ?? $this->opcional($o, $precios, $precioBase)
                + ['codigo_externo' => null, 'orden' => self::entero($o['orden_art'] ?? null)];
            // El máximo directo (máximo por producto) siempre existe y siempre gana (CFG-23).
            $base['cantidad_max'] = max(1, (int) ($o['cantidad_max_articulo'] ?? $base['cantidad_max']));
            $base['cantidad_min'] = min(self::entero($o['cantidad_min_articulo'] ?? null) ?? $base['cantidad_min'], $base['cantidad_max']);
            $base['obligatorio'] = self::bool($o['obligatorio_en_articulo'] ?? false);
            $base['origen'] = 'articulo';
            $sueltos[$id] = $base;
        }

        return [
            'referencia' => $referencia,
            'codfamilia' => $codfamilia,
            'codlista' => $codlista,
            'id_configurador' => $idConfigurador,
            'precio_base' => (float) $precioBase,
            'grupos' => array_values($grupos),
            'sueltos' => array_values($sueltos),
            'flujos' => $this->flujos->get_aplicables($referencia, $codfamilia, $idConfigurador),
        ];
    }

    /**
     * Rango por herencia campo a campo (CFG-23): el primer valor no nulo de cada
     * nivel, del más específico al más general. Si queda min > max, min = max.
     *
     * @param array{0:?int, 1:?int} ...$niveles
     * @return array{0:int, 1:int}
     */
    public static function resolver_rango(array ...$niveles): array
    {
        $min = null;
        $max = null;
        foreach ($niveles as [$nivelMin, $nivelMax]) {
            $min ??= $nivelMin;
            $max ??= $nivelMax;
        }
        $max = max(1, (int) ($max ?? 1));
        $min = min(max(0, (int) ($min ?? 1)), $max);

        return [$min, $max];
    }

    /** @param array<string, mixed> $g */
    private function grupo(array $g, bool $obligatorio, string $origen): array
    {
        return [
            'id' => (int) $g['id'],
            'codigo' => (string) $g['codigo'],
            'codigo_externo' => self::texto($g['codigo_externo'] ?? null),
            'nombre' => (string) $g['nombre'],
            'exclusivo' => self::bool($g['exclusivo'] ?? true),
            'obligatorio' => $obligatorio,
            'origen' => $origen,
            'codigo_externo_cantidad' => self::texto($g['codigo_externo_cantidad'] ?? null),
            'rango_base' => [self::entero($g['cantidad_min'] ?? null), self::entero($g['cantidad_max'] ?? null)],
            'orden' => null,
            'opcionales' => [],
        ];
    }

    private static function entero($v): ?int
    {
        return $v === null || $v === '' ? null : (int) $v;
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
            'composicion' => $this->composiciones[(int) $o['id']]['composicion'] ?? null,
            'componentes' => $this->composiciones[(int) $o['id']]['componentes'] ?? [],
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
        if (!empty($lista['por_articulo'])) {
            // El precio propio del artículo gana: importe o % sobre la base (como en SAP, por modelo).
            $porcentaje = $lista['porcentaje'] ?? null;
            if ($porcentaje !== null && $porcentaje !== '') {
                return (float) bround($base * ((float) $porcentaje / 100), defined('FS_NF0_ART') ? (int) FS_NF0_ART : 2);
            }

            return (float) $lista['precio'];
        }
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
