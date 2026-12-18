<?php

/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public License
 * along with this program. If not, see <http://www.gnu.org/licenses/>.
 */

namespace Tests\Plugins\catalogo_core;

use FSFramework\model\catalogo_traduccion_revision;
use FSFramework\Plugins\catalogo_core\Services\RevisionTraducciones;
use FSFramework\Plugins\catalogo_core\Services\TraduccionesCatalogo;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_model.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/RevisionTraducciones.php';

class RevisionTraduccionesTest extends TestCase
{
    private TraduccionesCatalogo $catalogo;

    private RevisionTraducciones $servicio;

    protected function setUp(): void
    {
        $this->catalogo = new class() extends TraduccionesCatalogo {
            /** @var array<string, array<string, array{string, string}>> tipo => clave => [origen, traducción] */
            public array $textos = [
                'articulos' => ['A/1' => ['Vitrina 90', ''], 'A/2' => ['Mesa', '']],
                'grupos' => ['C_COLOR' => ['Color', ''], 'C_PUERTA' => ['Puerta', 'Porte'], 'C_OTRO' => ['Otro', '']],
            ];

            public function __construct()
            {
            }

            public function idiomas(): array
            {
                return ['fr_FR' => 'Français'];
            }

            public function textos(string $tipo, string $idioma, bool $soloFaltan): array
            {
                $filas = [];
                foreach ($this->textos[$tipo] ?? [] as $clave => [$origen, $texto]) {
                    $filas[] = ['clave' => $clave, 'origen' => $origen, 'texto' => $texto, 'falta' => $texto === '', 'maximo' => 100];
                }

                return $filas;
            }

            public function una(string $tipo, string $idioma, string $clave): ?array
            {
                return array_column($this->textos($tipo, $idioma, false), null, 'clave')[$clave] ?? null;
            }

            public function guardar(string $tipo, string $idioma, string $clave, string $texto): bool
            {
                $this->textos[$tipo][$clave][1] = $texto;

                return true;
            }
        };
        $revisiones = new class() extends catalogo_traduccion_revision {
            /** Compartido por los clones: hace de tabla. */
            public \ArrayObject $tabla;

            public function __construct($data = false)
            {
                $this->tabla = new \ArrayObject();
            }

            public function all_from_idioma(string $codidioma): array
            {
                $lista = [];
                foreach ($this->tabla as $r) {
                    $lista[$r->tipo][$r->clave] = clone $r;
                }

                return $lista;
            }

            public function descartar_pendientes(string $codidioma): bool
            {
                foreach ($this->tabla as $r) {
                    $r->estado = $r->estado === self::PENDIENTE ? self::DESCARTADA : $r->estado;
                }

                return true;
            }

            public function save()
            {
                $this->tabla["$this->tipo|$this->clave"] = clone $this;

                return true;
            }
        };
        $this->servicio = new RevisionTraducciones($this->catalogo, $revisiones);
    }

    /**
     * @param array<string, string> $traducciones "tipo|clave" => traducción
     * @return array<string, mixed>
     */
    private function importar(array $traducciones): array
    {
        $textos = [];
        foreach ($traducciones as $id => $traduccion) {
            [$tipo, $clave] = explode('|', $id);
            $textos[] = ['tipo' => $tipo, 'clave' => $clave, 'traduccion' => $traduccion];
        }

        return $this->servicio->importar((string) json_encode([
            'formato' => 'traducciones_catalogo', 'idioma_destino' => 'fr_FR', 'textos' => $textos,
        ]));
    }

    /** @return list<string> */
    private function ids(string $vista, string $tras = '', int $porPagina = 50): array
    {
        return array_column($this->servicio->listar('fr_FR', $vista, '', '', $tras, $porPagina)['filas'], 'id');
    }

