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

class FamiliaModelTest extends TestCase
{
    protected function setUp(): void
    {
        global $plugins;
        $plugins = [];

        require_once FS_FOLDER . '/base/fs_model.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/familia.php';
    }

    /** @param list<string> $conFilas "tabla.columna" con alguna fila de la familia */
    private function familiaConUsos(array $conFilas): object
    {
        $db = new class($conFilas) {
            /** @var list<string> */
            public array $ejecutado = [];

            public function __construct(private array $conFilas)
            {
            }

            public function table_exists($tabla): bool
            {
                return true;
            }

            public function var2str($valor): string
            {
                return $valor === null ? 'NULL' : "'" . $valor . "'";
            }

            public function select_limit($sql, $limit, $offset): array
            {
                preg_match('/FROM (\w+) WHERE (\w+) =/', $sql, $m);

                return in_array($m[1] . '.' . $m[2], $this->conFilas, true) ? [['x' => 1]] : [];
            }

            /** Como fs_db2: sin $batch rechaza más de una sentencia. */
            public function exec($sql, $transaction = null, $params = [], $batch = false): bool
            {
                $this->ejecutado[] = $sql;

                return $batch || substr_count(rtrim($sql, '; '), ';') === 0;
            }
        };

        return new class($db) extends \FSFramework\model\familia {
            public function __construct(public $db)
            {
                $this->table_name = 'familias';
                $this->codfamilia = 'FAM1';
                $this->cache = new class {
                    public function delete($clave): bool
                    {
                        return true;
                    }
                };
            }

            protected function flujo_familia_model()
            {
                return new class {
                    public function delete_all_from_familia(string $cod): bool
                    {
                        return true;
                    }
                };
            }
        };
    }

    public function testMotivoNoBorrable(): void
    {
        $this->assertSame('', $this->familiaConUsos([])->motivo_no_borrable());
        $this->assertSame('subfamilias', $this->familiaConUsos(['familias.madre'])->motivo_no_borrable());
        $this->assertSame('articulos', $this->familiaConUsos(['articulos.codfamilia'])->motivo_no_borrable());
        $this->assertSame('articulos', $this->familiaConUsos(['tarif_tarifa_articulo.codfamilia'])->motivo_no_borrable());
        $this->assertSame('tarifas', $this->familiaConUsos(['tarif_tarifa_familia.codfamilia'])->motivo_no_borrable());
    }

    public function testDeleteLimpiaLasTablasSinClaveForanea(): void
    {
        $familia = $this->familiaConUsos([]);

        $this->assertTrue($familia->delete());
        $this->assertCount(1, $familia->db->ejecutado, 'una sola transacción: o se borra todo, o nada');
        $this->assertStringContainsString("DELETE FROM familias", $familia->db->ejecutado[0]);
        $this->assertStringContainsString("DELETE FROM tarif_tarifa_etiqueta_familia WHERE codfamilia = 'FAM1';", $familia->db->ejecutado[0]);
        $this->assertStringContainsString("DELETE FROM catalogo_traduccion_revisiones WHERE tipo = 'familias' AND clave = 'FAM1';", $familia->db->ejecutado[0]);
    }

    public function testConstructorHydratesFromArray(): void
    {
        $model = new \FSFramework\model\familia([
            'codfamilia' => 'FAM001',
            'descripcion' => 'Familia de prueba',
            'madre' => null,
            'nivel' => '1',
        ]);

        $this->assertSame('FAM001', $model->codfamilia);
        $this->assertSame('Familia de prueba', $model->descripcion);
        $this->assertNull($model->madre);
        $this->assertSame('1', $model->nivel);
    }

    public function testConstructorWithNullDefaultsProperties(): void
    {
        $model = new \FSFramework\model\familia(false);

        $this->assertNull($model->codfamilia);
        $this->assertSame('', $model->descripcion);
        $this->assertNull($model->madre);
        $this->assertSame('', $model->nivel);
    }

    public function testFamiliaIsInstantiable(): void
    {
        $model = new \FSFramework\model\familia(false);

        $this->assertIsObject($model);
    }
}
