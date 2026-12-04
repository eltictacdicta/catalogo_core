<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\model;

/**
 * Precio de un opcional para un artículo en una lista de precio (tarifa). Gana
 * al precio del opcional en la lista; sin fila, vale ese. Hoy no se edita a
 * mano: lo escriben los importadores (misma REF, precio por modelo).
 */
class catalogo_articulo_opcional_precio extends \fs_model
{
    public const TABLE = 'catalogo_articulo_opcional_precios';

    public $referencia;
    public $id_opcional;
    public $codlista;
    public $precio;

    public function __construct($data = false)
    {
        parent::__construct(self::TABLE);

        $this->referencia = $data ? $data['referencia'] : null;
        $this->id_opcional = $data ? intval($data['id_opcional']) : null;
        $this->codlista = $data ? $data['codlista'] : null;
        $this->precio = $data ? floatval($data['precio']) : 0.0;
    }

    protected function install()
    {
        return '';
    }

    /** @return array<int, float> id_opcional => precio de ese artículo en la lista */
    public function mapa(string $referencia, string $codlista): array
    {
        $mapa = [];
        foreach ($this->db->select('SELECT id_opcional, precio FROM ' . $this->table_name
            . ' WHERE referencia = ' . $this->var2str($referencia)
            . ' AND codlista = ' . $this->var2str($codlista) . ';') ?: [] as $fila) {
            $mapa[(int) $fila['id_opcional']] = (float) $fila['precio'];
        }

        return $mapa;
    }

    /**
     * mapa() de varios artículos en una consulta.
     *
     * @param list<string> $referencias
     * @return array<string, array<int, float>> referencia => id_opcional => precio
     */
    public function mapas(array $referencias, string $codlista): array
    {
        $referencias = array_values(array_unique(array_map('strval', $referencias)));
        $mapas = array_fill_keys($referencias, []);
        foreach (array_chunk($referencias, 500) as $lote) {
            foreach ($this->db->select('SELECT referencia, id_opcional, precio FROM ' . $this->table_name
                . ' WHERE codlista = ' . $this->var2str($codlista)
                . ' AND referencia IN (' . implode(',', array_map([$this, 'var2str'], $lote)) . ');') ?: [] as $fila) {
                $mapas[(string) $fila['referencia']][(int) $fila['id_opcional']] = (float) $fila['precio'];
            }
        }

        return $mapas;
    }

    public function guardar(string $referencia, int $idOpcional, string $codlista, float $precio): bool
    {
        $clave = ' WHERE referencia = ' . $this->var2str($referencia)
            . ' AND id_opcional = ' . $this->intval($idOpcional)
            . ' AND codlista = ' . $this->var2str($codlista) . ';';

        return (bool) ($this->db->select('SELECT 1 FROM ' . $this->table_name . $clave)
            ? $this->db->exec('UPDATE ' . $this->table_name . ' SET precio = ' . $this->var2str($precio) . $clave)
            : $this->db->exec('INSERT INTO ' . $this->table_name . ' (referencia, id_opcional, codlista, precio) VALUES ('
                . $this->var2str($referencia) . ',' . $this->intval($idOpcional) . ','
                . $this->var2str($codlista) . ',' . $this->var2str($precio) . ');'));
    }

    /** Sin fila, el artículo vuelve al precio del opcional en la lista. */
    public function borrar(string $referencia, int $idOpcional, string $codlista): bool
    {
        return (bool) $this->db->exec('DELETE FROM ' . $this->table_name
            . ' WHERE referencia = ' . $this->var2str($referencia)
            . ' AND id_opcional = ' . $this->intval($idOpcional)
            . ' AND codlista = ' . $this->var2str($codlista) . ';');
    }

    public function exists()
    {
        return false;
    }

    public function save()
    {
        return $this->guardar((string) $this->referencia, (int) $this->id_opcional, (string) $this->codlista, (float) $this->precio);
    }

    public function delete()
    {
        return $this->borrar((string) $this->referencia, (int) $this->id_opcional, (string) $this->codlista);
    }
}
