<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Controller\VentasConfiguradores;
use PHPUnit\Framework\TestCase;

/**
 * Página de configuradores (configurador-opcionales CFG-18).
 */
final class VentasConfiguradoresControllerTest extends TestCase
{
    private const CONTROLLER = FS_FOLDER . '/plugins/catalogo_core/Controller/VentasConfiguradores.php';
    private const VIEW = FS_FOLDER . '/plugins/catalogo_core/View/ventas_configuradores.html.twig';

    protected function setUp(): void
    {
        global $plugins;
        $plugins = [];
        require_once self::CONTROLLER;
    }

    private function methodSource(string $name): string
    {
        $ref = new \ReflectionMethod(VentasConfiguradores::class, $name);
        $lines = file(self::CONTROLLER);

        return implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }

    public function test_page_is_in_the_catalog_menu(): void
    {
        $this->assertFileExists(FS_FOLDER . '/plugins/catalogo_core/controller/ventas_configuradores.php');
        $data = $this->methodSource('getPageData');
        $this->assertStringContainsString("'name' => 'ventas_configuradores'", $data);
        $this->assertStringContainsString("'menu' => 'catalogo'", $data);
    }

    public function test_every_mutation_requires_the_token_first(): void
    {
        $src = $this->methodSource('procesar');
        $token = (int) strpos($src, 'validateFormToken()');

        $this->assertGreaterThan(0, $token);
        foreach (['nuevo_configurador', 'delete', 'save_configurador', 'set_grupo', 'quitar_grupo', 'set_opcional',
            'quitar_opcional', 'add_miembro_grupo', 'quitar_miembro_grupo', 'add_flujo', 'quitar_flujo', 'quitar_articulo', 'asignar_articulos', 'asignar_familia',
            'simular_paquete', 'importar_paquete'] as $accion) {
            $pos = strpos($src, "'" . $accion . "'");
            $this->assertNotFalse($pos, $accion);
            $this->assertGreaterThan($token, $pos, $accion);
        }
        $this->assertStringContainsString("isMethod('POST')", $this->methodSource('privateCore'));
    }

    public function test_delete_requires_permission_and_bulk_assignment_uses_the_service(): void
    {
        $this->assertStringContainsString('if (!$this->allow_delete)', $this->methodSource('eliminar'));
        $src = $this->methodSource('procesar');
        $this->assertStringContainsString('$asignacion->asignar(', $src);
        $this->assertStringContainsString('$asignacion->asignar_familia(', $src);
    }

    public function test_view_posts_with_csrf_and_has_no_raw(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        $this->assertStringNotContainsString('|raw', $view);
        $this->assertSame(substr_count($view, 'method="post"'), substr_count($view, '{{ csrf_field() }}'));
        $this->assertStringContainsString('name="cantidad_min"', $view);
        $this->assertStringContainsString('ventas_flujos&amp;configurador=', $view);
    }

    public function test_package_import_validates_the_upload_and_uses_the_importer(): void
    {
        $src = $this->methodSource('paquete');

        $this->assertStringContainsString("->files->get('paquete')", $src);
        $this->assertStringContainsString("'xlsx'", $src);
        $this->assertStringContainsString('self::MAX_PAQUETE', $src);
        $this->assertStringContainsString('ConfiguradorPaqueteReader::desdeFichero(', $src);
        $this->assertStringContainsString('->simular(', $src);
        $this->assertStringContainsString('->importar(', $src);
        $this->assertStringContainsString('ConfiguradorPaqueteImporter::csv(', $src);
        $this->assertStringContainsString('self::MAX_PAQUETES', $src);
        $this->assertStringContainsString('ConfiguradorPaqueteImporter::combinar(', $src);
    }

    public function test_export_all_is_a_read_only_zip_from_the_list(): void
    {
        $this->assertStringContainsString("->query->getBoolean('exportar_todos')", $this->methodSource('privateCore'));
        $src = $this->methodSource('exportarTodos');
        $this->assertStringContainsString('ConfiguradorPaqueteExporter::zip(', $src);
        $this->assertStringContainsString('application/zip', $src);
        $this->assertStringContainsString('@unlink($tmp)', $src, 'the temporary ZIP is always removed');
    }

