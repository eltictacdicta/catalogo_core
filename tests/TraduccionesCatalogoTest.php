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
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/TraduccionesCatalogo.php';

class TraduccionesCatalogoTest extends TestCase
{
    /** @param list<list<array<string, mixed>>> $resultados uno por consulta */
    private function db(array $resultados): object
    {
        return new class($resultados) {
            /** @var list<string> */
            public array $sql = [];

            /** @param list<list<array<string, mixed>>> $resultados */
            public function __construct(private array $resultados)
            {
            }

            public function var2str(mixed $v): string
            {
                return "'" . addslashes((string) $v) . "'";
            }

            /** @return list<array<string, mixed>> */
            public function select(string $sql): array
            {
                $this->sql[] = $sql;

                return array_shift($this->resultados) ?? [];
            }

            /** @return list<array<string, mixed>> */
            public function select_limit(string $sql, int $limit, int $offset): array
            {
                return $this->select("$sql LIMIT $limit OFFSET $offset");
            }
        };
    }

    public function test_counts_only_content_with_base_text(): void
    {
        $db = $this->db([[['total' => '10', 'faltan' => '3']], [['total' => '0', 'faltan' => null]]]);
        $servicio = new TraduccionesCatalogo($db, 'es_ES');

        $this->assertSame(['total' => 10, 'faltan' => 3], $servicio->recuento('grupos', 'fr_FR'));
        $this->assertSame(['total' => 0, 'faltan' => 0], $servicio->recuento('familias', 'fr_FR'));
        $this->assertStringContainsString("t.codidioma = 'fr_FR'", $db->sql[0]);
        $this->assertStringContainsString("WHERE COALESCE(b.nombre, '') <> ''", $db->sql[0]);
    }

    public function test_article_base_text_prefers_its_default_language_row(): void
    {
        $db = $this->db([]);
        (new TraduccionesCatalogo($db, 'es_ES'))->recuento('articulos', 'en_GB');

        $this->assertStringContainsString("p.codidioma = 'es_ES'", $db->sql[0]);
        $this->assertStringContainsString("COALESCE(NULLIF(p.descripcion, ''), b.descripcion, '')", $db->sql[0]);
    }

    public function test_search_decodes_stored_entities_and_escapes_the_query(): void
    {
        $db = $this->db([
            [['total' => '1']],
            [['clave' => 'OP/1', 'origen' => 'Tubo 36&quot;', 'texto' => '']],
        ]);
        $datos = (new TraduccionesCatalogo($db, 'es_ES'))->buscar('articulos', 'en_GB', "O'Hara", true, 3, 50);

        $this->assertSame(1, $datos['encontradas']);
        $this->assertSame('Tubo 36"', $datos['filas'][0]['origen']);
        $this->assertTrue($datos['filas'][0]['falta']);
        $this->assertStringEndsWith('ref=OP%2F1', $datos['filas'][0]['url']);
        $this->assertStringContainsString("'%o\\'hara%'", $db->sql[1]);
        $this->assertStringEndsWith('LIMIT 50 OFFSET 100', $db->sql[1]);
    }

    public function test_unknown_type_is_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new TraduccionesCatalogo($this->db([]), 'es_ES'))->recuento('fs_users', 'en_GB');
    }
}
