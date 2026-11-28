<?php
declare(strict_types=1);

namespace Tests\CatalogoCore\Services;

use FSFramework\Plugins\catalogo_core\Services\ReferenciasMigration;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/base/fs_db2.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ReferenciasMigration.php';

final class ReferenciasMigrationFakeDb extends \fs_db2
{
    /** @var list<string> */
    public array $executed = [];

    public function __construct(public bool $tieneId)
    {
    }

    public function var2str($val)
    {
        return "'" . addslashes((string) $val) . "'";
    }

    public function select($sql, $params = [])
    {
        return str_contains((string) $sql, "LIKE 'id'") && $this->tieneId ? [['Field' => 'id']] : false;
    }

    public function exec($sql, $transaction = null, $params = [], $batch = false)
    {
        $this->executed[] = (string) $sql;
        $this->tieneId = true;

        return true;
    }
}

/** referencias-consistentes REF-01/REF-06. */
final class ReferenciasMigrationTest extends TestCase
{
    public function test_adds_the_internal_id_with_its_unique_index_in_one_statement(): void
    {
        $db = new ReferenciasMigrationFakeDb(false);
        ReferenciasMigration::migrateIfNeeded($db);

        $this->assertSame(
            ['ALTER TABLE `articulos` ADD `id` INT NOT NULL AUTO_INCREMENT, ADD UNIQUE KEY `articulos_id_unique` (`id`);'],
            $db->executed
        );
    }

    public function test_is_idempotent(): void
    {
        $db = new ReferenciasMigrationFakeDb(true);
        ReferenciasMigration::migrateIfNeeded($db);

        $this->assertSame([], $db->executed);
    }

    public function test_postgres_uses_serial_plus_unique_constraint(): void
    {
        $this->assertSame([
            'ALTER TABLE articulos ADD COLUMN id SERIAL;',
            'ALTER TABLE articulos ADD CONSTRAINT articulos_id_unique UNIQUE (id);',
        ], ReferenciasMigration::sentencias(true));
    }

    public function test_reference_is_still_the_primary_key_and_id_is_never_written(): void
    {
        $xml = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/table/articulos.xml');
        $this->assertStringContainsString('PRIMARY KEY (referencia)', $xml);
        $this->assertStringContainsString('UNIQUE (id)', $xml);

        $modelo = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/model/core/articulo.php');
        $this->assertDoesNotMatchRegularExpression('/column_list = \'[^;]*\bid\b/', $modelo, 'id never goes into INSERT/UPDATE');
        $this->assertSame(6, substr_count($modelo, ',id FROM'), 'every read loads the id');
    }
}
