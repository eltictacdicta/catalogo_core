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
            'quitar_opcional', 'add_flujo', 'quitar_flujo', 'quitar_articulo', 'asignar_articulos', 'asignar_familia'] as $accion) {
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
}
