<?php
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
declare(strict_types=1);

namespace Tests\CatalogoCore\Services;

use FSFramework\Plugins\catalogo_core\Services\CatalogLegacyTableMigration;
use PHPUnit\Framework\TestCase;

/**
 * DB-free contract tests for the both-tables-exist copy path: when a legacy
 * table and its canonical counterpart coexist (the rename is impossible), the
 * migration must copy pending rows additively, preserve ids, and stay cheap in
 * steady state (no bulk INSERT when nothing is pending).
 *
 * The fake DB emulates only the statements the migration issues.
 */
final class CatalogMigrationFakeDb extends \fs_db2
{
    /** @var array<string, list<array<string, mixed>>> */
    public array $tables = [];

    /** @var array<string, list<string>> */
    public array $columns = [];

    /** @var list<string> */
    public array $executed = [];

    /**
     * @param array<string, list<array<string, mixed>>> $tables
     * @param array<string, list<string>> $columns
     */
    public function __construct(array $tables = [], array $columns = [])
    {
        // Deliberately skip parent::__construct(): no engine, no DB connection.
        $this->tables = $tables;
        $this->columns = $columns;
    }

    public function var2str($val)
    {
        if ($val === null) {
            return 'NULL';
        }
        if (is_bool($val)) {
            return $val ? '1' : '0';
        }
        if (is_int($val) || is_float($val)) {
            return (string) $val;
        }

        return "'" . addslashes((string) $val) . "'";
    }

    public function select($sql, $params = [])
    {
        $sql = trim($sql);

        if (preg_match("/^SHOW TABLES LIKE '(.+?)';?$/i", $sql, $m)) {
            return array_key_exists($m[1], $this->tables) ? [['Tables_in_db' => $m[1]]] : [];
        }

        if (preg_match('/^SHOW COLUMNS FROM `?([a-zA-Z0-9_]+)`? LIKE \'(.+?)\';?$/i', $sql, $m)) {
            return in_array($m[2], $this->columns[$m[1]] ?? [], true) ? [['Field' => $m[2]]] : [];
        }

        // Pending pre-check for the orphan description purge (D-01).
        if (preg_match(
            '/FROM\s+articulo_descripciones\s+d\s+LEFT JOIN\s+catalogo_idiomas\s+i\s+ON\s+i\.codidioma\s*=\s*d\.codidioma/si',
            $sql
        )) {
            $known = array_map('strval', array_column($this->tables['catalogo_idiomas'] ?? [], 'codidioma'));
            foreach ($this->tables['articulo_descripciones'] ?? [] as $row) {
                if (!in_array((string) ($row['codidioma'] ?? ''), $known, true)) {
                    return [['1' => 1]];
                }
            }

            return [];
        }

        // Pending pre-check for the M:N opcional↔group backfill:
        // (id_opcional, id_grupo) pair join on the frozen id_grupo source.
        if (preg_match(
            '/FROM\s+catalogo_opcionales\s+o\s+LEFT JOIN\s+catalogo_opcional_grupo_rel\s+r'
            . '\s+ON\s+r\.id_opcional\s*=\s*o\.id\s+AND\s+r\.id_grupo\s*=\s*o\.id_grupo/si',
            $sql
        )) {
            $pairs = [];
            foreach ($this->tables['catalogo_opcional_grupo_rel'] ?? [] as $rel) {
                $pairs[(string) $rel['id_opcional'] . '|' . (string) $rel['id_grupo']] = true;
            }
            foreach ($this->tables['catalogo_opcionales'] ?? [] as $row) {
                $grupo = $row['id_grupo'] ?? null;
                if ($grupo === null || (int) $grupo <= 0) {
                    continue;
                }
                if (!isset($pairs[(string) $row['id'] . '|' . (string) $grupo])) {
                    return [['1' => 1]];
                }
            }

            return [];
        }

        // Pending pre-check for the both-exist copy: legacy LEFT JOIN target on id.
        if (preg_match(
            '/FROM\s+([a-zA-Z0-9_]+)\s+l\s+LEFT JOIN\s+([a-zA-Z0-9_]+)\s+t\s+ON\s+t\.id\s*=\s*l\.id/si',
            $sql,
            $m
        )) {
            $targetIds = array_column($this->tables[$m[2]] ?? [], 'id');
            foreach ($this->tables[$m[1]] ?? [] as $row) {
                if (!in_array($row['id'] ?? null, $targetIds, false)) {
                    return [['1' => 1]];
                }
            }

            return [];
        }

        // Pending pre-check for optional prices: (id_opcional, codlista) join.
        if (preg_match('/FROM\s+tarif_opcional_precios\s+p\s+LEFT JOIN\s+catalogo_opcional_precios\s+c/si', $sql)) {
            $canonical = [];
            foreach ($this->tables['catalogo_opcional_precios'] ?? [] as $row) {
                $canonical[$row['id_opcional'] . '|' . $row['codlista']] = true;
            }
            foreach ($this->tables['tarif_opcional_precios'] ?? [] as $row) {
                if (!isset($canonical[$row['id_opcional'] . '|' . $row['codtarifa']])) {
                    return [['1' => 1]];
                }
            }

            return [];
        }

        // Pending pre-check for missing price lists.
        if (preg_match('/FROM\s+tarif_opcional_precios\s+p\s+LEFT JOIN\s+catalogo_listas_precio\s+l/si', $sql)) {
            $lists = array_map('strval', array_column($this->tables['catalogo_listas_precio'] ?? [], 'codlista'));
            foreach ($this->tables['tarif_opcional_precios'] ?? [] as $row) {
                if (!in_array((string) $row['codtarifa'], $lists, true)) {
                    return [['1' => 1]];
                }
            }

            return [];
        }

        // R-MT-010: lists without tariff (pre-check and full load share the join).
        if (preg_match('/FROM\s+catalogo_listas_precio\s+l\s+LEFT JOIN\s+tarif_tarifas\s+t\s+ON\s+t\.codtarifa\s*=\s*l\.codlista/si', $sql)) {
            $tariffs = array_map('strval', array_column($this->tables['tarif_tarifas'] ?? [], 'codtarifa'));
            $orphans = [];
            foreach ($this->tables['catalogo_listas_precio'] ?? [] as $row) {
                if (!in_array((string) $row['codlista'], $tariffs, true)) {
                    $orphans[] = $row;
                }
            }

            return $orphans;
        }

        // R-MT-008 pre-check A: a tariff without mirror or with a diverging one.
        if (preg_match('/FROM\s+tarif_tarifas\s+t\s+LEFT JOIN\s+catalogo_listas_precio\s+l\s+ON\s+l\.codlista\s*=\s*t\.codtarifa/si', $sql)) {
            $lists = [];
            foreach ($this->tables['catalogo_listas_precio'] ?? [] as $row) {
                $lists[(string) $row['codlista']] = $row;
            }
            foreach ($this->tables['tarif_tarifas'] ?? [] as $row) {
                $mirror = $lists[(string) $row['codtarifa']] ?? null;
                if ($mirror === null || !self::sameMirror($row, $mirror)) {
                    return [['codtarifa' => $row['codtarifa']]];
                }
            }

            return [];
        }

        // R-MT-008 pre-check B: a list is the default while another tariff is.
        if (preg_match('/FROM\s+catalogo_listas_precio\s+l\s+WHERE\s+l\.por_defecto\s*=\s*TRUE/si', $sql)) {
            foreach ($this->tables['catalogo_listas_precio'] ?? [] as $list) {
                if (empty($list['por_defecto'])) {
                    continue;
                }
                foreach ($this->tables['tarif_tarifas'] ?? [] as $tariff) {
                    if (!empty($tariff['por_defecto']) && (string) $tariff['codtarifa'] !== (string) $list['codlista']) {
                        return [['codlista' => $list['codlista']]];
                    }
                }
            }

            return [];
        }

        // R-MT-008 full loads used only when a pre-check found work.
        if (preg_match('/FROM\s+tarif_tarifas\s+ORDER BY\s+codtarifa/si', $sql)) {
            return $this->tables['tarif_tarifas'] ?? [];
        }
        if (preg_match('/FROM\s+catalogo_listas_precio\s+ORDER BY\s+codlista/si', $sql)) {
            return $this->tables['catalogo_listas_precio'] ?? [];
        }

        if (stripos($sql, 'FROM tarif_tarifas') !== false
            && stripos($sql, 'por_defecto') !== false) {
            foreach ($this->tables['tarif_tarifas'] ?? [] as $row) {
                if (!empty($row['por_defecto'])) {
                    return [$row];
                }
            }

            return [];
        }

        if (stripos($sql, 'FROM catalogo_listas_precio') !== false
            && preg_match("/codlista = '([^']*)'/", $sql, $m)) {
            foreach ($this->tables['catalogo_listas_precio'] ?? [] as $row) {
                if ((string) ($row['codlista'] ?? '') === $m[1]) {
                    return [$row];
                }
            }

            return [];
        }

        return [];
    }

