<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Controller\VentasArticulo;
use PHPUnit\Framework\TestCase;

/**
 * Pestaña Configurador de la ficha del artículo (configurador-opcionales CFG-11).
 */
final class VentasArticuloConfiguradorTabTest extends TestCase
{
    private const CONTROLLER = FS_FOLDER . '/plugins/catalogo_core/Controller/VentasArticulo.php';
    private const TAB = FS_FOLDER . '/plugins/catalogo_core/View/partials/articulos/tab_opcionales.html.twig';
    private const SIM = FS_FOLDER . '/plugins/catalogo_core/View/partials/articulos/configurador_simulador.html.twig';

    protected function setUp(): void
    {
        global $plugins;
        $plugins = [];
        require_once self::CONTROLLER;
    }

    private function methodSource(string $name): string
    {
        $ref = new \ReflectionMethod(VentasArticulo::class, $name);
        $lines = file(self::CONTROLLER);

        return implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }

    public function test_selection_is_read_from_the_query(): void
    {
        $sel = VentasArticulo::seleccionDesdeQuery([
            'sel' => ['2_20' => '1', '0_30' => '3', 'basura' => '1', '1_x' => '2'],
            'sel_g' => ['1' => '10', '5' => '0', '7' => '70'],
            'sel_q' => ['7' => '3'],
        ]);

        $this->assertSame([
            ['id_grupo' => 2, 'id_opcional' => 20, 'cantidad' => 1],
            ['id_grupo' => 0, 'id_opcional' => 30, 'cantidad' => 3],
            ['id_grupo' => 1, 'id_opcional' => 10, 'cantidad' => 1],
            ['id_grupo' => 7, 'id_opcional' => 70, 'cantidad' => 3],
        ], $sel);
    }

    public function test_initial_selection_comes_from_available_preselections(): void
    {
        $nodo = static fn (int $id, bool $pre, bool $visible = true, bool $off = false, int $min = 1): array => [
            'id' => $id, 'preseleccionado' => $pre, 'visible' => $visible, 'deshabilitado' => $off, 'cantidad_min' => $min,
        ];
        $sel = VentasArticulo::preseleccion([
            'grupos' => [['id' => 1, 'opcionales' => [$nodo(10, true), $nodo(11, false), $nodo(12, true, false), $nodo(13, true, true, true)]]],
            'sueltos' => [$nodo(30, true, true, false, 2)],
        ]);

        $this->assertSame([
            ['id_grupo' => 1, 'id_opcional' => 10, 'cantidad' => 1],
            ['id_grupo' => 0, 'id_opcional' => 30, 'cantidad' => 2],
        ], $sel);
    }

    public function test_new_mutations_go_through_the_token_permission_and_article_guard(): void
    {
        $guard = $this->methodSource('referenciaEditable');
        $this->assertStringContainsString('validateFormToken()', $guard);
        $this->assertStringContainsString('puedeEditarArticulo(', $guard);

        foreach (['setCantidadMaxOpcional', 'crearOpcionalRapido', 'copiarConfiguracion', 'setConfigurador', 'setRangoGrupo', 'setCantidadMinOpcional'] as $metodo) {
            $src = $this->methodSource($metodo);
            $this->assertStringContainsString('$this->referenciaEditable($request)', $src, $metodo);
            $this->assertMatchesRegularExpression('/if \(\$referencia === null\) \{\s*return;/', $src, $metodo);
        }
    }

    public function test_min_per_product_is_validated_by_the_assignment_service(): void
    {
        $src = $this->methodSource('setCantidadMinOpcional');

        // Mismo camino que el catálogo de tarifario: sin mínimo mayor que el máximo.
        $this->assertStringContainsString('$this->asignacion_service()->set_cantidad_min(', $src);
        $this->assertStringNotContainsString('new catalogo_articulo_opcional()', $src);
    }

    public function test_simulator_is_read_only_and_does_not_require_edit_permission(): void
    {
        $src = $this->methodSource('renderSimulador');

        $this->assertStringNotContainsString('puedeEditarArticulo', $src);
        $this->assertStringNotContainsString('->save(', $src);
        $this->assertStringContainsString('ConfiguradorService', $src);
    }

