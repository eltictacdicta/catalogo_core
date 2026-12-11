<?php
/**
 * This file is part of the catalogo_core plugin
 * Copyright (C) 2026 FSFramework Team
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */
declare(strict_types=1);

namespace FSFramework\Plugins\catalogo_core\Services;

/**
 * Da posición a los miembros de grupo que no la tienen
 * (`catalogo_opcional_grupo_rel.orden` NULL), sin cambiar lo que se ve:
 * los sin orden ya salían detrás de los ordenados y por nombre, y así se
 * numeran, a continuación del mayor orden del grupo y de 10 en 10.
 *
 * Idempotente: solo toca filas con orden NULL. Si la columna aún no existe
 * (la crea el XML del modelo) no hace nada.
 */
final class GrupoMiembroOrdenMigration
{
    private const TABLE = 'catalogo_opcional_grupo_rel';
    private const PASO = 10;

    /** @return int filas numeradas */
    public static function migrateIfNeeded(\fs_db2 $db): int
    {
        if (!$db->table_exists(self::TABLE)
            || !in_array('orden', array_column($db->get_columns(self::TABLE) ?: [], 'name'), true)) {
            return 0;
        }

        $sinOrden = $db->select('SELECT r.id, r.id_grupo FROM ' . self::TABLE . ' r'
            . ' LEFT JOIN catalogo_opcionales o ON o.id = r.id_opcional'
            . ' WHERE r.orden IS NULL ORDER BY r.id_grupo ASC, o.nombre ASC, r.id ASC;') ?: [];
        if ($sinOrden === []) {
            return 0;
        }

        $maximo = [];
        foreach ($db->select('SELECT id_grupo, MAX(orden) AS m FROM ' . self::TABLE
            . ' WHERE orden IS NOT NULL GROUP BY id_grupo;') ?: [] as $r) {
            $maximo[(int) $r['id_grupo']] = (int) $r['m'];
        }

        $hechas = 0;
        foreach ($sinOrden as $r) {
            $grupo = (int) $r['id_grupo'];
            $maximo[$grupo] = ($maximo[$grupo] ?? 0) + self::PASO;
            if ($db->exec('UPDATE ' . self::TABLE . ' SET orden = ' . $maximo[$grupo]
                . ' WHERE id = ' . (int) $r['id'] . ' AND orden IS NULL;')) {
                $hechas++;
            }
        }

        return $hechas;
    }
}
