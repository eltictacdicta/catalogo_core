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
        foreach (['catalogo_opcional_componentes', 'catalogo_opcional_grupo_equivalencias', 'catalogo_articulo_opcional_precios', 'catalogo_opcional_precios', 'catalogo_configurador_opcionales', 'catalogo_configurador_grupos',
            'catalogo_articulo_opcional', 'catalogo_opcional_grupo_rel', 'catalogo_articulo_opcional_grupo', 'articulos'] as $tabla) {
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
                // id_grupo is the frozen legacy column of catalogo_opcionales (always 1 here);
                // the membership comes from the bridge alias rel_id_grupo.
                $m[] = ['id_grupo' => 1, 'rel_id_grupo' => $i, 'rel_codigo_externo' => null, 'id' => $id, 'codigo' => 'O' . $id,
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

    /** Configurador 9 con el grupo 1 (no obligatorio) y el suelto 50; el artículo tiene el grupo 1 obligatorio y el grupo 2. */
    private function tablasConConfigurador(bool $activo = true): array
    {
        $tablas = $this->tablas(2, 1);
        $tablas['articulos'] = [['codfamilia' => 'FAM', 'id_configurador' => 9, 'configurador_activo' => $activo ? 't' : 'f']];
        $tablas['catalogo_configurador_grupos'] = [$tablas['catalogo_articulo_opcional_grupo'][0] + ['obligatorio_cfg' => 'f']];
        $tablas['catalogo_articulo_opcional_grupo'][0]['obligatorio_en_articulo'] = 't';
        $tablas['catalogo_configurador_opcionales'] = [[
            'id' => 50, 'codigo' => 'ALF', 'nombre' => 'Alfombra', 'precio' => 5, 'tipo_precio' => 'fijo', 'porcentaje' => null,
            'cantidad_min' => 1, 'cantidad_max' => 9, 'obligatorio_cfg' => 't', 'cantidad_min_cfg' => 2, 'cantidad_max_cfg' => null,
        ]];

        return $tablas;
    }

    public function test_configurador_and_direct_assignments_are_merged_and_direct_wins(): void
    {
        $datos = $this->loader(new ConfiguradorLoaderFakeDb($this->tablasConConfigurador()))->cargar('REF', 'GEN', 100.0);

        $this->assertSame(9, $datos['id_configurador']);
        $this->assertSame([1, 2], array_column($datos['grupos'], 'id'), 'configurador groups first, then the missing direct ones');
        $this->assertTrue($datos['grupos'][0]['obligatorio'], 'the direct obligatorio wins');
        $this->assertSame('articulo', $datos['grupos'][0]['origen']);
        $this->assertSame('articulo', $datos['grupos'][1]['origen']);
        $suelto = $datos['sueltos'][0];
        $this->assertSame(['configurador', true, 2, 9], [$suelto['origen'], $suelto['obligatorio'], $suelto['cantidad_min'], $suelto['cantidad_max']],
            'configurador min, opcional max (null in the configurador = inherit)');
    }

    public function test_inactive_configurador_is_ignored(): void
    {
        $datos = $this->loader(new ConfiguradorLoaderFakeDb($this->tablasConConfigurador(false)))->cargar('REF', 'GEN', 100.0);

        $this->assertSame(0, $datos['id_configurador']);
        $this->assertSame([], $datos['sueltos']);
        $this->assertSame([1, 2], array_column($datos['grupos'], 'id'), 'only the direct groups remain');
        $this->assertSame(['articulo', 'articulo'], array_column($datos['grupos'], 'origen'));
    }

    public function test_query_count_stays_fixed_with_a_configurador(): void
    {
        $small = new ConfiguradorLoaderFakeDb($this->tablasConConfigurador());
        $this->loader($small)->cargar('REF', 'GEN', 100.0);
        $big = new ConfiguradorLoaderFakeDb($this->tablas(20, 10) + []);
        $big->tablas['articulos'] = [['codfamilia' => 'FAM', 'id_configurador' => 9, 'configurador_activo' => 't']];
        $big->tablas['catalogo_configurador_grupos'] = array_slice($big->tablas['catalogo_articulo_opcional_grupo'], 0, 10);
        $big->tablas['catalogo_configurador_opcionales'] = $small->tablas['catalogo_configurador_opcionales'];
        $this->loader($big)->cargar('REF', 'GEN', 100.0);

        $this->assertSame(count($small->selects), count($big->selects));
    }

    public function test_group_range_is_narrowed_by_the_article(): void
    {
        $tablas = $this->tablasConConfigurador();
        // Grupo 1: base 1–6; configurador sin rango; artículo con máximo 4.
        $tablas['catalogo_configurador_grupos'][0] += ['cantidad_min' => 1, 'cantidad_max' => 6, 'cmin_cfg' => null, 'cmax_cfg' => null];
        $tablas['catalogo_articulo_opcional_grupo'][0] += ['cantidad_min' => 1, 'cantidad_max' => 6, 'cmin_art' => null, 'cmax_art' => 4];
        $datos = $this->loader(new ConfiguradorLoaderFakeDb($tablas))->cargar('REF', 'GEN', 100.0);

        $this->assertSame([1, 4], [$datos['grupos'][0]['cantidad_min'], $datos['grupos'][0]['cantidad_max']]);
        $this->assertSame([null, null], [$datos['grupos'][1]['cantidad_min'], $datos['grupos'][1]['cantidad_max']], 'no range anywhere = no range');
    }

    public function test_range_resolution_is_field_by_field(): void
    {
        $this->assertSame([1, 4], ConfiguradorLoader::resolver_rango([null, 4], [null, null], [1, 6]));
        $this->assertSame([2, 6], ConfiguradorLoader::resolver_rango([null, null], [2, null], [1, 6]));
        $this->assertSame([3, 3], ConfiguradorLoader::resolver_rango([5, 3]), 'min > max collapses to max');
        $this->assertSame([1, 1], ConfiguradorLoader::resolver_rango([null, null]), 'nothing set = exactly one');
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

    public function test_the_article_price_wins_over_the_list_and_the_percentage(): void
    {
        $tablas = $this->tablas(1, 3);
        $tablas['catalogo_opcional_grupo_rel'][1]['tipo_precio'] = 'porcentaje';
        $tablas['catalogo_opcional_grupo_rel'][1]['porcentaje'] = 5;
        $tablas['catalogo_articulo_opcional_precios'] = [
            ['id_opcional' => 101, 'precio' => 47],
            ['id_opcional' => 102, 'precio' => 30],
        ];
        $db = new ConfiguradorLoaderFakeDb($tablas);
        $datos = $this->loader($db)->cargar('REF', 'GEN', 250.0);

        $opcionales = $datos['grupos'][0]['opcionales'];
        $this->assertSame(47.0, $opcionales[0]['precio_unitario'], 'article price over the list price');
        $this->assertSame(30.0, $opcionales[1]['precio_unitario'], 'article price over the percentage');
        $this->assertSame(12.0, $opcionales[2]['precio_unitario'], 'no article price: the list price');
        $consulta = implode("\n", array_filter($db->selects, fn ($q) => str_contains($q, 'catalogo_articulo_opcional_precios')));
        $this->assertStringContainsString("referencia = 'REF'", $consulta);
        $this->assertStringContainsString("codlista = 'GEN'", $consulta);
    }

    /** Como en SAP, el recargo va por modelo: un % propio del artículo se aplica sobre su base. */
    public function test_the_article_percentage_applies_over_the_base(): void
    {
        $tablas = $this->tablas(1, 3);
        $tablas['catalogo_articulo_opcional_precios'] = [
            ['id_opcional' => 101, 'precio' => 0, 'porcentaje' => 6],
            ['id_opcional' => 102, 'precio' => 0, 'porcentaje' => null],
        ];
        $db = new ConfiguradorLoaderFakeDb($tablas);
        $opcionales = $this->loader($db)->cargar('REF', 'GEN', 250.0)['grupos'][0]['opcionales'];

        $this->assertSame(15.0, $opcionales[0]['precio_unitario'], '6 % of 250 for this article');
        $this->assertSame(0.0, $opcionales[1]['precio_unitario'], 'own 0 = no increment');
        $this->assertSame(12.0, $opcionales[2]['precio_unitario'], 'no article price: the list price');
    }

    public function test_service_is_read_only_and_returns_the_contract(): void
    {
        $db = new ConfiguradorLoaderFakeDb($this->tablas(1, 1));
        $r = (new ConfiguradorService($this->loader($db)))->evaluar('REF', 'GEN', [['id_grupo' => 1, 'id_opcional' => 101, 'cantidad' => 1]], 100.0);

        $this->assertSame([], $db->writes);
        $this->assertTrue($r['valido']);
        $this->assertSame(112.0, $r['precio_total']);
    }
    public function test_members_carry_their_equivalences_with_a_fixed_query(): void
    {
        $tablas = $this->tablas(2, 2);
        $tablas['catalogo_opcional_grupo_equivalencias'] = [
            ['id_grupo' => 1, 'id_opcional' => 101, 'caracteristica' => 'E_TENSI', 'valor' => '380'],
            ['id_grupo' => 1, 'id_opcional' => 101, 'caracteristica' => 'E_FRECU', 'valor' => '02'],
        ];
        $db = new ConfiguradorLoaderFakeDb($tablas);
        $datos = $this->loader($db)->cargar('REF', 'GEN', 100.0);

        $porId = array_column($datos['grupos'][0]['opcionales'], null, 'id');
        $this->assertSame([
            ['caracteristica' => 'E_TENSI', 'valor' => '380'],
            ['caracteristica' => 'E_FRECU', 'valor' => '02'],
        ], $porId[101]['equivalencias']);
        $this->assertSame([], $porId[102]['equivalencias']);
        $this->assertCount(1, array_filter($db->selects, static fn (string $q): bool => str_contains($q, 'catalogo_opcional_grupo_equivalencias')));
    }

    public function test_options_carry_their_composition_with_one_query(): void
    {
        $tablas = $this->tablas(2, 2);
        $tablas['catalogo_opcional_componentes'] = [
            ['id_opcional' => 101, 'tipo' => 'lote', 'referencia_pieza' => '705X16', 'cantidad' => 2, 'orden' => 0],
            ['id_opcional' => 101, 'tipo' => 'lote', 'referencia_pieza' => '705X17', 'cantidad' => 2, 'orden' => 1],
        ];
        $db = new ConfiguradorLoaderFakeDb($tablas);
        $datos = $this->loader($db)->cargar('REF', 'GEN', 100.0);

        $porId = array_column($datos['grupos'][0]['opcionales'], null, 'id');
        $this->assertSame('lote', $porId[101]['composicion']);
        $this->assertSame([['referencia' => '705X16', 'cantidad' => 2], ['referencia' => '705X17', 'cantidad' => 2]], $porId[101]['componentes']);
        $this->assertNull($porId[102]['composicion']);
        $this->assertSame([], $porId[102]['componentes']);
        $this->assertCount(1, array_filter($db->selects, static fn (string $q): bool => str_contains($q, 'catalogo_opcional_componentes')));
    }

    public function test_configurador_order_reaches_groups_and_loose_options(): void
    {
        $tablas = $this->tablasConConfigurador();
        $tablas['catalogo_configurador_grupos'][0]['orden_cfg'] = 40;
        $tablas['catalogo_configurador_opcionales'][0]['orden_cfg'] = 15;
        $db = new ConfiguradorLoaderFakeDb($tablas);
        $datos = $this->loader($db)->cargar('REF', 'GEN', 100.0);

        $this->assertSame(40, $datos['grupos'][0]['orden']);
        $this->assertNull($datos['grupos'][1]['orden'], 'a direct-only group has no configurador order');
        $this->assertSame(15, $datos['sueltos'][0]['orden']);
        $sql = implode("\n", $db->selects);
        $this->assertStringContainsString('cg.orden AS orden_cfg', $sql);
        $this->assertStringContainsString('co.orden AS orden_cfg', $sql);
    }

    public function test_direct_loose_option_keeps_the_configurador_order(): void
    {
        $tablas = $this->tablasConConfigurador();
        $tablas['catalogo_configurador_opcionales'][0]['orden_cfg'] = 15;
        $tablas['catalogo_articulo_opcional'] = [
            $tablas['catalogo_configurador_opcionales'][0] + ['obligatorio_en_articulo' => 'f', 'cantidad_max_articulo' => 3, 'cantidad_min_articulo' => null],
            ['id' => 60, 'codigo' => 'SOLO', 'nombre' => 'Solo del artículo', 'precio' => 1, 'tipo_precio' => 'fijo', 'porcentaje' => null,
                'cantidad_min' => 1, 'cantidad_max' => 1, 'obligatorio_en_articulo' => 'f', 'cantidad_max_articulo' => 1, 'cantidad_min_articulo' => null],
        ];
        $datos = $this->loader(new ConfiguradorLoaderFakeDb($tablas))->cargar('REF', 'GEN', 100.0);

        $porId = array_column($datos['sueltos'], null, 'id');
        $this->assertSame([15, 'articulo'], [$porId[50]['orden'], $porId[50]['origen']]);
        $this->assertNull($porId[60]['orden']);
    }
}
