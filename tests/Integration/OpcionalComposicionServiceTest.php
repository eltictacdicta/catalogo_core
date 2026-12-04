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

namespace Tests\CatalogoCore\Integration;

use FSFramework\model\catalogo_articulo_opcional;
use FSFramework\model\catalogo_articulo_opcional_grupo;
use FSFramework\model\catalogo_opcional;
use FSFramework\model\catalogo_opcional_componente;
use FSFramework\model\catalogo_opcional_grupo;
use FSFramework\Plugins\catalogo_core\Services\OpcionalComposicionService;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_core_log.php';
require_once FS_FOLDER . '/base/fs_db2.php';
require_once FS_FOLDER . '/base/fs_model.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/OpcionalComposicionService.php';

/**
 * OCO-05..07 contra la MariaDB de ddev. Piezas ficticias 990X*, artículos ZZCOMP-*;
 * fs_db2::exec() confirma cada sentencia, así que limpia siempre por esas marcas.
 */
final class OpcionalComposicionServiceTest extends TestCase
{
    private const ARTS = ['ZZCOMP-A', 'ZZCOMP-B'];

    private \fs_db2 $db;
    private string $codlista = '';

    public function test_reads_pieces_in_any_usual_spelling(): void
    {
        $this->assertSame(
            [['referencia' => '705X16', 'cantidad' => 2], ['referencia' => '705X17', 'cantidad' => 3], ['referencia' => '501X08', 'cantidad' => 1]],
            OpcionalComposicionService::leer_piezas("705x16=2\n705X17 × 3, 501X08")
        );
        $this->assertIsString(OpcionalComposicionService::leer_piezas('dos ruedas'));
        $this->assertSame('Ruedas', OpcionalComposicionService::nombre_base('Ruedas (705X16=2; 705X17=2)'));
    }

    public function test_breaking_down_a_lot_puts_its_pieces_on_the_article_with_their_quantities(): void
    {
        $this->conBase();
        $lote = $this->opcional('ZZCOMP-L', 'Ruedas ZZCOMP (990X16=2; 990X17=2)', 176.0);
        (new catalogo_opcional_componente())->set_para((int) $lote->id, 'lote', [['referencia' => '990X16', 'cantidad' => 2], ['referencia' => '990X17', 'cantidad' => 2]]);
        $rel = new catalogo_articulo_opcional();
        $rel->add('ZZCOMP-A', (int) $lote->id);

        [$mensaje, $error] = (new OpcionalComposicionService())->desglosar('ZZCOMP-A', (int) $lote->id);

        $this->assertSame('', $error);
        $this->assertStringContainsString('Sin precio todavía: 990X16, 990X17', $mensaje);
        $this->assertFalse($rel->exists_relation('ZZCOMP-A', (int) $lote->id), 'the lot leaves this article');
        $this->assertNotFalse((new catalogo_opcional())->get((int) $lote->id), 'the lot itself is kept');
        $max = $rel->get_cantidades_max_from_articulo('ZZCOMP-A');
        foreach (['990X16', '990X17'] as $ref) {
            $pieza = (new catalogo_opcional())->get_by_referencia($ref);
            $this->assertNotFalse($pieza);
            $this->assertSame('Ruedas ZZCOMP (' . $ref . ')', $pieza->nombre);
            $this->assertSame(2, (int) $max[(int) $pieza->id]);
        }
    }

    public function test_an_alternative_becomes_one_shared_exclusive_group(): void
    {
        $this->conBase();
        $alt = $this->opcional('ZZCOMP-C', 'Cerradura ZZCOMP (990X209; 990X210)', 46.0);
        (new catalogo_opcional_componente())->set_para((int) $alt->id, 'alternativa', [['referencia' => '990X209', 'cantidad' => 1], ['referencia' => '990X210', 'cantidad' => 1]]);
        $rel = new catalogo_articulo_opcional();
        $rel->add('ZZCOMP-A', (int) $alt->id, true);
        $rel->add('ZZCOMP-B', (int) $alt->id);
        $service = new OpcionalComposicionService();

        $this->assertSame('', $service->convertir_en_grupo('ZZCOMP-A', (int) $alt->id, $this->codlista)[1]);
        $this->assertSame('', $service->convertir_en_grupo('ZZCOMP-B', (int) $alt->id, $this->codlista)[1]);

        $grupo = (new catalogo_opcional_grupo())->get_by_codigo('ALT' . $alt->id);
        $this->assertNotFalse($grupo);
        $this->assertTrue((bool) $grupo->exclusivo);
        $this->assertSame('Cerradura ZZCOMP', $grupo->nombre);
        $this->assertSame(['990X209', '990X210'], array_map(static fn ($o) => $o->referencia, $grupo->get_opcionales()));
        foreach ($grupo->get_opcionales() as $pieza) {
            $this->assertEqualsWithDelta(46.0, (float) $pieza->precio_en_lista($this->codlista), 0.001, 'each piece costs what the alternative cost');
        }
        $asignaciones = new catalogo_articulo_opcional_grupo();
        $this->assertTrue($asignaciones->exists_relation('ZZCOMP-A', (int) $grupo->id));
        $this->assertTrue($asignaciones->exists_relation('ZZCOMP-B', (int) $grupo->id), 'the second article reuses the group');
        $this->assertTrue((bool) $asignaciones->get_grupos_from_articulo('ZZCOMP-A')[0]->obligatorio_en_articulo, 'it keeps being required');
        $this->assertFalse($rel->exists_relation('ZZCOMP-A', (int) $alt->id));
    }

