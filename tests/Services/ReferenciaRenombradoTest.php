<?php
declare(strict_types=1);

namespace Tests\CatalogoCore\Services;

use FSFramework\Plugins\catalogo_core\Services\ReferenciaRenombrado;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_db2.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ReferenciaRenombrado.php';

final class ReferenciaRenombradoFakeDb extends \fs_db2
{
    /** @var list<string> */
    public array $log = [];

    /** @param list<string> $tablas tablas que existen */
    public function __construct(
        public bool $fkActivas = true,
        public array $tablas = [],
        /** @var list<array<string,string>> filas que devuelve la búsqueda de duplicados */
        public array $existentes = [],
        public ?string $fallaEn = null
    ) {
    }

    public function var2str($val)
    {
        return "'" . addslashes((string) $val) . "'";
    }

    public function table_exists($name, $list = false)
    {
        return in_array($name, $this->tablas, true);
    }

    public function select($sql, $params = [])
    {
        $sql = (string) $sql;
        if (str_contains($sql, 'information_schema')) {
            return [['n' => $this->fkActivas ? '2' : '0']];
        }
        if (str_contains($sql, 'FROM articulos WHERE referencia')) {
            return $this->existentes === [] ? false : $this->existentes;
        }

        return false;
    }

    public function begin_transaction()
    {
        $this->log[] = 'BEGIN';

        return true;
    }

    public function commit()
    {
        $this->log[] = 'COMMIT';

        return true;
    }

    public function rollback()
    {
        $this->log[] = 'ROLLBACK';

        return true;
    }

    public function exec($sql, $transaction = null, $params = [], $batch = false)
    {
        $this->log[] = (string) $sql;
        if ($this->fallaEn !== null && str_contains((string) $sql, $this->fallaEn)) {
            return false;
        }

        return true;
    }
}

/** referencias-consistentes REF-02. */
final class ReferenciaRenombradoTest extends TestCase
{
    public function test_renames_the_article_then_updates_by_hand_only_the_tables_that_exist(): void
    {
        $db = new ReferenciaRenombradoFakeDb(true, ['catalogo_articulo_configurador', 'tarif_articulo_precios']);

        $this->assertNull((new ReferenciaRenombrado($db))->renombrar('ABC', 'ABC-1'));

        $this->assertSame([
            'BEGIN',
            "UPDATE articulos SET referencia = 'ABC-1' WHERE referencia = 'ABC';",
            "UPDATE catalogo_articulo_configurador SET referencia = 'ABC-1' WHERE referencia = 'ABC';",
            "UPDATE tarif_articulo_precios SET referencia = 'ABC-1' WHERE referencia = 'ABC';",
            'COMMIT',
        ], $db->log);
    }

    public function test_every_hand_updated_table_is_covered(): void
    {
        $db = new ReferenciaRenombradoFakeDb(true, ReferenciaRenombrado::tablasManuales());
        (new ReferenciaRenombrado($db))->renombrar('A', 'B');

        $this->assertCount(count(ReferenciaRenombrado::tablasManuales()) + 3, $db->log, 'BEGIN + articulos + manuales + COMMIT');
        foreach (['catalogo_articulo_opcional_grupo', 'catalogo_articulo_configurador', 'tarif_articulo_precios', 'articulosprov'] as $tabla) {
            $this->assertContains($tabla, ReferenciaRenombrado::TABLAS_MANUALES);
        }
    }

    public function test_another_plugin_registers_its_own_table_once(): void
    {
        ReferenciaRenombrado::registrarTablaManual('otro_plugin_refs');
        ReferenciaRenombrado::registrarTablaManual('otro_plugin_refs');
        $db = new ReferenciaRenombradoFakeDb(true, ['otro_plugin_refs']);

        (new ReferenciaRenombrado($db))->renombrar('A', 'B');

        $this->assertSame(1, count(array_keys($db->log, "UPDATE otro_plugin_refs SET referencia = 'B' WHERE referencia = 'A';", true)));
        $this->assertSame(1, count(array_keys(ReferenciaRenombrado::tablasManuales(), 'otro_plugin_refs', true)));
    }

