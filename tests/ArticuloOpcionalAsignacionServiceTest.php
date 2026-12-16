<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\model\catalogo_articulo_opcional;
use FSFramework\model\catalogo_articulo_opcional_grupo;
use FSFramework\model\catalogo_flujo_articulo;
use FSFramework\model\tarif_opcional;
use FSFramework\Plugins\catalogo_core\Services\ArticuloOpcionalAsignacionService;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_functions.php';
require_once FS_FOLDER . '/base/fs_model.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional_grupo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_flujo_articulo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ArticuloOpcionalAsignacionService.php';

/** Almacén en memoria de las tres relaciones de un artículo. */
final class AsignacionStore
{
    /** @var array<string, array<int, array{obligatorio:bool, cantidad_max:int}>> */
    public array $opcionales = [];
    /** @var array<string, array<int, bool>> */
    public array $grupos = [];
    /** @var array<string, array<int, true>> */
    public array $flujos = [];
    /** @var list<string> */
    public array $articulos = [];
    /** @var array<string, int> */
    public array $configuradores = [];
    /** @var list<string> */
    public array $falla = [];
    public int $escrituras = 0;
}

final class AsignacionServiceDouble extends ArticuloOpcionalAsignacionService
{
    public ?tarif_opcional $opcionalNuevo = null;

    public function __construct(public AsignacionStore $s)
    {
    }

    protected function filas(string $tabla, string $columnas, string $referencia): array
    {
        $out = [];
        if ($tabla === catalogo_articulo_opcional_grupo::TABLE) {
            foreach ($this->s->grupos[$referencia] ?? [] as $id => $ob) {
                $out[] = ['id_grupo' => $id, 'obligatorio' => $ob ? 't' : 'f'];
            }
        } elseif ($tabla === catalogo_articulo_opcional::TABLE) {
            foreach ($this->s->opcionales[$referencia] ?? [] as $id => $r) {
                $out[] = ['id_opcional' => $id, 'obligatorio' => $r['obligatorio'] ? '1' : '0', 'cantidad_max' => $r['cantidad_max']];
            }
        } else {
            foreach (array_keys($this->s->flujos[$referencia] ?? []) as $id) {
                $out[] = ['id_flujo' => $id];
            }
        }

        return $out;
    }

    /** El grupo 90 trae el opcional 900. */
    protected function opcionales_de(array $referencias): array
    {
        $out = [];
        foreach ($referencias as $ref) {
            $ids = array_keys($this->s->opcionales[$ref] ?? []);
            if (isset($this->s->grupos[$ref][90])) {
                $ids[] = 900;
            }
            foreach ($ids as $id) {
                $out[] = ['referencia' => $ref, 'id_opcional' => (string) $id];
            }
        }

        return $out;
    }

    protected function configuradores_de(array $referencias): array
    {
        return array_intersect_key($this->s->configuradores, array_flip($referencias));
    }

    protected function fijar_configurador(string $referencia, int $idConfigurador): bool
    {
        $this->s->escrituras++;
        $this->s->configuradores[$referencia] = $idConfigurador;

        return true;
    }

    protected function existe_articulo(string $referencia): bool
    {
        return in_array($referencia, $this->s->articulos, true);
    }

