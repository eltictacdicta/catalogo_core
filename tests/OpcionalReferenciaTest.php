<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\model\catalogo_opcional;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_model.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_opcional.php';

/**
 * referencias-consistentes REF-04: el opcional tiene `codigo` interno (lo usan las
 * reglas) y `referencia` visible, obligatoria, única y de 18 caracteres.
 */
final class OpcionalReferenciaTest extends TestCase
{
    public function test_correcting_the_reference_keeps_the_code_the_rules_point_to(): void
    {
        $o = $this->opcional(['id' => 3, 'codigo' => 'OPC0003', 'referencia' => 'R-1']);
        $o->referencia = 'R-2';

        $this->assertTrue($o->test());
        $this->assertSame('OPC0003', $o->codigo);
        $this->assertSame('R-2', $o->referencia);
    }

    public function test_a_reference_used_by_another_optional_is_rejected(): void
    {
        $o = $this->opcional(['id' => 3, 'codigo' => 'OPC0003', 'referencia' => 'R-1'], ['R-9' => 7]);
        $o->referencia = 'R-9';

        $this->assertFalse($o->test());
        $this->assertStringContainsString('referencia: R-9', implode(' ', $o->errores));
    }

    public function test_its_own_reference_is_not_a_duplicate(): void
    {
        $o = $this->opcional(['id' => 3, 'codigo' => 'OPC0003', 'referencia' => 'R-1'], ['R-1' => 3]);

        $this->assertTrue($o->test());
    }

    public function test_more_than_18_characters_is_rejected(): void
    {
        $o = $this->opcional(['id' => 3, 'codigo' => 'OPC0003', 'referencia' => str_repeat('X', 19)]);

        $this->assertFalse($o->test());
    }

    public function test_a_new_optional_gets_a_generated_code_and_defaults_the_reference_to_it(): void
    {
        $o = $this->opcional(['id' => null, 'codigo' => '', 'referencia' => '']);

        $this->assertTrue($o->test());
        $this->assertSame('OPC0042', $o->codigo);
        $this->assertSame('OPC0042', $o->referencia);
    }

    public function test_an_automatic_reference_skips_one_already_taken(): void
    {
        $o = $this->opcional(['id' => null, 'codigo' => 'OPC0002', 'referencia' => ''], ['OPC0002' => 1, 'OPC0002-1' => 4]);

        $this->assertTrue($o->test());
        $this->assertSame('OPC0002-2', $o->referencia);
    }

    public function test_an_automatic_reference_from_a_long_code_fits_in_18(): void
    {
        $o = $this->opcional(['id' => null, 'codigo' => 'ABCDEFGHIJKLMNOPQRST', 'referencia' => '']);

        $this->assertTrue($o->test());
        $this->assertSame('ABCDEFGHIJKLMN', $o->referencia);
    }

    public function test_the_reference_is_stored_as_typed_not_html_escaped(): void
    {
        $o = $this->opcional(['id' => 3, 'codigo' => 'OPC0003', 'referencia' => ' 501X16-->8 ']);

        $this->assertTrue($o->test());
        $this->assertSame('501X16-->8', $o->referencia);
    }

    public function test_a_reference_that_arrives_escaped_is_decoded(): void
    {
        $o = $this->opcional(['id' => 3, 'codigo' => 'OPC0003', 'referencia' => '501X16--&gt;8']);

        $this->assertTrue($o->test());
        $this->assertSame('501X16-->8', $o->referencia);
    }

    public function test_the_18_character_limit_counts_the_reference_as_typed(): void
    {
        $o = $this->opcional(['id' => 3, 'codigo' => 'OPC0003', 'referencia' => 'A&B<C>' . str_repeat('X', 12)]);

        $this->assertTrue($o->test());
    }

    public function test_the_reference_has_no_legacy_ref_sap_alias(): void
    {
        $o = new class() extends \FSFramework\model\tarif_opcional {
            public function __construct()
            {
            }
        };
        $o->referencia = 'R-1';

        $this->assertFalse(isset($o->ref_sap));
        $this->assertFalse(isset($o->codigo2));
    }

    /**
     * @param array<string, mixed> $datos
     * @param array<string, int> $ocupadas referencia => id que la usa
     */
    private function opcional(array $datos, array $ocupadas = []): catalogo_opcional
    {
        $o = new class($ocupadas) extends catalogo_opcional {
            /** @var list<string> */
            public array $errores = [];

            /** @param array<string, int> $ocupadas */
            public function __construct(private array $ocupadas)
            {
            }

            public function get_by_codigo($codigo)
            {
                return false;
            }

            public function get_by_referencia($referencia)
            {
                if (!isset($this->ocupadas[$referencia])) {
                    return false;
                }
                $otro = clone $this;
                $otro->id = $this->ocupadas[$referencia];

                return $otro;
            }

            public function get_new_codigo()
            {
                return 'OPC0042';
            }

            protected function new_error_msg($msg)
            {
                $this->errores[] = (string) $msg;
            }
        };
        $o->id = $datos['id'];
        $o->codigo = $datos['codigo'];
        $o->referencia = $datos['referencia'];
        $o->nombre = 'Opcional';
        $o->descripcion = '';
        $o->tipo_precio = catalogo_opcional::TIPO_PRECIO_FIJO;
        $o->cantidad_min = 1;
        $o->cantidad_max = 1;

        return $o;
    }
}
