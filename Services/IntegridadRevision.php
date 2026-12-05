<?php
/**
 * This file is part of catalogo_core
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
 * Comprobaciones de datos de catalogo_core para «Revisar y corregir» (system_updater).
 * Solo lee. Lo que falte del esquema lo informa el revisor del núcleo desde los XML.
 */
final class IntegridadRevision
{
    /** @return list<string> */
    public static function avisos(\fs_db2 $db): array
    {
        $contar = static function (string $sql) use ($db): int {
            $fila = $db->select($sql);

            return is_array($fila) ? (int) ($fila[0]['n'] ?? 0) : 0;
        };

        $avisos = [];
        if ($db->table_exists('catalogo_opcionales')) {
            $n = $contar("SELECT COUNT(*) AS n FROM catalogo_opcionales WHERE referencia IS NULL OR referencia = '';");
            if ($n > 0) {
                $avisos[] = $n . ' opcionales sin referencia (Corregir las rellena desde ref_sap, el código u OPC<id>).';
            }
            $n = $contar("SELECT COUNT(*) AS n FROM catalogo_opcionales WHERE referencia LIKE '%&%;%';");
            if ($n > 0) {
                $avisos[] = $n . ' opcionales con la referencia escapada en HTML (p. ej. «&gt;»); si siguen tras Corregir, chocan con otra y hay que resolverlos a mano.';
            }
        }
        if ($db->table_exists('catalogo_opcional_componentes')) {
            $n = $contar('SELECT COUNT(*) AS n FROM catalogo_opcional_componentes c'
                . ' LEFT JOIN articulos a ON a.referencia = c.referencia_pieza WHERE a.referencia IS NULL;');
            if ($n > 0) {
                $avisos[] = $n . ' piezas de lotes o alternativas apuntan a artículos que no existen (revisar a mano en la ficha del opcional).';
            }
        }

        return $avisos;
    }
}
