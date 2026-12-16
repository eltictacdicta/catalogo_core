<?php
declare(strict_types=1);
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2026 Javier Trujillo <mistertekcom@gmail.com>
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

namespace Tests\CatalogoCore;

use PHPUnit\Framework\TestCase;

/**
 * La ficha de familia (tarif_familias) edita el nombre en cada idioma: el de
 * por defecto es `familias.descripcion`; los demás van a familia_descripciones.
 */
final class TarifFamiliasTraduccionesTest extends TestCase
{
    private function source(string $relative): string
    {
        return (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/' . $relative);
    }

    public function test_edit_modal_offers_one_translation_field_per_language(): void
    {
        $modal = $this->source('View/partials/familias/edit_modal.html.twig');

        $this->assertStringContainsString('{% set idiomas_traduccion = fsc.idiomas_traduccion() %}', $modal);
        $this->assertStringContainsString('name="descripcion_idioma[{{ idioma.codidioma }}]"', $modal);
        // Las que faltan se resaltan y muestran la base como referencia.
        $this->assertStringContainsString("{% if traduccion == '' %} falta-traduccion{% endif %}", $modal);
        $this->assertStringContainsString('placeholder="{{ guardado.texto(fsc.editing_familia.descripcion) }}"', $modal);
    }

    public function test_both_save_paths_persist_the_translations(): void
    {
        $src = $this->source('controller/tarif_familias.php');

        // Camino legacy (por tarifa) y camino de estructura por lista.
        $this->assertSame(2, substr_count($src, 'if (!$this->save_familia_traducciones($codfamilia)) {'));
    }

    public function test_add_saves_the_translations_without_clearing_existing_ones(): void
    {
        $src = $this->source('controller/tarif_familias.php');

        // Alta por tarifa y por lista; vacío no borra la traducción de una familia ya existente.
        $this->assertSame(2, substr_count($src, '$this->save_familia_traducciones((string) $codfamilia, true)'));
        $this->assertStringContainsString("if (\$ignorar_vacias && trim((string) \$texto) === '') {", $src);
        foreach (['View/partials/familias/add_modal.html.twig', 'View/tarif_familias.html.twig'] as $modal) {
            $this->assertStringContainsString("{% include 'partials/familias/traducciones_alta.html.twig' %}", $this->source($modal));
        }
    }

    public function test_only_active_non_default_languages_are_written(): void
    {
        $src = $this->source('controller/tarif_familias.php');

        $this->assertMatchesRegularExpression(
            '/function save_familia_traducciones\(string \$codfamilia, bool \$ignorar_vacias = false\): bool.*?foreach \(\$this->idiomas_traduccion\(\) as \$idioma\).*?if \(!in_array\(\$codidioma, \$permitidos, true\)\) \{\s*continue;/s',
            $src
        );
        $this->assertMatchesRegularExpression(
            '/function idiomas_traduccion\(\): array.*?!== \$default/s',
            $src
        );
    }
}