    protected function articulo_opcional(): catalogo_articulo_opcional
    {
        return new class($this->s) extends catalogo_articulo_opcional {
            public function __construct(private AsignacionStore $s)
            {
            }

            public function exists_relation($referencia, $id_opcional)
            {
                return isset($this->s->opcionales[$referencia][(int) $id_opcional]);
            }

            public function add($referencia, $id_opcional, bool $obligatorio = false, ?int $cantidad_max = null)
            {
                if (in_array($referencia, $this->s->falla, true)) {
                    return false;
                }
                $this->s->escrituras++;
                $this->s->opcionales[$referencia][(int) $id_opcional] = ['obligatorio' => $obligatorio, 'cantidad_max' => $cantidad_max ?? 1];

                return true;
            }

            public function remove($referencia, $id_opcional)
            {
                if (in_array($referencia, $this->s->falla, true)) {
                    return false;
                }
                $this->s->escrituras++;
                unset($this->s->opcionales[$referencia][(int) $id_opcional]);

                return true;
            }

            public function set_cantidad_max(string $referencia, int $idOpcional, int $cantidadMax): bool
            {
                if (!isset($this->s->opcionales[$referencia][$idOpcional])) {
                    return false;
                }
                $this->s->escrituras++;
                $this->s->opcionales[$referencia][$idOpcional]['cantidad_max'] = $cantidadMax;

                return true;
            }

            public function set_cantidad_min(string $referencia, int $idOpcional, ?int $cantidadMin): bool
            {
                if (!isset($this->s->opcionales[$referencia][$idOpcional])) {
                    return false;
                }
                $this->s->escrituras++;
                if ($cantidadMin === null) {
                    unset($this->s->opcionales[$referencia][$idOpcional]['cantidad_min']);
                } else {
                    $this->s->opcionales[$referencia][$idOpcional]['cantidad_min'] = $cantidadMin;
                }

                return true;
            }

            public function get_cantidades_max_from_articulo(string $referencia): array
            {
                return array_map(static fn (array $r): int => $r['cantidad_max'], $this->s->opcionales[$referencia] ?? []);
            }

            public function get_cantidades_min_from_articulo(string $referencia): array
            {
                $map = [];
                foreach ($this->s->opcionales[$referencia] ?? [] as $id => $r) {
                    if (isset($r['cantidad_min'])) {
                        $map[$id] = $r['cantidad_min'];
                    }
                }

                return $map;
            }
        };
    }

    protected function articulo_grupo(): catalogo_articulo_opcional_grupo
    {
        return new class($this->s) extends catalogo_articulo_opcional_grupo {
            public function __construct(private AsignacionStore $s)
            {
            }

            public function add(string $referencia, int $idGrupo, bool $obligatorio = false): bool
            {
                $this->s->escrituras++;
                $this->s->grupos[$referencia][$idGrupo] = $obligatorio;

                return true;
            }
        };
    }

    protected function flujo_articulo(): catalogo_flujo_articulo
    {
        return new class($this->s) extends catalogo_flujo_articulo {
            public function __construct(private AsignacionStore $s)
            {
            }

            public function add(int $idFlujo, string $referencia): bool
            {
                $this->s->escrituras++;
                $this->s->flujos[$referencia][$idFlujo] = true;

                return true;
            }
        };
    }

    protected function nuevo_opcional(): tarif_opcional
    {
        return $this->opcionalNuevo ?? parent::nuevo_opcional();
    }
}

final class ArticuloOpcionalAsignacionServiceTest extends TestCase
{
    private function servicio(?AsignacionStore $s = null): AsignacionServiceDouble
    {
        $s ??= new AsignacionStore();
        $s->articulos = $s->articulos ?: ['A', 'B', 'C'];

        return new AsignacionServiceDouble($s);
    }

    public function test_cantidad_max_validates_integer_ge_one(): void
    {
        $srv = $this->servicio();
        $srv->s->opcionales['A'][5] = ['obligatorio' => false, 'cantidad_max' => 1];

        foreach (['0', '-1', 'abc', '1.5', '12345', ''] as $malo) {
            $this->assertSame('El máximo debe ser un número entero mayor o igual a 1', $srv->set_cantidad_max('A', 5, $malo), $malo);
        }
        $this->assertSame('', $srv->set_cantidad_max('A', 5, ' 3 '));
        $this->assertSame(3, $srv->s->opcionales['A'][5]['cantidad_max']);
        $this->assertSame('No se pudo guardar el máximo', $srv->set_cantidad_max('A', 99, '2'));
    }

    public function test_cantidad_max_cannot_drop_below_the_minimum(): void
    {
        $srv = $this->servicio();
        $srv->s->opcionales['A'][5] = ['obligatorio' => false, 'cantidad_max' => 6, 'cantidad_min' => 4];

        $this->assertSame('El máximo no puede ser menor que el mínimo (4)', $srv->set_cantidad_max('A', 5, '3'));
        $this->assertSame(6, $srv->s->opcionales['A'][5]['cantidad_max']);
        $this->assertSame('', $srv->set_cantidad_max('A', 5, '4'));
    }

