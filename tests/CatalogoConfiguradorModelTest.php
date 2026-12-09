<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\model\catalogo_configurador;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_functions.php';
require_once FS_FOLDER . '/base/fs_model.php';
require_once FS_FOLDER . '/base/fs_core_log.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';

/**
 * Configurador (configurador-opcionales CFG-14, CFG-23). Las escrituras SQL se
 * verifican contra MariaDB en el smoke; aquí, validación pura.
 */
final class CatalogoConfiguradorModelTest extends TestCase
{
    protected function setUp(): void
    {
        $property = (new \ReflectionClass(\fs_model::class))->getProperty('core_log');
        $property->setAccessible(true);
        $property->setValue(null, new \fs_core_log());
    }

    private function configurador(?catalogo_configurador $porCodigo = null, ?catalogo_configurador $porExterno = null): catalogo_configurador
    {
        return new class($porCodigo, $porExterno) extends catalogo_configurador {
            public function __construct(private ?catalogo_configurador $a, private ?catalogo_configurador $b)
            {
                $this->id = 1;
                $this->codigo = 'TOALLEROS';
                $this->nombre = 'Toalleros';
                $this->descripcion = null;
                $this->codigo_externo = null;
                $this->activo = true;
            }

            public function get_by_codigo($codigo)
            {
                return $this->a ?? false;
            }

            public function get_by_codigo_externo(string $codigo)
            {
                return $this->b ?? false;
            }
        };
    }

    public function test_valid_configurator(): void
    {
        $c = $this->configurador();
        $c->codigo_externo = '  CLS_TOALLERO ';

        $this->assertTrue($c->test());
        $this->assertSame('CLS_TOALLERO', $c->codigo_externo);
    }

    public function test_code_and_name_are_required(): void
    {
        $c = $this->configurador();
        $c->codigo = ' ';
        $this->assertFalse($c->test());

        $c = $this->configurador();
        $c->nombre = '';
        $this->assertFalse($c->test());
    }

    public function test_duplicate_code_or_external_code_is_rejected(): void
    {
        $otro = $this->configurador();
        $otro->id = 2;

        $this->assertFalse($this->configurador($otro)->test());

        $c = $this->configurador(null, $otro);
        $c->codigo_externo = 'CLS';
        $this->assertFalse($c->test());

        $c = $this->configurador();
        $c->codigo_externo = 'CON ESPACIO';
        $this->assertFalse($c->test());
    }

    public function test_url_points_to_the_single_configurator_page(): void
    {
        $this->assertSame('index.php?page=ventas_configuradores&id=1', $this->configurador()->url());
    }

    public function test_range_validation_allows_inheritance(): void
    {
        $this->assertSame('', catalogo_configurador::validar_rango(null, null));
        $this->assertSame('', catalogo_configurador::validar_rango(0, null));
        $this->assertSame('', catalogo_configurador::validar_rango(1, 6));
        $this->assertNotSame('', catalogo_configurador::validar_rango(-1, null));
        $this->assertNotSame('', catalogo_configurador::validar_rango(null, 0));
        $this->assertNotSame('', catalogo_configurador::validar_rango(5, 2));
    }

    public function test_empty_form_value_means_inherit(): void
    {
        $this->assertNull(catalogo_configurador::entero_o_nulo(''));
        $this->assertNull(catalogo_configurador::entero_o_nulo('  '));
        $this->assertNull(catalogo_configurador::entero_o_nulo('abc'));
        $this->assertSame(4, catalogo_configurador::entero_o_nulo(' 4 '));
        $this->assertSame(0, catalogo_configurador::entero_o_nulo('0'));
    }

    public function test_child_tables_have_schemas_with_nullable_ranges(): void
    {
        foreach (['catalogo_configurador_grupos', 'catalogo_configurador_opcionales'] as $tabla) {
            $xml = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/table/' . $tabla . '.xml');
            foreach (['cantidad_min', 'cantidad_max'] as $col) {
                $this->assertMatchesRegularExpression('#<nombre>' . $col . '</nombre>\s*<tipo>integer</tipo>\s*<nulo>YES</nulo>#', $xml, $tabla . '.' . $col);
            }
        }
        // CFG-33: los sueltos comparten el orden de los grupos; nulo = al final.
        $xml = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/table/catalogo_configurador_opcionales.xml');
        $this->assertMatchesRegularExpression('#<nombre>orden</nombre>\s*<tipo>integer</tipo>\s*<nulo>YES</nulo>#', $xml);
        $xml = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/table/catalogo_articulo_configurador.xml');
        $this->assertStringContainsString('PRIMARY KEY (referencia)', $xml, 'one configurator per article');
    }
}
