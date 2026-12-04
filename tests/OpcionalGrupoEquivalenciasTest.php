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

use FSFramework\model\catalogo_opcional_grupo_equivalencia;
use FSFramework\model\catalogo_opcional_grupo_rel;
use PHPUnit\Framework\TestCase;

final class EquivalenciasFakeDb extends \fs_db2
{
    /** @var list<string> */
    public array $executed = [];
    /** @var list<array<string, mixed>> */
    public array $rows = [];
    /** @var list<array<string, mixed>> filas de catalogo_opcional_grupo_rel */
    public array $rels = [];

    public function __construct()
    {
        // Sin parent::__construct(): no hay conexión.
    }

    public function var2str($val)
    {
        if ($val === null) {
            return 'NULL';
        }
        if (is_int($val)) {
            return (string) $val;
        }

        return "'" . addslashes((string) $val) . "'";
    }

    public function select($sql, $params = [])
    {
        if (str_contains($sql, 'FROM catalogo_opcional_grupo_equivalencias')) {
            return $this->rows ?: false;
        }
        if (str_contains($sql, 'FROM catalogo_opcional_grupo_rel')) {
            return $this->rels ?: false;
        }

        return false;
    }

    public function exec($sql, $transaction = null, $params = [], $batch = false)
    {
        $this->executed[] = (string) $sql;

        return true;
    }
}

/** CFG-27: equivalencias externas de una pertenencia grupo↔opcional. */
final class OpcionalGrupoEquivalenciasTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once FS_FOLDER . '/base/fs_model.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo_rel.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo_equivalencia.php';
    }

    private function model(EquivalenciasFakeDb $db): catalogo_opcional_grupo_equivalencia
    {
        return new class($db) extends catalogo_opcional_grupo_equivalencia {
            public function __construct(EquivalenciasFakeDb $db)
            {
                $this->db = $db;
                $this->table_name = self::TABLE;
            }
        };
    }

    public function test_parses_pairs_in_order(): void
    {
        [$pares, $error] = catalogo_opcional_grupo_equivalencia::parsear(' E_TENSI=380 ;E_NUM_FASES = 02;; E_FRECU=02 ');

        $this->assertSame('', $error);
        $this->assertSame([
            ['caracteristica' => 'E_TENSI', 'valor' => '380'],
            ['caracteristica' => 'E_NUM_FASES', 'valor' => '02'],
            ['caracteristica' => 'E_FRECU', 'valor' => '02'],
        ], $pares);
        $this->assertSame('E_TENSI=380; E_NUM_FASES=02; E_FRECU=02', catalogo_opcional_grupo_equivalencia::formatear($pares));
    }

    public function test_empty_text_is_no_pairs(): void
    {
        $this->assertSame([[], ''], catalogo_opcional_grupo_equivalencia::parsear('  '));
    }

    /** @return iterable<string, array{string}> */
    public static function malformados(): iterable
    {
        yield 'sin igual' => ['E_TENSI 380'];
        yield 'valor vacío' => ['E_TENSI='];
        yield 'característica vacía' => ['=380'];
        yield 'repetida' => ['E_TENSI=380; E_TENSI=400'];
        yield 'espacio interno' => ['E TENSI=380'];
        yield 'demasiado largo' => [str_repeat('A', 31) . '=1'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformados')]
    public function test_malformed_text_is_rejected(string $texto): void
    {
        [$pares, $error] = catalogo_opcional_grupo_equivalencia::parsear($texto);

        $this->assertSame([], $pares);
        $this->assertNotSame('', $error);
    }

    public function test_set_replaces_the_pairs_of_one_membership(): void
    {
        $db = new EquivalenciasFakeDb();
        $ok = $this->model($db)->set_para(7, 42, [
            ['caracteristica' => 'E_TENSI', 'valor' => '380'],
            ['caracteristica' => 'E_FRECU', 'valor' => '02'],
        ]);

        $this->assertTrue($ok);
        $this->assertSame('DELETE FROM catalogo_opcional_grupo_equivalencias WHERE id_grupo = 7 AND id_opcional = 42;', $db->executed[0]);
        $this->assertCount(3, $db->executed);
        $this->assertStringContainsString("(7,42,'E_TENSI','380',0)", $db->executed[1]);
        $this->assertStringContainsString("(7,42,'E_FRECU','02',1)", $db->executed[2]);
    }

    public function test_reads_pairs_for_groups_in_one_query(): void
    {
        $db = new EquivalenciasFakeDb();
        $db->rows = [
            ['id_grupo' => 7, 'id_opcional' => 42, 'caracteristica' => 'E_TENSI', 'valor' => '380'],
            ['id_grupo' => 7, 'id_opcional' => 42, 'caracteristica' => 'E_FRECU', 'valor' => '02'],
            ['id_grupo' => 8, 'id_opcional' => 1, 'caracteristica' => 'C_X', 'valor' => 'A'],
        ];

        $map = $this->model($db)->para_grupos([7, 8, 0]);

        $this->assertSame([
            7 => [42 => [['caracteristica' => 'E_TENSI', 'valor' => '380'], ['caracteristica' => 'E_FRECU', 'valor' => '02']]],
            8 => [1 => [['caracteristica' => 'C_X', 'valor' => 'A']]],
        ], $map);
        $this->assertSame([], $this->model(new EquivalenciasFakeDb())->para_grupos([]));
    }

    public function test_removing_a_membership_removes_its_pairs(): void
    {
        $db = new EquivalenciasFakeDb();
        $rel = new class($db) extends catalogo_opcional_grupo_rel {
            public function __construct(EquivalenciasFakeDb $db)
            {
                $this->db = $db;
                $this->table_name = self::TABLE;
            }
        };

        $rel->remove(42, 7);
        $rel->delete_all_from_opcional(42);
        $rel->delete_all_from_grupo(7);

        $equivalencias = array_values(array_filter($db->executed, static fn (string $s): bool => str_contains($s, 'catalogo_opcional_grupo_equivalencias')));
        $this->assertSame([
            'DELETE FROM catalogo_opcional_grupo_equivalencias WHERE id_grupo = 7 AND id_opcional = 42;',
            'DELETE FROM catalogo_opcional_grupo_equivalencias WHERE id_opcional = 42;',
            'DELETE FROM catalogo_opcional_grupo_equivalencias WHERE id_grupo = 7;',
        ], $equivalencias);
    }

    public function test_table_schema_exists(): void
    {
        $xml = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/table/catalogo_opcional_grupo_equivalencias.xml');

        $this->assertStringContainsString('<nombre>caracteristica</nombre>', $xml);
        $this->assertStringContainsString('UNIQUE (id_grupo, id_opcional, caracteristica)', $xml);
        $this->assertStringContainsString("'catalogo_opcional_grupo_equivalencia'", (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/Init.php'));
    }
}
