<?php
/**
 * This file is part of tarifario
 * Copyright (C) 2025 FSFramework Team
 *
 * Extiende catalogo_opcional del plugin catalogo_core con URLs, precios por tarifa
 * y el alias ref_sap de la referencia (REF-04).
 *
 * Catalog/tarifa visibility is no longer an opcional-owned flag
 * (`caracteristicas-producto` CAR-12 / D12): it is derived from the parent
 * product through `CaracteristicaResolver`.
 */
namespace FSFramework\model;

require_once 'plugins/catalogo_core/model/core/catalogo_opcional.php';
require_once 'plugins/catalogo_core/model/core/catalogo_articulo_opcional.php';
require_once 'plugins/catalogo_core/model/tarif_opcional_precio.php';
require_once 'plugins/catalogo_core/model/tarif_opcional_ext.php';

class tarif_opcional extends catalogo_opcional
{
    /**
     * `ref_sap` y `codigo2` son alias de `referencia` (REF-04): la REF vive en
     * catalogo_opcionales y tarif_opcional_ext ya no se escribe.
     */
    public function __get($name)
    {
        return in_array($name, ['ref_sap', 'codigo2'], true) ? $this->referencia : null;
    }

    /** @param mixed $value */
    public function __set($name, $value)
    {
        if (in_array($name, ['ref_sap', 'codigo2'], true)) {
            $this->referencia = $value === '' ? null : $value;
        }
    }

    public function __isset($name)
    {
        return in_array($name, ['ref_sap', 'codigo2'], true) && $this->referencia !== null;
    }

    public function url()
    {
        if (is_null($this->id)) {
            return 'index.php?page=ventas_opcionales';
        }

        return 'index.php?page=tarif_opcional_edit&id=' . $this->id;
    }

    public function get($id)
    {
        $sql = 'SELECT o.* FROM ' . $this->table_name . ' o '
            . 'WHERE o.id = ' . $this->intval($id) . ';';
        $data = $this->db->select($sql);
        if ($data) {
            return new static($data[0]);
        }

        return false;
    }

    /**
     * @param string $query
     * @param int    $offset
     * @param string $codfamilia
     * @param string $codtarifa
     * @param bool   $solo_activos
     * @param string $id_grupo    ''=all, '0'=Sin grupo, numeric=group id (AD-5/AD-6)
     * @return array
     */
    public function search($query = '', $offset = 0, $codfamilia = '', $codtarifa = '', $solo_activos = false, $id_grupo = '')
    {
        $list = [];
        $query = $this->no_html(mb_strtolower($query, 'UTF8'));
        $where_conditions = [];
        $grupo_condition = $this->where_id_grupo($id_grupo, 'o');

        if ($codfamilia != '' || $codtarifa != '' || $grupo_condition !== '') {
            $joins = ' FROM ' . $this->table_name . ' o';
            $order_expr = null;

            if ($codfamilia != '') {
                $where_conditions[] = 'o.id IN (' . catalogo_articulo_opcional::sql_ids_opcionales_de_familias($this->var2str($codfamilia)) . ')';
            }

            if ($codtarifa != '') {
                // Master `orden` is the per-tarifa listing order (design AD4).
                $joins .= ' LEFT JOIN tarif_tarifa_opcional mto ON mto.codtarifa = ' . $this->var2str($codtarifa)
                    . ' AND mto.id_opcional = o.id';
                $order_expr = 'COALESCE(mto.orden, 999999)';
            }

            if ($codtarifa != '' && $solo_activos) {
                // Activation is authoritative on the per-tarifa master: keep
                // opcionales without a master row (lazy inherit => active) and
                // drop only those explicitly set activa = FALSE. Price rows
                // never activate (design AD2).
                $where_conditions[] = 'NOT EXISTS (SELECT 1 FROM tarif_tarifa_opcional tto'
                    . ' WHERE tto.codtarifa = ' . $this->var2str($codtarifa)
                    . ' AND tto.id_opcional = o.id AND tto.activa = FALSE)';
            }

            if ($grupo_condition !== '') {
                $where_conditions[] = $grupo_condition;
            }

            if ($query != '') {
                $where_conditions[] = "(lower(o.codigo) LIKE '%" . $query . "%' OR lower(o.nombre) LIKE '%" . $query . "%' OR " . $this->nombre_idioma_match('o', $query) . " OR lower(o.referencia) LIKE '%" . $query . "%')";
            }

            // SELECT DISTINCT + an ORDER BY expression requires the expression
            // to be in the select list (MySQL error 3065 otherwise).
            $sql = 'SELECT DISTINCT o.*';
            if ($order_expr !== null) {
                $sql .= ', ' . $order_expr . ' AS orden_tarifa';
            }
            $sql .= $joins;

            if (count($where_conditions) > 0) {
                $sql .= ' WHERE ' . implode(' AND ', $where_conditions);
            }
            $sql .= $order_expr !== null
                ? ' ORDER BY orden_tarifa ASC, o.nombre ASC'
                : ' ORDER BY o.nombre ASC';
        } else {
            return parent::search($query, $offset, $codfamilia, $codtarifa, $solo_activos, $id_grupo);
        }

        $data = $this->db->select_limit($sql, FS_ITEM_LIMIT, $offset);
        if ($data) {
            foreach ($data as $d) {
                $list[] = new static($d);
            }
        }

        return $list;
    }

