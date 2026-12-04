<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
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
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Services\ConfiguradorPaqueteReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;

/** CFG-28: lectura del paquete de configurador. */
final class ConfiguradorPaqueteReaderTest extends TestCase
{
    /** @return array<string, list<list<mixed>>> */
    private function hojas(): array
    {
        return [
            'Configuradores' => [
                ['Código', 'Nombre', 'Descripción', 'Código externo'],
                ['ABT', 'Abatidores', '', 'ABT'],
            ],
            'Grupos' => [
                ['CONFIGURADOR', 'grupo', 'Nombre', 'Exclusivo', 'Obligatorio', 'Orden', 'Mínimo', 'Máximo', 'Código externo', 'Código externo cantidad', 'Texto SAP'],
                ['ABT', 'TENSION', 'Tensión', 'Sí', '', '2', '', '1', 'E_TENSI', '', 'ignorado'],
                [null, null, null, null, null, null, null, null, null, null, null],
            ],
            'Valores' => [
                ['GRUPO', 'referencia opcional', 'Código externo', 'Equivalencias', 'Texto SAP'],
                ['TENSION', ' 380V/3ph/60Hz ', '', 'E_TENSI=380; E_FRECU=02', '380 V'],
            ],
            'Artículos' => [
                ['Configurador', 'Referencia'],
                ['ABT', 'ABT101L'],
                ['ABT', 'ABT51C'],
            ],
        ];
    }

    public function test_reads_every_sheet_with_flexible_headers(): void
    {
        $p = ConfiguradorPaqueteReader::desdeFilas($this->hojas());

        $this->assertSame([['fila' => 2, 'codigo' => 'ABT', 'nombre' => 'Abatidores', 'descripcion' => '', 'codigo_externo' => 'ABT']], $p['configuradores']);
        $this->assertSame([[
            'fila' => 2, 'configurador' => 'ABT', 'grupo' => 'TENSION', 'nombre' => 'Tensión', 'exclusivo' => true,
            'obligatorio' => false, 'orden' => 2, 'minimo' => null, 'maximo' => 1,
            'codigo_externo' => 'E_TENSI', 'codigo_externo_cantidad' => '',
        ]], $p['grupos']);
        $this->assertSame([[
            'fila' => 2, 'grupo' => 'TENSION', 'referencia' => '380V/3ph/60Hz', 'codigo_externo' => '', 'equivalencias' => 'E_TENSI=380; E_FRECU=02',
        ]], $p['valores']);
        $this->assertSame(['ABT101L', 'ABT51C'], array_column($p['articulos'], 'referencia'));
        $this->assertSame([2, 3], array_column($p['articulos'], 'fila'));
    }

    public function test_missing_optional_sheets_are_empty(): void
    {
        $p = ConfiguradorPaqueteReader::desdeFilas(['configuradores' => $this->hojas()['Configuradores']]);

        $this->assertSame([], $p['grupos']);
        $this->assertSame([], $p['valores']);
        $this->assertSame([], $p['articulos']);
    }

    public function test_absent_column_leaves_exclusive_undecided(): void
    {
        $hojas = $this->hojas();
        $hojas['Grupos'] = [['Configurador', 'Grupo', 'Nombre'], ['ABT', 'G1', 'Uno']];

        $p = ConfiguradorPaqueteReader::desdeFilas($hojas);

        $this->assertNull($p['grupos'][0]['exclusivo']);
        $this->assertNull($p['grupos'][0]['obligatorio']);
        $this->assertNull($p['grupos'][0]['orden']);
    }

    public function test_workbook_without_configuradores_sheet_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ConfiguradorPaqueteReader::desdeFilas(['Valores' => $this->hojas()['Valores']]);
    }

    public function test_reads_an_xlsx_file(): void
    {
        $libro = new Spreadsheet();
        $libro->removeSheetByIndex(0);
        foreach ($this->hojas() as $nombre => $filas) {
            $hoja = $libro->createSheet();
            $hoja->setTitle($nombre);
            $hoja->fromArray($filas, null, 'A1', true);
        }
        $ruta = tempnam(sys_get_temp_dir(), 'paq') . '.xlsx';
        (new Xlsx($libro))->save($ruta);

        try {
            $p = ConfiguradorPaqueteReader::desdeFichero($ruta);
        } finally {
            @unlink($ruta);
        }

        $this->assertSame('ABT', $p['configuradores'][0]['codigo']);
        $this->assertSame(2, $p['grupos'][0]['orden']);
        $this->assertCount(2, $p['articulos']);
    }
}
