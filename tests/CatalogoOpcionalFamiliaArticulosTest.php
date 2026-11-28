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

use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_functions.php';
require_once FS_FOLDER . '/base/fs_model.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional.php';

/**
 * There is no optional-family relation: add_familia()/remove_familia() only
 * reach the articles of the family, and the "optionals of a family" filter is
 * the set assigned to its articles (directly or through a group).
 */
final class CatalogoOpcionalFamiliaArticulosTest extends TestCase
{
    /** @param list<string> $referencias */
    private function opcional(array $referencias, object $rel, array $grupos = []): object
    {
        $db = new class($referencias) {
            /** @var list<string> */
            public array $selects = [];

            public function __construct(private array $refs)
            {
            }

            public function select($sql)
            {
                $this->selects[] = (string) $sql;

                return array_map(static fn (string $r): array => ['referencia' => $r], $this->refs);
            }

            public function escape_string($str): string
            {
                return addslashes((string) $str);
            }

            public function var2str($val): string
            {
                return "'" . addslashes((string) $val) . "'";
            }
        };

        return new class($db, $rel, $grupos) extends \FSFramework\model\catalogo_opcional {
            public function __construct($db, private object $relRef, private array $gruposRef)
            {
                $this->db = $db;
                $this->table_name = 'catalogo_opcionales';
                $this->id = 7;
            }

            public function grupo_ids(): array
            {
                return $this->gruposRef;
            }

            protected function articulo_opcional_model(): \FSFramework\model\catalogo_articulo_opcional
            {
                return $this->relRef;
            }
        };
    }

    private function relation(array $existentes = [], array $fallan = []): object
    {
        return new class($existentes, $fallan) extends \FSFramework\model\catalogo_articulo_opcional {
            /** @var list<string> */
            public array $added = [];
            /** @var list<string> */
            public array $removed = [];

            public function __construct(private array $existentes, private array $fallan)
            {
            }

            public function exists_relation($referencia, $id_opcional)
            {
                return in_array($referencia, $this->existentes, true);
            }

            public function add($referencia, $id_opcional, bool $obligatorio = false, ?int $cantidad_max = null)
            {
                $this->added[] = $referencia;

                return !in_array($referencia, $this->fallan, true);
            }

            public function remove($referencia, $id_opcional)
            {
                $this->removed[] = $referencia;

                return true;
            }
        };
    }

    public function test_add_familia_assigns_the_family_articles_and_skips_existing_ones(): void
    {
        $rel = $this->relation(['B']);
        $opcional = $this->opcional(['A', 'B', 'C'], $rel);

        $result = $opcional->add_familia('F1');

        $this->assertSame(['A', 'C'], $rel->added, 'B already had it: its obligatorio flag is kept');
        $this->assertSame(['articulos' => 2, 'fallos' => 0], $result);
    }

    public function test_add_familia_counts_failures(): void
    {
        $rel = $this->relation([], ['B']);

        $this->assertSame(['articulos' => 1, 'fallos' => 1], $this->opcional(['A', 'B'], $rel)->add_familia('F1'));
    }

    public function test_remove_familia_removes_it_from_every_family_article(): void
    {
        $rel = $this->relation();
        $result = $this->opcional(['A', 'B'], $rel)->remove_familia('F1');

        $this->assertSame(['A', 'B'], $rel->removed);
        $this->assertSame(['articulos' => 2, 'fallos' => 0], $result);
    }

    public function test_empty_family_does_nothing(): void
    {
        $rel = $this->relation();

        $this->assertSame(['articulos' => 0, 'fallos' => 0], $this->opcional(['A'], $rel)->add_familia(''));
        $this->assertSame([], $rel->added);
    }

    public function test_family_filter_subquery_covers_direct_and_group_assignments(): void
    {
        $sql = \FSFramework\model\catalogo_articulo_opcional::sql_ids_opcionales_de_familias("'F1'");

        $this->assertStringContainsString("fa.codfamilia IN ('F1')", $sql);
        $this->assertStringContainsString('catalogo_articulo_opcional_grupo', $sql);
        $this->assertStringContainsString("fg.codfamilia IN ('F1')", $sql);
        $this->assertStringNotContainsString('catalogo_opcional_familias', $sql);
    }
}
