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

use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_core_log.php';
require_once FS_FOLDER . '/base/fs_db2.php';
require_once FS_FOLDER . '/base/fs_model.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_opcional_precio.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional_precio.php';

/**
 * Las lecturas por lotes con las que el catálogo pinta una familia entera
 * devuelven exactamente lo mismo que las de un artículo / un opcional.
 * Solo lectura sobre los datos que haya en la base de datos de ddev.
 */
final class CatalogoOpcionalPrecargaTest extends TestCase
{
    private \fs_db2 $db;

    /** @var list<string> */
    private array $referencias = [];

    private string $codlista = '';

    protected function setUp(): void
    {
        $this->db = new \fs_db2();
        if (!$this->db->connect() || !$this->db->table_exists('catalogo_articulo_opcional')) {
            $this->markTestSkipped('Sin base de catálogo migrada.');
        }

        $filas = $this->db->select('SELECT DISTINCT referencia FROM catalogo_articulo_opcional ORDER BY referencia LIMIT 25;') ?: [];
        $this->referencias = array_map(static fn($f) => (string) $f['referencia'], $filas);
        $lista = $this->db->select('SELECT codlista FROM catalogo_opcional_precios LIMIT 1;');
        $this->codlista = $lista ? (string) $lista[0]['codlista'] : '';
        if ($this->referencias === [] || $this->codlista === '') {
            $this->markTestSkipped('Sin artículos con opcionales ni precios de opcional.');
        }
    }

    protected function tearDown(): void
    {
        \FSFramework\model\tarif_opcional_precio::olvidar_precargados();
    }

    public function test_batched_opcionales_and_ranges_match_the_per_article_reads(): void
    {
        $relacion = new \FSFramework\model\catalogo_articulo_opcional();
        $opcionales = $relacion->get_opcionales_directos_from_articulos($this->referencias);
        $rangos = $relacion->get_rangos_from_articulos($this->referencias);

        foreach ($this->referencias as $ref) {
            $this->assertEquals($relacion->get_opcionales_directos_from_articulo($ref), $opcionales[$ref], $ref);
            $this->assertSame($relacion->get_rangos_from_articulo($ref), $rangos[$ref], $ref);
        }
    }

    public function test_batched_article_prices_match_the_per_article_map(): void
    {
        $precios = new \FSFramework\model\catalogo_articulo_opcional_precio();
        $mapas = $precios->mapas($this->referencias, $this->codlista);

        foreach ($this->referencias as $ref) {
            $this->assertSame($precios->mapa($ref, $this->codlista), $mapas[$ref], $ref);
        }
    }

    public function test_preloaded_prices_give_the_same_price_and_writes_forget_them(): void
    {
        $opcionales = [];
        foreach ((new \FSFramework\model\catalogo_articulo_opcional())->get_opcionales_directos_from_articulos($this->referencias) as $lista) {
            foreach ($lista as $opc) {
                $opcionales[(int) $opc->id] = $opc;
            }
        }
        $sinPrecarga = array_map(fn($opc) => $opc->precio_en_tarifa($this->codlista), $opcionales);

        $modelo = new \FSFramework\model\tarif_opcional_precio();
        $modelo->precargar(array_keys($opcionales), $this->codlista);
        $consultas = $this->db->get_selects();
        $conPrecarga = array_map(fn($opc) => $opc->precio_en_tarifa($this->codlista), $opcionales);

        $this->assertSame($sinPrecarga, $conPrecarga);
        $this->assertSame($consultas, $this->db->get_selects(), 'no query per opcional once preloaded');

        // Any write of the price model drops the preload: no stale price after saving.
        $id = (int) array_key_first($opcionales);
        $fila = $modelo->get($id, $this->codlista);
        if ($fila) {
            $fila->delete_from_tarifa('__ninguna__');
            $antes = $this->db->get_selects();
            $modelo->get($id, $this->codlista);
            $this->assertGreaterThan($antes, $this->db->get_selects(), 'read again from the database');
        }
    }
}
