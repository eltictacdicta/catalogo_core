<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Services\ConfiguradorEvaluador;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorEvaluador.php';

/**
 * Motor puro del configurador (configurador-opcionales CFG-03..CFG-08).
 * Los datos de entrada son arrays a mano: sin BD ni modelos.
 */
final class ConfiguradorEvaluadorTest extends TestCase
{
    private function opc(int $id, string $codigo, float $precio = 0.0, array $extra = []): array
    {
        return $extra + [
            'id' => $id,
            'codigo' => $codigo,
            'nombre' => $codigo,
            'codigo_externo' => null,
            'cantidad_min' => 1,
            'cantidad_max' => 1,
            'precio_unitario' => $precio,
        ];
    }

    private function grupo(int $id, string $codigo, array $opcionales, array $extra = []): array
    {
        return $extra + [
            'id' => $id,
            'codigo' => $codigo,
            'codigo_externo' => null,
            'nombre' => $codigo,
            'exclusivo' => true,
            'obligatorio' => false,
            'opcionales' => $opcionales,
        ];
    }

    private function flujo(array $condiciones, array $acciones, string $scope = 'articulo'): array
    {
        return ['codigo' => 'F', 'prioridad' => 0, 'scope' => $scope, 'condiciones' => $condiciones, 'acciones' => $acciones];
    }

    private function cond(string $tipo, string $codigo, string $op, ?string $valor = null, string $andOr = 'AND'): array
    {
        return ['grupo_and_or' => $andOr, 'sujeto_tipo' => $tipo, 'sujeto_codigo' => $codigo, 'operador' => $op, 'valor' => $valor];
    }

    private function acc(string $accion, string $tipo, string $codigo): array
    {
        return ['accion' => $accion, 'sujeto_tipo' => $tipo, 'sujeto_codigo' => $codigo];
    }

    /** Coche: MOTOR exclusivo (DIESEL, HIBRIDO), EXTRAS no exclusivo (TECHO), suelto ALFOMBRAS. */
    private function datos(array $flujos = [], array $over = []): array
    {
        return $over + [
            'precio_base' => 1000.0,
            'grupos' => [
                $this->grupo(1, 'MOTOR', [$this->opc(10, 'DIESEL', 200.0), $this->opc(11, 'HIBRIDO', 300.0)], ['obligatorio' => true]),
                $this->grupo(2, 'EXTRAS', [$this->opc(20, 'TECHO', 150.0)], ['exclusivo' => false]),
            ],
            'sueltos' => [$this->opc(30, 'ALFOMBRAS', 50.0, ['obligatorio' => false, 'cantidad_max' => 4])],
            'flujos' => $flujos,
        ];
    }

    private function sel(int $grupo, int $opcional, int $cantidad = 1): array
    {
        return ['id_grupo' => $grupo, 'id_opcional' => $opcional, 'cantidad' => $cantidad];
    }

    /** @return list<string> */
    private function codigosError(array $r): array
    {
        return array_column($r['errores'], 'codigo');
    }

    private function nodo(array $r, int $grupo, int $opcional): array
    {
        if ($grupo === 0) {
            foreach ($r['sueltos'] as $s) {
                if ($s['id'] === $opcional) {
                    return $s;
                }
            }
        }
        foreach ($r['grupos'] as $g) {
            if ($g['id'] === $grupo) {
                foreach ($g['opcionales'] as $o) {
                    if ($o['id'] === $opcional) {
                        return $o;
                    }
                }
            }
        }
        $this->fail("nodo $grupo/$opcional no encontrado");
    }

    // ---- CFG-03 estado base ----

    public function test_base_state_comes_from_assignments(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos(), [$this->sel(1, 10)]);

