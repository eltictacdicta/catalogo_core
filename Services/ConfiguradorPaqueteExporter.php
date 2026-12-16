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

use FSFramework\model\catalogo_opcional_grupo_equivalencia;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

require_once __DIR__ . '/../model/core/catalogo_opcional_grupo_equivalencia.php';

/**
 * Exporta un configurador como paquete (CFG-31), en el mismo formato que lee
 * ConfiguradorPaqueteReader: importar lo exportado no cambia nada. Los rangos
 * de la hoja Grupos son los del grupo en este configurador.
 *
 * La hoja "Opcionales de articulos" es informativa: lista los opcionales
 * asignados a cada artículo del configurador para que una herramienta externa
 * (p. ej. la que completa el paquete desde SAP) sepa qué opcionales enlazar.
 * El lector la ignora, así que no altera la ida y vuelta.

 */
final class ConfiguradorPaqueteExporter
{
    public const CABECERAS = [
        'Configuradores' => ['Código', 'Nombre', 'Descripción', 'Código externo'],
        'Grupos' => ['Configurador', 'Grupo', 'Nombre', 'Exclusivo', 'Obligatorio', 'Orden', 'Mínimo', 'Máximo', 'Código externo', 'Código externo cantidad'],
        'Valores' => ['Grupo', 'Referencia opcional', 'Nombre opcional', 'Código externo', 'Equivalencias'],
        'Articulos' => ['Configurador', 'Referencia'],
        'Opcionales de articulos' => ['Artículo', 'Referencia opcional', 'Nombre opcional'],
    ];

    /**
     * @param object $db fs_db2 o compatible
     * @return array<string, list<list<mixed>>> hoja => filas con cabecera; [] si el configurador no existe
     */
    public static function hojas(object $db, int $idConfigurador): array
    {
        $cfg = self::rows($db, 'SELECT id, codigo, nombre, descripcion, codigo_externo FROM catalogo_configuradores WHERE id = ' . $idConfigurador . ';')[0] ?? null;
        if ($cfg === null) {
            return [];
        }
        $codigo = (string) $cfg['codigo'];
        $hojas = [];
        foreach (self::CABECERAS as $hoja => $cabecera) {
            $hojas[$hoja] = [$cabecera];
        }
        $hojas['Configuradores'][] = [$codigo, self::texto($cfg['nombre']), self::texto($cfg['descripcion'] ?? ''), (string) ($cfg['codigo_externo'] ?? '')];

        $idsGrupo = [];
        foreach (self::rows($db, 'SELECT cg.id_configurador, cg.id_grupo, cg.obligatorio, cg.orden, cg.cantidad_min, cg.cantidad_max,'
            . ' g.codigo, g.nombre, g.exclusivo, g.codigo_externo, g.codigo_externo_cantidad'
            . ' FROM catalogo_configurador_grupos cg INNER JOIN catalogo_opcional_grupos g ON g.id = cg.id_grupo'
            . ' WHERE cg.id_configurador = ' . $idConfigurador . ' ORDER BY cg.orden ASC, g.codigo ASC;') as $g) {
            $idsGrupo[] = (int) $g['id_grupo'];
            $hojas['Grupos'][] = [
                $codigo, (string) $g['codigo'], self::texto($g['nombre']), self::siNo($g['exclusivo'] ?? true), self::siNo($g['obligatorio'] ?? false),
                (int) ($g['orden'] ?? 0), self::entero($g['cantidad_min'] ?? null), self::entero($g['cantidad_max'] ?? null),
                (string) ($g['codigo_externo'] ?? ''), (string) ($g['codigo_externo_cantidad'] ?? ''),
            ];
        }

        if ($idsGrupo !== []) {
            $ids = implode(',', $idsGrupo);
            $equivalencias = [];
            foreach (self::rows($db, 'SELECT id_grupo, id_opcional, caracteristica, valor FROM catalogo_opcional_grupo_equivalencias'
                . ' WHERE id_grupo IN (' . $ids . ') ORDER BY id_grupo ASC, id_opcional ASC, orden ASC, id ASC;') as $e) {
                $equivalencias[(int) $e['id_grupo']][(int) $e['id_opcional']][] = ['caracteristica' => (string) $e['caracteristica'], 'valor' => (string) $e['valor']];
            }
            // Sin referencia (REF-04) lo identifica su código; el estado de la importación hace lo mismo.
            foreach (self::rows($db, 'SELECT r.id_grupo, r.id_opcional, r.codigo_externo, COALESCE(o.referencia, o.codigo) AS referencia, o.nombre, g.codigo AS grupo'
                . ' FROM catalogo_opcional_grupo_rel r INNER JOIN catalogo_opcionales o ON o.id = r.id_opcional'
                . ' INNER JOIN catalogo_opcional_grupos g ON g.id = r.id_grupo'
                . ' WHERE r.id_grupo IN (' . $ids . ') ORDER BY g.codigo ASC, COALESCE(o.referencia, o.codigo) ASC;') as $v) {
                $hojas['Valores'][] = [
                    (string) $v['grupo'], (string) $v['referencia'], self::texto($v['nombre'] ?? ''), (string) ($v['codigo_externo'] ?? ''),
                    catalogo_opcional_grupo_equivalencia::formatear($equivalencias[(int) $v['id_grupo']][(int) $v['id_opcional']] ?? []),
                ];
            }
        }

        foreach (self::rows($db, 'SELECT referencia FROM catalogo_articulo_configurador WHERE id_configurador = ' . $idConfigurador
            . ' ORDER BY referencia ASC;') as $a) {
            $hojas['Articulos'][] = [$codigo, (string) $a['referencia']];
        }
        foreach (self::rows($db, 'SELECT ao.referencia AS articulo, COALESCE(o.referencia, o.codigo) AS referencia, o.nombre FROM catalogo_articulo_opcional ao'
            . ' INNER JOIN catalogo_opcionales o ON o.id = ao.id_opcional'
            . ' INNER JOIN catalogo_articulo_configurador ac ON ac.referencia = ao.referencia'
            . ' WHERE ac.id_configurador = ' . $idConfigurador
            . ' ORDER BY ao.referencia ASC, COALESCE(o.referencia, o.codigo) ASC;') as $o) {
            $hojas['Opcionales de articulos'][] = [(string) $o['articulo'], (string) $o['referencia'], self::texto($o['nombre'] ?? '')];
        }

        return $hojas;
    }

