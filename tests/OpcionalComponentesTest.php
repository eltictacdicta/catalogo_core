<?php
/**
 * This file is part of catalogo_core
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

use FSFramework\model\catalogo_opcional;
use FSFramework\model\catalogo_opcional_componente;
use PHPUnit\Framework\TestCase;

/** Base de datos en memoria para catalogo_opcional_componentes (sin conexión). */
final class ComponentesFakeDb extends \fs_db2
{
    /** @var list<string> */
    public array $executed = [];
    /** @var list<array<string, mixed>> */
    public array $rows = [];

    public function __construct()
    {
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
        if (!str_contains($sql, 'FROM catalogo_opcional_componentes')) {
            return false;
        }
        $rows = $this->rows;
        if (preg_match('/id_opcional IN \(([\d,]+)\)/', $sql, $m)) {
            $ids = array_map('intval', explode(',', $m[1]));
            $rows = array_values(array_filter($rows, static fn ($r) => in_array((int) $r['id_opcional'], $ids, true)));
        }
        if (preg_match('/id_opcional = (\d+)/', $sql, $m)) {
            $rows = array_values(array_filter($rows, static fn ($r) => (int) $r['id_opcional'] === (int) $m[1]));
        }
        if (preg_match('/id_opcional IN \(SELECT id_opcional FROM catalogo_opcional_componentes WHERE UPPER\(referencia_pieza\) = \'([^\']+)\'\)/', $sql, $m)) {
            $ids = [];
            foreach ($this->rows as $r) {
                if (mb_strtoupper((string) $r['referencia_pieza']) === $m[1]) {
                    $ids[(int) $r['id_opcional']] = true;
                }
            }
            $rows = array_values(array_filter($rows, static fn ($r) => isset($ids[(int) $r['id_opcional']])));
        }
        usort($rows, static fn ($a, $b) => [$a['id_opcional'], $a['orden']] <=> [$b['id_opcional'], $b['orden']]);

        return $rows ?: false;
    }

    public function exec($sql, $transaction = null, $params = [], $batch = false)
    {
        $this->executed[] = (string) $sql;
        if (preg_match('/^DELETE FROM catalogo_opcional_componentes WHERE id_opcional = (\d+);$/', (string) $sql, $m)) {
            $this->rows = array_values(array_filter($this->rows, static fn ($r) => (int) $r['id_opcional'] !== (int) $m[1]));
        } elseif (preg_match("/^INSERT INTO catalogo_opcional_componentes \(id_opcional, tipo, referencia_pieza, cantidad, orden\) VALUES \((\d+),'([^']*)','([^']*)',(\d+),(\d+)\);$/", (string) $sql, $m)) {
            $this->rows[] = ['id_opcional' => (int) $m[1], 'tipo' => $m[2], 'referencia_pieza' => $m[3], 'cantidad' => (int) $m[4], 'orden' => (int) $m[5]];
        }

        return true;
    }
}

/** OCO-01/02: composición (lote o alternativa) de un opcional. */
final class OpcionalComponentesTest extends TestCase
{
    private const RUEDAS = [['referencia' => '705X16', 'cantidad' => 2], ['referencia' => '705X17', 'cantidad' => 2]];

    protected function setUp(): void
    {
        parent::setUp();
        require_once FS_FOLDER . '/base/fs_model.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_componente.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional.php';
    }

    private function model(ComponentesFakeDb $db): catalogo_opcional_componente
    {
        $m = new catalogo_opcional_componente();
        $ref = new \ReflectionProperty(\fs_model::class, 'db');
        $ref->setValue($m, $db);

        return $m;
    }

    public function test_saves_and_reads_a_lot_in_order(): void
    {
        $db = new ComponentesFakeDb();
        $model = $this->model($db);

        $this->assertTrue($model->set_para(7, 'lote', self::RUEDAS));

        $this->assertSame(['tipo' => 'lote', 'componentes' => self::RUEDAS], $model->de_opcional(7));
        $this->assertSame('lote:705X16*2,705X17*2', catalogo_opcional_componente::clave('lote', self::RUEDAS));
    }

