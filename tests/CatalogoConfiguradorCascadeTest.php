<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use PHPUnit\Framework\TestCase;

/**
 * Cascadas del configurador (configurador-opcionales CFG-21): borrar un grupo,
 * un opcional, una regla o un artículo limpia las tablas del configurador; el
 * SQL se verifica contra MariaDB en el smoke.
 */
final class CatalogoConfiguradorCascadeTest extends TestCase
{
    private function methodBody(string $file, string $method): string
    {
        $src = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/core/' . $file);
        $start = strpos($src, 'function ' . $method . '(');
        $this->assertNotFalse($start, $file . '::' . $method);

        return substr($src, (int) $start, 1400);
    }

    /** @return array<string, array{0:string, 1:string, 2:string}> */
    public static function owners(): array
    {
        return [
            'grupo' => ['catalogo_opcional_grupo.php', 'delete', 'delete_all_from_grupo'],
            'opcional' => ['catalogo_opcional.php', 'delete', 'delete_all_from_opcional'],
            'flujo' => ['catalogo_flujo.php', 'delete', 'delete_all_from_flujo'],
            'articulo' => ['articulo.php', 'deleteOpcionalAssignments', 'delete_all_from_articulo'],
        ];
    }

    /** @dataProvider owners */
    #[\PHPUnit\Framework\Attributes\DataProvider('owners')]
    public function test_owner_delete_cleans_configurator_rows(string $file, string $method, string $cascade): void
    {
        $this->assertStringContainsString('$this->configurador_model()?->' . $cascade . '(', $this->methodBody($file, $method));
    }

    public function test_cascade_runs_only_after_the_owning_delete_succeeds(): void
    {
        foreach (['catalogo_opcional_grupo.php' => 'delete_all_from_grupo', 'catalogo_opcional.php' => 'delete_all_from_opcional'] as $file => $cascade) {
            $body = $this->methodBody($file, 'delete');
            $this->assertGreaterThan(
                (int) strpos($body, 'return false;'),
                (int) strpos($body, 'configurador_model()?->' . $cascade),
                $file . ': a failed DELETE must keep the configurator rows'
            );
        }
    }

    public function test_deleting_an_article_drops_its_direct_group_assignments(): void
    {
        $this->assertStringContainsString('$this->deleteOpcionalAssignments();', $this->methodBody('articulo.php', 'delete'));
        $this->assertStringContainsString('DELETE FROM catalogo_articulo_opcional_grupo', $this->methodBody('articulo.php', 'deleteOpcionalAssignments'));
    }

    public function test_deleting_a_configurator_never_touches_shared_entities(): void
    {
        $body = $this->methodBody('catalogo_configurador.php', 'delete');

        $this->assertStringContainsString('self::T_ARTICULOS', $body);
        $this->assertStringNotContainsString('catalogo_opcional_grupos', $body);
        $this->assertStringNotContainsString('catalogo_opcionales', $body);
        $this->assertStringNotContainsString('catalogo_flujos', $body);
    }
}
