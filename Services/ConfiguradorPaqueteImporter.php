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
 * Importa un paquete de configurador (CFG-29/30). Simular y importar calculan
 * el mismo plan; importar además lo aplica y añade al log lo que falle.
 *
 * Resultado: acciones, log, resumen (con 'errores') y 'aplicado'.
 */
class ConfiguradorPaqueteImporter
{
    private ?ConfiguradorPaqueteWriter $writer;

    /** @param object $db fs_db2 o compatible */
    public function __construct(private object $db, ?ConfiguradorPaqueteWriter $writer = null)
    {
        $this->writer = $writer;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $paquete
     * @return array{acciones: list<array<string, mixed>>, log: list<array<string, mixed>>, resumen: array<string, int>, aplicado: bool}
     */
    public function simular(array $paquete): array
    {
        $plan = ConfiguradorPaquetePlanner::planificar($paquete, ConfiguradorPaqueteEstado::cargar($this->db, $paquete));
        $plan['resumen']['errores'] = 0;

        return $plan + ['aplicado' => false];
    }

    /**
     * @param array<string, list<array<string, mixed>>> $paquete
     * @return array{acciones: list<array<string, mixed>>, log: list<array<string, mixed>>, resumen: array<string, int>, aplicado: bool}
     */
    public function importar(array $paquete): array
    {
        $estado = ConfiguradorPaqueteEstado::cargar($this->db, $paquete);
        $plan = ConfiguradorPaquetePlanner::planificar($paquete, $estado);
        $errores = $plan['acciones'] === [] ? [] : ($this->writer ??= new ConfiguradorPaqueteWriter())->aplicar($plan['acciones'], $estado);
        $plan['log'] = array_merge($plan['log'], $errores);
        $plan['resumen']['errores'] = count($errores);

        return $plan + ['aplicado' => true];
    }

    /**
     * Junta los resultados de varios paquetes (simulados o importados uno tras
     * otro) en uno: resúmenes sumados, cada entrada del log con su fichero y
     * el resumen de cada fichero en `ficheros`.
     *
     * @param array<string, array{log: list<array<string, mixed>>, resumen: array<string, int>, aplicado: bool}> $resultados fichero => resultado
     * @return array{acciones: list<array<string, mixed>>, log: list<array<string, mixed>>, resumen: array<string, int>, aplicado: bool, ficheros: list<array{fichero: string, resumen: array<string, int>}>}
     */
    public static function combinar(array $resultados): array
    {
        $total = ['acciones' => [], 'log' => [], 'resumen' => [], 'aplicado' => false, 'ficheros' => []];
        foreach ($resultados as $fichero => $r) {
            $fichero = (string) $fichero;
            foreach ($r['log'] as $l) {
                $total['log'][] = ['fichero' => $fichero] + $l;
            }
            foreach ($r['resumen'] as $clave => $n) {
                $total['resumen'][$clave] = ($total['resumen'][$clave] ?? 0) + (int) $n;
            }
            $total['aplicado'] = $total['aplicado'] || $r['aplicado'];
            $total['ficheros'][] = ['fichero' => $fichero, 'resumen' => $r['resumen']];
        }

        return $total;
    }

    /**
     * Log en CSV para Excel en español: BOM UTF-8 y punto y coma.
     *
     * @param list<array<string, mixed>> $log
     */
    public static function csv(array $log): string
    {
        // Varios paquetes a la vez (combinar()): cada entrada lleva su fichero.
        $conFichero = array_filter($log, static fn (array $l): bool => isset($l['fichero'])) !== [];
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        $cabecera = ['Hoja', 'Fila', 'Elemento', 'Tipo', 'En FSFramework', 'En fichero', 'Motivo'];
        fputcsv($out, $conFichero ? ['Fichero', ...$cabecera] : $cabecera, ';', '"', '');
        foreach ($log as $l) {
            $fila = [
                $l['hoja'] ?? '', $l['fila'] ?? '', $l['elemento'] ?? '', $l['tipo'] ?? '',
                $l['en_fsframework'] ?? '', $l['en_fichero'] ?? '', $l['motivo'] ?? '',
            ];
            fputcsv($out, $conFichero ? [$l['fichero'] ?? '', ...$fila] : $fila, ';', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
