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

use FSFramework\Plugins\catalogo_core\Services\OpcionalesPriceScope;
use FSFramework\Plugins\catalogo_core\Services\PriceUpdateScopes;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Scope "opcionales" (SDD unificar-superficies-precio-catalogo-core, WU-2.1 —
 * R-BU-006, R-BU-001, R-BU-002): opcionales selected by
 * the article assignments of the families (+ recursive subfamilies) and/or of
 * the article groups (several of each add up; families AND groups),
 * deterministic order by codigo, and the storage is the canonical opcional
 * book regardless of the target.
 */
#[CoversClass(OpcionalesPriceScope::class)]
#[CoversClass(PriceUpdateScopes::class)]
final class OpcionalesPriceUpdateScopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once FS_FOLDER . '/base/fs_functions.php';
        require_once FS_FOLDER . '/base/fs_model.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/familia.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_grupo_articulo.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/Services/PriceUpdateScopes.php';
    }

    // ---- factory ----

    public function testFactoryResolvesOpcionales(): void
    {
        $scope = PriceUpdateScopes::forCode('opcionales');

        $this->assertInstanceOf(OpcionalesPriceScope::class, $scope);
        $this->assertSame('opcionales', $scope->code());
        $this->assertSame('Opcionales', $scope->label());
        $this->assertSame('articulos', PriceUpdateScopes::defaultCode(), 'The default scope does not change');
    }

    public function testLabelsListBothScopesInDisplayOrder(): void
    {
        $this->assertSame(
            ['articulos' => 'Artículos', 'opcionales' => 'Opcionales'],
            PriceUpdateScopes::labels(),
        );
    }

    // ---- R-BU-006: canonical storage, independent of the target ----

    public function testCanonicalBookIsTheOpcionalBookForEveryKey(): void
    {
        $scope = new OpcionalesPriceScope();

        $book = $scope->canonicalBook('L1');

        $this->assertInstanceOf(
            \FSFramework\Plugins\catalogo_core\Services\CanonicalOpcionalPriceBook::class,
            $book,
            'Opcionales always live in catalogo_opcional_precios (D1: the target is never consulted)',
        );
    }

    // ---- membership ----

    public function testOptionalMembershipFiltersByCatalogoOpcionalFamiliasWithRecursion(): void
    {
        $scope = $this->makeScope(
            [
                'F' => [[1, 'OPC0001', 'Uno']],
                'F1' => [[2, 'OPC0002', 'Dos']],
                'F2' => [[3, 'OPC0003', 'Tres']],
                'OTRA' => [[9, 'OPC0009', 'Nueve']],
            ],
            ['F' => ['F1', 'F2']],
        );

        $recursive = $scope->match(['codfamilia' => 'F', 'incluir_subfamilias' => true]);
        $flat = $scope->match(['codfamilia' => 'F', 'incluir_subfamilias' => false]);

        $this->assertSame(['1', '2', '3'], array_column($recursive, 'key'));
        $this->assertSame(['1'], array_column($flat, 'key'));
    }

    public function testAnOptionalInTwoFamiliesAppearsOnce(): void
    {
        $scope = $this->makeScope(
            ['F' => [[1, 'OPC0001', 'Uno']], 'F1' => [[1, 'OPC0001', 'Uno']]],
            ['F' => ['F1']],
        );

        $rows = $scope->match(['codfamilia' => 'F', 'incluir_subfamilias' => true]);

        $this->assertSame(['1'], array_column($rows, 'key'));
    }

    public function testSeveralFamiliesAddUp(): void
    {
        $scope = $this->makeScope(
            ['F' => [[1, 'OPC0001', 'Uno']], 'G' => [[2, 'OPC0002', 'Dos'], [1, 'OPC0001', 'Uno']], 'H' => [[9, 'OPC0009', 'Nueve']]],
            [],
        );

        $rows = $scope->match(['codfamilia' => ['G', 'F']]);

        $this->assertSame(['1', '2'], array_column($rows, 'key'), 'Union of the families, each opcional once');
    }

    public function testArticleGroupAloneSelectsTheOpcionalesOfItsArticles(): void
    {
        $scope = $this->makeScope(
            [],
            [],
            [5 => ['A1'], 7 => ['A2']],
            ['A1' => [[1, 'OPC0001', 'Uno']], 'A2' => [[2, 'OPC0002', 'Dos'], [1, 'OPC0001', 'Uno']], 'A9' => [[9, 'OPC0009', 'Nueve']]],
        );

        $this->assertSame(['1'], array_column($scope->match(['codgrupo' => 5]), 'key'));
        $this->assertSame(['1', '2'], array_column($scope->match(['codgrupo' => ['5', '7']]), 'key'), 'Several groups add up');
    }

    public function testFamiliesAndGroupsAreAnded(): void
    {
        $scope = $this->makeScope(
            ['F' => [[1, 'OPC0001', 'Uno'], [2, 'OPC0002', 'Dos']]],
            [],
            [5 => ['A1']],
            ['A1' => [[2, 'OPC0002', 'Dos'], [3, 'OPC0003', 'Tres']]],
        );

        $this->assertSame(['2'], array_column($scope->match(['codfamilia' => 'F', 'codgrupo' => 5]), 'key'));
    }

    public function testAnEmptyGroupSelectsNothing(): void
    {
        $scope = $this->makeScope(['F' => [[1, 'OPC0001', 'Uno']]], [], [5 => []], []);

        $this->assertSame([], $scope->match(['codgrupo' => 5]));
        $this->assertSame([], $scope->match(['codfamilia' => 'F', 'codgrupo' => 5]), 'AND with an empty group is empty');
    }

    public function testRowsAreOrderedByCodigo(): void
    {
        $scope = $this->makeScope(
            [
                'F' => [[10, 'OPC0003', 'C'], [30, 'OPC0001', 'A']],
                'F1' => [[20, 'OPC0002', 'B']],
            ],
            ['F' => ['F1']],
        );

        $rows = $scope->match(['codfamilia' => 'F', 'incluir_subfamilias' => true]);

        $this->assertSame(['30', '20', '10'], array_column($rows, 'key'), 'Order is by codigo, not by id nor by family walk');
    }

    public function testLabelCombinesCodigoAndNombre(): void
    {
        $scope = $this->makeScope(['F' => [[1, 'OPC0001', 'Garantía'], [2, '', 'Sin código']]], []);

        $labels = array_column($scope->match(['codfamilia' => 'F']), 'label', 'key');

        $this->assertSame('OPC0001 — Garantía', $labels['1']);
        $this->assertSame('Sin código', $labels['2'], 'Without codigo the label is the name');
    }

    // ---- fail closed ----

    public function testEmptyFiltersReturnEmptyList(): void
    {
        $scope = $this->makeScope(['F' => [[1, 'OPC0001', 'Uno']]], []);

        $this->assertSame([], $scope->match([]));
        $this->assertSame([], $scope->match(['codfamilia' => '', 'codgrupo' => '']));
        $this->assertSame([], $scope->match(['codfamilia' => [], 'codgrupo' => []]));
    }

    public function testTargetKeysAreNotScopeFilters(): void
    {
        $scope = $this->makeScope(['F' => [[1, 'OPC0001', 'Uno']]], []);

        $this->assertSame([], $scope->match(['codlista' => 'L1', 'codtarifa' => 'T1']));
    }

    // ---- D11.1 equivalent: no silent cutoff ----

    public function testFamilyWithMoreOptionalsThanItemLimitIsComplete(): void
    {
        $members = [];
        for ($i = 1; $i <= 120; $i++) {
            $members[] = [$i, sprintf('OPC%04d', $i), 'N' . $i];
        }
        $scope = $this->makeScope(['F' => $members], []);

        $rows = $scope->match(['codfamilia' => 'F']);

        $this->assertCount(120, $rows, 'A family above FS_ITEM_LIMIT must not be silently truncated');
        $this->assertSame('1', $rows[0]['key']);
        $this->assertSame('120', $rows[119]['key']);
    }

    // ---- factory of the scope under test ----

    /**
     * @param array<string, list<array{0: int, 1: string, 2: string}>> $byFamily family => [id, codigo, nombre]
     * @param array<string, list<string>> $tree parent code => child codes
     */
    /**
     * @param array<int, list<string>> $groups group id => references
     * @param array<string, list<array{0: int, 1: string, 2: string}>> $byArticle reference => [id, codigo, nombre]
     */
    private function makeScope(array $byFamily, array $tree, array $groups = [], array $byArticle = []): OpcionalesPriceScope
    {
        $scope = new OpcionalesPriceScope();
        $scope->setFamiliaModel($this->fakeFamiliaModel($tree));
        $scope->setArticuloOpcionalModel($this->fakeArticuloOpcionalModel($byFamily, $byArticle));
        $scope->setGrupoArticuloModel($this->fakeGrupoArticuloModel($groups));

        return $scope;
    }

    private function fakeGrupoArticuloModel(array $byGroup): object
    {
        return new class($byGroup) extends \FSFramework\model\catalogo_grupo_articulo {
            public function __construct(private readonly array $fByGroup)
            {
                parent::__construct();
            }

            public function all_from_grupo($id_grupo)
            {
                $out = [];
                foreach ($this->fByGroup[(int) $id_grupo] ?? [] as $ref) {
                    $row = new \FSFramework\model\catalogo_grupo_articulo();
                    $row->id_grupo = (int) $id_grupo;
                    $row->referencia = $ref;
                    $out[] = $row;
                }

                return $out;
            }
        };
    }

    private function fakeFamiliaModel(array $tree): object
    {
        return new class($tree) extends \FSFramework\model\familia {
            public function __construct(private readonly array $fTree)
            {
                parent::__construct();
            }

            public function hijas($codmadre = false)
            {
                $out = [];
                foreach ($this->fTree[$codmadre] ?? [] as $cod) {
                    $fam = new \FSFramework\model\familia();
                    $fam->codfamilia = $cod;
                    $out[] = $fam;
                }

                return $out;
            }
        };
    }

    private function fakeArticuloOpcionalModel(array $byFamily, array $byArticle = []): object
    {
        return new class($byFamily, $byArticle) extends \FSFramework\model\catalogo_articulo_opcional {
            public function __construct(private readonly array $fByFamily, private readonly array $fByArticle)
            {
                parent::__construct();
            }

            public function get_opcionales_from_referencias(array $referencias): array
            {
                $out = [];
                foreach ($referencias as $ref) {
                    foreach ($this->fByArticle[$ref] ?? [] as [$id, $codigo, $nombre]) {
                        $opcional = new \FSFramework\model\catalogo_opcional();
                        $opcional->id = $id;
                        $opcional->codigo = $codigo;
                        $opcional->nombre = $nombre;
                        $out[$id] = $opcional;
                    }
                }

                return array_values($out);
            }

            public function get_opcionales_from_familia($codfamilia)
            {
                $out = [];
                foreach ($this->fByFamily[$codfamilia] ?? [] as [$id, $codigo, $nombre]) {
                    $opcional = new \FSFramework\model\catalogo_opcional();
                    $opcional->id = $id;
                    $opcional->codigo = $codigo;
                    $opcional->nombre = $nombre;
                    $out[] = $opcional;
                }

                return $out;
            }
        };
    }
}
