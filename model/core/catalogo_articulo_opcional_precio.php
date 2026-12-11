<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\model;

/**
 * Precio de un opcional para un artículo en una lista de precio (tarifa). Gana
 * al precio del opcional en la lista; sin fila, vale ese. Es un importe
 * (`precio`) o un porcentaje sobre el precio del artículo (`porcentaje`, con
 * precio 0), como los recargos por modelo de SAP. Lo escriben los importadores
 * (misma REF, precio por modelo), la celda del catálogo y la normalización
 * (Services/OpcionalPrecioNormalizer).
 */
class catalogo_articulo_opcional_precio extends \fs_model
{
    public const TABLE = 'catalogo_articulo_opcional_precios';

    public $referencia;
    public $id_opcional;
    public $codlista;
    public $precio;
    /** @var float|null null = importe fijo */
    public $porcentaje;

    public function __construct($data = false)
    {
        parent::__construct(self::TABLE);

        $this->referencia = $data ? $data['referencia'] : null;
        $this->id_opcional = $data ? intval($data['id_opcional']) : null;
        $this->codlista = $data ? $data['codlista'] : null;
        $this->precio = $data ? floatval($data['precio']) : 0.0;
        $this->porcentaje = $data && isset($data['porcentaje']) && $data['porcentaje'] !== '' ? floatval($data['porcentaje']) : null;
    }

    protected function install()
    {
        return '';
    }

    /**
     * Importe de cada opcional para el artículo. Un porcentaje no es un importe:
     * usa detalle() cuando haya que distinguirlo.
     *
     * @return array<int, float> id_opcional => precio de ese artículo en la lista
     */
    public function mapa(string $referencia, string $codlista): array
    {
        return array_map(static fn(array $d): float => $d['precio'], $this->detalle($referencia, $codlista));
    }

    /**
     * mapa() de varios artículos en una consulta.
     *
     * @param list<string> $referencias
     * @return array<string, array<int, float>> referencia => id_opcional => precio
     */
    public function mapas(array $referencias, string $codlista): array
    {
        return array_map(
            static fn(array $porOpcional): array => array_map(static fn(array $d): float => $d['precio'], $porOpcional),
            $this->detalles($referencias, $codlista)
        );
    }

    /** @return array<int, array{precio: float, porcentaje: ?float}> id_opcional => precio del artículo */
    public function detalle(string $referencia, string $codlista): array
    {
        return $this->detalles([$referencia], $codlista)[$referencia] ?? [];
    }

    /**
     * detalle() de varios artículos en una consulta por cada 500.
     *
     * @param list<string> $referencias
     * @return array<string, array<int, array{precio: float, porcentaje: ?float}>>
     */
    public function detalles(array $referencias, string $codlista): array
    {
        $referencias = array_values(array_unique(array_map('strval', $referencias)));
        $detalles = array_fill_keys($referencias, []);
        foreach (array_chunk($referencias, 500) as $lote) {
            foreach ($this->db->select('SELECT referencia, id_opcional, precio, porcentaje FROM ' . $this->table_name
                . ' WHERE codlista = ' . $this->var2str($codlista)
                . ' AND referencia IN (' . implode(',', array_map([$this, 'var2str'], $lote)) . ');') ?: [] as $fila) {
                $detalles[(string) $fila['referencia']][(int) $fila['id_opcional']] = self::fila($fila);
            }
        }

        return $detalles;
    }

    /**
     * Precios propios de un opcional en todos sus artículos.
     *
     * @return array<string, array{precio: float, porcentaje: ?float}> referencia => precio
     */
    public function de_opcional(int $idOpcional, string $codlista): array
    {
        $filas = [];
        foreach ($this->db->select('SELECT referencia, precio, porcentaje FROM ' . $this->table_name
            . ' WHERE id_opcional = ' . $this->intval($idOpcional)
            . ' AND codlista = ' . $this->var2str($codlista) . ';') ?: [] as $fila) {
            $filas[(string) $fila['referencia']] = self::fila($fila);
        }

        return $filas;
    }

    /** Importe fijo para el artículo (borra el porcentaje que tuviera). */
    public function guardar(string $referencia, int $idOpcional, string $codlista, float $precio): bool
    {
        return $this->escribir($referencia, $idOpcional, $codlista, $precio, null);
    }

    /** Porcentaje sobre el precio del artículo; el importe queda a 0. */
    public function guardar_porcentaje(string $referencia, int $idOpcional, string $codlista, float $porcentaje): bool
    {
        return $this->escribir($referencia, $idOpcional, $codlista, 0.0, $porcentaje);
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
        return $this->porcentaje !== null
            ? $this->guardar_porcentaje((string) $this->referencia, (int) $this->id_opcional, (string) $this->codlista, (float) $this->porcentaje)
            : $this->guardar((string) $this->referencia, (int) $this->id_opcional, (string) $this->codlista, (float) $this->precio);
    }

    public function delete()
    {
        return $this->borrar((string) $this->referencia, (int) $this->id_opcional, (string) $this->codlista);
    }

    /**
     * @param array<string, mixed> $fila
     * @return array{precio: float, porcentaje: ?float}
     */
    private static function fila(array $fila): array
    {
        $porcentaje = $fila['porcentaje'] ?? null;

        return [
            'precio' => (float) $fila['precio'],
            'porcentaje' => $porcentaje === null || $porcentaje === '' ? null : (float) $porcentaje,
        ];
    }

    private function escribir(string $referencia, int $idOpcional, string $codlista, float $precio, ?float $porcentaje): bool
    {
        $clave = ' WHERE referencia = ' . $this->var2str($referencia)
            . ' AND id_opcional = ' . $this->intval($idOpcional)
            . ' AND codlista = ' . $this->var2str($codlista) . ';';

        return (bool) ($this->db->select('SELECT 1 FROM ' . $this->table_name . $clave)
            ? $this->db->exec('UPDATE ' . $this->table_name . ' SET precio = ' . $this->var2str($precio)
                . ', porcentaje = ' . $this->var2str($porcentaje) . $clave)
            : $this->db->exec('INSERT INTO ' . $this->table_name . ' (referencia, id_opcional, codlista, precio, porcentaje) VALUES ('
                . $this->var2str($referencia) . ',' . $this->intval($idOpcional) . ','
                . $this->var2str($codlista) . ',' . $this->var2str($precio) . ',' . $this->var2str($porcentaje) . ');'));
    }
}
