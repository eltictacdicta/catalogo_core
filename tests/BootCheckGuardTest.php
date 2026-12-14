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

use FSFramework\Plugins\catalogo_core\Services\BootCheckGuard;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/BootCheckGuard.php';

/**
 * Los chequeos de arranque (migraciones, esquema, backfill) se ejecutaban en
 * cada petición: ~250 ms y ~450 consultas incluso para guardar un campo.
 * Ahora corren una vez por huella (versión + código) y, como red de
 * seguridad, una vez por hora.
 */
final class BootCheckGuardTest extends TestCase
{
    private const NOMBRE = 'zz_test_guard';

    protected function setUp(): void
    {
        BootCheckGuard::reset();
    }

    public function test_runs_without_record_with_another_fingerprint_or_after_the_ttl(): void
    {
        $ahora = 1_000_000;

        $this->assertTrue(BootCheckGuard::isDue(null, 'v1@1', $ahora), 'fresh install or restored database');
        $this->assertTrue(BootCheckGuard::isDue(['fp' => 'v1@1', 'at' => $ahora], 'v2@1', $ahora), 'new version or new code');
        $this->assertFalse(BootCheckGuard::isDue(['fp' => 'v1@1', 'at' => $ahora - 10], 'v1@1', $ahora));
        $this->assertTrue(
            BootCheckGuard::isDue(['fp' => 'v1@1', 'at' => $ahora - BootCheckGuard::TTL], 'v1@1', $ahora),
            'hourly safety net'
        );
    }

    public function test_keys_fit_the_fs_vars_name_column(): void
    {
        $this->assertSame('boot_catalogo_core', BootCheckGuard::key('catalogo_core'));

        $larga = BootCheckGuard::key('tarifario_caracteristicas_y_mas_cosas');
        $this->assertLessThanOrEqual(35, strlen($larga), 'fs_vars.name is varchar(35)');
        $this->assertStringStartsWith('boot_', $larga);
        $this->assertNotSame($larga, BootCheckGuard::key('tarifario_caracteristicas_y_otras_cosas'));
    }

    public function test_fingerprint_follows_the_version_and_the_code(): void
    {
        $dir = sys_get_temp_dir() . '/boot_guard_' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/fsframework.ini', "version = 1.2.3\n");
        file_put_contents($dir . '/Migration.php', '<?php');
        touch($dir . '/Migration.php', 1_700_000_000);

        try {
            $antes = BootCheckGuard::fingerprint($dir, [$dir . '/*.php']);
            $this->assertSame('1.2.3@1700000000', $antes);

            touch($dir . '/Migration.php', 1_700_000_100);
            clearstatcache();
            $this->assertNotSame($antes, BootCheckGuard::fingerprint($dir, [$dir . '/*.php']), 'an edited migration runs again');
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    public function test_a_check_runs_once_and_is_recorded(): void
    {
        $db = $this->db();
        $veces = 0;
        $check = static function () use (&$veces): void {
            $veces++;
        };

        try {
            $this->assertTrue(BootCheckGuard::run(self::NOMBRE, 'v1@1', $check, $db));
            $this->assertFalse(BootCheckGuard::run(self::NOMBRE, 'v1@1', $check, $db), 'once per request');

            BootCheckGuard::reset(); // next request
            $this->assertFalse(BootCheckGuard::run(self::NOMBRE, 'v1@1', $check, $db), 'recorded in fs_vars');

            BootCheckGuard::reset();
            $this->assertTrue(BootCheckGuard::run(self::NOMBRE, 'v2@1', $check, $db), 'new fingerprint');
            $this->assertSame(2, $veces);
        } finally {
            $db->exec("DELETE FROM fs_vars WHERE name = " . $db->var2str(BootCheckGuard::key(self::NOMBRE)) . ';');
        }
    }

    public function test_a_fresh_core_stamp_skips_the_check_without_touching_the_database(): void
    {
        if (!class_exists(\FSFramework\Core\Boot\BootStamp::class)) {
            $this->markTestSkipped('This core has no BootStamp.');
        }

        $dir = sys_get_temp_dir() . '/boot_guard_test_' . bin2hex(random_bytes(6));
        mkdir($dir);
        $stamp = new \FSFramework\Core\Boot\BootStamp($dir . '/boot_', 'test');
        \FSFramework\Core\Boot\BootStamp::setInstance($stamp);

        try {
            $stamp->mark(BootCheckGuard::key(self::NOMBRE), 'v1@1', 1000);
            $check = static function (): void {
                self::fail('A check with a fresh stamp must not run.');
            };

            // No $db: the default path. A fresh stamp answers before any query.
            $this->assertFalse(BootCheckGuard::run(self::NOMBRE, 'v1@1', $check, null, 1000 + BootCheckGuard::TTL - 1));
        } finally {
            \FSFramework\Core\Boot\BootStamp::setInstance(null);
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    public function test_init_runs_the_boot_checks_through_the_guard_and_upgrade_does_not(): void
    {
        $src = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/Init.php');

        $init = substr($src, (int) strpos($src, 'public function init(): void'), 1500);
        $this->assertStringContainsString("BootCheckGuard::run('catalogo_core', self::bootFingerprint()", $init);
        $this->assertStringNotContainsString('self::migrateLegacyTables();', $init, 'migrations live in runBootChecks()');

        // upgrade() is the explicit version-change path: it always runs in full.
        $upgrade = substr($src, (int) strpos($src, 'public static function upgrade(): void'), 800);
        $this->assertStringNotContainsString('BootCheckGuard', $upgrade);
        $this->assertStringContainsString('self::migrateLegacyTables();', $upgrade);
    }

    private function db(): \fs_db2
    {
        require_once FS_FOLDER . '/base/fs_core_log.php';
        require_once FS_FOLDER . '/base/fs_db2.php';
        $db = new \fs_db2();
        if (!$db->connect() || !$db->table_exists('fs_vars')) {
            $this->markTestSkipped('Sin base de datos con fs_vars.');
        }

        return $db;
    }
}