    public function test_importing_leaves_texts_pending_and_the_catalogue_untouched(): void
    {
        $antes = $this->catalogo->textos;
        $informe = $this->importar([
            'articulos|A/1' => 'Vitrine 80', 'articulos|A/2' => '', 'grupos|C_COLOR' => str_repeat('x', 101),
            'grupos|C_PUERTA' => 'Porte', 'grupos|NO' => 'x',
        ]);

        $this->assertSame([3, 1], [$informe['pendientes'], $informe['vacias']]);
        $this->assertSame(['no-existe'], array_column($informe['errores'], 'motivo'));
        $this->assertSame($antes, $this->catalogo->textos);
        $this->assertSame(['articulos|A/1', 'grupos|C_COLOR', 'grupos|C_PUERTA'], $this->ids('pendiente'));
        $this->assertSame(['numeros'], $this->servicio->una('fr_FR', 'articulos', 'A/1')['avisos']);
        $this->assertSame(['largo'], $this->servicio->una('fr_FR', 'grupos', 'C_COLOR')['avisos']);
        $this->assertSame(['articulos' => ['A/1'], 'grupos' => ['C_COLOR', 'C_PUERTA']], $this->servicio->pendientes('fr_FR'));
    }

    public function test_the_whole_catalogue_marks_what_was_imported(): void
    {
        $this->importar(['grupos|C_COLOR' => 'Couleur']);
        $datos = $this->servicio->listar('fr_FR', 'todo', '', '', '', 50);

        $this->assertSame(['', '', 'pendiente', '', ''], array_column($datos['filas'], 'estado'));
        $this->assertSame(['pendiente' => 1, 'validada' => 0, 'descartada' => 0, 'importadas' => 1, 'todo' => 5], $datos['recuentos']);
        $this->assertNull($this->servicio->una('fr_FR', 'articulos', 'A/1'));
    }

    public function test_validating_publishes_the_corrected_text(): void
    {
        $this->importar(['grupos|C_COLOR' => 'Color']);

        $this->assertSame('vacia', $this->servicio->validar('fr_FR', 'grupos', 'C_COLOR', ' '));
        $this->assertSame('largo', $this->servicio->validar('fr_FR', 'grupos', 'C_COLOR', str_repeat('x', 101)));
        $this->assertSame('no-existe', $this->servicio->validar('fr_FR', 'articulos', 'A/1', 'Vitrine'));
        $this->assertSame('', $this->catalogo->textos['grupos']['C_COLOR'][1]);

        $this->assertSame('', $this->servicio->validar('fr_FR', 'grupos', 'C_COLOR', 'Couleur'));
        $fila = $this->servicio->una('fr_FR', 'grupos', 'C_COLOR');
        $this->assertSame(['validada', 'Couleur', 'Color'], [$fila['estado'], $fila['texto'], $fila['propuesta']]);
        $this->assertFalse($this->servicio->descartar('fr_FR', 'grupos', 'C_COLOR'));
    }

    public function test_importing_again_keeps_what_was_validated(): void
    {
        $fichero = ['grupos|C_COLOR' => 'Color', 'grupos|C_OTRO' => 'Autre'];
        $this->importar($fichero);
        $this->servicio->validar('fr_FR', 'grupos', 'C_COLOR', 'Couleur');
        $this->servicio->descartar('fr_FR', 'grupos', 'C_OTRO');

        $informe = $this->importar($fichero);
        $this->assertSame([1, 1], [$informe['pendientes'], $informe['validadas']]);
        $this->assertSame(['grupos|C_COLOR'], $this->ids('validada'));

        // Una traducción distinta sí hay que mirarla.
        $this->assertSame(1, $this->importar(['grupos|C_COLOR' => 'Teinte'])['pendientes']);
        $this->assertSame('Couleur', $this->catalogo->textos['grupos']['C_COLOR'][1]);
    }

