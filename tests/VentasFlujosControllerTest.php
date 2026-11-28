<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Controller\VentasFlujos;
use PHPUnit\Framework\TestCase;

/**
 * Editor de reglas de opcionales (configurador-opcionales FLC-10).
 */
final class VentasFlujosControllerTest extends TestCase
{
    private const CONTROLLER = FS_FOLDER . '/plugins/catalogo_core/Controller/VentasFlujos.php';
    private const VIEW = FS_FOLDER . '/plugins/catalogo_core/View/ventas_flujos.html.twig';

    protected function setUp(): void
    {
        global $plugins;
        $plugins = [];
        require_once self::CONTROLLER;
    }

    private function methodSource(string $name): string
    {
        $ref = new \ReflectionMethod(VentasFlujos::class, $name);
        $lines = file(self::CONTROLLER);

        return implode('', array_slice($lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1));
    }

    public function test_page_is_registered_in_the_catalog_menu(): void
    {
        $this->assertFileExists(FS_FOLDER . '/plugins/catalogo_core/controller/ventas_flujos.php');
        $this->assertStringContainsString("'name' => 'ventas_flujos'", $this->methodSource('getPageData'));
        $this->assertStringContainsString("'menu' => 'catalogo'", $this->methodSource('getPageData'));
    }

    public function test_every_mutation_requires_the_token_first(): void
    {
        $src = $this->methodSource('procesar');
        $token = strpos($src, 'validateFormToken()');

        $this->assertNotFalse($token);
        foreach (['nuevo_flujo', 'delete', 'save_flujo', 'add_condicion', 'add_accion', 'del_condicion', 'del_accion',
            'add_articulo', 'del_articulo', 'add_configurador', 'del_configurador', 'del_familia'] as $accion) {
            $pos = strpos($src, "'" . $accion . "'");
            $this->assertNotFalse($pos, $accion);
            $this->assertGreaterThan($token, $pos, $accion . ' must be checked after the token');
        }
        $this->assertStringContainsString("isMethod('POST')", $this->methodSource('privateCore'));
    }

    public function test_deleting_a_rule_requires_delete_permission(): void
    {
        $this->assertStringContainsString('if (!$this->allow_delete)', $this->methodSource('eliminarFlujo'));
    }

    public function test_children_are_only_deleted_inside_their_rule(): void
    {
        $this->assertStringContainsString('(int) $item->id_flujo !== $idFlujo', $this->methodSource('borrarHijo'));
    }

    public function test_assignments_check_that_the_target_exists(): void
    {
        $this->assertStringContainsString("existe('articulos', 'referencia'", $this->methodSource('asignarArticulo'));
    }

    public function test_family_assignment_is_no_longer_offered(): void
    {
        $this->assertStringNotContainsString("'add_familia'", $this->methodSource('procesar'));
        $this->assertStringNotContainsString('name="add_familia"', (string) file_get_contents(self::VIEW));
        $this->assertStringContainsString('name="del_familia"', (string) file_get_contents(self::VIEW), 'legacy rows can still be removed');
        $this->assertStringContainsString('name="add_configurador"', (string) file_get_contents(self::VIEW));
    }

    public function test_view_posts_with_csrf_and_offers_the_closed_vocabularies(): void
    {
        $view = (string) file_get_contents(self::VIEW);

        $this->assertStringNotContainsString('|raw', $view);
        $this->assertSame(substr_count($view, 'method="post"'), substr_count($view, '{{ csrf_field() }}'));
        require_once FS_FOLDER . '/base/fs_model.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_flujo.php';
        foreach (\FSFramework\model\catalogo_flujo::ACTIONS as $accion) {
            $this->assertStringContainsString("'" . $accion . "'", $view, $accion);
        }
        foreach (\FSFramework\model\catalogo_flujo::OPERATORS as $op) {
            $this->assertStringContainsString("'" . $op . "'", $view, $op);
        }
    }
}
