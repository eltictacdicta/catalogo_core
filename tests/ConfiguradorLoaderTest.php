<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Services\ConfiguradorLoader;
use FSFramework\Plugins\catalogo_core\Services\ConfiguradorService;
use FSFramework\Plugins\catalogo_core\Services\FlujoResolver;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_functions.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/FlujoResolver.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorEvaluador.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorLoader.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorService.php';

/**
 * Doble de BD que responde por tabla y apunta cada consulta.
 */
final class ConfiguradorLoaderFakeDb
{
    /** @var list<string> */
    public array $selects = [];
    /** @var list<string> */
    public array $writes = [];

    /** @param array<string, list<array<string, mixed>>> $tablas */
    public function __construct(public array $tablas)
    {
    }

    public function var2str($v): string
    {
        if ($v === null) {
            return 'NULL';
        }
        if (is_bool($v)) {
            return $v ? 'TRUE' : 'FALSE';
        }

        return "'" . addslashes((string) $v) . "'";
    }

    public function select($sql, $params = [])
    {
        $this->selects[] = $sql;
        // Orden: la consulta de sueltos menciona la tabla puente en su NOT EXISTS.
        foreach (['catalogo_opcional_precios', 'catalogo_articulo_opcional', 'catalogo_opcional_grupo_rel',
            'catalogo_articulo_opcional_grupo', 'articulos'] as $tabla) {
            if (str_contains($sql, 'FROM ' . $tabla . ' ') || str_contains($sql, 'JOIN ' . $tabla . ' ')) {
                // Como fs_db2: sin filas devuelve false, no [].
                return ($this->tablas[$tabla] ?? []) ?: false;
            }
        }

        return [];
    }

    public function exec($sql, $transaction = null, $params = [], $batch = false)
    {
        $this->writes[] = $sql;

        return true;
    }
}

final class ConfiguradorLoaderTest extends TestCase
{
    /** @return array<string, list<array<string, mixed>>> */
    private function tablas(int $grupos, int $porGrupo): array
    {
        $g = [];
        $m = [];
        $precios = [];
        for ($i = 1; $i <= $grupos; $i++) {
            $g[] = ['id' => $i, 'codigo' => 'G' . $i, 'codigo_externo' => null, 'nombre' => 'G' . $i,
                'exclusivo' => 't', 'obligatorio_en_articulo' => 'f'];
            for ($j = 1; $j <= $porGrupo; $j++) {
                $id = $i * 100 + $j;
                $m[] = ['id_grupo' => $i, 'rel_codigo_externo' => null, 'id' => $id, 'codigo' => 'O' . $id,
                    'nombre' => 'O' . $id, 'precio' => 10, 'tipo_precio' => 'fijo', 'porcentaje' => null,
                    'cantidad_min' => 1, 'cantidad_max' => 1];
                $precios[] = ['id_opcional' => $id, 'precio' => 12, 'porcentaje' => null];
            }
        }

        return [
            'articulos' => [['codfamilia' => 'FAM']],
            'catalogo_articulo_opcional_grupo' => $g,
            'catalogo_opcional_grupo_rel' => $m,
            'catalogo_articulo_opcional' => [],
            'catalogo_opcional_precios' => $precios,
        ];
    }

    private function loader(ConfiguradorLoaderFakeDb $db): ConfiguradorLoader
    {
        $flujos = new class($db) extends FlujoResolver {
            public function __construct(private object $fake)
            {
            }

            protected function db(): object
            {
                return $this->fake;
            }
        };

        return new ConfiguradorLoader($db, $flujos);
    }

    public function test_query_count_does_not_grow_with_groups_and_options(): void
    {
        $small = new ConfiguradorLoaderFakeDb($this->tablas(1, 1));
        $this->loader($small)->cargar('REF', 'GEN', 100.0);
        $big = new ConfiguradorLoaderFakeDb($this->tablas(20, 10));
        $datos = $this->loader($big)->cargar('REF', 'GEN', 100.0);

        $this->assertCount(20, $datos['grupos']);
        $this->assertCount(10, $datos['grupos'][19]['opcionales']);
        $this->assertSame(count($small->selects), count($big->selects));
        $this->assertSame([], $big->writes, 'the loader is read-only');
    }

    public function test_article_without_configuration_loads_empty(): void
    {
        $datos = $this->loader(new ConfiguradorLoaderFakeDb([]))->cargar('REF', 'GEN', 10.0);

        $this->assertSame([], $datos['grupos']);
        $this->assertSame([], $datos['sueltos']);
        $this->assertSame('', $datos['codfamilia']);
    }

    public function test_list_price_wins_and_percentage_uses_the_base(): void
    {
        $tablas = $this->tablas(1, 2);
        $tablas['catalogo_opcional_grupo_rel'][1]['tipo_precio'] = 'porcentaje';
        $tablas['catalogo_opcional_grupo_rel'][1]['porcentaje'] = 5;
        $tablas['catalogo_opcional_precios'][1] = ['id_opcional' => 102, 'precio' => 0, 'porcentaje' => 10];
        $datos = $this->loader(new ConfiguradorLoaderFakeDb($tablas))->cargar('REF', 'GEN', 250.0);

        $this->assertSame(12.0, $datos['grupos'][0]['opcionales'][0]['precio_unitario'], 'list price over base price');
        $this->assertSame(25.0, $datos['grupos'][0]['opcionales'][1]['precio_unitario'], 'list percentage over the base');
    }

    public function test_service_is_read_only_and_returns_the_contract(): void
    {
        $db = new ConfiguradorLoaderFakeDb($this->tablas(1, 1));
        $r = (new ConfiguradorService($this->loader($db)))->evaluar('REF', 'GEN', [['id_grupo' => 1, 'id_opcional' => 101, 'cantidad' => 1]], 100.0);

        $this->assertSame([], $db->writes);
        $this->assertTrue($r['valido']);
        $this->assertSame(112.0, $r['precio_total']);
    }
}