    public function test_edit_replaces_the_composition_and_rejects_nonsense(): void
    {
        $this->conBase();
        $lote = $this->opcional('ZZCOMP-L', 'Bandejas ZZCOMP', 100.0);
        $service = new OpcionalComposicionService();

        $this->assertSame('', $service->editar((int) $lote->id, 'lote', '990X16=5, 990X13'));
        $this->assertSame(
            ['tipo' => 'lote', 'componentes' => [['referencia' => '990X16', 'cantidad' => 5], ['referencia' => '990X13', 'cantidad' => 1]]],
            (new catalogo_opcional_componente())->de_opcional((int) $lote->id)
        );
        $this->assertNotSame('', $service->editar((int) $lote->id, 'alternativa', '990X16'));
        $this->assertNotSame('', $service->editar((int) $lote->id, 'lote', 'cinco bandejas'));
        $this->assertSame('', $service->editar((int) $lote->id, 'lote', ''));
        $this->assertNull((new catalogo_opcional_componente())->de_opcional((int) $lote->id), 'empty text removes it');
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->limpiar();
        }
    }

    private function conBase(): void
    {
        $this->db = new \fs_db2();
        if (!$this->db->connect() || !$this->db->table_exists('catalogo_opcional_componentes')) {
            $this->markTestSkipped('Sin base de catálogo migrada (catalogo_opcional_componentes).');
        }
        $lista = $this->db->select('SELECT codlista FROM catalogo_listas_precio ORDER BY codlista ASC;');
        if (!$lista) {
            $this->markTestSkipped('Sin listas de precio.');
        }
        $this->codlista = (string) $lista[0]['codlista'];
        $this->limpiar();
        foreach (self::ARTS as $ref) {
            $this->db->exec("INSERT INTO articulos (referencia, descripcion) VALUES ('" . $ref . "', 'prueba composición');");
        }
    }

    private function opcional(string $referencia, string $nombre, float $precio): catalogo_opcional
    {
        $o = new catalogo_opcional();
        $o->referencia = $referencia;
        $o->nombre = $nombre;
        $o->precio = $precio;
        $o->activo = true;
        $this->assertTrue($o->save());
        $o->set_precio_lista($this->codlista, $precio);

        return $o;
    }

    private function limpiar(): void
    {
        $ids = [];
        foreach ($this->db->select("SELECT id FROM catalogo_opcionales WHERE referencia LIKE '990X%' OR referencia LIKE 'ZZCOMP%';") ?: [] as $f) {
            $ids[] = (int) $f['id'];
        }
        foreach ($ids as $id) {
            $grupo = (new catalogo_opcional_grupo())->get_by_codigo('ALT' . $id);
            if ($grupo) {
                $grupo->delete();
            }
        }
        foreach ($ids as $id) {
            (new catalogo_opcional())->get($id)?->delete();
        }
        $this->db->exec("DELETE FROM catalogo_opcional_componentes WHERE referencia_pieza LIKE '990X%';");
        foreach (self::ARTS as $ref) {
            $this->db->exec("DELETE FROM catalogo_articulo_opcional WHERE referencia = '" . $ref . "';");
            $this->db->exec("DELETE FROM catalogo_articulo_opcional_grupo WHERE referencia = '" . $ref . "';");
            $this->db->exec("DELETE FROM articulos WHERE referencia = '" . $ref . "';");
        }
    }
}
