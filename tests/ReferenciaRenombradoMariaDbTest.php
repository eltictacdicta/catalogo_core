<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Services\ReferenciaRenombrado;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/ReferenciaRenombrado.php';

/**
 * Adaptador PDO con la superficie de fs_db2 que usa el servicio (sin cargar el framework).
 * No cierra transacciones por su cuenta: begin/commit/rollback son explícitos.
 */
final class ReferenciaRenombradoPdoDb
{
    public function __construct(private \PDO $pdo)
    {
    }

    public function var2str($val): string
    {
        return $this->pdo->quote((string) $val);
    }

    public function table_exists($name, $list = false): bool
    {
        $st = $this->pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $st->execute([$name]);

        return (int) $st->fetchColumn() > 0;
    }

    /** @return array<int, array<string, mixed>>|false */
    public function select($sql, $params = [])
    {
        $filas = $this->pdo->query((string) $sql)->fetchAll(\PDO::FETCH_ASSOC);

        return $filas === [] ? false : $filas;
    }

    public function exec($sql, $transaction = null, $params = [], $batch = false): bool
    {
        try {
            $this->pdo->exec((string) $sql);

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    public function begin_transaction(): bool
    {
        return $this->pdo->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->pdo->commit();
    }

    public function rollback(): bool
    {
        return $this->pdo->inTransaction() ? $this->pdo->rollBack() : true;
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }
}

/**
 * referencias-consistentes REF-02 contra MariaDB real (la de ddev): crea un artículo de
 * prueba con relaciones en tablas con y sin clave foránea, lo renombra y lo borra
 * siempre. Se omite si no hay base de datos accesible o sin claves foráneas activas.
 */
final class ReferenciaRenombradoMariaDbTest extends TestCase
{
    private const A = 'ZZREF-TEST-A';
    private const B = 'ZZREF-TEST-B';
    private const NUEVA = 'ZZREF-TEST-A1';
    private const ID_GRUPO = 987654;

    private ReferenciaRenombradoPdoDb $db;

    protected function setUp(): void
    {
        try {
            $pdo = new \PDO(
                (string) (getenv('REF_TEST_DSN') ?: 'mysql:host=db;port=3306;dbname=db;charset=utf8mb4'),
                (string) (getenv('REF_TEST_USER') ?: 'db'),
                (string) (getenv('REF_TEST_PASS') ?: 'db'),
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\Throwable) {
            $this->markTestSkipped('MariaDB no accesible.');
        }

        $this->db = new ReferenciaRenombradoPdoDb($pdo);
        foreach (['articulos', 'articulo_propiedades', 'catalogo_articulo_opcional_grupo', 'catalogo_articulo_configurador', 'tarif_articulo_precios', 'articulosprov'] as $tabla) {
            if (!$this->db->table_exists($tabla)) {
                $this->markTestSkipped($tabla . ' no existe en esta base.');
            }
        }
        if (!$this->db->table_exists('articulos') || $pdo->query("SHOW COLUMNS FROM articulos LIKE 'id'")->fetch() === false) {
            $this->markTestSkipped('articulos.id no migrado.');
        }

        $this->limpiar();
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->limpiar();
        }
    }

    public function test_renaming_leaves_cascade_and_manual_tables_pointing_to_the_new_reference(): void
    {
        $this->sembrar(self::A);
        $idAntes = $this->scalar("SELECT id FROM articulos WHERE referencia = '" . self::A . "'");

        $this->assertNull((new ReferenciaRenombrado($this->db))->renombrar(self::A, self::NUEVA));

        $this->assertSame(self::NUEVA, $this->scalar("SELECT referencia FROM articulos WHERE id = {$idAntes}"), 'el id se conserva');
        foreach (['articulo_propiedades', 'catalogo_articulo_opcional_grupo', 'catalogo_articulo_configurador', 'tarif_articulo_precios', 'articulosprov'] as $tabla) {
            $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM {$tabla} WHERE referencia = '" . self::NUEVA . "'"), $tabla . ' sigue al artículo');
            $this->assertSame('0', $this->scalar("SELECT COUNT(*) FROM {$tabla} WHERE referencia = '" . self::A . "'"), $tabla . ' sin huérfanos');
        }
    }

    public function test_a_duplicate_reference_changes_nothing(): void
    {
        $this->sembrar(self::A);
        $this->sembrar(self::B);

        $error = (new ReferenciaRenombrado($this->db))->renombrar(self::A, self::B);

        $this->assertStringContainsString('ya existe', (string) $error);
        $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM catalogo_articulo_configurador WHERE referencia = '" . self::A . "'"));
    }

    public function test_a_manual_table_conflict_rolls_back_the_article_too(): void
    {
        $this->sembrar(self::A);
        // Fila ajena que ya ocupa la clave destino en una tabla sin FK: el UPDATE manual choca.
        $this->db->pdo()->exec("INSERT INTO catalogo_articulo_configurador (referencia, id_configurador) VALUES ('" . self::NUEVA . "', 1)");

        $error = (new ReferenciaRenombrado($this->db))->renombrar(self::A, self::NUEVA);

        $this->assertStringContainsString('catalogo_articulo_configurador', (string) $error);
        $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM articulos WHERE referencia = '" . self::A . "'"), 'el artículo no cambió');
        $this->assertSame('0', $this->scalar("SELECT COUNT(*) FROM articulos WHERE referencia = '" . self::NUEVA . "'"));
        $this->assertSame('1', $this->scalar("SELECT COUNT(*) FROM articulo_propiedades WHERE referencia = '" . self::A . "'"), 'la cascada también se deshizo');
    }

    private function sembrar(string $ref): void
    {
        $pdo = $this->db->pdo();
        $pdo->exec("INSERT INTO articulos (referencia, descripcion) VALUES ('{$ref}', 'prueba referencias')");
        $pdo->exec("INSERT INTO articulo_propiedades (name, referencia) VALUES ('zz', '{$ref}')");
        $pdo->exec('INSERT INTO catalogo_articulo_opcional_grupo (referencia, id_grupo) VALUES (' . $pdo->quote($ref) . ', ' . self::ID_GRUPO . ')');
        $pdo->exec("INSERT INTO catalogo_articulo_configurador (referencia, id_configurador) VALUES ('{$ref}', 1)");
        $pdo->exec("INSERT INTO tarif_articulo_precios (referencia, codtarifa, precio) VALUES ('{$ref}', 'ZZ', 1)");
        $pdo->exec("INSERT INTO articulosprov (referencia, codproveedor, refproveedor) VALUES ('{$ref}', 'ZZ', 'ZZ-{$ref}')");
    }

    private function limpiar(): void
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ([self::A, self::B, self::NUEVA] as $ref) {
            foreach (['catalogo_articulo_opcional_grupo', 'catalogo_articulo_configurador', 'tarif_articulo_precios', 'articulosprov'] as $tabla) {
                $pdo->exec("DELETE FROM {$tabla} WHERE referencia = '{$ref}'");
            }
            $pdo->exec("DELETE FROM articulos WHERE referencia = '{$ref}'"); // cascada: articulo_propiedades
        }
    }

    private function scalar(string $sql): string
    {
        return (string) $this->db->pdo()->query($sql)->fetchColumn();
    }
}