    public function test_rejects_an_unsafe_table_name(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReferenciaRenombrado::registrarTablaManual('x; DROP TABLE articulos');
    }

    public function test_document_lines_keep_the_historical_reference(): void
    {
        $db = new ReferenciaRenombradoFakeDb(true, [...ReferenciaRenombrado::TABLAS_HISTORICAS, 'tarif_articulo_precios']);
        (new ReferenciaRenombrado($db))->renombrar('A', 'B');

        foreach ($db->log as $sql) {
            $this->assertDoesNotMatchRegularExpression('/lineas(albaranes|facturas|pedidos|presupuestos)(cli|prov)/', $sql);
        }
        $this->assertSame(
            [
                'lineasalbaranescli', 'lineasfacturascli', 'lineaspedidoscli', 'lineaspresupuestoscli',
                'lineasalbaranesprov', 'lineasfacturasprov', 'lineaspedidosprov',
            ],
            ReferenciaRenombrado::TABLAS_HISTORICAS
        );
    }

    #[DataProvider('invalidas')]
    public function test_rejects_without_touching_anything(string $nueva, string $mensaje): void
    {
        $db = new ReferenciaRenombradoFakeDb();

        $error = (new ReferenciaRenombrado($db))->renombrar('ABC', $nueva);

        $this->assertNotNull($error);
        $this->assertStringContainsString($mensaje, (string) $error);
        $this->assertSame([], $db->log);
    }

    /** @return array<string, array{string, string}> */
    public static function invalidas(): array
    {
        return [
            'vacía' => ['   ', 'entre 1 y 18'],
            'más de 18' => [str_repeat('X', 19), 'entre 1 y 18'],
        ];
    }

    public function test_exactly_eighteen_characters_are_accepted(): void
    {
        $db = new ReferenciaRenombradoFakeDb();

        $this->assertNull((new ReferenciaRenombrado($db))->renombrar('ABC', str_repeat('X', 18)));
    }

    public function test_rejects_a_reference_already_used_by_another_article(): void
    {
        $db = new ReferenciaRenombradoFakeDb(true, [], [['referencia' => 'OTRO']]);

        $error = (new ReferenciaRenombrado($db))->renombrar('ABC', 'OTRO');

        $this->assertStringContainsString('ya existe', (string) $error);
        $this->assertSame([], $db->log);
    }

    public function test_a_case_only_change_is_not_a_duplicate_of_itself(): void
    {
        $db = new ReferenciaRenombradoFakeDb(true, [], [['referencia' => 'ABC']]);

        $this->assertNull((new ReferenciaRenombrado($db))->renombrar('ABC', 'abc'));
    }

    public function test_rejects_when_the_foreign_keys_are_not_active(): void
    {
        $db = new ReferenciaRenombradoFakeDb(false, ['tarif_articulo_precios']);

        $error = (new ReferenciaRenombrado($db))->renombrar('ABC', 'ABC-1');

        $this->assertStringContainsString('claves foráneas', (string) $error);
        $this->assertSame([], $db->log);
    }

    public function test_a_failing_table_rolls_everything_back(): void
    {
        $db = new ReferenciaRenombradoFakeDb(true, ['catalogo_articulo_configurador', 'tarif_articulo_precios'], [], 'tarif_articulo_precios');

        $error = (new ReferenciaRenombrado($db))->renombrar('ABC', 'ABC-1');

        $this->assertStringContainsString('tarif_articulo_precios', (string) $error);
        $this->assertContains('ROLLBACK', $db->log);
        $this->assertNotContains('COMMIT', $db->log);
    }

    public function test_a_failing_article_update_rolls_back(): void
    {
        $db = new ReferenciaRenombradoFakeDb(true, [], [], 'UPDATE articulos');

        $this->assertNotNull((new ReferenciaRenombrado($db))->renombrar('ABC', 'ABC-1'));
        $this->assertSame(['BEGIN', "UPDATE articulos SET referencia = 'ABC-1' WHERE referencia = 'ABC';", 'ROLLBACK'], $db->log);
    }

    public function test_the_model_delegates_to_the_service(): void
    {
        $modelo = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/core/articulo.php');

        $this->assertStringContainsString('ReferenciaRenombrado', $modelo);
    }
}
