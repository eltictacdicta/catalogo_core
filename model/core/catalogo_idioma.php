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
namespace FSFramework\model;

/**
 * Idiomas disponibles para descripciones multiidioma de artículos.
 */
class catalogo_idioma extends \fs_model
{
    public const TABLE = 'catalogo_idiomas';
    public const DEFAULT_CODE = 'es_ES';

    /** Region for bare language codes whose region is not the code itself. */
    private const BARE_CODE_REGION = [
        'en' => 'GB', 'ca' => 'ES', 'eu' => 'ES', 'gl' => 'ES', 'ja' => 'JP',
        'zh' => 'CN', 'da' => 'DK', 'sv' => 'SE', 'el' => 'GR', 'cs' => 'CZ',
    ];

    /**
     * Canonical locale form `ll_CC` (es_ES, en_GB, fr_FR). Accepts any case,
     * `-` as separator and bare legacy codes (`fr` -> `fr_FR`, `en` -> `en_GB`).
     * Anything else comes back trimmed so test() rejects it.
     */
    public static function normalize_code($code): string
    {
        $code = trim((string) $code);
        if (preg_match('/^([a-z]{2})[_-]([a-z]{2})$/i', $code, $m)) {
            return strtolower($m[1]) . '_' . strtoupper($m[2]);
        }

        if (preg_match('/^[a-z]{2}$/i', $code)) {
            $lang = strtolower($code);
            return $lang . '_' . (self::BARE_CODE_REGION[$lang] ?? strtoupper($lang));
        }

        return $code;
    }

    public $codidioma;
    public $nombre;
    public $activo;
    public $por_defecto;

    public function __construct($data = false)
    {
        parent::__construct(self::TABLE);

        if ($data) {
            $this->codidioma = $data['codidioma'];
            $this->nombre = $data['nombre'];
            $this->activo = $this->str2bool($data['activo']);
            $this->por_defecto = $this->str2bool($data['por_defecto']);
        } else {
            $this->codidioma = null;
            $this->nombre = '';
            $this->activo = true;
            $this->por_defecto = false;
        }
    }

    protected function install()
    {
        return $this->default_idiomas_sql();
    }

    public function ensure_defaults(): void
    {
        self::olvidar_default();
        $count = $this->db->select('SELECT COUNT(*) as total FROM ' . $this->table_name . ';');
        if ($count && intval($count[0]['total']) > 0) {
            return;
        }

        $this->db->exec($this->default_idiomas_sql());
    }

    private function default_idiomas_sql(): string
    {
        return 'INSERT INTO ' . $this->table_name . ' (codidioma, nombre, activo, por_defecto) VALUES '
            . "('es_ES', 'Español', TRUE, TRUE),"
            . "('en_GB', 'English', TRUE, FALSE);";
    }

    public function url()
    {
        return 'index.php?page=opciones_catalogo#idiomas';
    }

    public function get($cod)
    {
        $cod = self::normalize_code($cod);
        $data = $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE codidioma = ' . $this->var2str($cod) . ';');
        if ($data) {
            return new static($data[0]);
        }

        return false;
    }

    /**
     * Fila del idioma por defecto ya leída en esta petición (false: no hay).
     * Pintar el catálogo la pedía decenas de veces; cualquier escritura de
     * esta clase la olvida.
     *
     * @var array<string, mixed>|false|null
     */
    private static $defaultRow = null;

    public function get_default()
    {
        if (self::$defaultRow === null) {
            $data = $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE por_defecto = TRUE AND activo = TRUE LIMIT 1;');
            self::$defaultRow = $data ? $data[0] : false;
        }

        return self::$defaultRow === false ? false : new static(self::$defaultRow);
    }

    /** Olvida el idioma por defecto leído (tras escribir o en tests). */
    public static function olvidar_default(): void
    {
        self::$defaultRow = null;
    }

