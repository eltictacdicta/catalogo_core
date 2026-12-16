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
 * Qué códigos de fuera sirven como referencia (REF / SKU) de un opcional (REF-07).
 *
 * Un código con cifras y alguna letra minúscula («220V/1ph/60Hz», «501X32(7uds.)»)
 * es un texto, no una referencia: se descarta. La «x» entre cifras sí es de una
 * referencia escrita en minúscula y pasa a «X» («4600x0018» → «4600X0018»).
 *
 * El código descartado se guarda en `codigo_importado`, que no se enseña: con él una
 * nueva importación del mismo fichero reconoce el opcional en vez de duplicarlo.
 */
final class ReferenciaOpcional
{
    /** La referencia que se puede guardar, o null si el código no vale como tal. */
    public static function limpiar(string $codigo): ?string
    {
        $ref = (string) preg_replace('/(?<=\d)x(?=\d)/', 'X', trim($codigo));
        if ($ref === '' || (preg_match('/\d/', $ref) === 1 && preg_match('/\p{Ll}/u', $ref) === 1)) {
            return null;
        }

        return $ref;
    }

    /** id del opcional que se importó con ese código descartado. */
    public static function id_por_codigo_importado(\fs_db2 $db, string $codigo): ?int
    {
        $codigo = trim($codigo);
        if ($codigo === '') {
            return null;
        }
        $filas = $db->select('SELECT id FROM catalogo_opcionales WHERE codigo_importado = ' . $db->var2str($codigo) . ' ORDER BY id ASC;');

        return is_array($filas) && $filas !== [] ? (int) $filas[0]['id'] : null;
    }

    public static function guardar_codigo_importado(\fs_db2 $db, int $id, string $codigo): bool
    {
        return (bool) $db->exec('UPDATE catalogo_opcionales SET codigo_importado = ' . $db->var2str(mb_substr(trim($codigo), 0, 50)) . ' WHERE id = ' . $id . ';');
    }

    /**
     * Qué hacer con cada opcional cuya referencia no vale: la referencia que le queda y,
     * si otro opcional se llama igual y solo los distinguía la referencia, el texto que
     * se añade al nombre («Combinación de bandejas» + «501X32(7uds.)»).
     *
     * @param list<array<string, mixed>> $filas id, nombre, referencia de todos los opcionales
     * @return array<int, array{anterior: string, referencia: ?string, sufijo: string}> solo los que cambian
     */
    public static function plan_limpieza(array $filas): array
    {
        $nombres = array_count_values(array_map(static fn (array $f): string => mb_strtolower(trim((string) $f['nombre'])), $filas));
        $usadas = array_count_values(array_filter(array_map('strval', array_column($filas, 'referencia'))));
        $plan = [];
        foreach ($filas as $f) {
            $anterior = (string) ($f['referencia'] ?? '');
            $nueva = self::limpiar($anterior);
            if ($anterior === '' || $nueva === $anterior) {
                continue;
            }
            if ($nueva !== null) {
                if (isset($usadas[$nueva])) {
                    continue; // ya es de otro (PostgreSQL distingue mayúsculas): se deja como está
                }
                $usadas[$nueva] = 1;
            }
            $nombre = trim((string) $f['nombre']);
            $plan[(int) $f['id']] = [
                'anterior' => $anterior,
                'referencia' => $nueva,
                'sufijo' => $nueva === null && $nombres[mb_strtolower($nombre)] > 1 ? self::sufijo($nombre, $anterior) : '',
            ];
        }

        return $plan;
    }

    /** Lo que el código añade al nombre: «Porta precios» + «PortapreciosIL1500» → «IL1500». */
    private static function sufijo(string $nombre, string $codigo): string
    {
        $junto = mb_strtolower((string) preg_replace('/\s+/u', '', $nombre));
        $clave = mb_strtolower((string) preg_replace('/\s+/u', '', $codigo));
        if (str_contains($junto, $clave)) {
            return '';
        }

        // Los espacios del código cuentan: «Porta preciosIL1500» → «IL1500».
        $prefijo = implode('\s*', array_map(static fn (string $c): string => preg_quote($c, '/'), mb_str_split($junto)));

        return $junto !== '' && str_starts_with($clave, $junto) ? (string) preg_replace('/^\s*' . $prefijo . '\s*/iu', '', $codigo) : $codigo;
    }
}
