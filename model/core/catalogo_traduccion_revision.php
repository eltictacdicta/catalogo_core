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
 * Traducción importada que espera a que alguien la valide. No es la
 * traducción del catálogo: esa solo se escribe al validarla
 * (Services/RevisionTraducciones).
 */
class catalogo_traduccion_revision extends \fs_model
{
    public const TABLE = 'catalogo_traduccion_revisiones';

    public const PENDIENTE = 'pendiente';
    public const VALIDADA = 'validada';
    public const DESCARTADA = 'descartada';

    private const CAMPOS = ['codidioma', 'tipo', 'clave', 'origen', 'propuesta', 'estado'];

    public $id;
    public $codidioma;
    public $tipo;
    public $clave;
    public $origen;
    public $propuesta;
    public $estado;

    public function __construct($data = false)
    {
        parent::__construct(self::TABLE);
        foreach (self::CAMPOS as $campo) {
            $this->{$campo} = $data ? (string) $data[$campo] : '';
        }
        $this->id = $data['id'] ?? null;
    }

    protected function install()
    {
        return '';
    }

    /** @return array<string, array<string, static>> tipo => clave => revisión */
    public function all_from_idioma(string $codidioma): array
    {
        $lista = [];
        $filas = $this->db->select('SELECT * FROM ' . $this->table_name
            . ' WHERE codidioma = ' . $this->var2str($codidioma) . ';');
        foreach ($filas ?: [] as $fila) {
            $lista[$fila['tipo']][$fila['clave']] = new static($fila);
        }

        return $lista;
    }

    public function descartar_pendientes(string $codidioma): bool
    {
        return (bool) $this->db->exec('UPDATE ' . $this->table_name . ' SET estado = ' . $this->var2str(self::DESCARTADA)
            . ' WHERE codidioma = ' . $this->var2str($codidioma)
            . ' AND estado = ' . $this->var2str(self::PENDIENTE) . ';');
    }

    public function exists()
    {
        $this->id = sha1($this->codidioma . '|' . $this->tipo . '|' . $this->clave);

        return (bool) $this->db->select('SELECT id FROM ' . $this->table_name . ' WHERE id = ' . $this->var2str($this->id) . ';');
    }

    public function save()
    {
        if ($this->exists()) {
            $sql = 'UPDATE ' . $this->table_name . ' SET origen = ' . $this->var2str($this->origen)
                . ', propuesta = ' . $this->var2str($this->propuesta)
                . ', estado = ' . $this->var2str($this->estado)
                . ' WHERE id = ' . $this->var2str($this->id) . ';';
        } else {
            $valores = [$this->var2str($this->id)];
            foreach (self::CAMPOS as $campo) {
                $valores[] = $this->var2str($this->{$campo});
            }
            $sql = 'INSERT INTO ' . $this->table_name . ' (id, ' . implode(', ', self::CAMPOS) . ') VALUES (' . implode(', ', $valores) . ');';
        }

        return (bool) $this->db->exec($sql);
    }

    public function delete()
    {
        return (bool) $this->db->exec('DELETE FROM ' . $this->table_name . ' WHERE id = ' . $this->var2str($this->id) . ';');
    }
}