    /**
     * Resolves the effective default language code, total and deterministic
     * (GDI-02 / D-02): the configured active default wins, otherwise the lowest
     * active `codidioma`, and `DEFAULT_CODE` is the terminal fallback (documented
     * as unreachable while the invariants hold — the last language is undeletable
     * and the default cannot be inactive, so an active language always exists).
     */
    public function get_effective_default_code(): string
    {
        $default = $this->get_default();
        if ($default) {
            return (string) $default->codidioma;
        }

        $activos = $this->db->select(
            'SELECT codidioma FROM ' . $this->table_name . ' WHERE activo = TRUE ORDER BY codidioma ASC LIMIT 1;'
        );
        if ($activos) {
            return (string) $activos[0]['codidioma'];
        }

        return self::DEFAULT_CODE;
    }

    /**
     * Makes the given language the only default (D-02). A flag flip: it issues
     * no `articulo_descripciones` statement.
     */
    public function set_default(string $codidioma): bool
    {
        self::olvidar_default();
        $codidioma = self::normalize_code($codidioma);
        $target = $this->get($codidioma);
        if (!$target || !$target->activo) {
            $this->new_error_msg('El idioma indicado no existe o está inactivo.');
            return false;
        }

        $this->db->begin_transaction();

        $ok = $this->db->exec('UPDATE ' . $this->table_name . ' SET por_defecto = FALSE WHERE por_defecto = TRUE;')
            && $this->db->exec(
                'UPDATE ' . $this->table_name . ' SET por_defecto = TRUE, activo = TRUE WHERE codidioma = '
                . $this->var2str($codidioma) . ';'
            );

        if (!$ok) {
            $this->db->rollback();
            return false;
        }

        $this->normalize_default();
        $this->db->commit();

        return true;
    }

    /**
     * Restores the "exactly one active default" invariant after a mutation.
     *
     * Split into two PHP statements because a single UPDATE ... WHERE (SELECT ...
     * FROM the same table) raises MySQL error 1093.
     */
    private function normalize_default(): void
    {
        $this->db->exec(
            'UPDATE ' . $this->table_name . ' SET por_defecto = FALSE WHERE por_defecto = TRUE AND activo = FALSE;'
        );

        $count = $this->db->select('SELECT COUNT(*) as total FROM ' . $this->table_name . ' WHERE por_defecto = TRUE;');
        if ($count && intval($count[0]['total']) > 0) {
            return;
        }

        $candidates = $this->db->select(
            'SELECT codidioma FROM ' . $this->table_name . ' WHERE activo = TRUE ORDER BY codidioma ASC LIMIT 1;'
        );
        if ($candidates) {
            $this->db->exec(
                'UPDATE ' . $this->table_name . ' SET por_defecto = TRUE WHERE codidioma = '
                . $this->var2str($candidates[0]['codidioma']) . ';'
            );
        }
    }

    public function exists()
    {
        if (is_null($this->codidioma)) {
            return false;
        }

        return $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE codidioma = ' . $this->var2str($this->codidioma) . ';');
    }

    public function test()
    {
        $this->codidioma = self::normalize_code($this->codidioma);
        $this->nombre = $this->no_html($this->nombre);

        if (!preg_match('/^[a-z]{2}_[A-Z]{2}$/', $this->codidioma)) {
            $this->new_error_msg('Código de idioma no válido. Use el formato estándar idioma_REGIÓN, por ejemplo es_ES, en_GB o fr_FR.');
            return false;
        }

        if (mb_strlen($this->nombre) < 1 || mb_strlen($this->nombre) > 50) {
            $this->new_error_msg('Nombre de idioma no válido.');
            return false;
        }

        return true;
    }

