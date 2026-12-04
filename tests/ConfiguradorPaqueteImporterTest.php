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

use FSFramework\Plugins\catalogo_core\Services\ConfiguradorPaqueteEstado;
use FSFramework\Plugins\catalogo_core\Services\ConfiguradorPaqueteImporter;
use FSFramework\Plugins\catalogo_core\Services\ConfiguradorPaqueteWriter;
use PHPUnit\Framework\TestCase;

/** Base de datos falsa: responde a cada consulta por la tabla del FROM y anota las escrituras. */
final class PaqueteFakeDb
{
    /** @var list<string> */
    public array $selects = [];
    /** @var list<string> */
    public array $writes = [];

    /** @param array<string, list<array<string, mixed>>> $tablas */
    public function __construct(public array $tablas = [])
    {
    }

    public function var2str($v): string
    {
        return $v === null ? 'NULL' : "'" . addslashes((string) $v) . "'";
    }

    public function select($sql, $params = [])
    {
        $this->selects[] = (string) $sql;
        // La tabla es la del FROM principal, no la de las subconsultas de recuento.
        $principal = (string) preg_replace('/\(SELECT COUNT\(\*\) FROM [^)]*\)/', '', (string) $sql);
        if (preg_match('/FROM (\w+)/', $principal, $m)) {
            return ($this->tablas[$m[1]] ?? []) ?: false;
        }

        return false;
    }

    public function exec($sql, $transaction = null, $params = [], $batch = false)
    {
        $this->writes[] = (string) $sql;

        return true;
    }
}

final class PaqueteFakeWriter extends ConfiguradorPaqueteWriter
{
    /** @var list<string> */
    public array $aplicadas = [];

    public function __construct()
    {
    }

    public function aplicar(array $acciones, array $estado): array
    {
        foreach ($acciones as $a) {
            $this->aplicadas[] = $a['tipo'];
        }

        return [['hoja' => 'Grupos', 'fila' => 2, 'elemento' => 'X', 'tipo' => 'error', 'en_fsframework' => '', 'en_fichero' => '', 'motivo' => 'falló']];
    }
}

/** CFG-29/30: estado actual, simulación, importación y log. */
final class ConfiguradorPaqueteImporterTest extends TestCase
{
    private function paquete(): array
    {
        return [
            'configuradores' => [['fila' => 2, 'codigo' => 'ABT', 'nombre' => 'Abatidores', 'descripcion' => '', 'codigo_externo' => 'ABT']],
            'grupos' => [['fila' => 2, 'configurador' => 'ABT', 'grupo' => 'TENSION', 'nombre' => 'Tensión', 'exclusivo' => true,
                'obligatorio' => false, 'orden' => 1, 'minimo' => null, 'maximo' => null, 'codigo_externo' => 'E_TENSION', 'codigo_externo_cantidad' => '']],
            'valores' => [['fila' => 2, 'grupo' => 'TENSION', 'referencia' => '380V', 'codigo_externo' => '', 'equivalencias' => 'E_TENSI=380']],
            'articulos' => [['fila' => 2, 'configurador' => 'ABT', 'referencia' => 'ABT101L']],
        ];
    }

    /** Lo que hay en la base de datos tras una importación de paquete(). */
    private function tablasImportadas(): array
    {
        return [
            'catalogo_configuradores' => [['id' => 1, 'codigo' => 'ABT', 'nombre' => 'Abatidores', 'descripcion' => null, 'codigo_externo' => 'ABT']],
            'catalogo_configurador_grupos' => [['id_configurador' => 1, 'codigo' => 'TENSION', 'obligatorio' => '0', 'orden' => 1, 'cantidad_min' => null, 'cantidad_max' => null]],
            'catalogo_opcional_grupos' => [['id' => 7, 'codigo' => 'TENSION', 'nombre' => 'Tensión', 'exclusivo' => '1',
                'cantidad_min' => null, 'cantidad_max' => null, 'codigo_externo' => 'E_TENSION', 'codigo_externo_cantidad' => null]],
            'catalogo_opcionales' => [['id' => 42, 'referencia' => '380V']],
            'catalogo_opcional_grupo_rel' => [['id_grupo' => 7, 'id_opcional' => 42, 'codigo_externo' => null, 'referencia' => '380V']],
            'catalogo_opcional_grupo_equivalencias' => [['id_grupo' => 7, 'id_opcional' => 42, 'caracteristica' => 'E_TENSI', 'valor' => '380']],
            'articulos' => [['referencia' => 'ABT101L', 'configurador' => 'ABT']],
            'catalogo_articulo_configurador' => [['referencia' => 'ABT101L', 'id_configurador' => 1]],
        ];
    }

