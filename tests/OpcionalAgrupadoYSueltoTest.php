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

use FSFramework\model\catalogo_articulo_opcional;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_functions.php';
require_once FS_FOLDER . '/base/fs_model.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional.php';

/**
 * OPG-11: an optional can be grouped and loose at the same time. Runs the real
 * SQL predicate on an in-memory SQLite database (no project data involved).
 */
final class OpcionalAgrupadoYSueltoTest extends TestCase
{
    private \PDO $pdo;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite not available');
        }
        $this->pdo = new \PDO('sqlite::memory:');
        foreach ([
            'CREATE TABLE catalogo_opcionales (id INTEGER, nombre TEXT)',
            'CREATE TABLE catalogo_articulo_opcional (referencia TEXT, id_opcional INTEGER)',
            'CREATE TABLE catalogo_opcional_grupo_rel (id_opcional INTEGER, id_grupo INTEGER)',
            'CREATE TABLE catalogo_articulo_opcional_grupo (referencia TEXT, id_grupo INTEGER)',
            'CREATE TABLE catalogo_configurador_grupos (id_configurador INTEGER, id_grupo INTEGER)',
            'CREATE TABLE catalogo_articulo_configurador (referencia TEXT, id_configurador INTEGER)',
            "INSERT INTO catalogo_opcionales VALUES (1, 'Cerradura'), (2, 'Ruedas'), (3, 'Peto')",
            // Cerradura (1) and Ruedas (2) loose on three articles; Peto (3) loose on MP1740.
            "INSERT INTO catalogo_articulo_opcional VALUES ('MP1740', 1), ('ABT101L', 1), ('BMGN', 1), ('MP1740', 2), ('ABT101L', 2), ('BMGN', 2), ('MP1740', 3)",
            // Cerradura is in group 10 of configurador MP (1); Ruedas in group 20, assigned straight to BMGN.
            'INSERT INTO catalogo_opcional_grupo_rel VALUES (1, 10), (2, 20)',
            'INSERT INTO catalogo_configurador_grupos VALUES (1, 10)',
            "INSERT INTO catalogo_articulo_configurador VALUES ('MP1740', 1)",
            "INSERT INTO catalogo_articulo_opcional_grupo VALUES ('BMGN', 20)",
        ] as $sql) {
            $this->pdo->exec($sql);
        }
    }

    /** @return list<string> */
    private function sueltos(string $referencia): array
    {
        $sql = 'SELECT o.nombre FROM catalogo_opcionales o INNER JOIN catalogo_articulo_opcional ao ON ao.id_opcional = o.id'
            . " WHERE ao.referencia = '" . $referencia . "' AND "
            . catalogo_articulo_opcional::sql_no_cubierto_por_grupo('ao.referencia', 'o.id')
            . ' ORDER BY o.nombre';

        return $this->pdo->query($sql)->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function test_a_grouped_optional_hides_only_where_the_group_reaches(): void
    {
        // MP1740 gets Cerradura through its configurador: not listed loose.
        $this->assertSame(['Peto', 'Ruedas'], $this->sueltos('MP1740'));
        // ABT101L has no configurador nor group: everything stays loose.
        $this->assertSame(['Cerradura', 'Ruedas'], $this->sueltos('ABT101L'));
        // BMGN gets Ruedas through a group assigned to the article.
        $this->assertSame(['Cerradura'], $this->sueltos('BMGN'));
    }

    public function test_every_loose_read_uses_the_scoped_predicate(): void
    {
        $src = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional.php');

        $this->assertSame(3, substr_count($src, 'self::sql_no_cubierto_por_grupo('));
        $this->assertStringNotContainsString("is_grouped()", $src, 'a grouped optional can be assigned loose');
    }

    public function test_grouping_and_assigning_no_longer_reject_or_delete(): void
    {
        $opcional = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional.php');
        $this->assertStringNotContainsString('$this->deleteDirectArticleRelations();', $opcional);

        foreach (['Controller/VentasOpcional.php', 'Services/OpcionalCsvImportService.php'] as $file) {
            $src = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/' . $file);
            $this->assertStringNotContainsString('pertenece a un grupo', $src, $file);
        }
    }
}