    public function test_key_ignores_order_and_case_but_not_quantities_or_type(): void
    {
        $alReves = [['referencia' => '705x17', 'cantidad' => 2], ['referencia' => '705X16', 'cantidad' => 2]];

        $this->assertSame(
            catalogo_opcional_componente::clave('lote', self::RUEDAS),
            catalogo_opcional_componente::clave('lote', $alReves)
        );
        $this->assertNotSame(
            catalogo_opcional_componente::clave('lote', self::RUEDAS),
            catalogo_opcional_componente::clave('alternativa', self::RUEDAS)
        );
        $this->assertNotSame(
            catalogo_opcional_componente::clave('lote', self::RUEDAS),
            catalogo_opcional_componente::clave('lote', [['referencia' => '705X16', 'cantidad' => 1], ['referencia' => '705X17', 'cantidad' => 2]])
        );
    }

    public function test_saving_replaces_and_an_empty_list_removes(): void
    {
        $db = new ComponentesFakeDb();
        $model = $this->model($db);
        $model->set_para(7, 'lote', self::RUEDAS);

        $model->set_para(7, 'alternativa', [['referencia' => '506X209', 'cantidad' => 1], ['referencia' => '506X210', 'cantidad' => 1]]);
        $this->assertSame('alternativa', $model->de_opcional(7)['tipo']);
        $this->assertCount(2, $db->rows);

        $this->assertTrue($model->set_para(7, 'lote', []));
        $this->assertNull($model->de_opcional(7));
    }

    /**
     * @return iterable<string, array{0: string, 1: list<array{referencia: string, cantidad: int}>}>
     */
    public static function invalidas(): iterable
    {
        yield 'tipo desconocido' => ['kit', self::RUEDAS];
        yield 'cantidad cero' => ['lote', [['referencia' => '705X16', 'cantidad' => 0]]];
        yield 'referencia repetida' => ['lote', [['referencia' => '705X16', 'cantidad' => 1], ['referencia' => '705x16', 'cantidad' => 2]]];
        yield 'referencia vacía' => ['lote', [['referencia' => ' ', 'cantidad' => 1]]];
        yield 'referencia larga' => ['lote', [['referencia' => str_repeat('A', 19), 'cantidad' => 1]]];
    }

    /**
     * @param list<array{referencia: string, cantidad: int}> $componentes
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidas')]
    public function test_invalid_composition_is_rejected_without_writing(string $tipo, array $componentes): void
    {
        $db = new ComponentesFakeDb();

        $this->assertNotSame('', catalogo_opcional_componente::validar($tipo, $componentes));
        $this->assertFalse($this->model($db)->set_para(7, $tipo, $componentes));
        $this->assertSame([], $db->executed);
    }

    public function test_finds_optionals_by_key_whatever_the_order(): void
    {
        $db = new ComponentesFakeDb();
        $model = $this->model($db);
        $model->set_para(7, 'lote', array_reverse(self::RUEDAS));
        $model->set_para(8, 'lote', [['referencia' => '705X16', 'cantidad' => 1], ['referencia' => '705X17', 'cantidad' => 1]]);
        $model->set_para(9, 'alternativa', self::RUEDAS);

        $this->assertSame([7], $model->opcionales_con_clave('lote', self::RUEDAS));
        $this->assertSame([], $model->opcionales_con_clave('lote', [['referencia' => '501X16', 'cantidad' => 5]]));
    }

    public function test_reads_the_compositions_of_several_optionals_in_one_query(): void
    {
        $db = new ComponentesFakeDb();
        $model = $this->model($db);
        $model->set_para(7, 'lote', self::RUEDAS);
        $model->set_para(9, 'alternativa', [['referencia' => '506X209', 'cantidad' => 1], ['referencia' => '506X210', 'cantidad' => 1]]);

        $mapa = $model->para_opcionales([7, 8, 9, 0]);

        $this->assertSame([7, 9], array_keys($mapa));
        $this->assertSame(['tipo' => 'lote', 'componentes' => self::RUEDAS], $mapa[7]);
        $this->assertSame('alternativa', $mapa[9]['tipo']);
        $this->assertSame([], $model->para_opcionales([]));
    }

    public function test_deleting_an_optional_removes_its_composition(): void
    {
        $this->assertContains(catalogo_opcional_componente::TABLE, catalogo_opcional::DEPENDENT_TABLES);

        $db = new ComponentesFakeDb();
        $model = $this->model($db);
        $model->set_para(7, 'lote', self::RUEDAS);
        $this->assertTrue($model->delete_all_from_opcional(7));
        $this->assertNull($model->de_opcional(7));
    }
}
