<?php
declare(strict_types=1);

namespace Tests\CatalogoCore\Services;

use FSFramework\Plugins\catalogo_core\Services\ReferenciasAuditoria;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/ReferenciasAuditoria.php';

/** Doble de BD: responde por fragmento de SQL y registra lo que se ejecuta. */
final class AuditoriaFakeDb
{
    /** @var list<string> */
    public array $selects = [];
    public int $writes = 0;

    /**
     * @param array<string, list<array<string, mixed>>|false> $respuestas fragmento SQL => filas
     * @param list<string> $tablas
     */
    public function __construct(private array $respuestas, private array $tablas)
    {
    }

    public function table_exists($tabla): bool
    {
        return in_array($tabla, $this->tablas, true);
    }

    public function select($sql)
    {
        $this->selects[] = $sql;
        foreach ($this->respuestas as $fragmento => $filas) {
            if (str_contains($sql, $fragmento)) {
                return $filas;
            }
        }

        return false;
    }

    public function exec($sql): bool
    {
        $this->writes++;

        return true;
    }
}

final class ReferenciasAuditoriaTest extends TestCase
{
    private function db(array $tablas = ['tarif_articulos', 'tarif_opcional_ext']): AuditoriaFakeDb
    {
        return new AuditoriaFakeDb([
            'COUNT(*) AS n FROM articulos' => [['n' => 3]],
            'FROM articulos WHERE CHAR_LENGTH(referencia)' => false,
            // Las más específicas primero: la de repetidas también contiene «COUNT(*) AS n FROM».
            'GROUP BY TRIM(ref)' => [['ref' => 'SAP-9', 'n' => 2]],
            'COUNT(*) AS n FROM tarif_articulos' => [['n' => 2]],
            'AND TRIM(ref) <> referencia ORDER' => [['referencia' => 'A1', 'ref' => 'SAP-1']],
            'INNER JOIN articulos' => [['referencia' => 'A2', 'ref' => 'A3']],
            'FROM tarif_articulos WHERE CHAR_LENGTH' => false,
            'GROUP BY TRIM(e.ref_sap)' => false,
            'COUNT(*) AS n FROM catalogo_opcionales' => [['n' => 5]],
            'LEFT JOIN tarif_opcional_ext' => [['id' => 4, 'codigo' => 'OPC0004', 'nombre' => 'Sin ref']],
            'FROM tarif_opcional_ext e WHERE CHAR_LENGTH' => false,
            'information_schema.COLUMNS' => [['table_name' => 'stocks'], ['table_name' => 'catalogo_articulo_configurador'], ['table_name' => 'lineasfacturascli']],
            'information_schema.KEY_COLUMN_USAGE' => [['table_name' => 'stocks']],
        ], $tablas);
    }

    public function test_report_lists_every_conflict_kind(): void
    {
        $r = (new ReferenciasAuditoria($this->db()))->informe();

        $this->assertSame(3, $r['articulos']['total']);
        $this->assertSame([], $r['articulos']['mas_de_18'], 'select() false is not a row');
        $this->assertSame([['referencia' => 'A1', 'ref' => 'SAP-1']], $r['ref_sap']['distinta']);
        $this->assertSame([['ref' => 'SAP-9', 'n' => 2]], $r['ref_sap']['repetidas']);
        $this->assertSame([['referencia' => 'A2', 'ref' => 'A3']], $r['ref_sap']['chocan']);
        $this->assertSame(5, $r['opcionales']['total']);
        $this->assertCount(1, $r['opcionales']['sin_ref']);
        $this->assertSame(['stocks'], $r['esquema']['con_fk']);
        $this->assertSame(['catalogo_articulo_configurador', 'lineasfacturascli'], $r['esquema']['sin_fk']);
        $this->assertTrue($r['esquema']['fk_activas']);
    }

    public function test_missing_tables_are_reported_not_queried(): void
    {
        $db = $this->db([]);
        $r = (new ReferenciasAuditoria($db))->informe();

        $this->assertSame(['tabla_existe' => false], $r['ref_sap']);
        $this->assertFalse($r['opcionales']['tabla_existe']);
        foreach ($db->selects as $sql) {
            $this->assertStringNotContainsString('tarif_articulos', $sql);
            $this->assertStringNotContainsString('tarif_opcional_ext', $sql);
        }
    }

    public function test_audit_is_read_only(): void
    {
        $db = $this->db();
        (new ReferenciasAuditoria($db))->informe();

        $this->assertSame(0, $db->writes);
        foreach ($db->selects as $sql) {
            $this->assertMatchesRegularExpression('/^SELECT /', $sql);
        }
    }
}