    public function test_tab_mutations_post_and_simulator_gets(): void
    {
        $tab = (string) file_get_contents(self::TAB);
        // CFG-35: the row controls live in the single-list partials the tab includes.
        $filas = (string) file_get_contents(dirname(self::TAB) . '/opcionales_filas.html.twig');
        $this->assertStringContainsString("include '@catalogo_core/partials/articulos/opcionales_lista.html.twig'", $tab);

        foreach (['set_cantidad_max_opcional', 'crear_opcional_rapido', 'copiar_configuracion', 'set_configurador', 'set_rango_grupo', 'set_cantidad_min_opcional'] as $accion) {
            $this->assertMatchesRegularExpression('/hx-post="[^"]*"[^>]*' . $accion . '/s', $tab . $filas, $accion);
        }
        $this->assertStringContainsString('partial=configurador_simulador', $tab);
        $this->assertMatchesRegularExpression('/id="configurador-simulador"\s+hx-get=/', $tab);
        $this->assertStringContainsString('id="opcionales"', $tab, 'the tab keeps its id and endpoints');
        $this->assertStringNotContainsString('hx-on::', $tab . $filas);
        $this->assertStringContainsString('{% if fsc.opcionales_pane_activo %} active{% endif %}', $tab, 'a swapped pane stays visible');
        $this->assertStringContainsString('$this->opcionales_pane_activo = true;', $this->methodSource('respondHtmx'));
    }

    public function test_simulator_template_escapes_and_has_no_raw(): void
    {
        $sim = (string) file_get_contents(self::SIM);

        $this->assertStringNotContainsString('|raw', $sim);
        $this->assertStringContainsString('name="s" value="1"', $sim, 'marks user-submitted selections');
        $this->assertStringContainsString('sel_g[{{ g.id }}]', $sim);
        $this->assertStringContainsString('sel[{{ g.id }}_{{ o.id }}]', $sim);
    }

    public function test_with_a_configurator_only_removing_and_rules_are_editable(): void
    {
        $bloqueadas = VentasArticulo::ACCIONES_SIN_CONFIGURADOR;
        foreach (['add_opcional_articulo', 'add_grupo_articulo', 'set_rango_grupo', 'set_cantidad_min_opcional',
            'set_cantidad_max_opcional', 'toggle_obligatorio_grupo', 'toggle_obligatorio_opcional',
            'editar_composicion', 'crear_opcional_rapido', 'copiar_configuracion'] as $accion) {
            $this->assertContains($accion, $bloqueadas, $accion);
        }
        foreach (['remove_opcional_articulo', 'remove_grupo_articulo', 'set_configurador',
            'add_flujo_articulo', 'quitar_flujo_articulo'] as $accion) {
            $this->assertNotContains($accion, $bloqueadas, $accion);
        }

        // El bloqueo va antes que cualquier acción y mira el configurador del artículo.
        $core = $this->methodSource('privateCore');
        $this->assertLessThan(
            (int) strpos($core, "has('add_opcional_articulo')"),
            (int) strpos($core, 'accionBloqueadaPorConfigurador(')
        );
        $this->assertStringContainsString('->de_articulo(', $this->methodSource('accionBloqueadaPorConfigurador'));
    }

    public function test_article_rules_go_through_the_edit_guard(): void
    {
        $src = $this->methodSource('flujoArticulo');

        $this->assertStringContainsString('$this->referenciaEditable($request)', $src);
        $this->assertStringContainsString('->add($idFlujo, $referencia)', $src);
        $this->assertStringContainsString('->remove($idFlujo, $referencia)', $src);
    }

    public function test_tab_hides_the_editors_when_there_is_a_configurator(): void
    {
        $tab = (string) file_get_contents(self::TAB);
        $aviso = (int) strpos($tab, 'catalogo-configurador-ficha-solo-lectura');
        $sino = (int) strpos($tab, '{% else %}', $aviso);

        $this->assertGreaterThan(0, $aviso);
        foreach (['add_grupo_articulo', 'add_opcional_articulo', 'crear_opcional_rapido', 'copiar_configuracion'] as $accion) {
            $this->assertGreaterThan($sino, (int) strpos($tab, $accion), $accion);
        }
        $this->assertStringContainsString('reglas_articulo.html.twig', $tab);

        $filas = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/View/partials/articulos/opcionales_filas.html.twig');
        $this->assertSame(2, substr_count($filas, '{% if directo and fsc.configurador_articulo %}'));
        $this->assertStringContainsString('catalogo-configurador-propio-articulo', $filas);
    }
}