    /**
     * Cuenta los opcionales que cumplen los mismos filtros que search():
     * query (también por referencia), familia, tarifa (solo activos) y grupo. Devuelve el
     * total real para paginar sin depender del número de filas de la página.
     *
     * @param string $query
     * @param string $codfamilia
     * @param string $codtarifa
     * @param bool $solo_activos
     * @param string $id_grupo    ''=all, '0'=Sin grupo, numeric=group id (AD-5/AD-6)
     * @return int
     */
    public function count_filtered($query = '', $codfamilia = '', $codtarifa = '', $solo_activos = false, $id_grupo = '')
    {
        $query = $this->no_html(mb_strtolower($query, 'UTF8'));
        $where_conditions = [];
        $grupo_condition = $this->where_id_grupo($id_grupo, 'o');

        if ($codfamilia != '' || $codtarifa != '' || $grupo_condition !== '') {
            $sql = 'SELECT COUNT(DISTINCT o.id) as total FROM ' . $this->table_name . ' o';

            if ($codfamilia != '') {
                $where_conditions[] = 'o.id IN (' . catalogo_articulo_opcional::sql_ids_opcionales_de_familias($this->var2str($codfamilia)) . ')';
            }

            if ($codtarifa != '' && $solo_activos) {
                // Activation is authoritative on the per-tarifa master: keep
                // opcionales without a master row (lazy inherit => active) and
                // drop only those explicitly set activa = FALSE. Price rows
                // never activate (design AD2).
                $where_conditions[] = 'NOT EXISTS (SELECT 1 FROM tarif_tarifa_opcional tto'
                    . ' WHERE tto.codtarifa = ' . $this->var2str($codtarifa)
                    . ' AND tto.id_opcional = o.id AND tto.activa = FALSE)';
            }

            if ($grupo_condition !== '') {
                $where_conditions[] = $grupo_condition;
            }

            if ($query != '') {
                $where_conditions[] = "(lower(o.codigo) LIKE '%" . $query . "%' OR lower(o.nombre) LIKE '%" . $query . "%' OR " . $this->nombre_idioma_match('o', $query) . " OR lower(o.referencia) LIKE '%" . $query . "%')";
            }

            if (count($where_conditions) > 0) {
                $sql .= ' WHERE ' . implode(' AND ', $where_conditions);
            }
        } else {
            $sql = 'SELECT COUNT(*) as total FROM ' . $this->table_name;
            if ($query != '') {
                $sql .= " WHERE lower(codigo) LIKE '%" . $query . "%'"
                    . " OR lower(referencia) LIKE '%" . $query . "%'"
                    . " OR lower(nombre) LIKE '%" . $query . "%'"
                    . ' OR ' . $this->nombre_idioma_match($this->table_name, $query);
            }
        }

        $data = $this->db->select($sql);

        return $data ? intval($data[0]['total']) : 0;
    }