    /**
     * Configuradores que merece la pena exportar en lote: los que ya tienen
     * grupos o algún artículo con opcionales sueltos. Los demás no tienen nada
     * que reorganizar y solo darían paquetes vacíos.
     *
     * @param object $db fs_db2 o compatible
     * @return array{incluidos: list<array{id:int, codigo:string}>, omitidos: list<string>}
     */
    public static function paraLote(object $db): array
    {
        $con = [];
        foreach (self::rows($db, 'SELECT DISTINCT ac.id_configurador FROM catalogo_articulo_configurador ac'
            . ' INNER JOIN catalogo_articulo_opcional ao ON ao.referencia = ac.referencia'
            . ' UNION SELECT DISTINCT id_configurador FROM catalogo_configurador_grupos;') as $r) {
            $con[(int) $r['id_configurador']] = true;
        }
        $lote = ['incluidos' => [], 'omitidos' => []];
        foreach (self::rows($db, 'SELECT id, codigo FROM catalogo_configuradores ORDER BY codigo ASC;') as $c) {
            if (isset($con[(int) $c['id']])) {
                $lote['incluidos'][] = ['id' => (int) $c['id'], 'codigo' => (string) $c['codigo']];
            } else {
                $lote['omitidos'][] = (string) $c['codigo'];
            }
        }

        return $lote;
    }

    /** Nombre del fichero de un paquete: configurador_<codigo>.xlsx, sin caracteres raros. */
    public static function nombreFichero(string $codigo): string
    {
        return 'configurador_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $codigo) . '.xlsx';
    }

    /**
     * Escribe en `$ruta` un ZIP con un paquete por configurador de paraLote()
     * y un omitidos.txt con los que se dejan fuera. Solo lee la base de datos.
     *
     * @param object $db fs_db2 o compatible
     * @return array{incluidos: list<array{id:int, codigo:string}>, omitidos: list<string>}
     */
    public static function zip(object $db, string $ruta): array
    {
        $lote = self::paraLote($db);
        $zip = new \ZipArchive();
        if ($zip->open($ruta, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('No se pudo crear el ZIP.');
        }
        $temporales = [];
        try {
            foreach ($lote['incluidos'] as $c) {
                $hojas = self::hojas($db, $c['id']);
                if ($hojas === []) {
                    continue;
                }
                $tmp = tempnam(sys_get_temp_dir(), 'cfgpaq');
                if ($tmp === false) {
                    throw new \RuntimeException('No se pudo crear un fichero temporal.');
                }
                $temporales[] = $tmp;
                (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx(self::libro($hojas)))->save($tmp);
                $zip->addFile($tmp, self::nombreFichero($c['codigo']));
            }
            if ($lote['omitidos'] !== []) {
                $zip->addFromString('omitidos.txt', "Configuradores sin grupos ni artículos con opcionales (no se exportan):\r\n"
                    . implode("\r\n", $lote['omitidos']) . "\r\n");
            }
            if (!$zip->close()) {
                throw new \RuntimeException('No se pudo escribir el ZIP.');
            }
        } finally {
            foreach ($temporales as $tmp) {
                @unlink($tmp);
            }
        }

        return $lote;
    }

    /** @param array<string, list<list<mixed>>> $hojas */
    public static function libro(array $hojas): Spreadsheet
    {
        $libro = new Spreadsheet();
        $libro->removeSheetByIndex(0);
        foreach ($hojas as $nombre => $filas) {
            $hoja = $libro->createSheet();
            $hoja->setTitle($nombre);
            // Todo como texto: referencias como "0010" o "02" no deben perder ceros.
            foreach ($filas as $i => $fila) {
                foreach (array_values($fila) as $j => $valor) {
                    if ($valor !== null && $valor !== '') {
                        $hoja->setCellValueExplicit([$j + 1, $i + 1], (string) $valor, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    }
                }
            }
            $hoja->getStyle([1, 1, count($filas[0] ?? []), 1])->getFont()->setBold(true);
            $hoja->freezePane('A2');
            foreach (range(1, max(1, count($filas[0] ?? []))) as $col) {
                $hoja->getColumnDimensionByColumn($col)->setAutoSize(true);
            }
        }
        $libro->setActiveSheetIndex(0);

        return $libro;
    }

    /** @return list<array<string, mixed>> */
    private static function rows(object $db, string $sql): array
    {
        $data = $db->select($sql);

        return is_array($data) ? $data : [];
    }

    /** Los modelos guardan nombres escapados; el fichero los lleva tal cual. */
    private static function texto(mixed $v): string
    {
        return html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function siNo(mixed $v): string
    {
        return in_array(strtolower(trim((string) $v)), ['1', 't', 'true', 'yes', 'on'], true) || $v === true ? 'Sí' : 'No';
    }

    private static function entero(mixed $v): ?int
    {
        return $v === null || $v === '' ? null : (int) $v;
    }
}