    public function test_state_is_read_with_a_fixed_number_of_queries(): void
    {
        $db = new PaqueteFakeDb($this->tablasImportadas());
        $estado = ConfiguradorPaqueteEstado::cargar($db, $this->paquete());

        $this->assertSame(1, $estado['configuradores']['ABT']['id']);
        $this->assertTrue($estado['grupos']['TENSION']['exclusivo']);
        $this->assertFalse($estado['configurador_grupos']['ABT']['TENSION']['obligatorio']);
        $this->assertSame(42, $estado['opcionales']['380V']['id']);
        $this->assertSame([['caracteristica' => 'E_TENSI', 'valor' => '380']], $estado['valores']['TENSION']['380V']['equivalencias']);
        $this->assertSame('ABT', $estado['articulos']['ABT101L']['configurador']);
        $this->assertSame(['ABT101L'], $estado['configurador_articulos']['ABT']);
        $this->assertCount(8, $db->selects);

        $big = $this->paquete();
        for ($i = 0; $i < 50; $i++) {
            $big['valores'][] = ['fila' => 3 + $i, 'grupo' => 'TENSION', 'referencia' => 'R' . $i, 'codigo_externo' => '', 'equivalencias' => ''];
            $big['articulos'][] = ['fila' => 3 + $i, 'configurador' => 'ABT', 'referencia' => 'A' . $i];
        }
        $db2 = new PaqueteFakeDb($this->tablasImportadas());
        ConfiguradorPaqueteEstado::cargar($db2, $big);
        $this->assertCount(8, $db2->selects);
        $this->assertSame([], $db->writes);
    }

    public function test_reimport_of_the_imported_state_has_no_changes(): void
    {
        $r = (new ConfiguradorPaqueteImporter(new PaqueteFakeDb($this->tablasImportadas())))->simular($this->paquete());

        $this->assertSame([], $r['acciones']);
        $this->assertSame(0, $r['resumen']['diferencias'] + $r['resumen']['rechazados']);
    }

    public function test_simulating_never_writes(): void
    {
        $db = new PaqueteFakeDb(['catalogo_opcionales' => [['id' => 42, 'referencia' => '380V']], 'articulos' => [['referencia' => 'ABT101L', 'configurador' => null]]]);
        $writer = new PaqueteFakeWriter();

        $r = (new ConfiguradorPaqueteImporter($db, $writer))->simular($this->paquete());

        $this->assertFalse($r['aplicado']);
        $this->assertSame(['crear_configurador', 'crear_grupo', 'enlazar_grupo', 'anadir_valor', 'asignar_articulo'], array_column($r['acciones'], 'tipo'));
        $this->assertSame([], $db->writes);
        $this->assertSame([], $writer->aplicadas);
    }

    public function test_importing_applies_the_plan_and_logs_failures(): void
    {
        $db = new PaqueteFakeDb(['catalogo_opcionales' => [['id' => 42, 'referencia' => '380V']], 'articulos' => [['referencia' => 'ABT101L', 'configurador' => null]]]);
        $writer = new PaqueteFakeWriter();

        $r = (new ConfiguradorPaqueteImporter($db, $writer))->importar($this->paquete());

        $this->assertTrue($r['aplicado']);
        $this->assertSame(['crear_configurador', 'crear_grupo', 'enlazar_grupo', 'anadir_valor', 'asignar_articulo'], $writer->aplicadas);
        $this->assertSame(1, $r['resumen']['errores']);
        $this->assertSame('error', end($r['log'])['tipo']);
    }

    /** Varios paquetes: resúmenes sumados, log con su fichero y resumen por fichero; el CSV añade la columna Fichero. */
    public function test_combines_several_packages(): void
    {
        $a = ['acciones' => [], 'aplicado' => false, 'resumen' => ['creados' => 2, 'rechazados' => 1],
            'log' => [['hoja' => 'Valores', 'fila' => 3, 'elemento' => 'X', 'tipo' => 'rechazado', 'motivo' => 'No existe']]];
        $b = ['acciones' => [], 'aplicado' => false, 'resumen' => ['creados' => 1, 'anadidos' => 4], 'log' => []];

        $r = ConfiguradorPaqueteImporter::combinar(['configurador_ABT.xlsx' => $a, 'configurador_MR.xlsx' => $b]);

        $this->assertSame(['creados' => 3, 'rechazados' => 1, 'anadidos' => 4], $r['resumen']);
        $this->assertSame('configurador_ABT.xlsx', $r['log'][0]['fichero']);
        $this->assertSame(['configurador_ABT.xlsx', 'configurador_MR.xlsx'], array_column($r['ficheros'], 'fichero'));
        $this->assertFalse($r['aplicado']);

        $csv = ConfiguradorPaqueteImporter::csv($r['log']);
        $this->assertStringStartsWith("\xEF\xBB\xBF" . 'Fichero;Hoja;Fila', $csv);
        $this->assertStringContainsString('configurador_ABT.xlsx;Valores;3;X;rechazado', $csv);
    }

    public function test_log_exports_as_csv(): void
    {
        $csv = ConfiguradorPaqueteImporter::csv([
            ['hoja' => 'Grupos', 'fila' => 2, 'elemento' => 'TENSION · nombre', 'tipo' => 'diferencia', 'en_fsframework' => 'Tensión; red', 'en_fichero' => 'Tensión', 'motivo' => 'No se cambia'],
        ]);

        $this->assertStringStartsWith("\xEF\xBB\xBF" . 'Hoja;Fila;Elemento;Tipo;"En FSFramework";"En fichero";Motivo', $csv);
        $this->assertStringContainsString('Grupos;2;"TENSION · nombre";diferencia;"Tensión; red";Tensión;"No se cambia"', $csv);
    }
}