    public function save()
    {
        self::olvidar_default();
        if (!$this->test()) {
            return false;
        }

        if ($this->exists()) {
            $current = $this->get($this->codidioma);
            if ($current && $current->por_defecto && !$this->activo) {
                $this->new_error_msg('No se puede desactivar el idioma por defecto.');
                return false;
            }
        }

        $this->db->begin_transaction();

        if ($this->por_defecto) {
            $this->db->exec('UPDATE ' . $this->table_name . ' SET por_defecto = FALSE WHERE codidioma != ' . $this->var2str($this->codidioma) . ';');
            $this->activo = true;
        }

        if ($this->exists()) {
            $sql = 'UPDATE ' . $this->table_name . ' SET '
                . 'nombre = ' . $this->var2str($this->nombre)
                . ', activo = ' . $this->var2str($this->activo)
                . ', por_defecto = ' . $this->var2str($this->por_defecto)
                . ' WHERE codidioma = ' . $this->var2str($this->codidioma) . ';';
        } else {
            $sql = 'INSERT INTO ' . $this->table_name . ' (codidioma, nombre, activo, por_defecto) VALUES ('
                . $this->var2str($this->codidioma) . ','
                . $this->var2str($this->nombre) . ','
                . $this->var2str($this->activo) . ','
                . $this->var2str($this->por_defecto) . ');';
        }

        if (!$this->db->exec($sql)) {
            $this->db->rollback();
            return false;
        }

        $this->normalize_default();
        $this->db->commit();

        return true;
    }

    public function delete()
    {
        self::olvidar_default();
        $count = $this->db->select('SELECT COUNT(*) as total FROM ' . $this->table_name . ';');
        if ($count && intval($count[0]['total']) <= 1) {
            $this->new_error_msg('No se puede eliminar el último idioma.');
            return false;
        }

        if ($this->por_defecto) {
            $this->new_error_msg('No se puede eliminar el idioma por defecto.');
            return false;
        }

        // Whether the language owns description rows decides the search-cache
        // obligation (GDI-08 / D-03): the DELETE below is unconditional, but
        // only a delete that actually removes rows is a write. A cheap LIMIT 1
        // pre-check keeps a language with no translations from invalidating.
        $hasDescriptions = (bool) $this->db->select(
            'SELECT 1 FROM articulo_descripciones WHERE codidioma = ' . $this->var2str($this->codidioma) . ' LIMIT 1;'
        );

        $this->db->begin_transaction();

        $ok = $this->db->exec(
            'DELETE FROM articulo_descripciones WHERE codidioma = ' . $this->var2str($this->codidioma) . ';'
        ) && $this->db->exec(
            'DELETE FROM ' . $this->table_name . ' WHERE codidioma = ' . $this->var2str($this->codidioma) . ';'
        );

        // Una tarifa que iba en este idioma deja de ir en él (R-TAR-IDI-005).
        // Sin FK sobre codidioma, la limpieza es de la aplicación (D12).
        if ($ok && $this->db->table_exists('tarif_tarifa_idiomas')) {
            $ok = (bool) $this->db->exec(
                'DELETE FROM tarif_tarifa_idiomas WHERE codidioma = ' . $this->var2str($this->codidioma) . ';'
            );
        }

        if (!$ok) {
            $this->db->rollback();
            return false;
        }

        $this->normalize_default();
        $this->db->commit();

        // Deleting a language removes its description rows with raw SQL, so it
        // owns the same search-cache obligation as the description model
        // (GDI-08 / D-03). Placed after the successful commit: a rolled-back
        // delete wrote nothing, and a language with no description rows has
        // nothing to clean.
        if ($hasDescriptions) {
            articulo::invalidate_search_cache();
        }

        return true;
    }

    public function all()
    {
        $list = [];
        $data = $this->db->select('SELECT * FROM ' . $this->table_name . ' ORDER BY nombre ASC;');
        if ($data) {
            foreach ($data as $d) {
                $list[] = new static($d);
            }
        }

        return $list;
    }

    public function all_activos()
    {
        $list = [];
        $data = $this->db->select('SELECT * FROM ' . $this->table_name . ' WHERE activo = TRUE ORDER BY nombre ASC;');
        if ($data) {
            foreach ($data as $d) {
                $list[] = new static($d);
            }
        }

        return $list;
    }
}
