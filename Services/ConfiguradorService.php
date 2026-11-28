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

require_once __DIR__ . '/FlujoResolver.php';
require_once __DIR__ . '/ConfiguradorEvaluador.php';
require_once __DIR__ . '/ConfiguradorLoader.php';

/**
 * Configurador de opcionales (configurador-opcionales CFG-01): punto de
 * entrada para el simulador de la ficha y para los plugins consumidores. No escribe nada.
 *
 * `evaluar()` devuelve el contrato documentado en ConfiguradorEvaluador.
 */
final class ConfiguradorService
{
    private ConfiguradorLoader $loader;
    private ConfiguradorEvaluador $evaluador;

    public function __construct(?ConfiguradorLoader $loader = null, ?ConfiguradorEvaluador $evaluador = null)
    {
        $this->loader = $loader ?? new ConfiguradorLoader();
        $this->evaluador = $evaluador ?? new ConfiguradorEvaluador();
    }

    /**
     * @param string $codlista tarifa o lista de precio; vacío = la lista por defecto
     * @param list<array{id_grupo:int, id_opcional:int, cantidad:int}> $seleccion id_grupo 0 = suelto
     * @param ?float $precioBase precio del artículo si el llamante ya lo tiene (p. ej. el TPV)
     * @return array<string, mixed>
     */
    public function evaluar(string $referencia, string $codlista, array $seleccion, ?float $precioBase = null): array
    {
        return $this->evaluador->evaluar($this->loader->cargar($referencia, $codlista, $precioBase), $seleccion);
    }
}
