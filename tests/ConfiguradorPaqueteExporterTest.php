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

use FSFramework\Plugins\catalogo_core\Services\ConfiguradorPaqueteExporter;
use FSFramework\Plugins\catalogo_core\Services\ConfiguradorPaqueteImporter;
use FSFramework\Plugins\catalogo_core\Services\ConfiguradorPaqueteReader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ConfiguradorPaqueteImporterTest.php';

/** CFG-31: exportar un configurador e importarlo de vuelta no cambia nada. */
final class ConfiguradorPaqueteExporterTest extends TestCase
{
    /** Configurador ABT con el grupo TENSION (dos valores, uno con equivalencias) y un artículo. */
    private function tablas(): array
    {
        return [
            'catalogo_configuradores' => [['id' => 1, 'codigo' => 'ABT', 'nombre' => 'Abatidores &amp; más', 'descripcion' => null, 'codigo_externo' => 'ABT']],
            // La consulta de grupos del configurador trae a la vez los campos del enlace y los del grupo.
            'catalogo_configurador_grupos' => [['id_configurador' => 1, 'id_grupo' => 7, 'obligatorio' => '1', 'orden' => 2,
                'cantidad_min' => null, 'cantidad_max' => 1, 'codigo' => 'TENSION', 'nombre' => 'Tensión', 'exclusivo' => '1',
                'codigo_externo' => 'E_TENSION', 'codigo_externo_cantidad' => null]],
            'catalogo_opcional_grupos' => [['id' => 7, 'codigo' => 'TENSION', 'nombre' => 'Tensión', 'exclusivo' => '1',
                'cantidad_min' => null, 'cantidad_max' => null, 'codigo_externo' => 'E_TENSION', 'codigo_externo_cantidad' => null]],
            'catalogo_opcional_grupo_rel' => [
                ['id_grupo' => 7, 'id_opcional' => 42, 'codigo_externo' => null, 'referencia' => '380V', 'nombre' => '380 V', 'grupo' => 'TENSION'],
                ['id_grupo' => 7, 'id_opcional' => 43, 'codigo_externo' => '220', 'referencia' => '220V', 'nombre' => '220 V', 'grupo' => 'TENSION'],
            ],
            'catalogo_opcional_grupo_equivalencias' => [
                ['id_grupo' => 7, 'id_opcional' => 42, 'caracteristica' => 'E_TENSI', 'valor' => '380'],
                ['id_grupo' => 7, 'id_opcional' => 42, 'caracteristica' => 'E_FRECU', 'valor' => '02'],
            ],
            'catalogo_opcionales' => [['id' => 42, 'referencia' => '380V'], ['id' => 43, 'referencia' => '220V']],
            'catalogo_articulo_configurador' => [['referencia' => 'ABT101L', 'id_configurador' => 1]],
            'articulos' => [['referencia' => 'ABT101L', 'configurador' => 'ABT']],
            // Opcionales asignados a los artículos del configurador (la consulta ya trae los alias).
            'catalogo_articulo_opcional' => [
                ['articulo' => 'ABT101L', 'referencia' => '501X08', 'nombre' => 'Contenedor &amp; tapa'],
                ['articulo' => 'ABT101L', 'referencia' => '380V', 'nombre' => '380 V'],
            ],
        ];
    }

    public function test_exports_every_sheet(): void
    {
        $hojas = ConfiguradorPaqueteExporter::hojas(new PaqueteFakeDb($this->tablas()), 1);

        $this->assertSame(['Configuradores', 'Grupos', 'Valores', 'Articulos', 'Opcionales de articulos'], array_keys($hojas));
        $this->assertSame(['ABT', 'Abatidores & más', '', 'ABT'], $hojas['Configuradores'][1]);
        $this->assertSame(['ABT', 'TENSION', 'Tensión', 'Sí', 'Sí', 2, null, 1, 'E_TENSION', ''], $hojas['Grupos'][1]);
        $this->assertSame(['TENSION', '380V', '380 V', '', 'E_TENSI=380; E_FRECU=02'], $hojas['Valores'][1]);
        $this->assertSame(['TENSION', '220V', '220 V', '220', ''], $hojas['Valores'][2]);
        $this->assertSame([['Configurador', 'Referencia'], ['ABT', 'ABT101L']], $hojas['Articulos']);
    }