    public function test_cantidad_min_validates_range_and_empty_inherits(): void
    {
        $srv = $this->servicio();
        $srv->s->opcionales['A'][5] = ['obligatorio' => false, 'cantidad_max' => 6];

        foreach (['0', '-1', 'abc', '1.5', '12345'] as $malo) {
            $this->assertSame(
                'El mínimo debe ser un número entero mayor o igual a 1, o vacío para heredarlo',
                $srv->set_cantidad_min('A', 5, $malo),
                $malo
            );
        }
        $this->assertSame('El mínimo no puede ser mayor que el máximo (6)', $srv->set_cantidad_min('A', 5, '7'));
        $this->assertArrayNotHasKey('cantidad_min', $srv->s->opcionales['A'][5]);

        $this->assertSame('', $srv->set_cantidad_min('A', 5, ' 2 '));
        $this->assertSame(2, $srv->s->opcionales['A'][5]['cantidad_min']);

        // Vacío borra el mínimo propio: vuelve a heredarse.
        $this->assertSame('', $srv->set_cantidad_min('A', 5, '  '));
        $this->assertArrayNotHasKey('cantidad_min', $srv->s->opcionales['A'][5]);

        $this->assertSame('No se pudo guardar el mínimo', $srv->set_cantidad_min('A', 99, '1'));
    }

    public function test_crear_opcional_rapido_requires_a_name(): void
    {
        $this->assertSame([0, 'El nombre es obligatorio'], $this->servicio()->crear_opcional_rapido('  ', '5', 'GEN'));
    }

    public function test_crear_opcional_rapido_sets_the_list_price_only_when_positive(): void
    {
        $srv = $this->servicio();
        $opc = new class() extends tarif_opcional {
            /** @var list<array{0:string, 1:float}> */
            public array $preciosFijados = [];

            public function __construct()
            {
            }

            public function get_new_codigo()
            {
                return 'OPC9';
            }

            public function save()
            {
                $this->id = 42;

                return true;
            }

            public function set_precio_tarifa($codtarifa, $precio)
            {
                $this->preciosFijados[] = [$codtarifa, (float) $precio];

                return true;
            }
        };
        $srv->opcionalNuevo = $opc;

        $this->assertSame([42, ''], $srv->crear_opcional_rapido(' Llantas ', '12,5', 'GEN'));
        $this->assertSame('Llantas', $opc->nombre);
        $this->assertTrue($opc->activo);
        $this->assertSame([['GEN', 12.5]], $opc->preciosFijados);

        $opc->preciosFijados = [];
        $srv->crear_opcional_rapido('Gratis', '', 'GEN');
        $this->assertSame([], $opc->preciosFijados);
    }

    public function test_propagar_skips_existing_and_keeps_their_obligatorio(): void
    {
        $srv = $this->servicio();
        $srv->s->opcionales['A'][5] = ['obligatorio' => false, 'cantidad_max' => 1];
        $srv->s->opcionales['B'][5] = ['obligatorio' => true, 'cantidad_max' => 3];

        $this->assertSame('', $srv->propagar('A', 5, ['A', 'B', 'C']));
        $this->assertTrue($srv->s->opcionales['B'][5]['obligatorio']);
        $this->assertSame(3, $srv->s->opcionales['B'][5]['cantidad_max']);
        $this->assertArrayHasKey(5, $srv->s->opcionales['C']);
    }

    public function test_propagables_leaves_out_configurators_and_counts_groups_as_having_it(): void
    {
        $srv = $this->servicio();
        $r = ['obligatorio' => false, 'cantidad_max' => 1];
        $srv->s->opcionales = ['2378' => [5 => $r, 6 => $r, 900 => $r], 'B' => [5 => $r], 'CFG' => [7 => $r]];
        $srv->s->grupos['B'][90] = true;
        $srv->s->configuradores['CFG'] = 1;

        $p = $srv->propagables(['2378', 'B', 'CFG']);

        $this->assertEquals(['2378' => true, 'B' => true], $p['referencias']);
        $this->assertSame([6 => ['B']], $p['faltan'], '5: both have it; 900: B has it through a group; 7: only with a configurator');
        $this->assertSame(['referencias' => [], 'faltan' => []], $srv->propagables(['CFG']));
        $this->assertSame(['referencias' => [], 'faltan' => []], $srv->propagables([]));
    }

