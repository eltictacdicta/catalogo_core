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

use FSFramework\Plugins\catalogo_core\Services\TraduccionesCatalogo;
use FSFramework\Plugins\catalogo_core\Services\TraduccionesCatalogoJson;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/TraduccionesCatalogo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/TraduccionesCatalogoJson.php';

class TraduccionesCatalogoJsonTest extends TestCase
{
    /** Catálogo en memoria: dos grupos, uno ya traducido, y un artículo. */
    private function catalogo(): TraduccionesCatalogo
    {
        return new class() extends TraduccionesCatalogo {
            /** @var array<string, string> */
            public array $guardado = [];

            public function __construct()
            {
            }

            public function idiomas(): array
            {
                return ['fr_FR' => 'Français'];
            }

            public function idioma_defecto(): array
            {
                return ['codigo' => 'es_ES', 'nombre' => 'Español'];
            }

            public function textos(string $tipo, string $idioma, bool $soloFaltan): array
            {
                $todos = [
                    'grupos' => [['C_COLOR', 'Color "mueble"', '', 100], ['C_PUERTA', 'Puerta', 'Porte', 100]],
                    'articulos' => [['A/1', 'Vitrina 90 x 120', '', 0]],
                ][$tipo] ?? [];
                $filas = array_map(static fn (array $t): array => [
                    'clave' => $t[0], 'origen' => $t[1], 'texto' => $t[2], 'falta' => $t[2] === '', 'maximo' => $t[3],
                ], $todos);

                return array_values(array_filter($filas, static fn (array $f): bool => !$soloFaltan || $f['falta']));
            }

            public function guardar(string $tipo, string $idioma, string $clave, string $texto): bool
            {
                $this->guardado["$tipo|$idioma|$clave"] = $texto;

                return true;
            }
        };
    }

    /** @param list<array<string, mixed>> $textos */
    private function fichero(array $textos, string $idioma = 'fr_FR'): string
    {
        return (string) json_encode([
            'formato' => 'traducciones_catalogo', 'idioma_destino' => ['codigo' => $idioma], 'textos' => $textos,
        ]);
    }

    public function test_exports_only_what_is_missing(): void
    {
        $json = (new TraduccionesCatalogoJson($this->catalogo()))->exportar(TraduccionesCatalogo::tipos(), 'fr_FR');
        $datos = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame(['A/1', 'C_COLOR'], array_column($datos['textos'], 'clave'));
        $this->assertSame('Color "mueble"', $datos['textos'][1]['origen']);
        $this->assertSame(100, $datos['textos'][1]['maximo']);
        $this->assertSame('fr_FR', $datos['idioma_destino']['codigo']);
        $this->assertStringContainsString('Français', $datos['instrucciones']);
    }

    public function test_limit_and_empty_export_are_valid_json(): void
    {
        $servicio = new TraduccionesCatalogoJson($this->catalogo());

        $this->assertCount(1, json_decode($servicio->exportar(TraduccionesCatalogo::tipos(), 'fr_FR', 1), true)['textos']);
        $this->assertSame([], json_decode($servicio->exportar(['familias'], 'fr_FR'), true)['textos']);
        $sinRevisar = $servicio->exportar(TraduccionesCatalogo::tipos(), 'fr_FR', 0, ['articulos' => ['A/1']]);
        $this->assertSame(['C_COLOR'], array_column(json_decode($sinRevisar, true)['textos'], 'clave'));
    }

    public function test_round_trip_inside_a_model_answer(): void
    {
        $catalogo = $this->catalogo();
        $servicio = new TraduccionesCatalogoJson($catalogo);
        $datos = json_decode($servicio->exportar(TraduccionesCatalogo::tipos(), 'fr_FR'), true);
        $datos['textos'][0]['traduccion'] = 'Vitrine 90 x 120';
        $datos['textos'][1]['traduccion'] = 'Couleur "meuble"';

        $informe = $servicio->importar("Aquí tienes:\n```json\n" . json_encode($datos) . "\n```");

        $this->assertSame(2, $informe['guardadas']);
        $this->assertSame([], $informe['errores']);
        $this->assertSame(
            ['articulos|fr_FR|A/1' => 'Vitrine 90 x 120', 'grupos|fr_FR|C_COLOR' => 'Couleur "meuble"'],
            $catalogo->guardado
        );
    }

