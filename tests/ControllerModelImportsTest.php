<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use PHPUnit\Framework\TestCase;

/**
 * Los controladores namespaced que hacen `new modelo()` con nombre corto
 * necesitan su `use`: sin él PHP busca la clase en el namespace del
 * controlador y la página da un error fatal (p. ej. ventas_opcional_grupo con
 * catalogo_opcional_grupo_rel). phpstan:plugins no cubre este plugin entero.
 */
final class ControllerModelImportsTest extends TestCase
{
    public function test_short_model_instantiations_are_imported(): void
    {
        $faltan = [];
        foreach (glob(FS_FOLDER . '/plugins/catalogo_core/Controller/*.php') as $file) {
            $src = (string) file_get_contents($file);
            if (!preg_match('/^namespace\s+[^;]+;/m', $src)) {
                continue;
            }
            preg_match_all('/\bnew\s+([a-z][a-z0-9_]*)\s*\(/', $src, $m);
            foreach (array_unique($m[1]) as $clase) {
                if (!preg_match('/^use\s+[^;]*\\\\' . preg_quote($clase, '/') . ';/m', $src)) {
                    $faltan[] = basename($file) . ': ' . $clase;
                }
            }
        }

        $this->assertSame([], $faltan);
    }
}
