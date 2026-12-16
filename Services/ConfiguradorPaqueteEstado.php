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
 * Estado actual de FSFramework para los códigos que menciona un paquete
 * (CFG-29): solo lectura y un número fijo de consultas, sea cual sea el tamaño
 * del paquete. Es la entrada del ConfiguradorPaquetePlanner.
 *
 * Claves: configuradores y grupos por su código tal cual; opcionales, valores
 * y artículos por su referencia en mayúsculas.
 */
final class ConfiguradorPaqueteEstado
{
    /**
     * @param object $db fs_db2 o compatible (select, var2str)
     * @param array<string, list<array<string, mixed>>> $paquete
     * @return array<string, mixed>
     */
    public static function cargar(object $db, array $paquete): array
    {
        $estado = ['configuradores' => [], 'grupos' => [], 'configurador_grupos' => [], 'opcionales' => [],
            'valores' => [], 'articulos' => [], 'configurador_articulos' => []];
        $lista = static fn (array $codigos): string => implode(',', array_map(
            static fn (string $c): string => $db->var2str(mb_strtoupper($c)),
            array_values(array_unique(array_filter(array_map(static fn ($c): string => trim((string) $c), $codigos), static fn (string $c): bool => $c !== '')))
        ));

        // Configuradores por código o código externo.
        $claves = $lista(array_merge(
            array_column($paquete['configuradores'] ?? [], 'codigo'),
            array_column($paquete['configuradores'] ?? [], 'codigo_externo'),
            array_column($paquete['grupos'] ?? [], 'configurador'),
            array_column($paquete['articulos'] ?? [], 'configurador')
        ));
        $cfgPorId = [];
        if ($claves !== '') {
            foreach (self::rows($db, 'SELECT id, codigo, nombre, descripcion, codigo_externo FROM catalogo_configuradores'
                . ' WHERE UPPER(codigo) IN (' . $claves . ') OR UPPER(codigo_externo) IN (' . $claves . ');') as $c) {
                $estado['configuradores'][(string) $c['codigo']] = [
                    'id' => (int) $c['id'], 'codigo' => (string) $c['codigo'], 'nombre' => (string) $c['nombre'],
                    'descripcion' => (string) ($c['descripcion'] ?? ''), 'codigo_externo' => (string) ($c['codigo_externo'] ?? ''),
                ];
                $cfgPorId[(int) $c['id']] = (string) $c['codigo'];
            }
        }

        // Grupos ya enlazados a esos configuradores (también los que el fichero no menciona).
        $codigosGrupo = [];
        if ($cfgPorId !== []) {
            foreach (self::rows($db, 'SELECT cg.id_configurador, cg.obligatorio, cg.orden, cg.cantidad_min, cg.cantidad_max, g.codigo'
                . ' FROM catalogo_configurador_grupos cg INNER JOIN catalogo_opcional_grupos g ON g.id = cg.id_grupo'
                . ' WHERE cg.id_configurador IN (' . implode(',', array_keys($cfgPorId)) . ');') as $r) {
                $cfg = $cfgPorId[(int) $r['id_configurador']] ?? null;
                if ($cfg === null) {
                    continue;
                }
                $estado['configurador_grupos'][$cfg][(string) $r['codigo']] = [
                    'obligatorio' => self::bool($r['obligatorio'] ?? false), 'orden' => (int) ($r['orden'] ?? 0),
                    'cantidad_min' => self::entero($r['cantidad_min'] ?? null), 'cantidad_max' => self::entero($r['cantidad_max'] ?? null),
                ];
                $codigosGrupo[] = (string) $r['codigo'];
            }
        }

        // Grupos por código o código externo.
        $claves = $lista(array_merge(
            $codigosGrupo,
            array_column($paquete['grupos'] ?? [], 'grupo'),
            array_column($paquete['grupos'] ?? [], 'codigo_externo'),
            array_column($paquete['valores'] ?? [], 'grupo')
        ));
        $grupoPorId = [];
        if ($claves !== '') {
            foreach (self::rows($db, 'SELECT id, codigo, nombre, exclusivo, cantidad_min, cantidad_max, codigo_externo, codigo_externo_cantidad'
                . ' FROM catalogo_opcional_grupos WHERE UPPER(codigo) IN (' . $claves . ') OR UPPER(codigo_externo) IN (' . $claves . ');') as $g) {
                $estado['grupos'][(string) $g['codigo']] = [
                    'id' => (int) $g['id'], 'codigo' => (string) $g['codigo'], 'nombre' => (string) $g['nombre'],
                    'exclusivo' => self::bool($g['exclusivo'] ?? true),
                    'cantidad_min' => self::entero($g['cantidad_min'] ?? null), 'cantidad_max' => self::entero($g['cantidad_max'] ?? null),
                    'codigo_externo' => (string) ($g['codigo_externo'] ?? ''), 'codigo_externo_cantidad' => (string) ($g['codigo_externo_cantidad'] ?? ''),
                ];
                $grupoPorId[(int) $g['id']] = (string) $g['codigo'];
            }
        }

        // Opcionales que nombra el fichero.
        $claves = $lista(array_column($paquete['valores'] ?? [], 'referencia'));
        if ($claves !== '') {
            foreach (self::rows($db, 'SELECT o.id, COALESCE(o.referencia, o.codigo) AS referencia'
                . ' FROM catalogo_opcionales o WHERE UPPER(COALESCE(o.referencia, o.codigo)) IN (' . $claves . ');') as $o) {
                $estado['opcionales'][mb_strtoupper((string) $o['referencia'])] = [
                    'id' => (int) $o['id'], 'referencia' => (string) $o['referencia'],
                ];
            }
        }

        // Valores (pertenencias) de esos grupos, con sus equivalencias.
        if ($grupoPorId !== []) {
            $ids = implode(',', array_keys($grupoPorId));
            $equivalencias = [];
            foreach (self::rows($db, 'SELECT id_grupo, id_opcional, caracteristica, valor FROM catalogo_opcional_grupo_equivalencias'
                . ' WHERE id_grupo IN (' . $ids . ') ORDER BY id_grupo ASC, id_opcional ASC, orden ASC, id ASC;') as $e) {
                $equivalencias[(int) $e['id_grupo']][(int) $e['id_opcional']][] = ['caracteristica' => (string) $e['caracteristica'], 'valor' => (string) $e['valor']];
            }
            foreach (self::rows($db, 'SELECT r.id_grupo, r.id_opcional, r.codigo_externo, COALESCE(o.referencia, o.codigo) AS referencia FROM catalogo_opcional_grupo_rel r'
                . ' INNER JOIN catalogo_opcionales o ON o.id = r.id_opcional WHERE r.id_grupo IN (' . $ids . ');') as $r) {
                $grupo = $grupoPorId[(int) $r['id_grupo']] ?? null;
                if ($grupo === null) {
                    continue;
                }
                $estado['valores'][$grupo][mb_strtoupper((string) $r['referencia'])] = [
                    'id_opcional' => (int) $r['id_opcional'], 'referencia' => (string) $r['referencia'],
                    'codigo_externo' => (string) ($r['codigo_externo'] ?? ''),
                    'equivalencias' => $equivalencias[(int) $r['id_grupo']][(int) $r['id_opcional']] ?? [],
                ];
            }
        }

        // Artículos que nombra el fichero, con su configurador actual.
        $claves = $lista(array_column($paquete['articulos'] ?? [], 'referencia'));
        if ($claves !== '') {
            foreach (self::rows($db, 'SELECT a.referencia, c.codigo AS configurador FROM articulos a'
                . ' LEFT JOIN catalogo_articulo_configurador ac ON ac.referencia = a.referencia'
                . ' LEFT JOIN catalogo_configuradores c ON c.id = ac.id_configurador'
                . ' WHERE UPPER(a.referencia) IN (' . $claves . ');') as $a) {
                $estado['articulos'][mb_strtoupper((string) $a['referencia'])] = [
                    'referencia' => (string) $a['referencia'], 'configurador' => (string) ($a['configurador'] ?? ''),
                ];
            }
        }

        // Artículos ya asignados a esos configuradores.
        if ($cfgPorId !== []) {
            foreach (self::rows($db, 'SELECT referencia, id_configurador FROM catalogo_articulo_configurador'
                . ' WHERE id_configurador IN (' . implode(',', array_keys($cfgPorId)) . ') ORDER BY referencia ASC;') as $r) {
                $cfg = $cfgPorId[(int) $r['id_configurador']] ?? null;
                if ($cfg !== null) {
                    $estado['configurador_articulos'][$cfg][] = (string) $r['referencia'];
                }
            }
        }

        return $estado;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(object $db, string $sql): array
    {
        $data = $db->select($sql);

        return is_array($data) ? $data : [];
    }

    private static function bool(mixed $v): bool
    {
        return in_array(strtolower(trim((string) $v)), ['1', 't', 'true', 'yes', 'on'], true) || $v === true;
    }

    private static function entero(mixed $v): ?int
    {
        return $v === null || $v === '' ? null : (int) $v;
    }
}