    public function exec($sql, $transaction = null, $params = [], $batch = false)
    {
        $sql = trim($sql);
        $this->executed[] = $sql;

        // CREATE of the M:N opcional↔group bridge: register the table so the
        // post-create model-touch fallback is skipped and later statements can
        // target it (the real DB behaves the same way).
        if (preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?catalogo_opcional_grupo_rel/i', $sql)) {
            $this->tables['catalogo_opcional_grupo_rel'] = $this->tables['catalogo_opcional_grupo_rel'] ?? [];

            return true;
        }

        // Any other CREATE TABLE (the versatilidad tables): register the table
        // so tableExists() sees it and a second run is a no-op.
        if (preg_match('/^CREATE TABLE (?:IF NOT EXISTS )?([a-zA-Z0-9_]+)/i', $sql, $m)) {
            $this->tables[$m[1]] = $this->tables[$m[1]] ?? [];

            return true;
        }

        // MySQL column addition guarded by the column-exists pre-check: record
        // the new column so a second run skips the ALTER.
        if (preg_match('/^ALTER TABLE `([a-zA-Z0-9_]+)` ADD `([a-zA-Z0-9_]+)`/i', $sql, $m)) {
            $this->columns[$m[1]][] = $m[2];

            return true;
        }

        // M:N backfill from the frozen id_grupo column (INSERT IGNORE, MySQL).
        if (preg_match(
            '/^INSERT IGNORE INTO catalogo_opcional_grupo_rel \(id_opcional, id_grupo\)'
            . '\s*SELECT o\.id, o\.id_grupo FROM catalogo_opcionales o/si',
            $sql
        )) {
            $pairs = [];
            foreach ($this->tables['catalogo_opcional_grupo_rel'] ?? [] as $rel) {
                $pairs[(string) $rel['id_opcional'] . '|' . (string) $rel['id_grupo']] = true;
            }
            foreach ($this->tables['catalogo_opcionales'] ?? [] as $row) {
                $grupo = $row['id_grupo'] ?? null;
                if ($grupo === null || (int) $grupo <= 0) {
                    continue;
                }
                $key = (string) $row['id'] . '|' . (string) $grupo;
                if (isset($pairs[$key])) {
                    continue;
                }
                $this->tables['catalogo_opcional_grupo_rel'][] = [
                    'id_opcional' => $row['id'],
                    'id_grupo' => $grupo,
                ];
                $pairs[$key] = true;
            }

            return true;
        }

        if (preg_match('/^RENAME TABLE `([^`]+)` TO `([^`]+)`/i', $sql, $m)) {
            if (isset($this->tables[$m[1]])) {
                $this->tables[$m[2]] = $this->tables[$m[1]];
                unset($this->tables[$m[1]]);
            }

            return true;
        }

        if (preg_match(
            '/^DELETE d FROM articulo_descripciones d LEFT JOIN catalogo_idiomas i ON i\.codidioma = d\.codidioma WHERE i\.codidioma IS NULL;?$/i',
            $sql
        )) {
            $known = array_map('strval', array_column($this->tables['catalogo_idiomas'] ?? [], 'codidioma'));
            $this->tables['articulo_descripciones'] = array_values(array_filter(
                $this->tables['articulo_descripciones'] ?? [],
                static fn (array $row): bool => in_array((string) ($row['codidioma'] ?? ''), $known, true)
            ));

            return true;
        }

        if (stripos($sql, 'INSERT IGNORE INTO catalogo_opcional_precios') === 0) {
            $canonical = [];
            foreach ($this->tables['catalogo_opcional_precios'] ?? [] as $row) {
                $canonical[$row['id_opcional'] . '|' . $row['codlista']] = true;
            }
            foreach ($this->tables['tarif_opcional_precios'] ?? [] as $row) {
                $key = $row['id_opcional'] . '|' . $row['codtarifa'];
                if (isset($canonical[$key])) {
                    continue;
                }
                $this->tables['catalogo_opcional_precios'][] = [
                    'id_opcional' => $row['id_opcional'],
                    'codlista' => $row['codtarifa'],
                    'precio' => $row['precio'],
                    'en_catalogo' => $row['en_catalogo'] ?? 0,
                ];
                $canonical[$key] = true;
            }

            return true;
        }

        if (preg_match(
            '/^INSERT IGNORE INTO\s+([a-zA-Z0-9_]+)\s*\(([^)]+)\)\s*SELECT\s+(.+?)\s+FROM\s+([a-zA-Z0-9_]+)(?:\s+\w+)?\s*;?$/is',
            $sql,
            $m
        ) && strpos($m[3], '(') === false) {
            $targetCols = array_map('trim', explode(',', $m[2]));
            $exprs = array_map('trim', explode(',', $m[3]));
            $existingIds = array_map('strval', array_column($this->tables[$m[1]] ?? [], 'id'));
            foreach ($this->tables[$m[4]] ?? [] as $row) {
                $new = [];
                foreach ($targetCols as $i => $col) {
                    $new[$col] = $this->evaluateExpr($exprs[$i] ?? 'NULL', $row);
                }
                if (isset($new['id']) && in_array((string) $new['id'], $existingIds, true)) {
                    continue;
                }
                if (isset($new['id'])) {
                    $existingIds[] = (string) $new['id'];
                }
                $this->tables[$m[1]][] = $new;
            }

            return true;
        }

        if (stripos($sql, 'INSERT INTO catalogo_listas_precio') === 0
            && preg_match('/\((.*?)\)\s*VALUES\s*\((.*)\)/is', $sql, $m)) {
            $cols = array_map('trim', explode(',', $m[1]));
            $vals = array_map(static fn ($v) => trim(trim($v), "'"), explode(',', $m[2]));
            $this->tables['catalogo_listas_precio'][] = array_combine($cols, $vals);

            return true;
        }

        // R-MT-010 write: a list without tariff becomes a tariff.
        if (stripos($sql, 'INSERT INTO tarif_tarifas') === 0
            && preg_match('/\((.*?)\)\s*VALUES\s*\((.*)\)/is', $sql, $m)) {
            $cols = array_map('trim', explode(',', $m[1]));
            $vals = array_map(static fn ($v) => match (strtoupper(trim($v))) {
                'TRUE' => '1',
                'FALSE' => '0',
                default => trim(trim($v), "'"),
            }, explode(',', $m[2]));
            $this->tables['tarif_tarifas'][] = array_combine($cols, $vals);

            return true;
        }

        // R-MT-008 writes: `SET a = v, ... WHERE codlista = 'X'` and the
        // default demotion `WHERE por_defecto = TRUE AND codlista <> 'X'`.
        if (preg_match('/^UPDATE catalogo_listas_precio SET (.+?) WHERE (.+?);?$/is', $sql, $m)) {
            $set = [];
            foreach (array_map('trim', explode(',', $m[1])) as $assignment) {
                [$col, $val] = array_map('trim', explode('=', $assignment, 2));
                $set[$col] = match (strtoupper($val)) {
                    'TRUE' => '1',
                    'FALSE' => '0',
                    default => trim($val, "'"),
                };
            }

            foreach ($this->tables['catalogo_listas_precio'] ?? [] as $i => $row) {
                $code = (string) $row['codlista'];
                $hit = preg_match("/^codlista = '([^']*)'$/", trim($m[2]), $w)
                    ? $code === $w[1]
                    : (preg_match("/^por_defecto = TRUE AND codlista <> '([^']*)'$/", trim($m[2]), $w)
                        && !empty($row['por_defecto']) && $code !== $w[1]);
                if ($hit) {
                    $this->tables['catalogo_listas_precio'][$i] = array_merge($row, $set);
                }
            }

            return true;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $tariff
     * @param array<string, mixed> $list
     */
    public static function sameMirror(array $tariff, array $list): bool
    {
        return (string) ($tariff['nombre'] ?? '') === (string) ($list['nombre'] ?? '')
            && (bool) ($tariff['activa'] ?? false) === (bool) ($list['activa'] ?? false)
            && (bool) ($tariff['por_defecto'] ?? false) === (bool) ($list['por_defecto'] ?? false)
            && (string) ($tariff['coddivisa'] ?? 'EUR') === (string) ($list['coddivisa'] ?? 'EUR');
    }

    /**
     * @param array<string, mixed> $row
     * @return mixed
     */
    private function evaluateExpr(string $expr, array $row)
    {
        $expr = trim($expr);
        if ($expr === '0' || strcasecmp($expr, 'false') === 0) {
            return 0;
        }
        if (preg_match('/^[a-z_][a-z0-9_]*$/i', $expr)) {
            return $row[$expr] ?? null;
        }

        return trim($expr, "'");
    }
}

final class CatalogLegacyTableMigrationTest extends TestCase
{
    /** New tables added by the opcionales-versatilidad change (OVE-07). */
    private const VERSATILIDAD_TABLES = [
        'catalogo_opcional_idiomas',
        'catalogo_flujos',
        'catalogo_flujo_condiciones',
        'catalogo_flujo_acciones',
        'catalogo_flujo_articulos',
        'catalogo_flujo_familias',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        require_once FS_FOLDER . '/base/fs_model.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/Services/CatalogLegacyTableMigration.php';
    }

    private function migrationSource(): string
    {
        $path = FS_FOLDER . '/plugins/catalogo_core/Services/CatalogLegacyTableMigration.php';
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** Extracts a method body by brace matching from its signature. */
    private function methodSource(string $src, string $signature): string
    {
        $start = strpos($src, $signature);
        if ($start === false) {
            self::fail('missing migration method: ' . $signature);
        }

        $open = (int) strpos($src, '{', (int) $start);
        $depth = 0;
        $len = strlen($src);
        for ($i = $open; $i < $len; $i++) {
            if ($src[$i] === '{') {
                $depth++;
            } elseif ($src[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return substr($src, (int) $start, $i - $start + 1);
                }
            }
        }

        self::fail('method body is not terminated: ' . $signature);
    }

    /**
     * @return array<string, list<array<string, mixed>>>
     */
    private function baseTables(): array
    {
        return [
            'tarif_opcionales' => [
                ['id' => 10, 'codigo' => 'OPC-A', 'nombre' => 'Opcional A', 'descripcion' => null, 'precio' => 1.5, 'activo' => 1],
                ['id' => 11, 'codigo' => 'OPC-B', 'nombre' => 'Opcional B', 'descripcion' => null, 'precio' => 2.0, 'activo' => 0],
            ],
            'catalogo_opcionales' => [],
            'tarif_opcional_familia' => [
                ['id' => 100, 'id_opcional' => 10, 'codfamilia' => 'FAM1'],
                ['id' => 101, 'id_opcional' => 11, 'codfamilia' => 'FAM1'],
            ],
            'catalogo_opcional_familias' => [],
            'tarif_articulo_opcional' => [
                ['id' => 200, 'referencia' => 'ART1', 'id_opcional' => 10],
            ],
            'catalogo_articulo_opcional' => [],
            'tarif_opcional_precios' => [
                ['id_opcional' => 10, 'codtarifa' => 'DEF', 'precio' => 1.5, 'en_catalogo' => 1],
                ['id_opcional' => 11, 'codtarifa' => 'DEF', 'precio' => 2.0, 'en_catalogo' => 0],
            ],
            'catalogo_opcional_precios' => [],
            'catalogo_listas_precio' => [
                ['codlista' => 'DEF', 'nombre' => 'Default', 'activa' => 1, 'por_defecto' => 1, 'coddivisa' => 'EUR'],
            ],
            'catalogo_opcional_grupos' => [['id' => 1]],
            'catalogo_articulo_opcional_grupo' => [['id' => 1]],
            'catalogo_opcional_grupo_rel' => [],
            'tarif_tarifas' => [
                ['codtarifa' => 'DEF', 'nombre' => 'Default', 'activa' => 1, 'por_defecto' => 1, 'coddivisa' => 'EUR'],
            ],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    private function baseColumns(): array
    {
        return [
            'catalogo_opcionales' => ['tipo_precio', 'porcentaje', 'id_grupo'],
            'catalogo_opcional_precios' => ['porcentaje'],
            'catalogo_articulo_opcional' => ['obligatorio'],
            'catalogo_articulo_opcional_grupo' => ['obligatorio'],
        ];
    }

    private function freshDb(): CatalogMigrationFakeDb
    {
        return new CatalogMigrationFakeDb($this->baseTables(), $this->baseColumns());
    }

    private function executedContaining(CatalogMigrationFakeDb $db, string $needle): array
    {
        return array_values(array_filter(
            $db->executed,
            static fn (string $sql): bool => stripos($sql, $needle) !== false
        ));
    }

    public function test_both_exist_copies_pending_opcionales_preserving_ids(): void
    {
        $db = $this->freshDb();

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $ids = array_column($db->tables['catalogo_opcionales'], 'id');
        $this->assertSame([10, 11], array_map('intval', $ids));
        $this->assertSame('OPC-A', $db->tables['catalogo_opcionales'][0]['codigo']);
        $this->assertArrayNotHasKey(
            'tipo_precio',
            $db->tables['catalogo_opcionales'][0],
            'the copy must not invent pricing-mode columns; defaults are left untouched'
        );
        $this->assertNotEmpty(
            $this->executedContaining($db, 'INSERT IGNORE INTO catalogo_opcionales'),
            'a bulk copy must be emitted when legacy rows are pending'
        );
    }

    public function test_both_exist_copies_pending_familias_and_articulos(): void
    {
        $db = $this->freshDb();

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $familias = $db->tables['catalogo_opcional_familias'];
        $this->assertSame([100, 101], array_map('intval', array_column($familias, 'id')));

        $articulos = $db->tables['catalogo_articulo_opcional'];
        $this->assertSame([200], array_map('intval', array_column($articulos, 'id')));
        $this->assertSame(0, $articulos[0]['obligatorio'], 'obligatorio must default to 0');
    }

    public function test_steady_state_emits_no_bulk_copy(): void
    {
        $db = $this->freshDb();

        CatalogLegacyTableMigration::migrateIfNeeded($db);
        $db->executed = [];

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $this->assertSame(
            [],
            $this->executedContaining($db, 'INSERT IGNORE INTO catalogo_opcionales'),
            'the second run must skip the bulk copy when nothing is pending'
        );
        $this->assertSame(
            [],
            $this->executedContaining($db, 'INSERT IGNORE INTO catalogo_opcional_familias'),
            'the second run must skip the familias bulk copy'
        );
        $this->assertSame(
            [],
            $this->executedContaining($db, 'INSERT IGNORE INTO catalogo_articulo_opcional ('),
            'the second run must skip the articulo_opcional bulk copy'
        );
    }

    public function test_partial_target_only_copies_missing_ids(): void
    {
        $tables = $this->baseTables();
        $tables['catalogo_opcionales'] = [
            ['id' => 10, 'codigo' => 'OPC-A', 'nombre' => 'Opcional A', 'descripcion' => null, 'precio' => 1.5, 'activo' => 1],
        ];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $this->assertSame([10, 11], array_map('intval', array_column($db->tables['catalogo_opcionales'], 'id')));
    }

    public function test_both_exist_copies_pending_prices_mapping_codtarifa_to_codlista(): void
    {
        $db = $this->freshDb();

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $rows = $db->tables['catalogo_opcional_precios'];
        $this->assertCount(2, $rows);
        $this->assertSame('DEF', $rows[0]['codlista']);
        $this->assertSame(1.5, $rows[0]['precio']);
        $this->assertArrayNotHasKey('porcentaje', $rows[0], 'porcentaje must stay NULL');

        $inserts = $this->executedContaining($db, 'INSERT IGNORE INTO catalogo_opcional_precios');
        $this->assertNotEmpty($inserts);
        $this->assertStringContainsString('codtarifa', $inserts[0]);
    }

    public function test_missing_price_list_is_created_from_tarif_tarifas(): void
    {
        $tables = $this->baseTables();
        $tables['tarif_opcional_precios'] = [
            ['id_opcional' => 10, 'codtarifa' => 'MAYOR', 'precio' => 1.5, 'en_catalogo' => 1],
        ];
        $tables['catalogo_listas_precio'] = [];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $sqls = $this->executedContaining($db, 'catalogo_listas_precio');
        $this->assertNotEmpty($sqls, 'the migration must ensure the referenced price lists exist');
    }

    public function test_stale_mirror_is_realigned_with_its_tariff(): void
    {
        $tables = $this->baseTables();
        $tables['tarif_tarifas'][] = ['codtarifa' => 'EXP', 'nombre' => 'Exportación', 'activa' => 1, 'por_defecto' => 0, 'coddivisa' => 'USD'];
        $tables['catalogo_listas_precio'][] = ['codlista' => 'EXP', 'nombre' => 'EXP', 'activa' => 0, 'por_defecto' => 0, 'coddivisa' => 'EUR'];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $mirror = $this->listRow($db, 'EXP');
        $this->assertSame('USD', $mirror['coddivisa']);
        $this->assertSame('Exportación', $mirror['nombre']);
        $this->assertTrue((bool) $mirror['activa']);
    }

    public function test_tariff_without_option_prices_gets_its_mirror(): void
    {
        $tables = $this->baseTables();
        $tables['tarif_tarifas'][] = ['codtarifa' => 'NUEVA', 'nombre' => 'Nueva', 'activa' => 1, 'por_defecto' => 0, 'coddivisa' => 'MXN'];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $mirror = $this->listRow($db, 'NUEVA');
        $this->assertSame('MXN', $mirror['coddivisa']);
        $this->assertSame('Nueva', $mirror['nombre']);
    }

    public function test_default_is_realigned_across_both_tables(): void
    {
        $tables = $this->baseTables();
        $tables['tarif_tarifas'][0]['por_defecto'] = 0;
        $tables['tarif_tarifas'][] = ['codtarifa' => 'B', 'nombre' => 'B', 'activa' => 1, 'por_defecto' => 1, 'coddivisa' => 'EUR'];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $defaults = array_values(array_map(
            static fn (array $row): string => (string) $row['codlista'],
            array_filter($db->tables['catalogo_listas_precio'], static fn (array $row): bool => (bool) $row['por_defecto'])
        ));
        $this->assertSame(['B'], $defaults);
    }

    public function test_aligned_mirrors_cost_no_write_on_the_list_table(): void
    {
        $tables = $this->baseTables();
        $tables['tarif_tarifas'][] = ['codtarifa' => 'EXP', 'nombre' => 'Exportación', 'activa' => 1, 'por_defecto' => 0, 'coddivisa' => 'USD'];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);
        $db->executed = [];

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $this->assertSame([], $this->executedContaining($db, 'catalogo_listas_precio'));
    }

    public function test_mirror_backfill_skips_when_the_tariff_table_is_missing(): void
    {
        $tables = $this->baseTables();
        unset($tables['tarif_tarifas']);
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $this->assertSame(
            [],
            array_values(array_filter(
                $db->executed,
                static fn (string $sql): bool => (bool) preg_match('/^UPDATE catalogo_listas_precio\b/i', $sql)
            ))
        );
    }

    public function test_list_without_tariff_is_promoted_to_a_tariff(): void
    {
        $tables = $this->baseTables();
        $tables['catalogo_listas_precio'][] = ['codlista' => 'MAY', 'nombre' => 'Mayoristas', 'activa' => 0, 'por_defecto' => 0, 'coddivisa' => 'USD'];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $tariff = $this->tariffRow($db, 'MAY');
        $this->assertSame('Mayoristas', $tariff['nombre']);
        $this->assertSame('USD', $tariff['coddivisa']);
        $this->assertFalse((bool) $tariff['activa'], 'an inactive list becomes an inactive tariff');
        $this->assertFalse((bool) $tariff['por_defecto']);
    }

    public function test_promoted_list_never_steals_the_tariff_default(): void
    {
        $tables = $this->baseTables();
        $tables['catalogo_listas_precio'][] = ['codlista' => 'OLD', 'nombre' => 'Antigua', 'activa' => 1, 'por_defecto' => 1, 'coddivisa' => 'EUR'];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $this->assertFalse((bool) $this->tariffRow($db, 'OLD')['por_defecto'], 'DEF stays the default tariff');
        $this->assertFalse((bool) $this->listRow($db, 'OLD')['por_defecto'], 'and the mirror follows its tariff');
        $this->assertTrue((bool) $this->tariffRow($db, 'DEF')['por_defecto']);
    }

    public function test_promoted_default_list_becomes_the_default_tariff_when_none_is(): void
    {
        $tables = $this->baseTables();
        $tables['tarif_tarifas'][0]['por_defecto'] = 0;
        $tables['catalogo_listas_precio'][0]['por_defecto'] = 0;
        $tables['catalogo_listas_precio'][] = ['codlista' => 'L', 'nombre' => 'L', 'activa' => 1, 'por_defecto' => 1, 'coddivisa' => 'EUR'];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $this->assertTrue((bool) $this->tariffRow($db, 'L')['por_defecto']);
    }

    public function test_list_promotion_runs_once(): void
    {
        $tables = $this->baseTables();
        $tables['catalogo_listas_precio'][] = ['codlista' => 'MAY', 'nombre' => 'Mayoristas', 'activa' => 1, 'por_defecto' => 0, 'coddivisa' => 'EUR'];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);
        $db->executed = [];
        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $this->assertSame([], $this->executedContaining($db, 'INSERT INTO tarif_tarifas'));
        $this->assertCount(1, array_filter(
            $db->tables['tarif_tarifas'],
            static fn (array $row): bool => (string) $row['codtarifa'] === 'MAY'
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function tariffRow(CatalogMigrationFakeDb $db, string $codtarifa): array
    {
        foreach ($db->tables['tarif_tarifas'] ?? [] as $row) {
            if ((string) $row['codtarifa'] === $codtarifa) {
                return $row;
            }
        }

        $this->fail('tarif_tarifas has no row ' . $codtarifa);
    }

    /**
     * @return array<string, mixed>
     */
    private function listRow(CatalogMigrationFakeDb $db, string $codlista): array
    {
        foreach ($db->tables['catalogo_listas_precio'] ?? [] as $row) {
            if ((string) $row['codlista'] === $codlista) {
                return $row;
            }
        }

        $this->fail('catalogo_listas_precio has no row ' . $codlista);
    }

    public function test_orphan_descriptions_are_purged_once(): void
    {
        $tables = $this->baseTables();
        $tables['articulo_descripciones'] = [
            ['id' => 1, 'referencia' => 'ART1', 'codidioma' => 'es', 'descripcion' => 'Hola', 'descripcion_larga' => null],
            ['id' => 2, 'referencia' => 'ART1', 'codidioma' => 'zz', 'descripcion' => 'Orphan', 'descripcion_larga' => null],
        ];
        $tables['catalogo_idiomas'] = [
            ['codidioma' => 'es', 'nombre' => 'Español', 'activo' => 1, 'por_defecto' => 1],
        ];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $this->assertSame(
            ['es'],
            array_column($db->tables['articulo_descripciones'], 'codidioma'),
            'rows whose codidioma has no registry row must be removed'
        );
        $this->assertNotEmpty(
            $this->executedContaining($db, 'DELETE d FROM articulo_descripciones'),
            'the purge must emit one delete when orphans are pending'
        );

        $db->executed = [];
        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $this->assertSame(
            [],
            $this->executedContaining($db, 'DELETE d FROM articulo_descripciones'),
            'the purge must be idempotent: a second run is a no-op'
        );
    }

    public function test_creates_the_opcional_group_bridge_when_missing(): void
    {
        $tables = $this->baseTables();
        unset($tables['catalogo_opcional_grupo_rel']); // force the create path
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $creates = $this->executedContaining($db, 'CREATE TABLE IF NOT EXISTS catalogo_opcional_grupo_rel');
        $this->assertNotEmpty($creates, 'the migration must create the bridge when it is missing');
        $this->assertStringContainsString(
            'UNIQUE KEY catalogo_opcional_grupo_rel_unique (id_opcional, id_grupo)',
            $creates[0]
        );
        $this->assertArrayHasKey('catalogo_opcional_grupo_rel', $db->tables);
    }

    public function test_backfills_the_bridge_from_positive_id_grupo_idempotently(): void
    {
        $tables = $this->baseTables();
        unset(
            $tables['tarif_opcionales'],
            $tables['tarif_opcional_familia'],
            $tables['tarif_articulo_opcional'],
            $tables['tarif_opcional_precios']
        );
        $tables['catalogo_opcionales'] = [
            ['id' => 1, 'id_grupo' => 5],
            ['id' => 2, 'id_grupo' => null],
            ['id' => 3, 'id_grupo' => 0],
        ];
        $tables['catalogo_opcional_grupo_rel'] = [];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $pairs = array_map(
            static fn (array $row): array => [
                'id_opcional' => (int) $row['id_opcional'],
                'id_grupo' => (int) $row['id_grupo'],
            ],
            $db->tables['catalogo_opcional_grupo_rel']
        );
        $this->assertSame(
            [['id_opcional' => 1, 'id_grupo' => 5]],
            $pairs,
            'only positive id_grupo values become bridge rows'
        );
        $this->assertNotEmpty($this->executedContaining($db, 'INSERT IGNORE INTO catalogo_opcional_grupo_rel'));

        $db->executed = [];
        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $this->assertSame(
            [],
            $this->executedContaining($db, 'INSERT IGNORE INTO catalogo_opcional_grupo_rel'),
            'the second run must skip the backfill when no pair is pending'
        );
        $this->assertCount(1, $db->tables['catalogo_opcional_grupo_rel']);
    }

    public function test_grouped_assignments_read_the_bridge(): void
    {
        $tables = $this->baseTables();
        unset(
            $tables['tarif_articulo_opcional'],
            $tables['tarif_opcionales'],
            $tables['tarif_opcional_familia'],
            $tables['tarif_opcional_precios']
        );
        $tables['catalogo_opcionales'] = [['id' => 7, 'id_grupo' => 3]];
        $tables['catalogo_articulo_opcional'] = [
            ['id' => 50, 'referencia' => 'ART1', 'id_opcional' => 7, 'obligatorio' => 0],
        ];
        $tables['catalogo_opcional_grupo_rel'] = [];
        $db = new CatalogMigrationFakeDb($tables, $this->baseColumns());

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $inserts = $this->executedContaining($db, 'INSERT IGNORE INTO catalogo_articulo_opcional_grupo');
        $this->assertNotEmpty($inserts);
        $this->assertStringContainsString(
            'INNER JOIN catalogo_opcional_grupo_rel r ON r.id_opcional = ao.id_opcional',
            $inserts[0],
            'the grouped-assignment insert must source membership from the bridge'
        );

        $deletes = $this->executedContaining($db, 'DELETE ao FROM catalogo_articulo_opcional');
        $this->assertNotEmpty($deletes);
        $this->assertStringContainsString(
            'INNER JOIN catalogo_opcional_grupo_rel r ON r.id_opcional = ao.id_opcional',
            $deletes[0],
            'the grouped-assignment delete must source membership from the bridge'
        );
    }

    public function test_versatilidad_tables_are_created_when_missing(): void
    {
        $db = $this->freshDb();

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        foreach (self::VERSATILIDAD_TABLES as $table) {
            $creates = array_values(array_filter(
                $this->executedContaining($db, 'CREATE TABLE'),
                static fn (string $sql): bool => stripos($sql, $table) !== false
            ));
            $this->assertNotEmpty($creates, $table . ' must be created when missing');
            $this->assertArrayHasKey($table, $db->tables, $table . ' must exist after the migration');
        }
    }

    public function test_versatilidad_table_creation_is_idempotent(): void
    {
        $db = $this->freshDb();
        CatalogLegacyTableMigration::migrateIfNeeded($db);
        $db->executed = [];

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        foreach (self::VERSATILIDAD_TABLES as $table) {
            $creates = array_values(array_filter(
                $this->executedContaining($db, 'CREATE TABLE'),
                static fn (string $sql): bool => stripos($sql, $table) !== false
            ));
            $this->assertSame([], $creates, $table . ' must not be re-created on a second run');
        }
    }

    public function test_per_product_max_and_external_code_columns_reach_existing_tables(): void
    {
        $db = $this->freshDb();

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $added = implode("\n", $this->executedContaining($db, 'ALTER TABLE'));
        $this->assertStringContainsString('ALTER TABLE `catalogo_articulo_opcional` ADD `cantidad_max` INT NOT NULL DEFAULT 1', $added);
        $this->assertStringContainsString('ALTER TABLE `catalogo_opcional_grupos` ADD `codigo_externo` VARCHAR(30) NULL', $added);
        $this->assertStringContainsString('ALTER TABLE `catalogo_opcional_grupo_rel` ADD `codigo_externo` VARCHAR(30) NULL', $added);
        $this->assertStringContainsString('ALTER TABLE `catalogo_opcional_grupos` ADD `cantidad_max` INT NULL', $added);
        $this->assertStringContainsString('ALTER TABLE `catalogo_opcional_grupos` ADD `codigo_externo_cantidad` VARCHAR(30) NULL', $added);
        $this->assertStringContainsString('ALTER TABLE `catalogo_articulo_opcional_grupo` ADD `cantidad_min` INT NULL', $added);
        $this->assertStringContainsString('ALTER TABLE `catalogo_articulo_opcional` ADD `cantidad_min` INT NULL', $added);

        $db->executed = [];
        CatalogLegacyTableMigration::migrateIfNeeded($db);
        $this->assertSame([], $this->executedContaining($db, 'ALTER TABLE'), 'the second run adds nothing');
    }

    public function test_cantidad_min_max_and_imagen_columns_are_added_guarded_by_a_pre_check(): void
    {
        $db = $this->freshDb();

        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $cantidadMin = array_filter(
            $db->executed,
            static fn (string $sql): bool => stripos($sql, 'ADD `cantidad_min`') !== false
        );
        $cantidad = array_filter(
            $db->executed,
            static fn (string $sql): bool => stripos($sql, 'ADD `cantidad_max`') !== false
        );
        $imagen = array_filter(
            $db->executed,
            static fn (string $sql): bool => stripos($sql, 'ADD `imagen`') !== false
        );
        $this->assertNotEmpty($cantidadMin, 'cantidad_min must be added when missing');
        $this->assertNotEmpty($cantidad, 'cantidad_max must be added when missing');
        $this->assertNotEmpty($imagen, 'imagen must be added when missing');
        $this->assertStringContainsString('DEFAULT 1', implode(' ', $cantidadMin));
        $this->assertStringContainsString('DEFAULT 1', implode(' ', $cantidad));

        $db->executed = [];
        CatalogLegacyTableMigration::migrateIfNeeded($db);

        $this->assertSame(
            [],
            array_filter($db->executed, static fn (string $sql): bool => stripos($sql, 'ADD `cantidad_min`') !== false),
            'the second run must skip cantidad_min when the column exists'
        );
        $this->assertSame(
            [],
            array_filter($db->executed, static fn (string $sql): bool => stripos($sql, 'ADD `cantidad_max`') !== false),
            'the second run must skip cantidad_max when the column exists'
        );
        $this->assertSame(
            [],
            array_filter($db->executed, static fn (string $sql): bool => stripos($sql, 'ADD `imagen`') !== false),
            'the second run must skip imagen when the column exists'
        );
    }

    public function test_versatilidad_ddl_is_additive_with_fk_and_unique_constraints(): void
    {
        $method = $this->methodSource(
            $this->migrationSource(),
            'function syncOpcionalVersatilidad('
        );

        // Foreign keys and uniqueness of the new schema.
        $this->assertStringContainsString('catalogo_opcional_idiomas', $method);
        $this->assertStringContainsString('UNIQUE (codigo, codidioma)', $method);
        $this->assertStringContainsString('FOREIGN KEY (codigo)', $method);
        $this->assertStringContainsString('ON DELETE CASCADE ON UPDATE CASCADE', $method);
        $this->assertStringContainsString('UNIQUE (id_flujo, referencia)', $method);
        // The article FK target is assembled via REFERENCED_PRODUCT_TABLE to
        // respect the GDI-06 frozen guard (ArticuloDescripcionFrozenBaseTest),
        // which forbids the literal table name in this file.
        $this->assertStringContainsString('FOREIGN KEY (referencia)', $method);
        $this->assertStringContainsString('self::REFERENCED_PRODUCT_TABLE', $method);
        $this->assertStringContainsString('(referencia) ON DELETE CASCADE ON UPDATE CASCADE', $method);
        $this->assertStringContainsString('REFERENCES familias (codfamilia)', $method);
        $this->assertStringContainsString('CREATE TABLE IF NOT EXISTS', $method);

        // Additive only: no destructive DDL in the new migration method.
        $this->assertStringNotContainsString('DROP', $method);
        $this->assertStringNotContainsString('DELETE FROM', $method);
        $this->assertStringNotContainsString('TRUNCATE', $method);
    }
}