    /** CFG-31: hoja informativa con los opcionales de cada artículo; el import la ignora. */
    public function test_exports_the_optionals_of_each_article(): void
    {
        $db = new PaqueteFakeDb($this->tablas());
        $hojas = ConfiguradorPaqueteExporter::hojas($db, 1);

        $this->assertSame([
            ['Artículo', 'Referencia opcional', 'Nombre opcional'],
            ['ABT101L', '501X08', 'Contenedor & tapa'],
            ['ABT101L', '380V', '380 V'],
        ], $hojas['Opcionales de articulos']);
        $consulta = implode("\n", array_filter($db->selects, static fn (string $q) => str_contains($q, 'FROM catalogo_articulo_opcional')));
        $this->assertStringContainsString('catalogo_articulo_configurador', $consulta, 'solo artículos de este configurador');
        $this->assertStringContainsString('id_configurador = 1', $consulta);
    }

    public function test_round_trip_has_no_changes(): void
    {
        $db = new PaqueteFakeDb($this->tablas());
        $paquete = ConfiguradorPaqueteReader::desdeFilas(ConfiguradorPaqueteExporter::hojas($db, 1));

        $r = (new ConfiguradorPaqueteImporter($db))->simular($paquete);

        $this->assertSame([], $r['acciones']);
        $this->assertSame([], $r['log']);
        $this->assertSame(6, $r['resumen']['sin_cambios']);
    }

    public function test_unknown_configurator_exports_nothing(): void
    {
        $this->assertSame([], ConfiguradorPaqueteExporter::hojas(new PaqueteFakeDb([]), 99));
    }

    public function test_workbook_has_the_sheets_in_order(): void
    {
        $libro = ConfiguradorPaqueteExporter::libro(ConfiguradorPaqueteExporter::hojas(new PaqueteFakeDb($this->tablas()), 1));

        $this->assertSame(['Configuradores', 'Grupos', 'Valores', 'Articulos', 'Opcionales de articulos'], $libro->getSheetNames());
        $this->assertSame('Equivalencias', $libro->getSheetByName('Valores')?->getCell('E1')->getValue());
    }

    /** Lote: solo configuradores con grupos o con artículos que tienen opcionales. */
    public function test_batch_keeps_configurators_with_groups_or_article_optionals(): void
    {
        $db = new class () {
            public function select($sql, $params = [])
            {
                return match (true) {
                    str_contains($sql, 'UNION') => [['id_configurador' => 1], ['id_configurador' => 3]],
                    str_contains($sql, 'FROM catalogo_configuradores ORDER BY') => [
                        ['id' => 1, 'codigo' => 'ABT'], ['id' => 2, 'codigo' => 'FHC'], ['id' => 3, 'codigo' => 'MR/US'],
                    ],
                    default => false,
                };
            }
        };

        $lote = ConfiguradorPaqueteExporter::paraLote($db);

        $this->assertSame([['id' => 1, 'codigo' => 'ABT'], ['id' => 3, 'codigo' => 'MR/US']], $lote['incluidos']);
        $this->assertSame(['FHC'], $lote['omitidos']);
        $this->assertSame('configurador_MR_US.xlsx', ConfiguradorPaqueteExporter::nombreFichero('MR/US'));
    }

    /** El ZIP lleva un paquete por configurador, legible por el importador, y la lista de omitidos. */
    public function test_zip_has_one_readable_package_per_configurator(): void
    {
        $tablas = $this->tablas();
        $db = new class ($tablas) {
            private PaqueteFakeDb $base;

            public function __construct(array $tablas)
            {
                $this->base = new PaqueteFakeDb($tablas);
            }

            public function select($sql, $params = [])
            {
                return match (true) {
                    str_contains($sql, 'UNION') => [['id_configurador' => 1]],
                    str_contains($sql, 'FROM catalogo_configuradores ORDER BY') => [['id' => 1, 'codigo' => 'ABT'], ['id' => 2, 'codigo' => 'FHC']],
                    default => $this->base->select($sql, $params),
                };
            }
        };
        $ruta = tempnam(sys_get_temp_dir(), 'cfgtest');
        $dir = sys_get_temp_dir() . '/cfgtest_' . bin2hex(random_bytes(4));
        try {
            ConfiguradorPaqueteExporter::zip($db, $ruta);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($ruta));
            $nombres = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $nombres[] = $zip->getNameIndex($i);
            }
            sort($nombres);
            $this->assertSame(['configurador_ABT.xlsx', 'omitidos.txt'], $nombres);
            $this->assertStringContainsString('FHC', (string) $zip->getFromName('omitidos.txt'));
            mkdir($dir);
            $zip->extractTo($dir, 'configurador_ABT.xlsx');
            $zip->close();

            $paquete = ConfiguradorPaqueteReader::desdeFichero($dir . '/configurador_ABT.xlsx');
            $this->assertSame('ABT', $paquete['configuradores'][0]['codigo']);
        } finally {
            @unlink($ruta);
            @unlink($dir . '/configurador_ABT.xlsx');
            @rmdir($dir);
        }
    }
}
