<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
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

namespace Tests\CatalogoCore\Services;

use FSFramework\Plugins\catalogo_core\Services\ReferenciaOpcional as R;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/ReferenciaOpcional.php';

/** REF-07: qué códigos importados valen como referencia de un opcional. */
final class ReferenciaOpcionalTest extends TestCase
{
    public function test_texts_with_digits_and_lowercase_are_not_references(): void
    {
        foreach (['220V/1ph/60Hz', '501X32(7uds.)', 'Bandeja600x400', 'Líneaestante400', '70f04f1ab804', '1ñ', '', ' '] as $texto) {
            $this->assertNull(R::limpiar($texto), $texto);
        }
        foreach (['502X27', '501X16-->8', '123456', 'TotalNegro', 'Termómetro'] as $ref) {
            $this->assertSame($ref, R::limpiar(" $ref "));
        }
    }

    public function test_a_lowercase_x_between_digits_becomes_uppercase(): void
    {
        $this->assertSame('4600X0018', R::limpiar('4600x0018'));
        $this->assertSame('502X94/502X95', R::limpiar('502x94/502x95'));
    }

    public function test_cleanup_tells_apart_optionals_that_share_the_name(): void
    {
        $this->assertSame([
            1 => ['anterior' => '501X32(7uds.)', 'referencia' => null, 'sufijo' => '501X32(7uds.)'],
            3 => ['anterior' => 'PortapreciosIL1500', 'referencia' => null, 'sufijo' => 'IL1500'],
            5 => ['anterior' => '115V/60Hz', 'referencia' => null, 'sufijo' => ''],
            6 => ['anterior' => '4600x0018', 'referencia' => '4600X0018', 'sufijo' => ''],
        ], R::plan_limpieza([
            ['id' => 1, 'nombre' => 'Bandejas', 'referencia' => '501X32(7uds.)'],
            ['id' => 2, 'nombre' => 'bandejas', 'referencia' => null],
            ['id' => 3, 'nombre' => 'Porta precios', 'referencia' => 'PortapreciosIL1500'],
            ['id' => 4, 'nombre' => 'Porta precios', 'referencia' => 'PP-1'],
            ['id' => 5, 'nombre' => '115V/60Hz', 'referencia' => '115V/60Hz'],
            ['id' => 6, 'nombre' => 'Bandejas', 'referencia' => '4600x0018'],
        ]));
    }

    public function test_cleanup_leaves_a_reference_another_optional_already_has(): void
    {
        $this->assertSame([3], array_keys(R::plan_limpieza([
            ['id' => 1, 'nombre' => 'A', 'referencia' => '4600x0018'],
            ['id' => 2, 'nombre' => 'B', 'referencia' => '4600X0018'],
            ['id' => 3, 'nombre' => 'C', 'referencia' => '220V/1ph/60Hz'],
        ])));
    }

    public function test_the_suffix_ignores_spaces_in_the_discarded_code(): void
    {
        $this->assertSame('IL1500', R::plan_limpieza([
            ['id' => 1, 'nombre' => 'Porta precios', 'referencia' => 'Porta preciosIL1500'],
            ['id' => 2, 'nombre' => 'Porta precios', 'referencia' => null],
        ])[1]['sufijo']);
    }
}
