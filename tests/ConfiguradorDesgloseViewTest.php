<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Services\ConfiguradorEvaluador;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorEvaluador.php';

/** CFG-34: desglose de grupos y opcionales del configurador de un artículo. */
final class ConfiguradorDesgloseViewTest extends TestCase
{
    private function render(array $desglose, bool $conPrecios = true, array $editables = [], array $deGrupos = []): string
    {
        $twig = new \Twig\Environment(new \Twig\Loader\ChainLoader([
            new \Twig\Loader\ArrayLoader(['ficha.twig' => '<span class="ficha">{{ opc.nombre }} {{ opc.precio }} {{ tarifa }}</span>']),
            new \Twig\Loader\FilesystemLoader(FS_FOLDER . '/plugins/catalogo_core/View'),
        ]));
        $trans = static fn (string $k, array $p = []): string => $k . ($p === [] ? '' : json_encode($p));
        $twig->addFilter(new \Twig\TwigFilter('trans', $trans));
        $twig->addFunction(new \Twig\TwigFunction('trans', $trans));

        return $twig->render('partials/articulos/configurador_desglose.html.twig', ['desglose' => $desglose, 'con_precios' => $conPrecios]
            + ($editables === [] ? [] : ['editables' => ['plantilla' => 'ficha.twig', 'items' => $editables, 'contexto' => ['tarifa' => 'T1']]])
            + ($deGrupos === [] ? [] : ['editables_grupos' => ['plantilla' => 'ficha.twig', 'items' => $deGrupos, 'contexto' => ['tarifa' => 'T2']]]));
    }

    private function opc(int $id, string $nombre, float $precio = 0.0, array $extra = []): array
    {
        return $extra + ['id' => $id, 'codigo' => 'C' . $id, 'nombre' => $nombre, 'cantidad_min' => 1, 'cantidad_max' => 1, 'precio_unitario' => $precio];
    }

    private function desglose(): array
    {
        $flujo = ['codigo' => 'F', 'prioridad' => 0, 'scope' => 'articulo', 'condiciones' => [], 'acciones' => [
            ['accion' => 'ocultar', 'sujeto_tipo' => 'opcional', 'sujeto_codigo' => 'C21'],
            ['accion' => 'ocultar', 'sujeto_tipo' => 'grupo', 'sujeto_codigo' => 'PATAS'],
        ]];

        return (new ConfiguradorEvaluador())->evaluar([
            'precio_base' => 100.0,
            'grupos' => [
                ['id' => 2, 'codigo' => 'POT_AN', 'nombre' => 'Potencia', 'exclusivo' => true, 'obligatorio' => false, 'origen' => 'configurador', 'orden' => 90,
                    'opcionales' => [$this->opc(20, '230V/50Hz'), $this->opc(21, '115V/60Hz')]],
                ['id' => 3, 'codigo' => 'PATAS', 'nombre' => 'Patas', 'exclusivo' => false, 'obligatorio' => false, 'origen' => 'articulo', 'orden' => 20,
                    'opcionales' => [$this->opc(30, 'Ruedas')]],
            ],
            'sueltos' => [$this->opc(10, 'Cerradura', 46.0, ['orden' => 10, 'origen' => 'configurador'])],
            'flujos' => [$flujo],
        ], []);
    }

    public function test_groups_and_their_options_in_configurator_order(): void
    {
        $html = $this->render($this->desglose());

        $this->assertLessThan(strpos($html, 'Potencia'), strpos($html, 'Cerradura'));
        $this->assertStringContainsString('230V/50Hz', $html);
        $this->assertStringNotContainsString('115V/60Hz', $html, 'what a rule hides is not listed');
        $this->assertStringNotContainsString('ocultos', $html, 'nor counted');
        $this->assertStringNotContainsString('Patas', $html, 'a hidden group is not listed');
        $this->assertStringNotContainsString('Ruedas', $html);
        $this->assertStringContainsString('catalogo-configurador-desglose-elige-uno', $html);
        $this->assertStringContainsString('+46,00', $html);
    }

    public function test_prices_can_be_left_out(): void
    {
        $this->assertStringNotContainsString('+46,00', $this->render($this->desglose(), false));
    }

    public function test_empty_configuration(): void
    {
        $this->assertStringContainsString('catalogo-configurador-sin-opciones', $this->render(['elementos' => []]));
    }

    public function test_the_caller_can_render_loose_options_in_their_place(): void
    {
        $html = $this->render($this->desglose(), false, [10 => ['nombre' => 'Cerradura', 'precio' => '47,00']]);

        $this->assertSame(1, substr_count($html, 'Cerradura'), 'once, as the caller\'s editable item');
        $this->assertStringContainsString('<span class="ficha">Cerradura 47,00 T1</span>', $html);
        $this->assertLessThan(strpos($html, 'Potencia'), strpos($html, 'class="ficha"'), 'in its place of the order');
    }

    public function test_the_caller_can_render_group_options_too(): void
    {
        $html = $this->render($this->desglose(), false, [], [20 => ['nombre' => '230V/50Hz', 'precio' => '12,00']]);

        $this->assertSame(1, substr_count($html, '230V/50Hz'));
        $this->assertStringContainsString('<span class="ficha">230V/50Hz 12,00 T2</span>', $html);
        $this->assertStringContainsString('Cerradura', $html, 'loose options keep the default rendering');
    }
}
