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
 * Renombrado seguro de la referencia de un artículo (referencias-consistentes REF-02).
 *
 * Las tablas con clave foránea `ON UPDATE CASCADE` siguen al artículo por la
 * cascada de la base de datos; las que guardan la referencia sin clave foránea
 * se actualizan aquí a mano (TABLAS_MANUALES, solo las que existan). Las líneas
 * de documentos de venta conservan la referencia con la que se vendió
 * (TABLAS_HISTORICAS). `ReferenciaCoberturaTest` falla si aparece una tabla
 * nueva con columna `referencia` que no esté en ninguno de los tres grupos.
 *
 * Todo ocurre en una transacción: o cambia todo o no cambia nada.
 */
final class ReferenciaRenombrado
{
    public const LONGITUD = 18;

    /**
     * Tablas propias con `referencia` sin clave foránea que deben seguir al
     * artículo. Los demás plugins añaden las suyas con registrarTablaManual().
     * Se actualizan solo si existen.
     */
    public const TABLAS_MANUALES = [
        'catalogo_articulo_opcional_grupo',
        'catalogo_articulo_configurador',
        'tarif_articulo_precios',
        'articulosprov',
    ];

    /** Líneas de documentos de venta y compra: conservan la referencia histórica (sin FK a propósito). */
    public const TABLAS_HISTORICAS = [
        'lineasalbaranescli',
        'lineasfacturascli',
        'lineaspedidoscli',
        'lineaspresupuestoscli',
        'lineasalbaranesprov',
        'lineasfacturasprov',
        'lineaspedidosprov',
    ];

    /** @var list<string> tablas registradas por otros plugins */
    private static array $registradas = [];

    /** Tablas centinela: si ninguna tiene su FK en cascada, la base no tiene las claves foráneas activas. */
    private const CENTINELAS = ['stocks', 'catalogo_articulo_opcional'];

    public function __construct(private object $db)
    {
    }

    /**
     * Un plugin declara una tabla suya con `referencia` sin clave foránea para que
     * el renombrado la actualice (idempotente). Cada plugin es dueño de sus tablas.
     */
    public static function registrarTablaManual(string $tabla): void
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $tabla) !== 1) {
            throw new \InvalidArgumentException('Nombre de tabla no válido: ' . $tabla);
        }
        if (!in_array($tabla, self::tablasManuales(), true)) {
            self::$registradas[] = $tabla;
        }
    }

    /** @return list<string> propias + registradas */
    public static function tablasManuales(): array
    {
        return [...self::TABLAS_MANUALES, ...self::$registradas];
    }

    /**
     * @return string|null mensaje de error, o null si la referencia se cambió
     */
    public function renombrar(string $actual, string $nueva): ?string
    {
        $nueva = trim($nueva);
        if ($nueva === '' || strlen($nueva) > self::LONGITUD) {
            return '¡Referencia de artículo no válida! Debe tener entre 1 y ' . self::LONGITUD . ' caracteres.';
        }

        if (!$this->clavesForaneasActivas()) {
            return 'Las claves foráneas de la base de datos no están activas: no se puede cambiar la referencia sin dejar datos huérfanos.';
        }

        if ($this->usadaPorOtro($nueva, $actual)) {
            return 'La referencia ' . $nueva . ' ya existe.';
        }

        $this->db->begin_transaction();

        $nuevaSql = $this->db->var2str($nueva);
        $actualSql = $this->db->var2str($actual);

        if (!$this->db->exec('UPDATE articulos SET referencia = ' . $nuevaSql . ' WHERE referencia = ' . $actualSql . ';', false)) {
            $this->db->rollback();

            return 'Imposible modificar la referencia.';
        }

        foreach (self::tablasManuales() as $tabla) {
            if (!$this->db->table_exists($tabla)) {
                continue;
            }
            if (!$this->db->exec('UPDATE ' . $tabla . ' SET referencia = ' . $nuevaSql . ' WHERE referencia = ' . $actualSql . ';', false)) {
                $this->db->rollback();

                return 'No se pudo actualizar la referencia en ' . $tabla . '; no se ha cambiado nada.';
            }
        }

        if (!$this->db->commit()) {
            $this->db->rollback();

            return 'Imposible modificar la referencia.';
        }

        return null;
    }

    private function usadaPorOtro(string $nueva, string $actual): bool
    {
        $filas = $this->db->select('SELECT referencia FROM articulos WHERE referencia = ' . $this->db->var2str($nueva) . ';');
        if (!is_array($filas)) {
            return false;
        }

        foreach ($filas as $fila) {
            // Con colación insensible a mayúsculas, cambiar solo la capitalización devuelve el propio artículo.
            if ((string) ($fila['referencia'] ?? '') !== $actual) {
                return true;
            }
        }

        return false;
    }

    private function clavesForaneasActivas(): bool
    {
        $lista = "'" . implode("','", self::CENTINELAS) . "'";

        if (defined('FS_DB_TYPE') && strtolower((string) FS_DB_TYPE) === 'postgresql') {
            $sql = 'SELECT COUNT(*) AS n FROM information_schema.referential_constraints rc'
                . ' JOIN information_schema.key_column_usage kcu ON kcu.constraint_name = rc.constraint_name'
                . ' JOIN information_schema.constraint_column_usage ccu ON ccu.constraint_name = rc.constraint_name'
                . " WHERE rc.update_rule = 'CASCADE' AND ccu.table_name = 'articulos' AND kcu.column_name = 'referencia'"
                . ' AND kcu.table_name IN (' . $lista . ');';
        } else {
            $sql = 'SELECT COUNT(*) AS n FROM information_schema.REFERENTIAL_CONSTRAINTS'
                . " WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME = 'articulos' AND UPDATE_RULE = 'CASCADE'"
                . ' AND TABLE_NAME IN (' . $lista . ');';
        }

        $filas = $this->db->select($sql);

        return is_array($filas) && (int) ($filas[0]['n'] ?? 0) > 0;
    }
}