    public function test_preview_classifies_every_text_and_saves_nothing(): void
    {
        $catalogo = $this->catalogo();
        $previa = (new TraduccionesCatalogoJson($catalogo))->analizar($this->fichero([
            ['tipo' => 'grupos', 'clave' => 'NO', 'traduccion' => 'x'],
            ['tipo' => 'fs_users', 'clave' => 'admin', 'traduccion' => 'x'],
            'basura',
            ['tipo' => 'grupos', 'clave' => 'C_COLOR', 'origen' => 'Puerta', 'traduccion' => 'Porte'],
            ['tipo' => 'grupos', 'clave' => 'C_PUERTA', 'traduccion' => 'Portes'],
            ['tipo' => 'grupos', 'clave' => 'C_PUERTA', 'traduccion' => 'Otra'],
            ['tipo' => 'articulos', 'clave' => 'A/1', 'traduccion' => 'Vitrine 90 x 12'],
        ]));

        $this->assertSame(
            ['error', 'error', 'error', 'error', 'cambia', 'error', 'nueva'],
            array_column($previa['lineas'], 'estado')
        );
        $this->assertSame(
            ['no-existe', 'no-existe', 'no-existe', 'origen', '', 'repetida', 'numeros'],
            array_column($previa['lineas'], 'motivo')
        );
        $this->assertSame('Porte', $previa['lineas'][4]['actual']);
        $this->assertSame([], $catalogo->guardado);
    }

    public function test_a_changed_decimal_is_a_different_number(): void
    {
        $numeros = TraduccionesCatalogoJson::numeros(...);

        $this->assertNotSame($numeros('Medida 12.5 mm'), $numeros('Size 5.12 mm'));
        $this->assertSame($numeros('Medida 12,5 x 30 mm'), $numeros('Size 30 x 12.5 mm.'), 'order and decimal sign are free');
    }

    public function test_texts_that_can_be_corrected_are_not_locked(): void
    {
        $lineas = (new TraduccionesCatalogoJson($this->catalogo()))->analizar($this->fichero([
            ['tipo' => 'grupos', 'clave' => 'C_COLOR', 'traduccion' => str_repeat("é'", 50)],
            ['tipo' => 'grupos', 'clave' => 'C_PUERTA', 'traduccion' => 'Porte'],
            ['tipo' => 'articulos', 'clave' => 'A/1', 'traduccion' => ''],
        ]))['lineas'];

        $this->assertSame(['error', 'igual', 'vacia'], array_column($lineas, 'estado'));
        $this->assertSame('largo', $lineas[0]['motivo']);
        $this->assertSame([false, false, false], array_column($lineas, 'fija'));
    }

    public function test_import_saves_the_valid_texts_and_reports_the_rest(): void
    {
        $catalogo = $this->catalogo();
        $informe = (new TraduccionesCatalogoJson($catalogo))->importar($this->fichero([
            ['tipo' => 'grupos', 'clave' => 'NO', 'traduccion' => 'x'],
            ['tipo' => 'grupos', 'clave' => 'C_COLOR', 'traduccion' => ''],
            ['tipo' => 'grupos', 'clave' => 'C_PUERTA', 'traduccion' => 'Portes'],
        ]));

        $this->assertSame(1, $informe['guardadas']);
        $this->assertSame(['no-existe'], array_column($informe['errores'], 'motivo'));
        $this->assertSame(['grupos|fr_FR|C_PUERTA' => 'Portes'], $catalogo->guardado);
    }

    /** @return array<string, array{string, string}> */
    public static function ficherosMalos(): array
    {
        return [
            'cortado' => ['{"formato": "traducciones_catalogo", "textos": [{"tipo": "gru', 'json'],
            'otro json' => ['{"textos": []}', 'formato'],
            'idioma' => ['{"formato": "traducciones_catalogo", "idioma_destino": "es_ES", "textos": []}', 'idioma'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ficherosMalos')]
    public function test_bad_files_are_refused(string $json, string $motivo): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($motivo);
        (new TraduccionesCatalogoJson($this->catalogo()))->importar($json);
    }
}
