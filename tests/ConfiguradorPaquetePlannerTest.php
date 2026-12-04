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

use FSFramework\Plugins\catalogo_core\Services\ConfiguradorPaquetePlanner;
use PHPUnit\Framework\TestCase;

/** CFG-29: el import solo añade; diferencias, rechazos y lo que sobra van al log. */
final class ConfiguradorPaquetePlannerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once FS_FOLDER . '/base/fs_model.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo_equivalencia.php';
    }

    /** Paquete ABT: grupo TENSION con dos valores y dos artículos. */
    private function paquete(): array
    {
        return [
            'configuradores' => [['fila' => 2, 'codigo' => 'ABT', 'nombre' => 'Abatidores', 'descripcion' => '', 'codigo_externo' => 'ABT']],
            'grupos' => [[
                'fila' => 2, 'configurador' => 'ABT', 'grupo' => 'TENSION', 'nombre' => 'Tensión', 'exclusivo' => true,
                'obligatorio' => true, 'orden' => 1, 'minimo' => null, 'maximo' => null,
                'codigo_externo' => 'E_TENSION', 'codigo_externo_cantidad' => '',
            ]],
            'valores' => [
                ['fila' => 2, 'grupo' => 'TENSION', 'referencia' => '380V/3ph/60Hz', 'codigo_externo' => '', 'equivalencias' => 'E_TENSI=380; E_FRECU=02'],
                ['fila' => 3, 'grupo' => 'TENSION', 'referencia' => '220V/1ph/50Hz', 'codigo_externo' => '220', 'equivalencias' => ''],
            ],
            'articulos' => [
                ['fila' => 2, 'configurador' => 'ABT', 'referencia' => 'ABT101L'],
                ['fila' => 3, 'configurador' => 'ABT', 'referencia' => 'ABT51C'],
            ],
        ];
    }

    /** Base de datos sin configuradores; existen los opcionales y los artículos. */
    private function estadoVacio(): array
    {
        return [
            'configuradores' => [],
            'grupos' => [],
            'configurador_grupos' => [],
            'opcionales' => ['380V/3PH/60HZ' => ['id' => 42, 'referencia' => '380V/3ph/60Hz'], '220V/1PH/50HZ' => ['id' => 43, 'referencia' => '220V/1ph/50Hz']],
            'valores' => [],
            'articulos' => ['ABT101L' => ['referencia' => 'ABT101L', 'configurador' => ''], 'ABT51C' => ['referencia' => 'ABT51C', 'configurador' => '']],
            'configurador_articulos' => [],
        ];
    }

    /** El estado tal y como queda tras importar paquete() sobre estadoVacio(). */
    private function estadoImportado(): array
    {
        $e = $this->estadoVacio();
        $e['configuradores']['ABT'] = ['id' => 1, 'codigo' => 'ABT', 'nombre' => 'Abatidores', 'descripcion' => '', 'codigo_externo' => 'ABT'];
        $e['grupos']['TENSION'] = ['id' => 7, 'codigo' => 'TENSION', 'nombre' => 'Tensión', 'exclusivo' => true,
            'cantidad_min' => null, 'cantidad_max' => null, 'codigo_externo' => 'E_TENSION', 'codigo_externo_cantidad' => ''];
        $e['configurador_grupos']['ABT']['TENSION'] = ['obligatorio' => true, 'orden' => 1, 'cantidad_min' => null, 'cantidad_max' => null];
        $e['valores']['TENSION'] = [
            '380V/3PH/60HZ' => ['id_opcional' => 42, 'referencia' => '380V/3ph/60Hz', 'codigo_externo' => '',
                'equivalencias' => [['caracteristica' => 'E_TENSI', 'valor' => '380'], ['caracteristica' => 'E_FRECU', 'valor' => '02']]],
            '220V/1PH/50HZ' => ['id_opcional' => 43, 'referencia' => '220V/1ph/50Hz', 'codigo_externo' => '220', 'equivalencias' => []],
        ];
        $e['articulos']['ABT101L']['configurador'] = 'ABT';
        $e['articulos']['ABT51C']['configurador'] = 'ABT';
        $e['configurador_articulos']['ABT'] = ['ABT101L', 'ABT51C'];

        return $e;
    }

    /** @return list<string> */
    private function tipos(array $plan): array
    {
        return array_column($plan['acciones'], 'tipo');
    }

    /** @return list<array<string, mixed>> */
    private function log(array $plan, string $tipo): array
    {
        return array_values(array_filter($plan['log'], static fn (array $l): bool => $l['tipo'] === $tipo));
    }

    public function test_first_load_creates_everything(): void
    {
        $plan = ConfiguradorPaquetePlanner::planificar($this->paquete(), $this->estadoVacio());

        $this->assertSame(
            ['crear_configurador', 'crear_grupo', 'enlazar_grupo', 'anadir_valor', 'anadir_valor', 'asignar_articulo', 'asignar_articulo'],
            $this->tipos($plan)
        );
        $this->assertSame(['E_TENSI' => '380', 'E_FRECU' => '02'], array_column($plan['acciones'][3]['equivalencias'], 'valor', 'caracteristica'));
        $this->assertSame(42, $plan['acciones'][3]['id_opcional']);
        $this->assertSame(0, $plan['resumen']['rechazados']);
        $this->assertSame(0, $plan['resumen']['diferencias']);
        $this->assertSame(2, $plan['resumen']['creados']);
        $this->assertSame(5, $plan['resumen']['anadidos']);
    }

    public function test_reimporting_the_same_file_changes_nothing(): void
    {
        $plan = ConfiguradorPaquetePlanner::planificar($this->paquete(), $this->estadoImportado());

        $this->assertSame([], $plan['acciones']);
        $this->assertSame([], $plan['log']);
        $this->assertSame(7, $plan['resumen']['sin_cambios']);
    }

    public function test_second_load_does_not_overwrite_a_renamed_group(): void
    {
        $estado = $this->estadoImportado();
        $estado['grupos']['TENSION']['nombre'] = 'Tensión de red';

        $plan = ConfiguradorPaquetePlanner::planificar($this->paquete(), $estado);

        $this->assertSame([], $plan['acciones']);
        $diferencias = $this->log($plan, 'diferencia');
        $this->assertCount(1, $diferencias);
        $this->assertSame(['hoja' => 'Grupos', 'fila' => 2, 'elemento' => 'TENSION · nombre', 'tipo' => 'diferencia',
            'en_fsframework' => 'Tensión de red', 'en_fichero' => 'Tensión', 'motivo' => 'No se cambia: revisa cuál es el bueno.'], $diferencias[0]);
    }

    public function test_missing_option_is_rejected_and_never_created(): void
    {
        $estado = $this->estadoVacio();
        unset($estado['opcionales']['220V/1PH/50HZ']);

        $plan = ConfiguradorPaquetePlanner::planificar($this->paquete(), $estado);

        $this->assertNotContains('crear_opcional', $this->tipos($plan));
        $rechazos = $this->log($plan, 'rechazado');
        $this->assertCount(1, $rechazos);
        $this->assertSame('Valores', $rechazos[0]['hoja']);
        $this->assertSame(3, $rechazos[0]['fila']);
        $this->assertStringStartsWith('opcional_inexistente', $rechazos[0]['motivo']);
    }

    public function test_rows_pointing_to_unknown_parents_are_rejected(): void
    {
        $paquete = $this->paquete();
        $paquete['grupos'][0]['configurador'] = 'OTRO';
        $paquete['articulos'][1]['configurador'] = 'OTRO';
        $paquete['articulos'][0]['referencia'] = 'NOEXISTE';

        $plan = ConfiguradorPaquetePlanner::planificar($paquete, $this->estadoVacio());

        $motivos = array_map(static fn (array $l): string => explode(':', $l['motivo'])[0], $this->log($plan, 'rechazado'));
        $this->assertSame(['configurador_inexistente', 'grupo_inexistente', 'grupo_inexistente', 'articulo_inexistente', 'configurador_inexistente'], $motivos);
        $this->assertSame(['crear_configurador'], $this->tipos($plan));
    }

    public function test_article_with_another_configurator_is_not_reassigned(): void
    {
        $estado = $this->estadoVacio();
        $estado['articulos']['ABT51C']['configurador'] = 'VIEJO';

        $plan = ConfiguradorPaquetePlanner::planificar($this->paquete(), $estado);

        $this->assertSame(['ABT101L'], array_column(array_filter($plan['acciones'], static fn ($a) => $a['tipo'] === 'asignar_articulo'), 'referencia'));
        $d = $this->log($plan, 'diferencia');
        $this->assertSame(['ABT51C · configurador', 'VIEJO', 'ABT'], [$d[0]['elemento'], $d[0]['en_fsframework'], $d[0]['en_fichero']]);
    }

    public function test_empty_fields_of_an_existing_value_are_filled_and_different_ones_logged(): void
    {
        $estado = $this->estadoImportado();
        $estado['valores']['TENSION']['380V/3PH/60HZ']['equivalencias'] = [];
        $estado['valores']['TENSION']['220V/1PH/50HZ']['codigo_externo'] = '230';

        $plan = ConfiguradorPaquetePlanner::planificar($this->paquete(), $estado);

        $this->assertSame(['completar_valor'], $this->tipos($plan));
        $this->assertSame(42, $plan['acciones'][0]['id_opcional']);
        $this->assertNull($plan['acciones'][0]['codigo_externo'], 'only the empty field is completed');
        $this->assertCount(2, $plan['acciones'][0]['equivalencias']);
        $d = $this->log($plan, 'diferencia');
        $this->assertSame(['220V/1ph/50Hz · código externo', '230', '220'], [$d[0]['elemento'], $d[0]['en_fsframework'], $d[0]['en_fichero']]);
    }

    public function test_invalid_rows_are_rejected(): void
    {
        $paquete = $this->paquete();
        $paquete['valores'][0]['equivalencias'] = 'E_TENSI=380; E_TENSI=400';
        $paquete['valores'][] = ['fila' => 4, 'grupo' => 'TENSION', 'referencia' => '220V/1ph/50Hz', 'codigo_externo' => '', 'equivalencias' => ''];
        $paquete['valores'][] = ['fila' => 5, 'grupo' => 'TENSION', 'referencia' => '', 'codigo_externo' => '', 'equivalencias' => ''];
        $paquete['configuradores'][] = ['fila' => 3, 'codigo' => '', 'nombre' => 'Sin código', 'descripcion' => '', 'codigo_externo' => ''];

        $plan = ConfiguradorPaquetePlanner::planificar($paquete, $this->estadoVacio());

        $motivos = array_map(static fn (array $l): string => $l['hoja'] . ':' . $l['fila'] . ':' . explode(':', $l['motivo'])[0], $this->log($plan, 'rechazado'));
        $this->assertSame([
            'Configuradores:3:codigo_ausente',
            'Valores:2:equivalencias_no_validas',
            'Valores:4:duplicado_en_fichero',
            'Valores:5:referencia_ausente',
        ], $motivos);
    }

    public function test_codes_resolve_by_external_code_when_the_code_is_empty(): void
    {
        $paquete = $this->paquete();
        $paquete['configuradores'][0]['codigo'] = '';
        $paquete['grupos'][0]['configurador'] = 'ABT';
        $paquete['grupos'][0]['grupo'] = '';
        $paquete['valores'][0]['grupo'] = 'E_TENSION';
        $paquete['valores'][1]['grupo'] = 'E_TENSION';
        $estado = $this->estadoImportado();
        $estado['configuradores']['ABATIDOR'] = $estado['configuradores']['ABT'] + ['codigo' => 'ABATIDOR'];
        $estado['configuradores']['ABATIDOR']['codigo'] = 'ABATIDOR';
        unset($estado['configuradores']['ABT']);
        $estado['configurador_grupos'] = ['ABATIDOR' => $estado['configurador_grupos']['ABT']];
        $estado['configurador_articulos'] = ['ABATIDOR' => ['ABT101L', 'ABT51C']];
        $estado['articulos']['ABT101L']['configurador'] = 'ABATIDOR';
        $estado['articulos']['ABT51C']['configurador'] = 'ABATIDOR';

        $plan = ConfiguradorPaquetePlanner::planificar($paquete, $estado);

        $this->assertSame([], $plan['acciones']);
        $this->assertSame([], $plan['log'], 'ABT is the external code of ABATIDOR and E_TENSION the one of TENSION');
    }

    public function test_what_is_only_in_fsframework_is_logged_never_deleted(): void
    {
        $estado = $this->estadoImportado();
        $estado['configurador_grupos']['ABT']['PUERTAS'] = ['obligatorio' => false, 'orden' => 2, 'cantidad_min' => null, 'cantidad_max' => null];
        $estado['valores']['TENSION']['440V'] = ['id_opcional' => 44, 'referencia' => '440V', 'codigo_externo' => '', 'equivalencias' => []];
        $estado['configurador_articulos']['ABT'][] = 'ABT71L';

        $plan = ConfiguradorPaquetePlanner::planificar($this->paquete(), $estado);

        $this->assertSame([], $plan['acciones']);
        $this->assertSame(
            ['Grupos:ABT · PUERTAS', 'Valores:TENSION · 440V', 'Articulos:ABT · ABT71L'],
            array_map(static fn (array $l): string => $l['hoja'] . ':' . $l['elemento'], $this->log($plan, 'solo_en_fsframework'))
        );
    }

    /** OPG-11: a loose optional used by articles can be grouped; those articles keep it loose. */
    public function test_a_loose_option_used_by_articles_is_grouped_too(): void
    {
        $estado = $this->estadoVacio();
        $estado['opcionales']['380V/3PH/60HZ'] += ['grupos' => 0, 'articulos_directos' => 395];

        $plan = ConfiguradorPaquetePlanner::planificar($this->paquete(), $estado);

        $this->assertSame([], $this->log($plan, 'rechazado'));
        $this->assertContains(
            (int) $estado['opcionales']['380V/3PH/60HZ']['id'],
            array_column(array_filter($plan['acciones'], static fn ($a) => $a['tipo'] === 'anadir_valor'), 'id_opcional')
        );
    }
}
