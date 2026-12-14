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

namespace FSFramework\Plugins\catalogo_core\Services;

/**
 * Runs the idempotent boot checks (schema ensures, migrations, backfills) once
 * instead of on every request.
 *
 * Every check is safe to repeat, but repeating them cost ~250 ms and ~450
 * queries per request, even for a one-field AJAX save. A check runs again
 * when:
 * - its fingerprint changes: plugin version or the code of its migrations
 *   (file modification times), so a deploy or a pulled change re-runs it;
 * - it last ran more than {@see self::TTL} seconds ago: the self-healing
 *   safety net (a table dropped by hand, a migration that failed half way)
 *   still works, just not on every request;
 * - its record is missing (fresh install, restored database).
 *
 * The record lives in `fs_vars` (one row per check) so it travels with the
 * database: a restored older database has its own record, not this one.
 * Within a request each check runs at most once.
 *
 * On cores that provide {@see \FSFramework\Core\Boot\BootStamp}, a file
 * stamp in tmp/ mirrors the record, so a check that is not due costs no query
 * at all. Clearing the caches (admin_info) drops the stamps; the fs_vars record
 * then decides again.
 */
final class BootCheckGuard
{
    /** Seconds after which a check runs again even with the same fingerprint. */
    public const TTL = 3600;

    private const PREFIX = 'boot_';

    /** Length of fs_vars.name (varchar(35)). */
    private const MAX_KEY = 35;

    /** @var array<string, true> checks already handled in this request */
    private static array $handled = [];

    /**
     * Runs $check unless it already ran with this fingerprint less than TTL
     * seconds ago. A check that throws is not recorded, so the next request
     * retries it.
     *
     * @param callable(): void $check
     * @return bool whether the check ran
     */
    public static function run(string $name, string $fingerprint, callable $check, ?\fs_db2 $db = null, ?int $now = null): bool
    {
        if (isset(self::$handled[$name])) {
            return false;
        }
        self::$handled[$name] = true;

        $now ??= time();
        // Fast path, no query: the core file stamp says this check already ran
        // with this fingerprint less than TTL seconds ago. Only on the default
        // database: an injected $db (tests, tools) always reads its own record.
        $stamp = $db === null ? self::stamp() : null;
        if ($stamp !== null && $stamp->isFresh(self::key($name), $fingerprint, self::TTL, $now)) {
            return false;
        }

        $db ??= self::db();
        $record = $db !== null ? self::read($db, $name) : null;
        if (!self::isDue($record, $fingerprint, $now)) {
            // Up to date in fs_vars: stamp it with the same age, so the stamp
            // expires when the record would.
            $stamp?->mark(self::key($name), $fingerprint, (int) ($record['at'] ?? $now));

            return false;
        }

        $check();

        if ($db !== null) {
            self::write($db, $name, $fingerprint, $now);
            $stamp?->mark(self::key($name), $fingerprint, $now);
        }

        return true;
    }

    /**
     * The core stamp store, when this core ships it (src/Core/Boot/BootStamp.php);
     * older cores keep the fs_vars-only behaviour.
     */
    private static function stamp(): ?\FSFramework\Core\Boot\BootStamp
    {
        return class_exists(\FSFramework\Core\Boot\BootStamp::class)
            ? \FSFramework\Core\Boot\BootStamp::instance()
            : null;
    }

    /**
     * Whether a check with this stored record must run again.
     *
     * @param array{fp?: mixed, at?: mixed}|null $record
     */
    public static function isDue(?array $record, string $fingerprint, int $now): bool
    {
        if ($record === null || ($record['fp'] ?? null) !== $fingerprint) {
            return true;
        }

        return $now - (int) ($record['at'] ?? 0) >= self::TTL;
    }

    /**
     * Fingerprint of a plugin's boot checks: its version plus the newest
     * modification time of the given files (globs allowed), so editing a
     * migration re-runs it without bumping the version.
     *
     * @param list<string> $patterns absolute paths or glob patterns
     */
    public static function fingerprint(string $pluginDir, array $patterns): string
    {
        $version = '';
        $ini = @parse_ini_file($pluginDir . '/fsframework.ini');
        if (is_array($ini)) {
            $version = (string) ($ini['version'] ?? '');
        }

        $mtime = 0;
        foreach ($patterns as $pattern) {
            foreach (glob($pattern) ?: [] as $file) {
                $mtime = max($mtime, (int) @filemtime($file));
            }
        }

        return $version . '@' . $mtime;
    }

    /** Forgets what ran in this request (tests and long-running workers). */
    public static function reset(): void
    {
        self::$handled = [];
    }

    /** fs_vars key of a check; a name that does not fit is shortened to a hash. */
    public static function key(string $name): string
    {
        $key = self::PREFIX . $name;

        return strlen($key) <= self::MAX_KEY ? $key : self::PREFIX . substr(md5($name), 0, self::MAX_KEY - strlen(self::PREFIX));
    }

    /** @return array{fp?: mixed, at?: mixed}|null */
    private static function read(\fs_db2 $db, string $name): ?array
    {
        // `varchar` is a reserved word in MySQL/MariaDB: read with * (as fs_var does).
        $data = $db->select('SELECT * FROM fs_vars WHERE name = ' . $db->var2str(self::key($name)) . ';');
        if (!$data) {
            return null;
        }

        $record = json_decode((string) $data[0]['varchar'], true);

        return is_array($record) ? $record : null;
    }

    private static function write(\fs_db2 $db, string $name, string $fingerprint, int $now): void
    {
        $key = $db->var2str(self::key($name));
        $value = $db->var2str((string) json_encode(['fp' => $fingerprint, 'at' => $now]));
        // Same quoting as fs_var::simple_save(): `varchar` is reserved in MySQL.
        $columna = defined('FS_DB_TYPE') && strtolower((string) FS_DB_TYPE) === 'mysql' ? '`varchar`' : 'varchar';
        if ($db->select('SELECT 1 FROM fs_vars WHERE name = ' . $key . ';')) {
            $db->exec('UPDATE fs_vars SET ' . $columna . ' = ' . $value . ' WHERE name = ' . $key . ';');
        } else {
            $db->exec('INSERT INTO fs_vars (name, ' . $columna . ') VALUES (' . $key . ', ' . $value . ');');
        }
    }

    private static function db(): ?\fs_db2
    {
        try {
            if (!class_exists('\fs_db2', false)) {
                require_once FS_FOLDER . '/base/fs_core_log.php';
                require_once FS_FOLDER . '/base/fs_db2.php';
            }
            $db = new \fs_db2();

            return $db->connected() || $db->connect() ? $db : null;
        } catch (\Throwable $e) {
            error_log('[catalogo_core] BootCheckGuard without database: ' . $e->getMessage());

            return null;
        }
    }
}
