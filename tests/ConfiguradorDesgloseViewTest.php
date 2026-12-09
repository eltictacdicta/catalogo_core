<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Services\ConfiguradorEvaluador;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorEvaluador.php';

/** CFG-34: desglose de grupos y opcionales del configurador de un artículo. */
final class ConfiguradorDesgloseViewTest extends TestCase
{
    private function render(array $desglose, bool $conPrecios = true): string
    {
        $twig = new \Twig\Environment(new \Twig\Loader\FilesystemLoader(FS_FOLDER . '/plugins/catalogo_core/View'));
        $trans = static fn (string $k, array $p = []): string => $k . ($p === [] ? '' : json_encode($p));
        $twig->addFilter(new \Twig\TwigFilter('trans', $trans));
        $twig->addFunction(new \Twig\TwigFunction('trans', $trans));

        return $twig->render('partials/articulos/configurador_desglose.html.twig', ['desglose' => $desglose, 'con_precios' => $conPrecios]);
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

        $this->assertLessThan(strpos($html, 'Patas'), strpos($html, 'Cerradura'));
        $this->assertLessThan(strpos($html, 'Potencia'), strpos($html, 'Patas'));
        $this->assertStringContainsString('230V/50Hz', $html);
        $this->assertSame(1, substr_count($html, '115V/60Hz'), 'the hidden option is only in the hover title, not listed');
        $this->assertStringContainsString('catalogo-configurador-desglose-ocultos{&quot;%n%&quot;:1}', $html);
        $this->assertStringContainsString('title="115V/60Hz"', $html, 'the hidden ones are named on hover');
        $this->assertStringContainsString('catalogo-configurador-desglose-grupo-oculto', $html);
        $this->assertStringNotContainsString('Ruedas', $html, 'a hidden group does not list its options');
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
}