    public function all($offset = 0, $limit = FS_ITEM_LIMIT)
    {
        $list = [];
        $sql = 'SELECT o.* FROM ' . $this->table_name . ' o '
            . 'ORDER BY o.nombre ASC';
        $data = $this->db->select_limit($sql, $limit, $offset);
        if ($data) {
            foreach ($data as $d) {
                $list[] = new static($d);
            }
        }

        return $list;
    }

    public function get_precios_tarifas()
    {
        $precio_model = new tarif_opcional_precio();
        return $precio_model->all_from_opcional($this->id);
    }

    public function get_precio_tarifa($codtarifa)
    {
        $precio_model = $this->opcional_precio_model();
        return $precio_model->get($this->id, $codtarifa);
    }

    /**
     * Price-adapter factory (design AD-4). Overridable seam so the writer
     * symmetry is unit-testable without a live database.
     */
    public function opcional_precio_model(): tarif_opcional_precio
    {
        return new tarif_opcional_precio();
    }

    public function precio_en_tarifa($codtarifa, $articulo = null)
    {
        if ($this->es_precio_porcentaje()) {
            if ($articulo !== null) {
                return $this->precio_para_articulo($articulo, $codtarifa);
            }

            $porcentaje = $this->get_porcentaje($codtarifa);

            return $porcentaje ?? 0.0;
        }

        $precio = $this->get_precio_tarifa($codtarifa);
        if ($precio) {
            return $precio->precio;
        }

        return $this->precio_en_lista($codtarifa);
    }

    /**
     * Stores a fixed price for a tarifa and clears any stored percentage
     * (symmetry with `catalogo_opcional::set_precio_lista()`, design AD-2).
     *
     * @param string $codtarifa
     * @param mixed  $precio
     */
    public function set_precio_tarifa($codtarifa, $precio)
    {
        $precio_model = $this->opcional_precio_model();
        $p = $precio_model->get($this->id, $codtarifa);

        if ($p) {
            $p->precio = floatval($precio);
            $p->limpiar_porcentaje();
        } else {
            $p = $this->opcional_precio_model();
            $p->id_opcional = $this->id;
            $p->codtarifa = $codtarifa;
            $p->precio = floatval($precio);
        }

        return $p->save();
    }

    /**
     * Stores an effective percentage for a tarifa and zeroes the price
     * (design AD-2). Counterpart of {@see set_precio_tarifa()}.
     *
     * @param string $codtarifa
     * @param mixed  $porcentaje
     */
    public function set_porcentaje_tarifa($codtarifa, $porcentaje)
    {
        $precio_model = $this->opcional_precio_model();
        $p = $precio_model->get($this->id, $codtarifa);

        if ($p) {
            $p->porcentaje = floatval($porcentaje);
            $p->precio = 0.0;
        } else {
            $p = $this->opcional_precio_model();
            $p->id_opcional = $this->id;
            $p->codtarifa = $codtarifa;
            $p->porcentaje = floatval($porcentaje);
            $p->precio = 0.0;
        }

        return $p->save();
    }

    public function delete_precio_tarifa($codtarifa)
    {
        $precio_model = new tarif_opcional_precio();
        $p = $precio_model->get($this->id, $codtarifa);
        if ($p) {
            return $p->delete();
        }

        return true;
    }

    public function delete_precios_tarifas()
    {
        $precio_model = new tarif_opcional_precio();
        return $precio_model->delete_from_opcional($this->id);
    }
}
