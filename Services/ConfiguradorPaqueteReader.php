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

use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Lee un paquete de configurador (configurador-intercambio CFG-28): un libro con
 * las hojas Configuradores, Grupos, Valores y Articulos. Hojas y cabeceras se
 * reconocen sin distinguir mayúsculas, tildes ni espacios; las columnas que no
 * conoce se ignoran, así el fichero puede llevar columnas de ayuda.
 *
 * Resultado: ['configuradores'|'grupos'|'valores'|'articulos' => list<fila>],
 * cada fila con su número de fila del Excel en 'fila'.
 */
final class ConfiguradorPaqueteReader
{
    /** Campo => cabeceras aceptadas (ya normalizadas con clave()). */
    private const HOJAS = [
        'configuradores' => [
            'codigo' => ['codigo', 'configurador'],
            'nombre' => ['nombre'],
            'descripcion' => ['descripcion'],
            'codigo_externo' => ['codigoexterno'],
        ],
        'grupos' => [
            'configurador' => ['configurador'],
            'grupo' => ['grupo', 'codigo', 'codigogrupo'],
            'nombre' => ['nombre'],
            'exclusivo' => ['exclusivo'],
            'obligatorio' => ['obligatorio'],
            'orden' => ['orden'],
            'minimo' => ['minimo', 'cantidadminima', 'min'],
            'maximo' => ['maximo', 'cantidadmaxima', 'max'],
            'codigo_externo' => ['codigoexterno'],
            'codigo_externo_cantidad' => ['codigoexternocantidad'],
        ],
        'valores' => [
            'grupo' => ['grupo'],
            'referencia' => ['referenciaopcional', 'referencia', 'opcional'],
            'codigo_externo' => ['codigoexterno'],
            'equivalencias' => ['equivalencias'],
        ],
        'articulos' => [
            'configurador' => ['configurador'],
            'referencia' => ['referencia', 'articulo', 'referenciaarticulo'],
        ],
    ];

    private const BOOLEANOS = ['grupos' => ['exclusivo', 'obligatorio']];
    private const ENTEROS = ['grupos' => ['orden', 'minimo', 'maximo']];
    /** Booleanos que, sin columna, quedan sin decidir (null) para que el planificador aplique su valor por defecto. */
    private const SIN_DECIDIR = ['grupos' => ['exclusivo', 'obligatorio']];

    /**
     * @param array<string, list<list<mixed>>> $hojas nombre de hoja => filas (la primera no vacía es la cabecera)
     * @return array{configuradores: list<array<string, mixed>>, grupos: list<array<string, mixed>>, valores: list<array<string, mixed>>, articulos: list<array<string, mixed>>}
     */
    public static function desdeFilas(array $hojas): array
    {
        $porClave = [];
        foreach ($hojas as $nombre => $filas) {
            $porClave[self::clave((string) $nombre)] = $filas;
        }
        if (!isset($porClave['configuradores'])) {
            throw new \InvalidArgumentException('El fichero no tiene la hoja "Configuradores".');
        }

        $paquete = [];
        foreach (self::HOJAS as $hoja => $campos) {
            $paquete[$hoja] = self::leerHoja($hoja, $campos, $porClave[$hoja] ?? []);
        }

        return $paquete;
    }

    /** @return array{configuradores: list<array<string, mixed>>, grupos: list<array<string, mixed>>, valores: list<array<string, mixed>>, articulos: list<array<string, mixed>>} */
    public static function desdeFichero(string $ruta): array
    {
        $lector = IOFactory::createReader('Xlsx');
        $lector->setReadDataOnly(true);
        $libro = $lector->load($ruta);

        $hojas = [];
        foreach ($libro->getWorksheetIterator() as $hoja) {
            $hojas[$hoja->getTitle()] = $hoja->toArray(null, true, false, false);
        }
        $libro->disconnectWorksheets();

        return self::desdeFilas($hojas);
    }

    /**
     * @param array<string, list<string>> $campos
     * @param list<list<mixed>> $filas
     * @return list<array<string, mixed>>
     */
    private static function leerHoja(string $hoja, array $campos, array $filas): array
    {
        $columnas = null;
        $resultado = [];
        foreach (array_values($filas) as $i => $fila) {
            $celdas = array_map(static fn ($v): string => trim((string) ($v ?? '')), (array) $fila);
            if (implode('', $celdas) === '') {
                continue;
            }
            if ($columnas === null) {
                $columnas = self::columnas($campos, $celdas);
                continue;
            }

            $registro = ['fila' => $i + 1];
            foreach (array_keys($campos) as $campo) {
                $col = $columnas[$campo] ?? null;
                $texto = $col === null ? null : ($celdas[$col] ?? '');
                $registro[$campo] = self::convertir($hoja, $campo, $texto);
            }
            $resultado[] = $registro;
        }

        return $resultado;
    }

    /**
     * @param array<string, list<string>> $campos
     * @param list<string> $cabeceras
     * @return array<string, int> campo => índice de columna
     */
    private static function columnas(array $campos, array $cabeceras): array
    {
        $indice = [];
        foreach ($cabeceras as $i => $cabecera) {
            $indice[self::clave($cabecera)] ??= $i;
        }
        $columnas = [];
        foreach ($campos as $campo => $alias) {
            foreach ($alias as $a) {
                if (isset($indice[$a])) {
                    $columnas[$campo] = $indice[$a];
                    break;
                }
            }
        }

        return $columnas;
    }

    private static function convertir(string $hoja, string $campo, ?string $texto): mixed
    {
        if (in_array($campo, self::BOOLEANOS[$hoja] ?? [], true)) {
            if ($texto === null && in_array($campo, self::SIN_DECIDIR[$hoja] ?? [], true)) {
                return null;
            }

            return in_array(self::clave((string) $texto), ['si', 's', 'x', '1', 'true', 'yes', 'y'], true);
        }
        if (in_array($campo, self::ENTEROS[$hoja] ?? [], true)) {
            $texto = trim((string) $texto);

            return preg_match('/^-?\d{1,6}(\.0+)?$/', $texto) === 1 ? (int) $texto : null;
        }

        return (string) $texto;
    }

    /** Minúsculas, sin tildes, sin espacios ni signos: "Código externo" → "codigoexterno". */
    public static function clave(string $texto): string
    {
        $texto = mb_strtolower(trim($texto));
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        return (string) preg_replace('/[^a-z0-9]/', '', $texto);
    }
}
