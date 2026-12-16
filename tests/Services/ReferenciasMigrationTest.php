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
        $this->assertSame(7, substr_count($modelo, ',id FROM'), 'every read loads the id (get_by_id included)');
    }

    public function test_initial_optional_references_come_only_from_a_usable_ref_sap(): void
    {
        $this->assertSame([1 => 'SAP-1'], ReferenciasMigration::referenciasIniciales([
            ['id' => 1, 'codigo' => 'OPC0001', 'referencia' => null, 'ref_sap' => ' SAP-1 '],
            ['id' => 2, 'codigo' => 'OPC0002', 'referencia' => '', 'ref_sap' => str_repeat('L', 19)],
            ['id' => 3, 'codigo' => 'OPC0003', 'referencia' => null, 'ref_sap' => 'sap-1'],
            ['id' => 4, 'codigo' => 'Roble', 'referencia' => 'Blanco', 'ref_sap' => null],
            ['id' => 5, 'codigo' => 'X', 'referencia' => null, 'ref_sap' => 'blanco'],
        ]), 'too long, repeated or missing: no reference');
    }

    public function test_only_references_copied_from_a_generated_code_are_fillers(): void
    {
        $this->assertSame([1, 2], ReferenciasMigration::idsConRelleno([
            ['id' => 1, 'codigo' => '70f04f1ab804', 'referencia' => '70f04f1ab804'],
            ['id' => 2, 'codigo' => '123456789012', 'referencia' => '123456789012'],
            ['id' => 3, 'codigo' => 'eedca1a4bac8', 'referencia' => '123456789012'],
            ['id' => 4, 'codigo' => 'DPEXVEU25SI1', 'referencia' => 'DPEXVEU25SI1'],
            ['id' => 5, 'codigo' => 'OPC0005', 'referencia' => 'OPC0005'],
            ['id' => 6, 'codigo' => '70f04f1ab805', 'referencia' => null],
        ]));
    }

    public function test_escaped_optional_references_are_decoded_when_they_fit_and_are_free(): void
    {
        $this->assertSame([
            1 => '501X16-->8',
            2 => 'A&B',
            8 => 'ZZZZZZZZZZZZZZZ&',
        ], ReferenciasMigration::referenciasDesescapadas([
            ['id' => 1, 'referencia' => '501X16--&gt;8'],
            ['id' => 2, 'referencia' => 'A&amp;amp;B'],     // escapada dos veces
            ['id' => 8, 'referencia' => str_repeat('Z', 15) . '&amp;'], // 16 al decodificar: cabe
            ['id' => 3, 'referencia' => 'X&lt;' . str_repeat('9', 15)], // choca con el 4 (sin mayúsculas)
            ['id' => 4, 'referencia' => 'x<' . str_repeat('9', 15)],
            ['id' => 5, 'referencia' => 'SIN-ENTIDADES'],
            ['id' => 6, 'referencia' => 'Q&amp;'],         // choca con el 7
            ['id' => 7, 'referencia' => 'q&'],
        ]));
    }

    public function test_decoding_escaped_references_updates_only_the_changed_rows(): void
    {
        $db = new class() extends \fs_db2 {
            /** @var list<string> */
            public array $executed = [];

            public function __construct()
            {
            }

            public function var2str($val)
            {
                return "'" . addslashes((string) $val) . "'";
            }

            public function exec($sql, $transaction = null, $params = [], $batch = false)
            {
                $this->executed[] = (string) $sql;

                return true;
            }

            public function select($sql, $params = [])
            {
                return [
                    ['id' => 1, 'referencia' => '501X16--&gt;8'],
                    ['id' => 5, 'referencia' => 'SIN-ENTIDADES'],
                ];
            }
        };
        ReferenciasMigration::desescaparReferenciasOpcionales($db);

        $this->assertSame(["UPDATE catalogo_opcionales SET referencia = '501X16-->8' WHERE id = 1;"], $db->executed);
    }
}
