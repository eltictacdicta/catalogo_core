<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Services\ConfiguradorEvaluador;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorEvaluador.php';

/** CFG-35: una sola lista de opciones en la ficha, con los controles en la fila. */
final class OpcionalesListaViewTest extends TestCase
{
    private function render(array $desglose, array $gruposDirectos = [], array $opcionalesDirectos = [], array $extra = []): string
    {
        $loader = new \Twig\Loader\FilesystemLoader();
        $loader->addPath(FS_FOLDER . '/plugins/catalogo_core/View', 'catalogo_core');
        $twig = new \Twig\Environment($loader, ['strict_variables' => false]);
        $trans = static fn (string $k, array $p = []): string => $k . ($p === [] ? '' : json_encode($p));
        $twig->addFilter(new \Twig\TwigFilter('trans', $trans));
        $twig->addFunction(new \Twig\TwigFunction('trans', $trans));

        $fsc = new class ($desglose, $gruposDirectos, $opcionalesDirectos, $extra) {
            public ?object $configurador_articulo;
            public array $grupos_sin_desglose;
            public array $opcionales_sin_desglose;
            public array $rangos_grupo = [];
            public array $composiciones = [];
            public array $cantidades_min = [];
            public array $cantidades_max = [];
            public ?object $articulo = null;
            public ?string $lista_precio_defecto = null;

            public function __construct(public ?array $desglose_configurador, public array $grupos_directos, public array $opcionales_directos, array $extra)
            {
                $this->configurador_articulo = new class {
                    public string $codigo = 'ABT';
                    public function url(): string { return 'index.php?page=ventas_configurador&id=1'; }
                };
                $this->grupos_sin_desglose = $extra['grupos_sin_desglose'] ?? [];
                $this->opcionales_sin_desglose = $extra['opcionales_sin_desglose'] ?? [];
            }

            public function url(): string { return 'index.php?page=ventas_articulo&ref=X'; }
        };

        return $twig->render('@catalogo_core/partials/articulos/opcionales_lista.html.twig', ['fsc' => $fsc]);
    }

    private function opc(int $id, string $nombre, array $extra = []): array
    {
        return $extra + ['id' => $id, 'codigo' => 'C' . $id, 'nombre' => $nombre, 'cantidad_min' => 1, 'cantidad_max' => 1, 'precio_unitario' => 10.0];
    }

    private function directoOpcional(int $id, string $nombre): object
    {
        return new class ($id, $nombre) {
            public string $codigo;
            public int $cantidad_min = 1;
            public bool $obligatorio_en_articulo = false;
            public function __construct(public int $id, public string $nombre) { $this->codigo = 'C' . $id; }
            public function precio_para_articulo(): float { return 12.0; }
            public function es_precio_porcentaje(): bool { return $this->id === 40; }
            public function etiqueta_precio_lista(): string { return '10%'; }
        };
    }

    private function directoGrupo(int $id, string $nombre): object
    {
        return (object) ['id' => $id, 'codigo' => 'G' . $id, 'nombre' => $nombre, 'exclusivo' => true,
            'cantidad_min' => null, 'cantidad_max' => null, 'obligatorio_en_articulo' => false];
    }

    private function desglose(): array
    {
        return (new ConfiguradorEvaluador())->evaluar([
            'precio_base' => 0.0,
            'grupos' => [
                ['id' => 2, 'codigo' => 'POT_ABT', 'nombre' => 'Potencia', 'exclusivo' => true, 'obligatorio' => false, 'origen' => 'configurador', 'orden' => 90,
                    'opcionales' => [$this->opc(20, '230V/50Hz'), $this->opc(21, '115V/60Hz')]],
                ['id' => 3, 'codigo' => 'G3', 'nombre' => 'Parrilla', 'exclusivo' => true, 'obligatorio' => false, 'origen' => 'articulo', 'orden' => 10,
                    'opcionales' => [$this->opc(30, 'Bandeja')]],
            ],
            'sueltos' => [
                $this->opc(10, 'Esterilizador', ['orden' => 20, 'origen' => 'articulo']),
                $this->opc(11, 'Cerradura', ['orden' => 30, 'origen' => 'configurador']),
            ],
            'flujos' => [['codigo' => 'F', 'prioridad' => 0, 'scope' => 'articulo', 'condiciones' => [], 'acciones' => [
                ['accion' => 'ocultar', 'sujeto_tipo' => 'opcional', 'sujeto_codigo' => 'C21'],
            ]]],
        ], []);
    }

    public function test_each_option_appears_once_with_its_controls_in_order(): void
    {
        $html = $this->render($this->desglose(), [3 => $this->directoGrupo(3, 'Parrilla')], [10 => $this->directoOpcional(10, 'Esterilizador')]);

        foreach (['Parrilla', 'Bandeja', 'Esterilizador', 'Cerradura', 'Potencia', '230V/50Hz'] as $nombre) {
            $this->assertSame(1, substr_count($html, '>' . $nombre . '<') + substr_count($html, $nombre . ' <'), $nombre . ' is listed once');
        }
        $this->assertLessThan(strpos($html, 'Esterilizador'), strpos($html, 'Parrilla'));
        $this->assertLessThan(strpos($html, 'Cerradura'), strpos($html, 'Esterilizador'));
        $this->assertLessThan(strpos($html, 'Potencia'), strpos($html, 'Cerradura'));

        $this->assertStringContainsString('"remove_grupo_articulo": "1", "id_grupo": "3"', $html);
        $this->assertStringContainsString('partial=quitar_opcional&amp;ajax=1&amp;id_opcional=10"', $html, 'remove opens the «Quitar opcional» modal');
        $this->assertStringNotContainsString('"id_grupo": "2"', $html, 'the configurator group has no article controls');
        $this->assertStringNotContainsString('"id_opcional": "11"', $html, 'the configurator option has no article controls');
        $this->assertStringNotContainsString('id_opcional=11"', $html);
        $this->assertSame(2, substr_count($html, 'catalogo-configurador-lista-del-configurador'));
        $this->assertStringContainsString('index.php?page=ventas_configurador&amp;id=1', $html);
        $this->assertStringNotContainsString('115V/60Hz', $html, 'what a rule hides is not listed');
        $this->assertStringNotContainsString('ocult', $html);
    }

