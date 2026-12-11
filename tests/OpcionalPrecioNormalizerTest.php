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

use FSFramework\Plugins\catalogo_core\Services\OpcionalPrecioNormalizer as N;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/OpcionalPrecioNormalizer.php';

/**
 * The generic price of an opcional is its most repeated price among its
 * articles; the rest keep their own price (amount or %). No article changes
 * its final price.
 */
final class OpcionalPrecioNormalizerTest extends TestCase
{
    public function test_zero_and_zero_percent_are_the_same_key(): void
    {
        $this->assertSame('fijo:0', N::clave(0.0, null));
        $this->assertSame('fijo:0', N::clave(0.0, 0.0));
        $this->assertSame('fijo:0', N::clave(-0.0, null));
        $this->assertSame('porcentaje:6', N::clave(0.0, 6.0));
        $this->assertSame('porcentaje:2.5', N::clave(0.0, 2.5));
        $this->assertSame('fijo:46.8', N::clave(46.8, null));
        $this->assertSame(['tipo' => 'porcentaje', 'valor' => 2.5], N::desdeClave('porcentaje:2.5'));
        $this->assertSame(['tipo' => 'fijo', 'valor' => -20.0], N::desdeClave('fijo:-20'));
    }

    public function test_mode_prefers_current_then_zero_then_the_lowest(): void
    {
        $this->assertSame('fijo:0', N::moda(['A' => 'fijo:0', 'B' => 'fijo:0', 'C' => 'porcentaje:6'], 'porcentaje:6'));
        $this->assertSame('porcentaje:6', N::moda(['A' => 'fijo:0', 'B' => 'porcentaje:6'], 'porcentaje:6'), 'tie: the current generic stays');
        $this->assertSame('fijo:0', N::moda(['A' => 'fijo:0', 'B' => 'fijo:40'], 'fijo:50'), 'tie: no increment');
        $this->assertSame('fijo:40', N::moda(['A' => 'fijo:47', 'B' => 'fijo:40'], 'fijo:50'), 'tie: deterministic');
        $this->assertSame('fijo:50', N::moda([], 'fijo:50'), 'no articles: unchanged');
    }

    /** The 230V case: generic 6 % that only 9 models pay, 392 pinned at 0. */
    public function test_plan_turns_the_minority_generic_into_exceptions(): void
    {
        $efectivos = ['A' => 'fijo:0', 'B' => 'fijo:0', 'C' => 'fijo:0', 'V1' => 'porcentaje:6', 'V2' => 'porcentaje:6'];
        $propios = ['A' => 'fijo:0', 'B' => 'fijo:0', 'C' => 'fijo:0'];

        $plan = N::planificar($efectivos, $propios, 'porcentaje:6');

        $this->assertSame('fijo:0', $plan['generico']);
        $this->assertSame(['V1' => 'porcentaje:6', 'V2' => 'porcentaje:6'], $plan['guardar'], 'the 6 % models keep 6 % as their own price');
        $this->assertSame(['A', 'B', 'C'], $plan['borrar'], 'the 0 models follow the generic');
    }

    public function test_plan_does_nothing_when_already_normalized(): void
    {
        $plan = N::planificar(['A' => 'fijo:0', 'B' => 'fijo:0', 'V' => 'porcentaje:6'], ['V' => 'porcentaje:6'], 'fijo:0');

        $this->assertSame(['generico' => 'fijo:0', 'guardar' => [], 'borrar' => []], $plan);
    }

    public function test_plan_keeps_every_final_price(): void
    {
        $efectivos = ['A' => 'fijo:40', 'B' => 'fijo:47', 'C' => 'fijo:47', 'D' => 'porcentaje:3'];
        $propios = ['A' => 'fijo:40', 'D' => 'porcentaje:3'];
        $plan = N::planificar($efectivos, $propios, 'fijo:47');

        foreach ($efectivos as $ref => $antes) {
            $despues = $plan['guardar'][$ref] ?? (in_array($ref, $plan['borrar'], true) ? $plan['generico'] : ($propios[$ref] ?? $plan['generico']));
            $this->assertSame($antes, $despues, $ref);
        }
    }
}
