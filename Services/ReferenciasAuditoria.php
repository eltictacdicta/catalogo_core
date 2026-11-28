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
 * Auditoría de referencias (referencias-consistentes WU-0): solo lectura.
 *
 * Informa de lo que impediría que la referencia de artículos y opcionales sea
 * obligatoria, única y de hasta 18 caracteres (REF-01/04/06) y de las tablas que
 * guardan la referencia del artículo sin clave foránea (REF-02). No escribe
 * nada; las tablas que no existen se informan, no fallan.
 */
class ReferenciasAuditoria
{
    public const LONGITUD = 18;
    private const MUESTRA = 200;

    public function __construct(private object $db)
    {
    }

    /** @return array<string, mixed> */
    public function informe(): array
    {
        return [
            'articulos' => $this->articulos(),
            'ref_sap' => $this->refSapArticulos(),
            'opcionales' => $this->opcionales(),
            'esquema' => $this->esquema(),
        ];
    }

    /** @return array<string, mixed> */
    private function articulos(): array
    {
        $total = (int) ($this->rows('SELECT COUNT(*) AS n FROM articulos;')[0]['n'] ?? 0);
        $largas = array_column($this->rows('SELECT referencia FROM articulos WHERE ' . $this->len('referencia') . ' > '
            . self::LONGITUD . ' ORDER BY referencia LIMIT ' . self::MUESTRA . ';'), 'referencia');

        return ['total' => $total, 'mas_de_18' => $largas];
    }

    /**
     * «Ref SAP» de la tabla `tarif_articulos` (columna `ref`) frente a la referencia: será
     * la misma cosa (REF-03), así que todo lo que no coincida hay que decidirlo.
     *
     * @return array<string, mixed>
     */
    private function refSapArticulos(): array
    {
        if (!$this->existe('tarif_articulos')) {
            return ['tabla_existe' => false];
        }

        $conRef = 'ref IS NOT NULL AND TRIM(ref) <> \'\'';

        return [
            'tabla_existe' => true,
            'con_ref' => (int) ($this->rows('SELECT COUNT(*) AS n FROM tarif_articulos WHERE ' . $conRef . ';')[0]['n'] ?? 0),
            'distinta' => $this->rows('SELECT referencia, ref FROM tarif_articulos WHERE ' . $conRef
                . ' AND TRIM(ref) <> referencia ORDER BY referencia LIMIT ' . self::MUESTRA . ';'),
            'repetidas' => $this->rows('SELECT TRIM(ref) AS ref, COUNT(*) AS n FROM tarif_articulos WHERE ' . $conRef
                . ' GROUP BY TRIM(ref) HAVING COUNT(*) > 1 ORDER BY 1 LIMIT ' . self::MUESTRA . ';'),
            // Renombrar a esa Ref SAP chocaría con otro artículo que ya la tiene como referencia.
            'chocan' => $this->rows('SELECT t.referencia, t.ref FROM tarif_articulos t INNER JOIN articulos a'
                . ' ON a.referencia = TRIM(t.ref) WHERE TRIM(t.ref) <> t.referencia ORDER BY t.referencia LIMIT ' . self::MUESTRA . ';'),
            'mas_de_18' => $this->rows('SELECT referencia, ref FROM tarif_articulos WHERE ' . $this->len('TRIM(ref)') . ' > '
                . self::LONGITUD . ' LIMIT ' . self::MUESTRA . ';'),
        ];
    }

    /** @return array<string, mixed> */
    private function opcionales(): array
    {
        $total = (int) ($this->rows('SELECT COUNT(*) AS n FROM catalogo_opcionales;')[0]['n'] ?? 0);
        if (!$this->existe('tarif_opcional_ext')) {
            return ['total' => $total, 'tabla_existe' => false];
        }

        $conRef = 'e.ref_sap IS NOT NULL AND TRIM(e.ref_sap) <> \'\'';

        return [
            'total' => $total,
            'tabla_existe' => true,
            'sin_ref' => $this->rows('SELECT o.id, o.codigo, o.nombre FROM catalogo_opcionales o LEFT JOIN tarif_opcional_ext e'
                . ' ON e.id_opcional = o.id WHERE NOT (' . $conRef . ') OR e.id_opcional IS NULL ORDER BY o.id LIMIT ' . self::MUESTRA . ';'),
            'repetidas' => $this->rows('SELECT TRIM(e.ref_sap) AS ref, COUNT(*) AS n FROM tarif_opcional_ext e WHERE ' . $conRef
                . ' GROUP BY TRIM(e.ref_sap) HAVING COUNT(*) > 1 ORDER BY 1 LIMIT ' . self::MUESTRA . ';'),
            'mas_de_18' => $this->rows('SELECT e.id_opcional, e.ref_sap FROM tarif_opcional_ext e WHERE ' . $this->len('TRIM(e.ref_sap)')
                . ' > ' . self::LONGITUD . ' LIMIT ' . self::MUESTRA . ';'),
        ];
    }

    /**
     * Columnas `referencia` y si tienen clave foránea a `articulos` (REF-02).
     *
     * @return array{fk_activas:bool, con_fk:list<string>, sin_fk:list<string>}
     */
    private function esquema(): array
    {
        if ($this->postgres()) {
            $columnas = $this->rows("SELECT table_name FROM information_schema.columns WHERE table_schema = 'public'"
                . " AND column_name = 'referencia' AND table_name <> 'articulos' ORDER BY 1;");
            $conFk = $this->rows("SELECT DISTINCT kcu.table_name FROM information_schema.table_constraints tc"
                . ' JOIN information_schema.key_column_usage kcu ON kcu.constraint_name = tc.constraint_name'
                . ' JOIN information_schema.constraint_column_usage ccu ON ccu.constraint_name = tc.constraint_name'
                . " WHERE tc.constraint_type = 'FOREIGN KEY' AND ccu.table_name = 'articulos' AND kcu.column_name = 'referencia';");
        } else {
            $columnas = $this->rows("SELECT TABLE_NAME AS table_name FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()"
                . " AND COLUMN_NAME = 'referencia' AND TABLE_NAME <> 'articulos' ORDER BY 1;");
            $conFk = $this->rows("SELECT DISTINCT TABLE_NAME AS table_name FROM information_schema.KEY_COLUMN_USAGE"
                . " WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'articulos' AND COLUMN_NAME = 'referencia';");
        }

        $todas = array_map('strval', array_column($columnas, 'table_name'));
        $fk = array_map('strval', array_column($conFk, 'table_name'));

        return [
            'fk_activas' => $fk !== [],
            'con_fk' => array_values(array_intersect($todas, $fk)),
            'sin_fk' => array_values(array_diff($todas, $fk)),
        ];
    }

    private function existe(string $tabla): bool
    {
        return method_exists($this->db, 'table_exists') ? (bool) $this->db->table_exists($tabla) : true;
    }

    private function postgres(): bool
    {
        return defined('FS_DB_TYPE') && strtolower((string) FS_DB_TYPE) === 'postgresql';
    }

    private function len(string $expr): string
    {
        return ($this->postgres() ? 'LENGTH(' : 'CHAR_LENGTH(') . $expr . ')';
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $data = $this->db->select($sql);

        return is_array($data) ? $data : [];
    }
}
