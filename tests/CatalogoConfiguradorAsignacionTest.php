<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\model\catalogo_configurador;
use FSFramework\Plugins\catalogo_core\Services\ConfiguradorAsignacionService;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_functions.php';
require_once FS_FOLDER . '/base/fs_model.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorAsignacionService.php';

/** Memoria compartida: configuradores existentes, artículos y asignaciones. */
final class ConfiguradorAsignacionStore
{
    /** @var list<int> */
    public array $configuradores = [9, 4];
    /** @var array<string, string> referencia => codfamilia */
    public array $articulos = [];
    /** @var array<string, int> */
    public array $asignaciones = [];
}

final class ConfiguradorAsignacionDouble extends ConfiguradorAsignacionService
{
    public function __construct(public ConfiguradorAsignacionStore $s)
    {
    }

    protected function configurador_model(): catalogo_configurador
    {
        return new class($this->s) extends catalogo_configurador {
            public function __construct(private ConfiguradorAsignacionStore $s)
            {
            }

            public function get($id)
            {
                return in_array((int) $id, $this->s->configuradores, true) ? $this : false;
            }

            public function ids_de_articulos(array $referencias): array
            {
                return array_intersect_key($this->s->asignaciones, array_flip($referencias));
            }

            public function set_de_articulo(string $referencia, ?int $idConfigurador): bool
            {
                if ($idConfigurador === null) {
                    unset($this->s->asignaciones[$referencia]);
                } else {
                    $this->s->asignaciones[$referencia] = $idConfigurador;
                }

                return true;
            }
        };
    }

    protected function articulos_existentes(array $referencias): array
    {
        return array_values(array_intersect($referencias, array_keys($this->s->articulos)));
    }

    protected function referencias_familia(string $codfamilia): array
    {
        return array_keys(array_filter($this->s->articulos, static fn (string $f): bool => $f === $codfamilia));
    }
}

final class CatalogoConfiguradorAsignacionTest extends TestCase
{
    private function servicio(): ConfiguradorAsignacionDouble
    {
        $s = new ConfiguradorAsignacionStore();
        $s->articulos = ['A' => 'F', 'B' => 'F', 'D' => 'F', 'X' => 'G'];

        return new ConfiguradorAsignacionDouble($s);
    }

    public function test_bulk_assignment_never_overrides_another_configurador(): void
    {
        $srv = $this->servicio();
        $srv->s->asignaciones = ['B' => 9, 'D' => 4];

        [$error, $cuenta] = $srv->asignar(9, ['A', 'B', 'D', 'NOPE', 'A', ' ']);

        $this->assertSame('', $error);
        $this->assertSame(['asignados' => 1, 'ya' => 1, 'saltados' => 1, 'no_encontrados' => 1], $cuenta);
        $this->assertSame(['B' => 9, 'D' => 4, 'A' => 9], $srv->s->asignaciones);
    }

    public function test_family_assignment_is_a_one_shot_action(): void
    {
        $srv = $this->servicio();

        [, $cuenta] = $srv->asignar_familia(9, 'F');
        $this->assertSame(3, $cuenta['asignados']);

        // An article that joins the family later does not inherit it.
        $srv->s->articulos['NUEVO'] = 'F';
        $this->assertArrayNotHasKey('NUEVO', $srv->s->asignaciones);
        $this->assertArrayNotHasKey('X', $srv->s->asignaciones);
        $this->assertNotSame('', $srv->asignar_familia(9, ' ')[0]);
    }

    public function test_unknown_configurador_is_rejected_without_writing(): void
    {
        $srv = $this->servicio();

        $this->assertNotSame('', $srv->asignar(77, ['A'])[0]);
        $this->assertNotSame('', $srv->fijar('A', 77));
        $this->assertSame([], $srv->s->asignaciones);
    }

    public function test_from_the_article_the_configurador_is_replaced_or_removed(): void
    {
        $srv = $this->servicio();
        $srv->s->asignaciones = ['A' => 4];

        $this->assertSame('', $srv->fijar('A', 9));
        $this->assertSame(9, $srv->s->asignaciones['A']);
        $this->assertSame('', $srv->fijar('A', null));
        $this->assertArrayNotHasKey('A', $srv->s->asignaciones);
    }

    public function test_quitar_only_removes_its_own_configurador(): void
    {
        $srv = $this->servicio();
        $srv->s->asignaciones = ['A' => 4];

        $this->assertNotSame('', $srv->quitar(9, 'A'));
        $this->assertSame(4, $srv->s->asignaciones['A']);
        $this->assertSame('', $srv->quitar(4, 'A'));
        $this->assertSame([], $srv->s->asignaciones);
    }

    public function test_summary_text(): void
    {
        $this->assertSame(
            '2 asignado(s), 1 ya lo tenían, 1 saltado(s) porque ya usan otro configurador.',
            ConfiguradorAsignacionService::resumen(['asignados' => 2, 'ya' => 1, 'saltados' => 1, 'no_encontrados' => 0])
        );
    }
}