    public function test_one_price_column_and_every_row_fits_it(): void
    {
        $html = $this->render($this->desglose(), [3 => $this->directoGrupo(3, 'Parrilla')], [10 => $this->directoOpcional(10, 'Esterilizador')]);

        $this->assertSame(6, preg_match_all('#<th[ >]#', (string) strstr(strstr($html, '<thead>'), '</thead>', true)));
        $this->assertStringNotContainsString('optional-calculated-price', $html);
        preg_match('#<tr class="cfg-fila-suelto">\s*<td>\s*Esterilizador.*?</tr>#s', $html, $fila);
        $this->assertStringContainsString('12,00', $fila[0], 'the price this article pays');
        $this->assertStringNotContainsString('10,00', $fila[0], 'not the base price beside it');

        preg_match_all('#<tr[^>]*>(.*?)</tr>#s', (string) strstr($html, '<tbody>'), $filas);
        foreach ($filas[1] as $fila) {
            preg_match_all('#<td(?:[^>]*colspan="(\d+)")?[^>]*>#', $fila, $celdas);
            $ancho = array_sum(array_map(static fn (string $c): int => $c === '' ? 1 : (int) $c, $celdas[1]));
            $this->assertSame(6, $ancho, 'row width: ' . substr(trim(strip_tags($fila)), 0, 40));
        }
    }

    public function test_a_percentage_price_shows_the_percentage_under_the_amount(): void
    {
        $html = $this->render(['elementos' => []], [], [], ['opcionales_sin_desglose' => [$this->directoOpcional(40, 'Pintura')]]);

        $this->assertStringContainsString('12,00', $html);
        $this->assertStringContainsString('10%', $html);
    }

    public function test_assigned_items_the_configurator_does_not_show_still_get_a_row(): void
    {
        $html = $this->render(['elementos' => []], [], [], [
            'grupos_sin_desglose' => [$this->directoGrupo(5, 'Vacío')],
            'opcionales_sin_desglose' => [$this->directoOpcional(40, 'Inactivo')],
        ]);

        $this->assertStringContainsString('"remove_grupo_articulo": "1", "id_grupo": "5"', $html);
        $this->assertStringContainsString('partial=quitar_opcional&amp;ajax=1&amp;id_opcional=40"', $html, 'remove opens the «Quitar opcional» modal');
        $this->assertStringContainsString('catalogo-configurador-lista-sin-desglose', $html);
        $this->assertStringNotContainsString('catalogo-configurador-sin-opciones', $html);
    }

    public function test_empty_list(): void
    {
        $this->assertStringContainsString('catalogo-configurador-sin-opciones', $this->render(['elementos' => []]));
    }

    public function test_ids_del_desglose(): void
    {
        [$grupos, $sueltos] = ConfiguradorEvaluador::ids_del_desglose($this->desglose());

        $this->assertSame([3, 2], array_keys($grupos));
        $this->assertSame([10, 11], array_keys($sueltos));
        $this->assertSame([[], []], ConfiguradorEvaluador::ids_del_desglose(null));
    }

    public function test_a_hidden_configurator_item_is_not_listed_but_an_own_one_keeps_its_controls(): void
    {
        $d = (new ConfiguradorEvaluador())->evaluar([
            'precio_base' => 0.0,
            'grupos' => [
                ['id' => 2, 'codigo' => 'POT', 'nombre' => 'Potencia', 'exclusivo' => true, 'obligatorio' => false, 'origen' => 'configurador', 'orden' => 10,
                    'opcionales' => [$this->opc(20, '230V')]],
            ],
            'sueltos' => [
                $this->opc(11, 'Cerradura', ['orden' => 20, 'origen' => 'configurador']),
                $this->opc(12, 'Propio', ['orden' => 30, 'origen' => 'articulo']),
            ],
            'flujos' => [['codigo' => 'F', 'prioridad' => 0, 'scope' => 'articulo', 'condiciones' => [], 'acciones' => [
                ['accion' => 'ocultar', 'sujeto_tipo' => 'grupo', 'sujeto_codigo' => 'POT'],
                ['accion' => 'ocultar', 'sujeto_tipo' => 'opcional', 'sujeto_codigo' => 'C11'],
                ['accion' => 'ocultar', 'sujeto_tipo' => 'opcional', 'sujeto_codigo' => 'C12'],
            ]]],
        ], []);
        $html = $this->render($d, [], [12 => $this->directoOpcional(12, 'Propio')]);

        $this->assertStringNotContainsString('Potencia', $html);
        $this->assertStringNotContainsString('230V', $html);
        $this->assertStringNotContainsString('Cerradura', $html);
        $this->assertStringContainsString('partial=quitar_opcional&amp;ajax=1&amp;id_opcional=12"', $html, 'remove opens the «Quitar opcional» modal');
    }
}
