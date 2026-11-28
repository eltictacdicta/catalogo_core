<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\model\catalogo_opcional_grupo;
use FSFramework\model\catalogo_opcional_grupo_rel;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_functions.php';
require_once FS_FOLDER . '/base/fs_model.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo_rel.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo.php';

/**
 * In-memory bridge for the external-code reads/writes (OPG-13).
 */
final class CodigoExternoRelFakeDb extends \fs_db2
{
    /** @var list<array{id_opcional:int, id_grupo:int, codigo_externo:?string}> */
    public array $rows = [];
    public int $selectCount = 0;
    /** @var list<string> */
    public array $executed = [];

    public function __construct(array $rows = [])
    {
        $this->rows = $rows;
    }

    public function var2str($val)
    {
        return $val === null ? 'NULL' : "'" . addslashes((string) $val) . "'";
    }

    public function select($sql, $params = [])
    {
        $this->selectCount++;
        $sql = trim((string) $sql);
        if (preg_match('/WHERE id_grupo = (\d+) AND codigo_externo = \'([^\']*)\' AND id_opcional <> (\d+)/', $sql, $m)) {
            return array_values(array_filter($this->rows, static fn ($r) => $r['id_grupo'] === (int) $m[1]
                && $r['codigo_externo'] === $m[2] && $r['id_opcional'] !== (int) $m[3]));
        }
        if (preg_match('/WHERE id_opcional = (\d+) AND id_grupo = (\d+)/', $sql, $m)) {
            return array_values(array_filter($this->rows, static fn ($r) => $r['id_opcional'] === (int) $m[1]
                && $r['id_grupo'] === (int) $m[2]));
        }
        if (preg_match('/WHERE id_grupo IN \(([\d,]+)\) AND codigo_externo IS NOT NULL/', $sql, $m)) {
            $ids = array_map('intval', explode(',', $m[1]));
            return array_values(array_filter($this->rows, static fn ($r) => in_array($r['id_grupo'], $ids, true)
                && $r['codigo_externo'] !== null));
        }

        return [];
    }

    public function exec($sql, $transaction = null, $params = [], $batch = false)
    {
        $this->executed[] = $sql;
        if (preg_match('/SET codigo_externo = (NULL|\'([^\']*)\') WHERE id_opcional = (\d+) AND id_grupo = (\d+)/', $sql, $m)) {
            foreach ($this->rows as &$row) {
                if ($row['id_opcional'] === (int) $m[3] && $row['id_grupo'] === (int) $m[4]) {
                    $row['codigo_externo'] = $m[1] === 'NULL' ? null : $m[2];
                }
            }

            return true;
        }

        return true;
    }
}

final class CatalogoCodigoExternoTest extends TestCase
{
    protected function setUp(): void
    {
        // The doubles skip the real constructor, which is what installs core_log.
        require_once FS_FOLDER . '/base/fs_core_log.php';
        $property = (new \ReflectionClass(\fs_model::class))->getProperty('core_log');
        $property->setAccessible(true);
        $property->setValue(null, new \fs_core_log());
    }

    public function test_normalizar_trims_and_maps_empty_to_null(): void
    {
        $this->assertNull(catalogo_opcional_grupo::normalizar_codigo_externo(null));
        $this->assertNull(catalogo_opcional_grupo::normalizar_codigo_externo('   '));
        $this->assertSame('Color_Ext', catalogo_opcional_grupo::normalizar_codigo_externo('  Color_Ext '));
    }

    public function test_validar_rejects_whitespace_control_and_length(): void
    {
        $this->assertSame('', catalogo_opcional_grupo::validar_codigo_externo(null));
        $this->assertSame('', catalogo_opcional_grupo::validar_codigo_externo('COLOR-EXT.01'));
        $this->assertNotSame('', catalogo_opcional_grupo::validar_codigo_externo('COLOR EXT'));
        $this->assertNotSame('', catalogo_opcional_grupo::validar_codigo_externo("A\tB"));
        $this->assertNotSame('', catalogo_opcional_grupo::validar_codigo_externo(str_repeat('A', 31)));
        $this->assertSame('', catalogo_opcional_grupo::validar_codigo_externo(str_repeat('A', 30)));
    }

    private function grupo(?catalogo_opcional_grupo $duplicado): catalogo_opcional_grupo
    {
        $grupo = new class($duplicado) extends catalogo_opcional_grupo {
            public function __construct(private ?catalogo_opcional_grupo $dup)
            {
                $this->clear_for_test();
            }

            public function get_by_codigo($codigo)
            {
                return false;
            }

            public function get_by_codigo_externo(string $codigo)
            {
                return $this->dup ?? false;
            }

            public function clear_for_test(): void
            {
                $this->id = 1;
                $this->codigo = 'GRP0001';
                $this->nombre = 'Color';
                $this->exclusivo = true;
                $this->activo = true;
                $this->orden = 0;
                $this->codigo_externo = null;
                $this->cantidad_min = null;
                $this->cantidad_max = null;
                $this->codigo_externo_cantidad = null;
            }
        };

        return $grupo;
    }