    public function test_export_is_a_read_only_download(): void
    {
        $this->assertStringContainsString("->query->getBoolean('exportar')", $this->methodSource('privateCore'));
        $src = $this->methodSource('exportar');
        $this->assertStringContainsString('ConfiguradorPaqueteExporter::hojas(', $src);
        $this->assertStringContainsString('$this->descargar(', $src);
        $this->assertStringContainsString('$this->template = false', $this->methodSource('descargar'));
    }

    public function test_view_offers_export_import_and_the_log(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        $this->assertStringContainsString('enctype="multipart/form-data"', $view);
        $this->assertStringContainsString('name="paquete[]"', $view);
        $this->assertStringContainsString(' multiple required', $view, 'several packages per upload');
        $this->assertStringContainsString('&amp;exportar_todos=1', $view);
        $this->assertStringContainsString('rp.ficheros', $view, 'one summary per file');
        $this->assertStringContainsString('name="simular_paquete"', $view);
        $this->assertStringContainsString('name="importar_paquete"', $view);
        $this->assertStringContainsString('&amp;exportar=1', $view);
        $this->assertStringContainsString('fsc.resultado_paquete', $view);
        $this->assertStringContainsString('fsc.log_paquete_csv', $view);
    }

    public function test_group_members_are_edited_inline_with_edit_links(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        $this->assertStringContainsString('fsc.miembros[g.id_grupo]', $view);
        $this->assertStringContainsString('name="add_miembro_grupo"', $view);
        $this->assertStringContainsString('name="quitar_miembro_grupo"', $view);
        $this->assertStringContainsString('page=tarif_opcional_edit&amp;id={{ m.id }}" data-opcional-modal', $view);
        $this->assertStringContainsString('page=tarif_opcional_edit&amp;id={{ o.id_opcional }}" data-opcional-modal', $view);
        $this->assertStringContainsString("include 'partials/articulos/modal_ficha.html.twig'", $view);
        $this->assertStringContainsString('fsc.grupo_compartido', $view);
    }

    public function test_member_change_checks_the_group_and_loose_conflict(): void
    {
        $src = $this->methodSource('miembroGrupo');

        $this->assertStringContainsString('El grupo no está en este configurador.', $src);
        $this->assertStringContainsString('ya es suelto en este configurador', $src);
        $this->assertStringContainsString('->add_to_grupo($idGrupo)', $src);
        $this->assertStringContainsString('->remove_from_grupo($idGrupo)', $src);
    }

    public function test_generic_price_text(): void
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional.php';
        $opcional = static function (string $tipo, ?float $pct, float $precio): \FSFramework\model\catalogo_opcional {
            $o = new class() extends \FSFramework\model\catalogo_opcional {
                public ?float $pct = null;
                public float $importe = 0.0;
                public function __construct() {}
                public function get_porcentaje($codlista = null) { return $this->pct; }
                public function precio_en_lista($codlista = null) { return $this->importe; }
            };
            $o->tipo_precio = $tipo;
            $o->pct = $pct;
            $o->importe = $precio;

            return $o;
        };