    public function test_validating_all_publishes_what_fits_and_keeps_the_rest_pending(): void
    {
        $this->importar([
            'articulos|A/1' => 'Vitrine 90', 'grupos|C_COLOR' => str_repeat('x', 101), 'grupos|C_OTRO' => 'Autre',
            'grupos|C_PUERTA' => 'Portail',
        ]);
        $this->servicio->descartar('fr_FR', 'grupos', 'C_PUERTA');

        $this->assertSame(['validadas' => 2, 'omitidas' => 1], $this->servicio->validar_pendientes('fr_FR'));
        $this->assertSame(['Vitrine 90', 'Autre', 'Porte'], [
            $this->catalogo->textos['articulos']['A/1'][1],
            $this->catalogo->textos['grupos']['C_OTRO'][1],
            $this->catalogo->textos['grupos']['C_PUERTA'][1],
        ], 'discarded texts are not published');
        $this->assertSame('', $this->catalogo->textos['grupos']['C_COLOR'][1]);
        $this->assertSame(['grupos|C_COLOR'], $this->ids('pendiente'));
        $this->assertSame(['articulos|A/1', 'grupos|C_OTRO'], $this->ids('validada'));
        $this->assertSame(['validadas' => 0, 'omitidas' => 1], $this->servicio->validar_pendientes('fr_FR'));
    }

    public function test_discarding_does_not_touch_the_catalogue(): void
    {
        $this->importar(['grupos|C_PUERTA' => 'Portail', 'grupos|C_COLOR' => 'Couleur']);

        $this->assertTrue($this->servicio->descartar('fr_FR', 'grupos', 'C_PUERTA'));
        $this->assertTrue($this->servicio->descartar_pendientes('fr_FR'));
        $this->assertSame(['grupos|C_COLOR', 'grupos|C_PUERTA'], $this->ids('descartada'));
        $this->assertSame('Porte', $this->catalogo->textos['grupos']['C_PUERTA'][1]);
        $this->assertSame([], $this->servicio->pendientes('fr_FR'));
    }

    public function test_paging_skips_nothing_while_pending_texts_shrink(): void
    {
        $this->importar([
            'articulos|A/1' => 'Vitrine 90', 'articulos|A/2' => 'Table', 'grupos|C_COLOR' => 'Couleur', 'grupos|C_OTRO' => 'Autre',
        ]);
        $primera = $this->servicio->listar('fr_FR', 'pendiente', '', '', '', 2);
        $this->assertSame([null, 'articulos|A/2'], [$primera['anterior'], $primera['siguiente']]);

        $this->servicio->validar('fr_FR', 'articulos', 'A/2', 'Table');
        $segunda = $this->servicio->listar('fr_FR', 'pendiente', '', '', 'articulos|A/2', 2);
        $this->assertSame(['grupos|C_COLOR', 'grupos|C_OTRO'], array_column($segunda['filas'], 'id'));
        $this->assertSame(['', null, 2], [$segunda['anterior'], $segunda['siguiente'], $segunda['desde']]);
    }

    public function test_one_text_can_be_reviewed_where_it_is_edited(): void
    {
        $this->importar(['grupos|C_COLOR' => 'Couleur', 'grupos|C_PUERTA' => 'Portes']);
        $this->assertSame(['grupos' => ['C_COLOR' => true, 'C_PUERTA' => true]], $this->servicio->claves_pendientes('fr_FR'));

        $propuestas = $this->servicio->propuestas('grupos', 'C_PUERTA');
        $this->assertSame(['fr_FR'], array_keys($propuestas));
        $this->assertSame(['Portes', 'Porte'], [$propuestas['fr_FR']['propuesta'], $propuestas['fr_FR']['actual']]);
        $this->assertSame([], $this->servicio->propuestas('grupos', 'C_OTRO'));

        $this->assertTrue($this->servicio->marcar_validada('fr_FR', 'grupos', 'C_PUERTA'));
        $this->assertFalse($this->servicio->marcar_validada('fr_FR', 'grupos', 'C_OTRO'), 'nothing imported for it');
        $this->assertSame([], $this->servicio->propuestas('grupos', 'C_PUERTA'));
        $this->assertSame(['grupos' => ['C_COLOR' => true]], $this->servicio->claves_pendientes('fr_FR'));
        $this->assertSame('Porte', $this->catalogo->textos['grupos']['C_PUERTA'][1], 'the caller owns the text');
    }
}