        $this->assertCount(2, $r['grupos']);
        $this->assertTrue($r['grupos'][0]['visible']);
        $this->assertTrue($r['grupos'][0]['obligatorio']);
        $this->assertFalse($r['grupos'][0]['deshabilitado']);
        $diesel = $this->nodo($r, 1, 10);
        $this->assertTrue($diesel['visible']);
        $this->assertFalse($diesel['preseleccionado']);
        $this->assertSame(1, $diesel['cantidad']);
        $this->assertSame(0, $this->nodo($r, 1, 11)['cantidad']);
        $this->assertTrue($r['valido']);
    }

    public function test_group_without_options_is_omitted(): void
    {
        $datos = $this->datos();
        $datos['grupos'][] = $this->grupo(3, 'VACIO', []);
        $r = (new ConfiguradorEvaluador())->evaluar($datos, [$this->sel(1, 10)]);

        $this->assertSame(['MOTOR', 'EXTRAS'], array_column($r['grupos'], 'codigo'));
    }

    public function test_selection_is_normalized(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos(), [
            $this->sel(1, 10), $this->sel(0, 30, 2), $this->sel(0, 30, 1), $this->sel(2, 20, 0),
        ]);

        $this->assertSame(3, $this->nodo($r, 0, 30)['cantidad'], 'duplicates add up');
        $this->assertSame(0, $this->nodo($r, 2, 20)['cantidad'], 'cantidad <= 0 is not selected');
    }

    // ---- CFG-04 flujos ----

    public function test_precondition_hides_a_value(): void
    {
        $flujos = [$this->flujo([$this->cond('grupo', 'MOTOR', 'is', 'DIESEL')], [$this->acc('ocultar', 'opcional', 'TECHO')])];
        $ev = new ConfiguradorEvaluador();

        $this->assertFalse($this->nodo($ev->evaluar($this->datos($flujos), [$this->sel(1, 10)]), 2, 20)['visible']);
        $this->assertTrue($this->nodo($ev->evaluar($this->datos($flujos), [$this->sel(1, 11)]), 2, 20)['visible']);
    }

    public function test_mostrar_is_a_precondition_target_starts_hidden(): void
    {
        $flujos = [$this->flujo([$this->cond('grupo', 'MOTOR', 'is', 'DIESEL')], [$this->acc('mostrar', 'grupo', 'EXTRAS')])];
        $ev = new ConfiguradorEvaluador();

        $this->assertFalse($ev->evaluar($this->datos($flujos), [])['grupos'][1]['visible']);
        $this->assertFalse($ev->evaluar($this->datos($flujos), [$this->sel(1, 11)])['grupos'][1]['visible']);
        $this->assertTrue($ev->evaluar($this->datos($flujos), [$this->sel(1, 10)])['grupos'][1]['visible']);
    }

    public function test_later_flow_wins_article_over_family(): void
    {
        $flujos = [
            $this->flujo([], [$this->acc('ocultar', 'grupo', 'EXTRAS')], 'familia'),
            $this->flujo([], [$this->acc('mostrar', 'grupo', 'EXTRAS')], 'articulo'),
        ];
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos($flujos), [$this->sel(1, 10)]);

        $this->assertTrue($r['grupos'][1]['visible']);
    }

    public function test_hidden_group_hides_its_values_and_is_not_required(): void
    {
        $flujos = [$this->flujo([], [$this->acc('ocultar', 'grupo', 'MOTOR')])];
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos($flujos), []);

        $this->assertFalse($r['grupos'][0]['visible']);
        $this->assertFalse($r['grupos'][0]['obligatorio']);
        $this->assertFalse($this->nodo($r, 1, 10)['visible']);
        $this->assertTrue($r['valido'], 'a hidden mandatory group raises no error');
    }

    public function test_requerir_deshabilitar_and_preseleccionar(): void
    {
        $flujos = [$this->flujo([$this->cond('opcional', 'HIBRIDO', 'isnotempty')], [
            $this->acc('requerir', 'grupo', 'EXTRAS'),
            $this->acc('deshabilitar', 'opcional', 'ALFOMBRAS'),
            $this->acc('preseleccionar', 'opcional', 'TECHO'),
        ])];
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos($flujos), [$this->sel(1, 11)]);

        $this->assertTrue($r['grupos'][1]['obligatorio']);
        $this->assertTrue($this->nodo($r, 0, 30)['deshabilitado']);
        $techo = $this->nodo($r, 2, 20);
        $this->assertTrue($techo['preseleccionado']);
        $this->assertSame(0, $techo['cantidad'], 'preselection is a hint, the selection is unchanged');
        $this->assertSame(['obligatorio_sin_elegir'], $this->codigosError($r));
    }

    public function test_and_or_combination_and_empty_conditions(): void
    {
        $flujo = $this->flujo([
            $this->cond('grupo', 'MOTOR', 'is', 'DIESEL', 'AND'),
            $this->cond('opcional', 'ALFOMBRAS', 'greaterthanequal', '2', 'OR'),
            $this->cond('opcional', 'TECHO', 'isnotempty', null, 'OR'),
        ], [$this->acc('ocultar', 'opcional', 'HIBRIDO')]);
        $ev = new ConfiguradorEvaluador();

        $off = $ev->evaluar($this->datos([$flujo]), [$this->sel(1, 10), $this->sel(0, 30, 1)]);
        $this->assertTrue($this->nodo($off, 1, 11)['visible'], 'AND true but no OR true');
        $on = $ev->evaluar($this->datos([$flujo]), [$this->sel(1, 10), $this->sel(0, 30, 2)]);
        $this->assertFalse($this->nodo($on, 1, 11)['visible']);
    }

    public function test_group_text_operators_and_counts(): void
    {
        $ev = new ConfiguradorEvaluador();
        $check = function (array $cond, array $sel) use ($ev): bool {
            $r = $ev->evaluar($this->datos([$this->flujo([$cond], [$this->acc('deshabilitar', 'opcional', 'ALFOMBRAS')])]), $sel);

            return $this->nodo($r, 0, 30)['deshabilitado'];
        };
        $diesel = [$this->sel(1, 10)];

        $this->assertTrue($check($this->cond('grupo', 'MOTOR', 'startswith', 'DIE'), $diesel));
        $this->assertTrue($check($this->cond('grupo', 'MOTOR', 'endswith', 'SEL'), $diesel));
        $this->assertTrue($check($this->cond('grupo', 'MOTOR', 'isnot', 'HIBRIDO'), $diesel));
        $this->assertFalse($check($this->cond('grupo', 'MOTOR', 'isnot', 'DIESEL'), $diesel));
        $this->assertTrue($check($this->cond('grupo', 'EXTRAS', 'isempty'), $diesel));
        $this->assertTrue($check($this->cond('grupo', 'MOTOR', 'lessthan', '2'), $diesel));
        $this->assertFalse($check($this->cond('grupo', 'NOEXISTE', 'isnotempty'), $diesel), 'unknown subject is empty');
    }

    // ---- CFG-05 consistencia ----

    public function test_mandatory_group_without_value(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos(), []);

        $this->assertSame(['obligatorio_sin_elegir'], $this->codigosError($r));
        $this->assertSame(1, $r['errores'][0]['id_grupo']);
        $this->assertFalse($r['valido']);
    }

    public function test_exclusive_group_with_two_values(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos(), [$this->sel(1, 10), $this->sel(1, 11)]);

        $this->assertSame(['exclusivo_multiple'], $this->codigosError($r));
    }

    public function test_quantity_out_of_range(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos(), [$this->sel(1, 10), $this->sel(0, 30, 5)]);
        $this->assertSame(['cantidad_fuera_de_rango'], $this->codigosError($r));

        $datos = $this->datos();
        $datos['sueltos'][0]['cantidad_min'] = 2;
        $r = (new ConfiguradorEvaluador())->evaluar($datos, [$this->sel(1, 10), $this->sel(0, 30, 1)]);
        $this->assertSame(['cantidad_fuera_de_rango'], $this->codigosError($r));
    }

    public function test_hidden_or_disabled_selection_is_not_available(): void
    {
        $flujos = [$this->flujo([], [$this->acc('ocultar', 'opcional', 'TECHO'), $this->acc('deshabilitar', 'opcional', 'ALFOMBRAS')])];
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos($flujos), [$this->sel(1, 10), $this->sel(2, 20), $this->sel(0, 30)]);

        $this->assertSame(['no_disponible', 'no_disponible'], $this->codigosError($r));
    }

    public function test_unknown_selection(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos(), [$this->sel(1, 10), $this->sel(1, 20), $this->sel(0, 99)]);

        $this->assertSame(['desconocido', 'desconocido'], $this->codigosError($r));
        $this->assertCount(1, $r['lineas'], 'unknown entries are not priced');
    }

    public function test_required_option_must_be_selected(): void
    {
        $datos = $this->datos();
        $datos['sueltos'][0]['obligatorio'] = true;
        $r = (new ConfiguradorEvaluador())->evaluar($datos, [$this->sel(1, 10)]);

        $this->assertSame(['obligatorio_sin_elegir'], $this->codigosError($r));
        $this->assertSame(30, $r['errores'][0]['id_opcional']);
    }

    public function test_empty_selection_without_mandatory_is_valid(): void
    {
        $datos = $this->datos();
        $datos['grupos'][0]['obligatorio'] = false;

        $this->assertTrue((new ConfiguradorEvaluador())->evaluar($datos, [])['valido']);
    }

    // ---- CFG-06 precio ----

    public function test_price_adds_surcharges_times_quantity(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos(), [$this->sel(1, 10), $this->sel(0, 30, 3)]);

        $this->assertSame(1000.0, $r['precio_base']);
        $this->assertSame(1350.0, $r['precio_total']);
        $this->assertSame([200.0, 150.0], array_column($r['lineas'], 'importe'));
    }

    public function test_negative_surcharge_and_rounding(): void
    {
        $datos = $this->datos();
        $datos['sueltos'][0]['precio_unitario'] = -12.345;
        $r = (new ConfiguradorEvaluador())->evaluar($datos, [$this->sel(1, 10), $this->sel(0, 30)]);

        $this->assertSame(-12.35, $r['lineas'][1]['importe']);
        $this->assertSame(1187.65, $r['precio_total'], 'the total is the sum of the rounded lines');
    }

    public function test_option_in_two_groups_is_charged_once_but_gives_two_pairs(): void
    {
        $datos = $this->datos();
        $datos['grupos'][1]['opcionales'][] = $this->opc(10, 'DIESEL', 200.0, ['codigo_externo' => 'D2']);
        $r = (new ConfiguradorEvaluador())->evaluar($datos, [$this->sel(1, 10), $this->sel(2, 10)]);

        $this->assertCount(1, $r['lineas']);
        $this->assertSame(1200.0, $r['precio_total']);
        $this->assertCount(2, $r['valores']);
    }

    // ---- CFG-07 pares ----

    public function test_pairs_use_external_codes_with_internal_fallback(): void
    {
        $datos = $this->datos();
        $datos['grupos'][0]['codigo_externo'] = 'ENGINE';
        $datos['grupos'][0]['opcionales'][0]['codigo_externo'] = 'DSL';
        $r = (new ConfiguradorEvaluador())->evaluar($datos, [$this->sel(1, 10), $this->sel(2, 20), $this->sel(0, 30, 2)]);

        $this->assertSame([
            ['caracteristica' => 'ENGINE', 'valor' => 'DSL', 'cantidad' => 1, 'sin_equivalente_externo' => false],
            ['caracteristica' => 'EXTRAS', 'valor' => 'TECHO', 'cantidad' => 1, 'sin_equivalente_externo' => false],
            ['caracteristica' => null, 'valor' => 'ALFOMBRAS', 'cantidad' => 2, 'sin_equivalente_externo' => true],
        ], $r['valores']);
    }

    // ---- CFG-08 contrato ----

    public function test_result_contract_keys(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos(), []);

        $this->assertSame(
            ['grupos', 'sueltos', 'errores', 'valido', 'precio_base', 'lineas', 'precio_total', 'valores', 'elementos'],
            array_keys($r)
        );
        $this->assertSame(
            ['id', 'codigo', 'codigo_externo', 'nombre', 'exclusivo', 'visible', 'obligatorio', 'deshabilitado', 'origen',
                'cantidad_min', 'cantidad_max', 'cantidad_total', 'codigo_externo_cantidad', 'opcionales', 'orden'],
            array_keys($r['grupos'][0])
        );
        $this->assertSame(
            ['id', 'codigo', 'codigo_externo', 'nombre', 'descripcion', 'visible', 'obligatorio', 'deshabilitado', 'preseleccionado',
                'cantidad_min', 'cantidad_max', 'precio', 'cantidad', 'origen', 'equivalencias', 'composicion', 'componentes'],
            array_keys($r['grupos'][0]['opcionales'][0])
        );
        $this->assertSame(['codigo', 'id_grupo', 'id_opcional', 'mensaje'], array_keys($r['errores'][0]));
    }

    // ---- CFG-24/25 unidades de un grupo ----

    private function baldas(bool $exclusivo, ?int $min, ?int $max, ?string $codigoCantidad = null): array
    {
        return [
            'precio_base' => 100.0,
            'grupos' => [$this->grupo(5, 'BALDAS', [
                $this->opc(51, 'A', 10.0, ['codigo_externo' => 'A']),
                $this->opc(52, 'B', 12.0),
            ], ['exclusivo' => $exclusivo, 'cantidad_min' => $min, 'cantidad_max' => $max,
                'codigo_externo' => 'BALDA_TIPO', 'codigo_externo_cantidad' => $codigoCantidad])],
            'sueltos' => [],
            'flujos' => [],
        ];
    }

    public function test_mixed_shelves_out_of_range(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->baldas(false, 1, 4), [$this->sel(5, 51, 3), $this->sel(5, 52, 2)]);

        $this->assertSame(5, $r['grupos'][0]['cantidad_total']);
        $this->assertSame(['cantidad_grupo_fuera_de_rango'], $this->codigosError($r));
        $this->assertTrue($this->nodo($r, 5, 51)['cantidad_max'] >= 4, 'each value may take up to the group maximum');
    }

    public function test_mixed_shelves_in_range_are_priced_per_unit(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->baldas(false, 1, 4), [$this->sel(5, 51, 2), $this->sel(5, 52, 1)]);

        $this->assertTrue($r['valido']);
        $this->assertSame(132.0, $r['precio_total']);
    }

    public function test_min_of_one_makes_the_group_mandatory(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->baldas(true, 1, 6), []);

        $this->assertTrue($r['grupos'][0]['obligatorio']);
        $this->assertSame(['obligatorio_sin_elegir'], $this->codigosError($r));
    }

    public function test_group_without_range_behaves_as_before(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->baldas(false, null, null), [$this->sel(5, 51, 1), $this->sel(5, 52, 1)]);

        $this->assertNull($r['grupos'][0]['cantidad_max']);
        $this->assertTrue($r['valido']);
    }

    public function test_three_shelves_of_type_a_export_type_and_count(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->baldas(true, 1, 6, 'BALDA_CANT'), [$this->sel(5, 51, 3)]);

        $this->assertTrue($r['valido']);
        $this->assertSame([
            ['caracteristica' => 'BALDA_TIPO', 'valor' => 'A', 'cantidad' => 3, 'sin_equivalente_externo' => false],
            ['caracteristica' => 'BALDA_CANT', 'valor' => '3', 'cantidad' => 3, 'sin_equivalente_externo' => false],
        ], $r['valores']);
    }

    public function test_without_quantity_code_a_quantity_stays_without_equivalent(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->baldas(true, 1, 6), [$this->sel(5, 51, 3)]);

        $this->assertCount(1, $r['valores']);
        $this->assertTrue($r['valores'][0]['sin_equivalente_externo']);
    }
    // ---- CFG-27 equivalencias ----

    private function tension(): array
    {
        return [
            'precio_base' => 100.0,
            'grupos' => [$this->grupo(7, 'TENSION', [
                $this->opc(42, '380V/3ph/60Hz', 0.0, ['codigo_externo' => 'IGNORADO', 'equivalencias' => [
                    ['caracteristica' => 'E_TENSI', 'valor' => '380'],
                    ['caracteristica' => 'E_NUM_FASES', 'valor' => '02'],
                    ['caracteristica' => 'E_FRECU', 'valor' => '02'],
                ]]),
                $this->opc(43, '220V/1ph/50Hz', 0.0, ['codigo_externo' => '220']),
            ], ['codigo_externo' => 'E_TENSION'])],
            'sueltos' => [],
            'flujos' => [],
        ];
    }

    public function test_an_option_with_equivalences_exports_all_its_pairs(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->tension(), [$this->sel(7, 42)]);

        $this->assertSame([
            ['caracteristica' => 'E_TENSI', 'valor' => '380', 'cantidad' => 1, 'sin_equivalente_externo' => false],
            ['caracteristica' => 'E_NUM_FASES', 'valor' => '02', 'cantidad' => 1, 'sin_equivalente_externo' => false],
            ['caracteristica' => 'E_FRECU', 'valor' => '02', 'cantidad' => 1, 'sin_equivalente_externo' => false],
        ], $r['valores']);
        $this->assertCount(3, $this->nodo($r, 7, 42)['equivalencias']);
    }

    public function test_an_option_without_equivalences_keeps_the_single_pair(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->tension(), [$this->sel(7, 43)]);

        $this->assertSame([
            ['caracteristica' => 'E_TENSION', 'valor' => '220', 'cantidad' => 1, 'sin_equivalente_externo' => false],
        ], $r['valores']);
        $this->assertSame([], $this->nodo($r, 7, 43)['equivalencias']);
    }

    // ---- OCO-04 lotes: elegir el lote elige sus piezas, al precio del lote ----

    public function test_a_lot_carries_its_pieces_scaled_by_the_quantity_at_its_own_price(): void
    {
        $ruedas = $this->opc(40, 'RUEDAS', 176.0, [
            'cantidad_max' => 3,
            'composicion' => 'lote',
            'componentes' => [['referencia' => '705X16', 'cantidad' => 2], ['referencia' => '705X17', 'cantidad' => 2]],
        ]);
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos([], ['sueltos' => [$ruedas]]), [$this->sel(0, 40, 2)]);

        $this->assertSame('lote', $this->nodo($r, 0, 40)['composicion']);
        $this->assertCount(2, $this->nodo($r, 0, 40)['componentes']);
        $linea = $r['lineas'][0];
        $this->assertSame(352.0, $linea['importe'], 'the lot keeps its own price');
        $this->assertSame(
            [['referencia' => '705X16', 'cantidad' => 4], ['referencia' => '705X17', 'cantidad' => 4]],
            $linea['componentes']
        );
    }

    public function test_an_optional_without_composition_has_no_pieces(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos(), [$this->sel(0, 30, 1)]);

        $this->assertNull($this->nodo($r, 0, 30)['composicion']);
        $this->assertSame([], $r['lineas'][0]['componentes']);
    }

    // ---- CFG-33 orden mixto de grupos y sueltos ----

    /** @return list<string> tipo:id de cada elemento, en orden de pintado */
    private function elementos(array $r): array
    {
        $out = [];
        foreach ($r['elementos'] as $e) {
            $out[] = $e['tipo'] === 'grupo'
                ? 'g:' . $e['grupo']['codigo']
                : 's:' . implode('+', array_column($e['opcionales'], 'codigo'));
        }

        return $out;
    }

    public function test_without_order_groups_come_first_then_the_loose_ones(): void
    {
        $r = (new ConfiguradorEvaluador())->evaluar($this->datos(), []);

        $this->assertSame(['g:MOTOR', 'g:EXTRAS', 's:ALFOMBRAS'], $this->elementos($r));
    }

    public function test_groups_and_loose_options_share_one_order(): void
    {
        $datos = $this->datos([], [
            'grupos' => [
                $this->grupo(1, 'MOTOR', [$this->opc(10, 'DIESEL')], ['orden' => 20]),
                $this->grupo(2, 'POTENCIA', [$this->opc(20, '230V/50Hz')], ['orden' => 90]),
                $this->grupo(3, 'DIRECTO', [$this->opc(21, 'X')]),
            ],
            'sueltos' => [
                $this->opc(30, 'ALFOMBRAS', 0.0, ['orden' => 10]),
                $this->opc(31, 'CERRADURA', 0.0, ['orden' => 30]),
                $this->opc(32, 'RUEDAS', 0.0, ['orden' => 40]),
                $this->opc(33, 'SIN_ORDEN'),
            ],
        ]);
        $r = (new ConfiguradorEvaluador())->evaluar($datos, []);

        // Consecutive loose options share one block; anything without an order goes last.
        $this->assertSame(
            ['s:ALFOMBRAS', 'g:MOTOR', 's:CERRADURA+RUEDAS', 'g:POTENCIA', 'g:DIRECTO', 's:SIN_ORDEN'],
            $this->elementos($r)
        );
        $this->assertSame(90, $r['grupos'][1]['orden']);
        $this->assertNull($r['grupos'][2]['orden']);
        $this->assertSame(10, $this->nodo($r, 0, 30)['orden']);
        $this->assertSame(['grupos', 'sueltos'], array_slice(array_keys($r), 0, 2), 'grupos/sueltos are kept for existing consumers');
    }

    public function test_elements_carry_the_evaluated_state(): void
    {
        $datos = $this->datos([$this->flujo([], [$this->acc('ocultar', 'opcional', 'ALFOMBRAS')])]);
        $r = (new ConfiguradorEvaluador())->evaluar($datos, []);

        $this->assertFalse($r['elementos'][2]['opcionales'][0]['visible'], 'a hidden loose option stays hidden in elementos');
    }
}
