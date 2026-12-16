<?php

declare(strict_types=1);

namespace Tests\CatalogoCore\Services;

use FSFramework\Plugins\catalogo_core\Services\BorradoFamiliaTarifa;
use PHPUnit\Framework\TestCase;

final class BorradoFamiliaTarifaTest extends TestCase
{
    protected function setUp(): void
    {
        foreach (['TarifaFamiliaReorder', 'CaracteristicaResolver', 'BorradoFamiliaTarifa'] as $clase) {
            require_once FS_FOLDER . '/plugins/catalogo_core/Services/' . $clase . '.php';
        }
    }

    /** @return array<int, object> 1 A, 2 B (2.1 B1, 2.2 B2 (2.2.1 B21)), 3 '123' */
    private function filas(): array
    {
        $filas = [];
        foreach ([['A', null], ['B', null], ['B1', 'B'], ['B2', 'B'], ['B21', 'B2'], ['123', null]] as [$cod, $madre]) {
            $filas[] = (object) ['codfamilia' => $cod, 'madre' => $madre];
        }

        return $filas;
    }

    public function testLasSubfamiliasSubenAlSitioDeLaFamiliaYSeRenumera(): void
    {
        $this->assertEquals(
            ['A' => '1', 'B1' => '2', 'B2' => '3', 'B21' => '3.1', '123' => '4'],
            BorradoFamiliaTarifa::planSin($this->filas(), 'B')['chapters']
        );
        $this->assertEquals(
            ['A' => '1', 'B' => '2', 'B1' => '2.1', 'B21' => '2.2', '123' => '3'],
            BorradoFamiliaTarifa::planSin($this->filas(), 'B2')['chapters']
        );
        $this->assertSame([], BorradoFamiliaTarifa::planSin([(object) ['codfamilia' => 'A', 'madre' => null]], 'A')['chapters']);
    }

    private function db(): object
    {
        return new class {
            public array $traza = [];
            public bool $fallaLectura = false;
            private bool $auto = true;

            public function get_auto_transactions(): bool { return $this->auto; }
            public function set_auto_transactions(bool $v): void { $this->auto = $v; }
            public function begin_transaction(): bool { $this->traza[] = 'BEGIN'; return true; }
            public function commit(): bool { $this->traza[] = 'COMMIT'; return true; }
            public function rollback(): bool { $this->traza[] = 'ROLLBACK'; return true; }
            public function var2str($v): string { return $v === null ? 'NULL' : "'$v'"; }
            public function exec(string $sql): bool { $this->traza[] = $sql; return true; }

            public function select(string $sql): array|false
            {
                if ($this->fallaLectura) {
                    return false;
                }
                if (str_contains($sql, 'SELECT referencia')) {
                    return [['referencia' => 'R1']];
                }

                return str_contains($sql, 'MAX(orden)') ? [['m' => '5']] : [];
            }
        };
    }

    private function ejecutar(object $db, string $destino, bool $borra = true, bool $ocultar = false): bool
    {
        $familias = new class($this->filas()) {
            public function __construct(private array $filas) {}
            public function all_by_capitulo($t): array { return $this->filas; }
            public function get($t, $cod) { return $cod === 'A' ? (object) ['codfamilia' => 'A'] : false; }
            public function apply_chapter_map($t, $m): bool { return true; }
        };
        $valores = new class($db) {
            public function __construct(private object $db) {}
            public function assign_with_dual_write($s, $t, $k, $codigo, $valor): bool
            {
                $this->db->traza[] = "$codigo {$k['referencia']} " . var_export($valor, true);

                return true;
            }
        };
        $familia = new class($borra) {
            public string $codtarifa = 'T';
            public string $codfamilia = 'B';
            public ?string $madre = null;
            public function __construct(private bool $borra) {}
            public function delete(): bool { return $this->borra; }
        };

        return (new BorradoFamiliaTarifa($db, $familias, $valores))->ejecutar($familia, $destino, $ocultar);
    }

    public function testMueveLosArticulosAlFinalDelDestinoEnUnaTransaccion(): void
    {
        $db = $this->db();

        $this->assertTrue($this->ejecutar($db, 'A', true, true));
        $this->assertSame('BEGIN', $db->traza[0]);
        $this->assertSame('COMMIT', end($db->traza));
        $this->assertContains('en_catalogo R1 false', $db->traza);
        $this->assertContains('en_tarifa R1 false', $db->traza);
        $this->assertContains("UPDATE tarif_tarifa_articulo SET orden = 6 WHERE codtarifa = 'T' AND referencia = 'R1';", $db->traza);
        $this->assertContains("UPDATE tarif_tarifa_articulo SET codfamilia = 'A' WHERE codtarifa = 'T' AND codfamilia = 'B';", $db->traza);
        $this->assertTrue($db->get_auto_transactions());
    }

    public function testSiNoSePuedenLeerLosArticulosNoSeBorraLaFamilia(): void
    {
        $db = $this->db();
        $db->fallaLectura = true;

        $this->assertFalse($this->ejecutar($db, 'A'));
        $this->assertSame(['BEGIN', 'ROLLBACK'], $db->traza);
    }

    public function testSinDestinoValidoOSiFallaElBorradoNoCambiaNada(): void
    {
        foreach ([['', true], ['NOEXISTE', true], ['A', false]] as [$destino, $borra]) {
            $db = $this->db();
            $this->assertFalse($this->ejecutar($db, $destino, $borra));
            $this->assertSame('ROLLBACK', end($db->traza));
            $this->assertNotContains('COMMIT', $db->traza);
            $this->assertTrue($db->get_auto_transactions());
        }
    }
}