    public function test_grupo_without_external_code_is_valid(): void
    {
        $this->assertTrue($this->grupo(null)->test());
    }

    public function test_grupo_external_code_is_trimmed_and_valid(): void
    {
        $grupo = $this->grupo(null);
        $grupo->codigo_externo = ' COLOR_EXT ';
        $this->assertTrue($grupo->test());
        $this->assertSame('COLOR_EXT', $grupo->codigo_externo);
    }

    public function test_grupo_duplicate_external_code_is_rejected(): void
    {
        $otro = $this->grupo(null);
        $otro->id = 2;
        $grupo = $this->grupo($otro);
        $grupo->codigo_externo = 'COLOR_EXT';
        $this->assertFalse($grupo->test());
    }

    public function test_grupo_external_code_with_spaces_is_rejected(): void
    {
        $grupo = $this->grupo(null);
        $grupo->codigo_externo = 'COLOR EXT';
        $this->assertFalse($grupo->test());
    }

    private function rel(CodigoExternoRelFakeDb $db): catalogo_opcional_grupo_rel
    {
        return new class($db) extends catalogo_opcional_grupo_rel {
            public function __construct(CodigoExternoRelFakeDb $db)
            {
                $this->db = $db;
                $this->table_name = 'catalogo_opcional_grupo_rel';
            }
        };
    }

    public function test_same_opcional_carries_a_code_per_group(): void
    {
        $db = new CodigoExternoRelFakeDb([
            ['id_opcional' => 7, 'id_grupo' => 1, 'codigo_externo' => null],
            ['id_opcional' => 7, 'id_grupo' => 2, 'codigo_externo' => null],
        ]);
        $rel = $this->rel($db);

        $this->assertSame('', $rel->set_codigo_externo(7, 1, 'RED'));
        $this->assertSame('', $rel->set_codigo_externo(7, 2, ' R01 '));

        $this->assertSame([1 => [7 => 'RED'], 2 => [7 => 'R01']], $rel->codigos_externos_for_grupos([1, 2]));
    }

    public function test_code_is_unique_within_the_group_only(): void
    {
        $db = new CodigoExternoRelFakeDb([
            ['id_opcional' => 7, 'id_grupo' => 1, 'codigo_externo' => 'RED'],
            ['id_opcional' => 8, 'id_grupo' => 1, 'codigo_externo' => null],
            ['id_opcional' => 8, 'id_grupo' => 2, 'codigo_externo' => null],
        ]);
        $rel = $this->rel($db);

        $this->assertNotSame('', $rel->set_codigo_externo(8, 1, 'RED'));
        $this->assertSame('', $rel->set_codigo_externo(8, 2, 'RED'));
    }

    public function test_code_on_missing_membership_is_rejected_and_empty_clears(): void
    {
        $db = new CodigoExternoRelFakeDb([['id_opcional' => 7, 'id_grupo' => 1, 'codigo_externo' => 'RED']]);
        $rel = $this->rel($db);

        $this->assertNotSame('', $rel->set_codigo_externo(9, 1, 'X'));
        $this->assertSame('', $rel->set_codigo_externo(7, 1, ''));
        $this->assertNull($db->rows[0]['codigo_externo']);
    }

    public function test_batched_read_uses_one_query_and_none_without_ids(): void
    {
        $db = new CodigoExternoRelFakeDb();
        $rel = $this->rel($db);

        $this->assertSame([], $rel->codigos_externos_for_grupos([]));
        $this->assertSame(0, $db->selectCount);
        $rel->codigos_externos_for_grupos([1, 2, 3]);
        $this->assertSame(1, $db->selectCount);
    }

    public function test_schema_declares_nullable_columns(): void
    {
        foreach (['catalogo_opcional_grupos', 'catalogo_opcional_grupo_rel'] as $tabla) {
            $xml = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/table/' . $tabla . '.xml');
            $this->assertMatchesRegularExpression(
                '#<nombre>codigo_externo</nombre>\s*<tipo>character varying\(30\)</tipo>\s*<nulo>YES</nulo>#',
                $xml,
                $tabla
            );
        }
    }

    public function test_group_unit_range_is_validated_and_empty_means_no_range(): void
    {
        $grupo = $this->grupo(null);
        $grupo->cantidad_min = '';
        $grupo->cantidad_max = '';
        $this->assertTrue($grupo->test());
        $this->assertNull($grupo->cantidad_min);

        $grupo->cantidad_min = 5;
        $grupo->cantidad_max = 2;
        $this->assertFalse($grupo->test(), 'OPG-14: min > max is rejected');

        $grupo = $this->grupo(null);
        $grupo->cantidad_min = 1;
        $grupo->cantidad_max = 6;
        $grupo->codigo_externo_cantidad = ' BALDA_CANT ';
        $this->assertTrue($grupo->test());
        $this->assertSame('BALDA_CANT', $grupo->codigo_externo_cantidad);
    }
}