        $this->assertSame('+3 %', VentasConfiguradores::texto_precio($opcional('porcentaje', 3.0, 0), 'L'));
        $this->assertSame('+2,5 %', VentasConfiguradores::texto_precio($opcional('porcentaje', 2.5, 0), 'L'));
        $this->assertSame('—', VentasConfiguradores::texto_precio($opcional('porcentaje', null, 0), 'L'));
        $this->assertSame('150,00 €', VentasConfiguradores::texto_precio($opcional('fijo', null, 150.0), 'L'));
        $this->assertSame('—', VentasConfiguradores::texto_precio($opcional('fijo', null, 0.0), 'L'));
    }

    public function test_contents_mix_groups_and_loose_in_the_article_order(): void
    {
        $grupos = [['id_grupo' => 1, 'orden' => 30], ['id_grupo' => 2, 'orden' => 10], ['id_grupo' => 3, 'orden' => null]];
        $sueltos = [['id_opcional' => 7, 'orden' => 20], ['id_opcional' => 8, 'orden' => 10], ['id_opcional' => 9, 'orden' => null]];

        $orden = array_map(
            static fn (array $e): string => $e['tipo'][0] . ($e['dato']['id_grupo'] ?? $e['dato']['id_opcional']),
            VentasConfiguradores::contenido($grupos, $sueltos)
        );

        // Por número; a igual número, el grupo delante; sin número, al final (grupos primero).
        $this->assertSame(['g2', 's8', 's7', 'g1', 'g3', 's9'], $orden);
    }

    public function test_positions_keep_only_integer_values_for_real_ids(): void
    {
        $this->assertSame([5 => 10, 6 => -3, 7 => 20],
            VentasConfiguradores::posiciones(['5' => '10', '6' => ' -3 ', 7 => 20, '0' => '5', '8' => '', '9' => 'abc', '10' => ['x']]));
    }

    public function test_order_is_saved_at_once_and_only_for_own_groups(): void
    {
        $src = $this->methodSource('ordenar');
        $this->assertStringContainsString("\$c->ordenar(self::posiciones(\$post->all('orden_grupo')), self::posiciones(\$post->all('orden_suelto')))", $src);
        $this->assertStringContainsString('in_array((int) $idGrupo, $propios, true)', $src);
        $this->assertStringContainsString('$rel->ordenar((int) $idGrupo, self::posiciones($miembros))', $src);
        // Guardar un grupo sin número conserva su posición (nuevo: al final).
        $this->assertStringContainsString('siguiente_orden()', $this->methodSource('ordenGrupo'));
    }

    public function test_view_orders_by_drag_and_number_with_one_csrf_form(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        $this->assertMatchesRegularExpression('#<form id="cfg-orden" method="post"[^>]*>\s*\{\{ csrf_field\(\) \}\}\s*<input type="hidden" name="ordenar_contenido"#', $view);
        foreach (['orden_grupo[{{ g.id_grupo }}]', 'orden_suelto[{{ o.id_opcional }}]', 'orden_miembro[{{ g.id_grupo }}][{{ m.id }}]'] as $nombre) {
            $this->assertStringContainsString('form="cfg-orden" name="' . $nombre . '"', $view);
        }
        $this->assertStringContainsString('x-data="cfgOrden"', $view);
        $this->assertStringContainsString("Alpine.data('cfgOrden'", $view);
        $this->assertStringContainsString('view/js/Sortable.min.js', $view);
        // Sortable y los Alpine.data() antes de arrancar Alpine.
        $this->assertLessThan(strpos($view, '{{ alpine.boot() }}'), strpos($view, 'view/js/Sortable.min.js'));
        $this->assertLessThan(strpos($view, '{{ alpine.boot() }}'), strpos($view, "Alpine.data('cfgOrden'"));
        $this->assertStringNotContainsString('jQuery', $view);
    }

    public function test_group_members_are_read_in_their_group_order(): void
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo_rel.php';
        $this->assertSame('CASE WHEN r.orden IS NULL THEN 1 ELSE 0 END ASC, r.orden ASC, o.nombre ASC',
            \FSFramework\model\catalogo_opcional_grupo_rel::ORDEN_SQL);
        $loader = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorLoader.php');
        $this->assertStringContainsString('CASE WHEN r.orden IS NULL THEN 1 ELSE 0 END ASC, r.orden ASC, o.nombre ASC', $loader);
        $grupo = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo.php');
        $this->assertSame(2, substr_count($grupo, 'catalogo_opcional_grupo_rel::ORDEN_SQL'));
        $this->assertStringContainsString('catalogo_opcional_grupo_rel::ORDEN_SQL', $this->methodSource('cargarMiembros'));
    }
}
