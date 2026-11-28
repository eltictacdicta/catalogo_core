<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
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
 * referencias-consistentes REF-01/REF-06: identificador interno de artículos.
 *
 * Añade `articulos.id` (entero, automático, único, nunca editable) y lo rellena
 * para los existentes. La referencia sigue siendo la clave primaria. Aditiva e
 * idempotente: si la columna ya existe no hace nada.
 *
 * Tiene que correr antes de que se instancie `articulo`: el comparador de
 * esquemas añadiría la columna `serial` sin índice y MySQL la rechazaría.
 */
final class ReferenciasMigration
{
    public static function migrateIfNeeded(\fs_db2 $db): void
    {
        if (self::columnaExiste($db, 'articulos', 'id')) {
            return;
        }

        foreach (self::sentencias(self::postgres()) as $sql) {
            if (!$db->exec($sql)) {
                error_log('[catalogo_core] No se pudo añadir articulos.id: ' . $sql);
                return;
            }
        }
        self::invalidarCache('articulos');
    }

    /**
     * El índice único va en la misma sentencia: MySQL exige que una columna
     * AUTO_INCREMENT tenga índice.
     *
     * @return list<string>
     */
    public static function sentencias(bool $postgres): array
    {
        return $postgres
            ? [
                'ALTER TABLE articulos ADD COLUMN id SERIAL;',
                'ALTER TABLE articulos ADD CONSTRAINT articulos_id_unique UNIQUE (id);',
            ]
            : ['ALTER TABLE `articulos` ADD `id` INT NOT NULL AUTO_INCREMENT, ADD UNIQUE KEY `articulos_id_unique` (`id`);'];
    }

    private static function columnaExiste(\fs_db2 $db, string $tabla, string $columna): bool
    {
        $data = self::postgres()
            ? $db->select("SELECT 1 FROM information_schema.columns WHERE table_schema = 'public' AND table_name = "
                . $db->var2str($tabla) . ' AND column_name = ' . $db->var2str($columna) . ' LIMIT 1;')
            : $db->select('SHOW COLUMNS FROM `' . $tabla . '` LIKE ' . $db->var2str($columna) . ';');

        return (bool) $data;
    }

    private static function postgres(): bool
    {
        return defined('FS_DB_TYPE') && FS_DB_TYPE === 'postgresql';
    }

    private static function invalidarCache(string $tabla): void
    {
        try {
            require_once FS_FOLDER . '/base/fs_cache.php';
            $cache = new \fs_cache();
            $checked = $cache->get_array('fs_checked_tables');
            if (is_array($checked) && in_array($tabla, $checked, true)) {
                $cache->set('fs_checked_tables', array_values(array_diff($checked, [$tabla])), 5400);
            }
        } catch (\Throwable $e) {
            error_log('[catalogo_core] No se pudo invalidar fs_checked_tables: ' . $e->getMessage());
        }
    }
}
