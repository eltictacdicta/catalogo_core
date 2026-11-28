<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\model;

require_once __DIR__ . '/catalogo_configurador.php';

/**
 * Opcionales sueltos de un configurador. Solo existe para que fs_model cree la tabla desde su XML:
 * las lecturas y escrituras las hace catalogo_configurador (CFG-14).
 */
class catalogo_configurador_opcional extends \fs_model
{
    public function __construct()
    {
        parent::__construct(catalogo_configurador::T_OPCIONALES);
    }

    protected function install()
    {
        return '';
    }

    public function exists()
    {
        return false;
    }

    public function save()
    {
        return false;
    }

    public function delete()
    {
        return false;
    }
}
