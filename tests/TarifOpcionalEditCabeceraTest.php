<?php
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
declare(strict_types=1);

namespace Tests\CatalogoCore;

use PHPUnit\Framework\TestCase;

/**
 * The optional's sheet keeps its header card (name, active flag, REF) above the
 * tabs, like the article sheet, so the optional being edited stays in view on
 * every tab. The card's fields still post with the Datos form.
 */
final class TarifOpcionalEditCabeceraTest extends TestCase
{
    private function template(): string
    {
        return (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/View/tarif_opcional_edit.html.twig');
    }

    public function test_header_card_sits_above_the_tabs(): void
    {
        $src = $this->template();
        $card = strpos($src, '<div class="ficha-cabecera">');
        $tabs = strpos($src, '<ul id="ul_tabs" class="nav nav-tabs"');

        $this->assertNotFalse($card);
        $this->assertNotFalse($tabs);
        $this->assertLessThan($tabs, $card, 'the name must be visible whatever the open tab');
    }

    public function test_header_fields_post_with_the_datos_form(): void
    {
        $src = $this->template();

        $this->assertStringContainsString('id="opcional_datos_form"', $src);
        $this->assertStringContainsString('name="idioma_nombre[{{ idioma.codidioma }}]" form="opcional_datos_form"', $src);
        $this->assertStringContainsString('name="nombre" form="opcional_datos_form"', $src);
        $this->assertStringContainsString('name="activo" form="opcional_datos_form"', $src);
    }
}
