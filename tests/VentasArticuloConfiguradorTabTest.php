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

        foreach (['set_cantidad_max_opcional', 'copiar_configuracion', 'set_configurador', 'set_rango_grupo', 'set_cantidad_min_opcional'] as $accion) {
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

    public function test_with_a_configurator_the_tab_shows_chips_like_the_catalog_cell(): void
    {
        $tab = (string) file_get_contents(self::TAB);
        $chips = (int) strpos($tab, "include '@catalogo_core/partials/articulos/opcionales_chips.html.twig'");
        $lista = (int) strpos($tab, "include '@catalogo_core/partials/articulos/opcionales_lista.html.twig'");
        $this->assertGreaterThan(0, $chips);
        $this->assertGreaterThan($chips, $lista, 'the editable table is the no-configurator branch');

        // Sin configurador: añadir grupo, alta con el modal y copiar, tras el aviso del configurador.
        $aviso = (int) strpos($tab, 'catalogo-configurador-ficha-solo-lectura');
        $sino = (int) strpos($tab, '{% else %}', $aviso);
        foreach (['add_grupo_articulo', 'partial=alta_opcional', 'copiar_configuracion'] as $marca) {
            $this->assertGreaterThan($sino, (int) strpos($tab, $marca), $marca);
        }
        $this->assertStringNotContainsString('crear_opcional_rapido', $tab, 'the add modal replaces the quick form');
        $this->assertStringContainsString('reglas_articulo.html.twig', $tab);

        $dir = dirname(self::TAB);
        $vista = (string) file_get_contents($dir . '/opcionales_chips.html.twig');
        $this->assertStringContainsString('opcional_chip.html.twig', $vista);
        $this->assertStringContainsString('acciones_grupo:', $vista);
        $this->assertStringContainsString('partial=alta_opcional&amp;ajax=1" hx-target="#cfg-modal-cuerpo"', $vista);
        $this->assertStringContainsString('"mostrar_opcional"', $vista, 'disabled-here options can be enabled again');
        $chip = (string) file_get_contents($dir . '/opcional_chip.html.twig');
        $this->assertStringContainsString('partial=quitar_opcional&amp;ajax=1&amp;id_opcional={{ opc.id }}" hx-target="#cfg-modal-cuerpo"', $chip);
        $this->assertStringContainsString('page=tarif_opcional_edit&amp;id={{ opc.id }}" data-opcional-modal', $chip);
    }

    public function test_deleting_an_optional_needs_delete_permission(): void
    {
        $borrar = $this->methodSource('borrarOpcional');
        $this->assertStringContainsString('if (!$this->allow_delete)', $borrar);
        $this->assertLessThan(strpos($borrar, '$opc->delete()'), strpos($borrar, 'allow_delete'));
        // Without permission the modal does not offer it and the POST is refused.
        $this->assertStringContainsString('array_diff($modos, [\'borrar\'])', $this->methodSource('modosQuitar'));
        $this->assertStringContainsString('$this->modosQuitar($o)', $this->methodSource('quitarOpcionalModal'));
    }

    public function test_family_removal_checks_every_affected_article_first(): void
    {
        $familia = $this->methodSource('quitarEnFamilia');
        $this->assertStringContainsString('$this->puedeEditarArticulo($ref, $this->codtarifa)', $familia);
        $this->assertLessThan(strpos($familia, 'quitar_de('), strpos($familia, 'puedeEditarArticulo'));
    }

    public function test_remove_and_add_modals_post_with_csrf_and_only_offered_modes(): void
    {
        $dir = dirname(self::TAB);
        foreach (['opcional_quitar', 'opcional_alta'] as $vista) {
            $html = (string) file_get_contents($dir . '/' . $vista . '.html.twig');
            $this->assertStringContainsString('{{ csrf_field() }}', $html, $vista);
            $this->assertStringContainsString('name="sreferencia"', $html, $vista);
            $this->assertStringContainsString('hx-target="#opcionales"', $html, $vista);
            $this->assertStringNotContainsString('|raw', $html, $vista);
        }
        $modal = (string) file_get_contents($dir . '/modales_opcional.html.twig');
        $this->assertStringNotContainsString('|raw', $modal);
        // Sin jQuery: el modal es un componente Alpine y el contenido lo trae htmx.
        $this->assertStringContainsString('x-data="opcionalModal"', $modal);
        $this->assertStringNotContainsString('<script', $modal);
        $this->assertStringNotContainsString('.modal(', $modal);
        $vistaFicha = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/View/ventas_articulo.html.twig');
        $this->assertStringContainsString("Alpine.data('opcionalModal'", $vistaFicha);

        $quitar = $this->methodSource('quitarOpcionalModal');
        $this->assertStringContainsString('$this->referenciaEditable($request)', $quitar);
        $this->assertStringContainsString('in_array($modo, $this->modosQuitar($o), true)', $quitar);
        $this->assertStringContainsString("get('confirmar', '') !== '1'", $this->methodSource('borrarOpcional'));
        $this->assertStringContainsString('$this->referenciaEditable($request)', $this->methodSource('altaOpcionalModal'));
        $this->assertStringContainsString('$this->referenciaEditable($request)', $this->methodSource('mostrarOpcional'));
        $this->assertNotContains('alta_opcional_modal', VentasArticulo::ACCIONES_SIN_CONFIGURADOR);
        $this->assertNotContains('quitar_opcional_modo', VentasArticulo::ACCIONES_SIN_CONFIGURADOR);
    }

    public function test_sheet_modal_iframe_has_no_alpine_directives(): void
    {
        // Alpine CSP build: «Evaluating expressions on an iframe is prohibited».
        $modal = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/View/partials/articulos/modal_ficha.html.twig');
        $this->assertSame(1, preg_match_all('#<iframe\b[^>]*>#', $modal, $m));
        $this->assertDoesNotMatchRegularExpression('#\s(x-[\w:.-]+|@[\w.-]+|:[\w-]+)=#', $m[0][0]);
        $this->assertStringContainsString("marco.addEventListener('load'", $modal);
    }

    public function test_configurator_links_open_in_the_sheet_modal_and_the_page_can_be_framed(): void
    {
        $vista = FS_FOLDER . '/plugins/catalogo_core/View/';
        $tab = (string) file_get_contents($vista . 'partials/articulos/tab_opcionales.html.twig');
        $this->assertSame(2, preg_match_all('#href="\{\{ fsc\.configurador_articulo\.url\(\) \}\}" data-configurador-modal#', $tab));
        $this->assertStringContainsString('a[data-configurador-modal]', (string) file_get_contents($vista . 'partials/articulos/modal_ficha.html.twig'));
        // Dentro del modal la página del configurador oculta el menú del tema.
        $this->assertStringContainsString("include 'partials/ficha_embebida.html.twig'", (string) file_get_contents($vista . 'ventas_configuradores.html.twig'));
    }
}
