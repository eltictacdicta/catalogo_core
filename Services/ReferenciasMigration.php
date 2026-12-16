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

    /**
     * REF-04: `catalogo_opcionales.referencia` (18, opcional, única). Se rellena desde
     * `tarif_opcional_ext.ref_sap`; si falta, es demasiado larga o está repetida, se queda sin ella.
     */
    public static function migrarOpcionalesIfNeeded(\fs_db2 $db): void
    {
        $nueva = !self::columnaExiste($db, 'catalogo_opcionales', 'referencia');
        if ($nueva && !$db->exec('ALTER TABLE catalogo_opcionales ADD COLUMN referencia VARCHAR(18) NULL;')) {
            error_log('[catalogo_core] No se pudo añadir catalogo_opcionales.referencia');
            return;
        }

        // Con la restricción única puesta, la migración está completa; si falló, se reintenta.
        if (!$nueva && self::opcionalesConReferenciaUnica($db)) {
            return;
        }

        $conRefSap = self::postgres()
            ? (bool) $db->select("SELECT 1 FROM information_schema.tables WHERE table_name = 'tarif_opcional_ext' LIMIT 1;")
            : (bool) $db->select("SHOW TABLES LIKE 'tarif_opcional_ext';");
        $filas = $db->select('SELECT o.id, o.codigo, o.referencia' . ($conRefSap ? ', e.ref_sap' : '')
            . ' FROM catalogo_opcionales o'
            . ($conRefSap ? ' LEFT JOIN tarif_opcional_ext e ON e.id_opcional = o.id' : '')
            . ' ORDER BY o.id ASC;');

        foreach (self::referenciasIniciales(is_array($filas) ? $filas : []) as $id => $ref) {
            $db->exec('UPDATE catalogo_opcionales SET referencia = ' . $db->var2str($ref) . ' WHERE id = ' . (int) $id . ';');
        }

        $db->exec("UPDATE catalogo_opcionales SET referencia = NULL WHERE referencia = '';");
        $sentencias = self::postgres()
            ? ['ALTER TABLE catalogo_opcionales ADD CONSTRAINT catalogo_opcionales_referencia_unique UNIQUE (referencia);']
            : ['ALTER TABLE catalogo_opcionales ADD UNIQUE KEY catalogo_opcionales_referencia_unique (referencia);'];
        foreach ($sentencias as $sql) {
            if (!$db->exec($sql)) {
                error_log('[catalogo_core] No se pudo exigir la referencia única de opcionales: ' . $sql);
            }
        }
        self::invalidarCache('catalogo_opcionales');
    }

    /**
     * Referencia inicial de cada opcional que no la tiene: su `ref_sap` si cabe y está libre,
     * si no, ninguna. Sin distinguir mayúsculas, como la colación de la base.
     *
     * @param list<array<string, mixed>> $filas id, codigo, referencia, ref_sap (opcional)
     * @return array<int, string> id => referencia, solo las que hay que escribir
     */
    public static function referenciasIniciales(array $filas): array
    {
        $usadas = [];
        foreach ($filas as $f) {
            $ref = trim((string) ($f['referencia'] ?? ''));
            if ($ref !== '') {
                $usadas[mb_strtolower($ref)] = true;
            }
        }

        $res = [];
        foreach ($filas as $f) {
            if (trim((string) ($f['referencia'] ?? '')) !== '') {
                continue;
            }
            $id = (int) $f['id'];
            $elegida = trim((string) ($f['ref_sap'] ?? ''));
            if ($elegida === '' || mb_strlen($elegida) > 18 || isset($usadas[mb_strtolower($elegida)])) {
                continue;
            }
            $usadas[mb_strtolower($elegida)] = true;
            $res[$id] = $elegida;
        }

        return $res;
    }

    /**
     * REF-04: la referencia deja de ser obligatoria y se vacían las de relleno, las que
     * una versión anterior copió del código generado (12 letras minúsculas o cifras). El
     * `codigo` no se toca, así que el relleno se podría recuperar de él.
     */
    public static function quitarReferenciasDeRelleno(\fs_db2 $db): void
    {
        if (!self::columnaExiste($db, 'catalogo_opcionales', 'referencia')) {
            return;
        }
        $filas = $db->select("SELECT id, codigo, referencia FROM catalogo_opcionales WHERE referencia = codigo;");
        $ids = self::idsConRelleno(is_array($filas) ? $filas : []);
        $obligatoria = (bool) $db->select("SELECT 1 AS n FROM information_schema.columns WHERE table_name = 'catalogo_opcionales'"
            . " AND column_name = 'referencia' AND is_nullable = 'NO' AND table_schema = " . (self::postgres() ? 'current_schema()' : 'DATABASE()') . ';');
        if ($obligatoria) {
            if (!$db->exec(self::postgres()
                ? 'ALTER TABLE catalogo_opcionales ALTER COLUMN referencia DROP NOT NULL;'
                : 'ALTER TABLE catalogo_opcionales MODIFY referencia VARCHAR(18) NULL;')) {
                error_log('[catalogo_core] No se pudo hacer opcional la referencia de los opcionales');

                return;
            }
            self::invalidarCache('catalogo_opcionales');
        }
        if ($ids !== []) {
            $db->exec('UPDATE catalogo_opcionales SET referencia = NULL WHERE referencia = codigo AND id IN (' . implode(',', $ids) . ');');
        }
    }

    /** Marca en fs_vars: la limpieza de REF-07 se hace una sola vez por instalación. */
    private const LIMPIEZA_MINUSCULAS = 'opcionales_ref_minusculas';

    /**
     * REF-07: quita una vez las referencias que son un texto (cifras y minúsculas) y
     * las conserva en `codigo_importado`. Una sola vez, para no borrar después lo que
     * alguien escriba a mano. Todo o nada: si falla, se reintenta.
     */
    public static function limpiarReferenciasConMinusculas(\fs_db2 $db): void
    {
        if (!self::columnaExiste($db, 'catalogo_opcionales', 'referencia')) {
            return;
        }
        if (!self::columnaExiste($db, 'catalogo_opcionales', 'codigo_importado')) {
            if (!$db->exec('ALTER TABLE catalogo_opcionales ADD COLUMN codigo_importado VARCHAR(50) NULL;')) {
                error_log('[catalogo_core] No se pudo añadir catalogo_opcionales.codigo_importado');

                return;
            }
            self::invalidarCache('catalogo_opcionales');
        }
        $vars = new \fs_var();
        if ($vars->simple_get(self::LIMPIEZA_MINUSCULAS)) {
            return;
        }

        require_once __DIR__ . '/ReferenciaOpcional.php';
        $filas = $db->select('SELECT id, codigo, nombre, descripcion, referencia FROM catalogo_opcionales ORDER BY id ASC;');
        $filas = is_array($filas) ? array_column($filas, null, 'id') : [];
        $sentencias = [];
        foreach (ReferenciaOpcional::plan_limpieza(array_values($filas)) as $id => $p) {
            $sentencias[] = 'UPDATE catalogo_opcionales SET referencia = ' . $db->var2str($p['referencia'])
                . ($p['referencia'] === null ? ', codigo_importado = ' . $db->var2str($p['anterior']) : '')
                . self::conSufijo($db, $filas[$id], $p['sufijo']) . ' WHERE id = ' . $id . ';';
            if ($p['sufijo'] !== '' && $db->table_exists('catalogo_opcional_idiomas')) {
                foreach ($db->select('SELECT id, nombre, descripcion FROM catalogo_opcional_idiomas WHERE codigo = '
                    . $db->var2str($filas[$id]['codigo']) . ';') ?: [] as $t) {
                    $sentencias[] = 'UPDATE catalogo_opcional_idiomas SET ' . substr(self::conSufijo($db, $t, $p['sufijo']), 2)
                        . ' WHERE id = ' . (int) $t['id'] . ';';
                }
            }
        }

        if (!$db->begin_transaction()) {
            return;
        }
        foreach ($sentencias as $sql) {
            if (!$db->exec($sql, false)) {
                $db->rollback();
                error_log('[catalogo_core] No se pudieron limpiar las referencias de opcionales: ' . $sql);

                return;
            }
        }
        if (!$db->commit()) {
            $db->rollback();
            error_log('[catalogo_core] No se pudieron limpiar las referencias de opcionales: falló el commit');

            return;
        }
        $vars->simple_save(self::LIMPIEZA_MINUSCULAS, '1');
    }

    /**
     * `, nombre = …, descripcion = …` con el texto añadido; '' si no hay nada que añadir.
     * La descripción solo cambia si repetía el nombre.
     *
     * @param array<string, mixed> $fila nombre, descripcion
     */
    private static function conSufijo(\fs_db2 $db, array $fila, string $sufijo): string
    {
        if ($sufijo === '') {
            return '';
        }
        $nombre = trim((string) $fila['nombre']);
        $sql = ', nombre = ' . $db->var2str(mb_substr($nombre, 0, 99 - mb_strlen($sufijo)) . ' ' . $sufijo);
        if (trim((string) $fila['descripcion']) === $nombre) {
            $sql .= ', descripcion = ' . $db->var2str($nombre . ' ' . $sufijo);
        }

        return $sql;
    }

    /**
     * @param list<array<string, mixed>> $filas id, codigo, referencia
     * @return list<int> los que tienen como referencia su propio código generado
     */
    public static function idsConRelleno(array $filas): array
    {
        $ids = [];
        foreach ($filas as $f) {
            $ref = (string) ($f['referencia'] ?? '');
            if ($ref === (string) $f['codigo'] && preg_match('/^[0-9a-z]{12}$/D', $ref) === 1) {
                $ids[] = (int) $f['id'];
            }
        }

        return $ids;
    }

    /**
     * Las referencias de opcionales guardadas antes con no_html() («501X16--&gt;8») se
     * vuelven a escribir tal cual («501X16-->8»). Idempotente: solo mira las que tienen «&».
     */
    public static function desescaparReferenciasOpcionales(\fs_db2 $db): void
    {
        $filas = $db->select("SELECT id, referencia FROM catalogo_opcionales WHERE referencia LIKE '%&%';");
        if (!is_array($filas) || $filas === []) {
            return;
        }
        $candidatas = array_map(
            static fn (array $f): string => self::referenciaSinEscapar((string) $f['referencia']),
            $filas
        );
        $todas = $db->select('SELECT id, referencia FROM catalogo_opcionales WHERE referencia IN ('
            . implode(', ', array_map(static fn (string $r): string => (string) $db->var2str($r), array_unique($candidatas))) . ');');

        $cambios = self::referenciasDesescapadas(array_merge($filas, is_array($todas) ? $todas : []));
        foreach ($cambios as $id => $ref) {
            $db->exec('UPDATE catalogo_opcionales SET referencia = ' . $db->var2str($ref) . ' WHERE id = ' . (int) $id . ';');
        }
        if ($cambios !== []) {
            self::invalidarCache('catalogo_opcionales');
        }
    }

    /**
     * id => referencia decodificada, solo para las que cambian, caben en 18 y no chocan
     * (sin distinguir mayúsculas) con la de otro opcional ni con otra decodificada.
     *
     * @param list<array<string, mixed>> $filas id, referencia (pueden repetirse ids)
     * @return array<int, string>
     */
    public static function referenciasDesescapadas(array $filas): array
    {
        $actual = [];
        foreach ($filas as $f) {
            $actual[(int) $f['id']] = (string) $f['referencia'];
        }

        $duenos = [];
        foreach ($actual as $id => $ref) {
            $nueva = self::referenciaSinEscapar($ref);
            $duenos[mb_strtolower($ref)][$id] = true;
            if ($nueva !== $ref) {
                $duenos[mb_strtolower($nueva)][$id] = true;
            }
        }

        $res = [];
        foreach ($actual as $id => $ref) {
            $nueva = self::referenciaSinEscapar($ref);
            if ($nueva === $ref || $nueva === '' || mb_strlen($nueva) > 18) {
                continue;
            }
            if (count($duenos[mb_strtolower($nueva)]) > 1) {
                continue; // la usa otro opcional (o la reclaman dos): se resuelve a mano
            }
            $res[$id] = $nueva;
        }

        return $res;
    }

    /** Misma regla que catalogo_opcional::referencia_sin_escapar() (sin depender del modelo). */
    public static function referenciaSinEscapar(string $referencia): string
    {
        $texto = trim($referencia);
        for ($i = 0; $i < 5; $i++) {
            $decodificado = html_entity_decode($texto, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decodificado === $texto) {
                break;
            }
            $texto = $decodificado;
        }

        return trim($texto);
    }

    private static function opcionalesConReferenciaUnica(\fs_db2 $db): bool
    {
        return (bool) (self::postgres()
            ? $db->select("SELECT 1 FROM information_schema.table_constraints WHERE table_name = 'catalogo_opcionales'"
                . " AND constraint_name = 'catalogo_opcionales_referencia_unique' LIMIT 1;")
            : $db->select("SHOW INDEX FROM catalogo_opcionales WHERE Key_name = 'catalogo_opcionales_referencia_unique';"));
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