    public function test_propagar_requires_the_origin_assignment_and_counts_failures(): void
    {
        $srv = $this->servicio();
        $this->assertSame('El opcional no está asignado a este artículo', $srv->propagar('A', 5, ['B']));

        $srv->s->opcionales['A'][5] = ['obligatorio' => false, 'cantidad_max' => 1];
        $srv->s->falla = ['B', 'C'];
        $this->assertSame('No se pudo asignar el opcional en 2 artículo(s) de la familia', $srv->propagar('A', 5, ['B', 'C']));
    }

    public function test_quitar_de_removes_and_counts_failures(): void
    {
        $srv = $this->servicio();
        $srv->s->opcionales['A'][5] = ['obligatorio' => false, 'cantidad_max' => 1];
        $srv->s->opcionales['B'][5] = ['obligatorio' => false, 'cantidad_max' => 1];

        $this->assertSame('', $srv->quitar_de(5, ['A', 'B', 'A']));
        $this->assertArrayNotHasKey(5, $srv->s->opcionales['A']);

        $srv->s->falla = ['C'];
        $this->assertSame('No se pudo quitar el opcional en 1 artículo(s) de la familia', $srv->quitar_de(5, ['C']));
    }

    public function test_copiar_adds_only_what_is_missing(): void
    {
        $srv = $this->servicio();
        $srv->s->grupos['A'] = [1 => true, 2 => false];
        $srv->s->grupos['B'] = [2 => false];
        $srv->s->opcionales['A'] = [5 => ['obligatorio' => true, 'cantidad_max' => 4]];
        $srv->s->flujos['A'] = [7 => true];

        [$error, $cuenta] = $srv->copiar('A', 'B');

        $this->assertSame('', $error);
        $this->assertSame(['grupos' => 1, 'sueltos' => 1, 'flujos' => 1, 'configurador' => 0, 'fallos' => 0], $cuenta);
        $this->assertSame([2 => false, 1 => true], $srv->s->grupos['B'], 'G2 keeps its obligatorio, G1 arrives mandatory');
        $this->assertSame(['obligatorio' => true, 'cantidad_max' => 4], $srv->s->opcionales['B'][5]);

        [, $otra] = $srv->copiar('A', 'B');
        $this->assertSame(['grupos' => 0, 'sueltos' => 0, 'flujos' => 0, 'configurador' => 0, 'fallos' => 0], $otra, 'idempotent');
    }

    public function test_copiar_rejects_same_or_missing_article_without_writing(): void
    {
        $srv = $this->servicio();
        $srv->s->grupos['A'] = [1 => true];

        $this->assertNotSame('', $srv->copiar('A', 'A')[0]);
        $this->assertNotSame('', $srv->copiar('NOEXISTE', 'B')[0]);
        $this->assertNotSame('', $srv->copiar('', 'B')[0]);
        $this->assertSame(0, $srv->s->escrituras);
    }

    public function test_copiar_takes_the_configurador_only_when_the_target_has_none(): void
    {
        $srv = $this->servicio();
        $srv->s->configuradores = ['A' => 9, 'C' => 4];

        $this->assertSame(1, $srv->copiar('A', 'B')[1]['configurador']);
        $this->assertSame(9, $srv->s->configuradores['B']);

        $this->assertSame(0, $srv->copiar('A', 'C')[1]['configurador']);
        $this->assertSame(4, $srv->s->configuradores['C'], 'an existing configurador is kept');
    }

    public function test_copiar_reports_failures(): void
    {
        $srv = $this->servicio();
        $srv->s->opcionales['A'] = [5 => ['obligatorio' => false, 'cantidad_max' => 1]];
        $srv->s->falla = ['B'];

        [$error, $cuenta] = $srv->copiar('A', 'B');

        $this->assertSame(1, $cuenta['fallos']);
        $this->assertStringContainsString('vuelve a copiar', $error);
    }
}
