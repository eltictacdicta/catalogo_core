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

use FSFramework\model\catalogo_articulo_opcional_precio;
use FSFramework\model\tarif_opcional;

/**
 * Precio genérico de un opcional = el valor más repetido entre sus artículos.
 *
 * Como en SAP, el recargo de un opcional va por modelo; el precio genérico de
 * la lista es solo el valor que comparten más artículos, y los demás llevan
 * su precio propio (importe o %) en catalogo_articulo_opcional_precios.
 *
 * Nunca cambia el precio final de ningún artículo: se calcula el precio que
 * paga hoy cada uno (propio o genérico), se elige el más repetido como
 * genérico y se reescriben las excepciones. Cuentan todos los artículos que
 * llegan al opcional: asignación directa, grupos del artículo, grupos y
 * sueltos de su configurador, y los que ya tienen precio propio.
 *
 * Orden de escritura (fs_db2 confirma cada sentencia): primero las
 * excepciones nuevas, luego el genérico y al final se borran las que ya
 * coinciden con él. Si algo falla a mitad, ningún artículo cambia de precio.
 */
final class OpcionalPrecioNormalizer
{
    private object $db;

    public function __construct(?object $db = null)
    {
        $this->db = $db ?? new \fs_db2();
    }

    /** Clave comparable de un precio: 0 y 0 % son el mismo «sin incremento». */
    public static function clave(?float $precio, ?float $porcentaje): string
    {
        if ($porcentaje !== null && $porcentaje != 0.0) {
            return 'porcentaje:' . self::numero($porcentaje);
        }

        return 'fijo:' . self::numero($precio ?? 0.0);
    }

    /** @return array{tipo: 'fijo'|'porcentaje', valor: float} */
    public static function desdeClave(string $clave): array
    {
        [$tipo, $valor] = explode(':', $clave, 2);

        return ['tipo' => $tipo === 'porcentaje' ? 'porcentaje' : 'fijo', 'valor' => (float) $valor];
    }

    /**
     * Valor más repetido. En empate gana el genérico actual (no se mueve sin
     * motivo), después «sin incremento» y después el menor, para que el
     * resultado no dependa del orden.
     *
     * @param array<string, string> $efectivos referencia => clave
     */
    public static function moda(array $efectivos, string $actual): string
    {
        if ($efectivos === []) {
            return $actual;
        }
        $cuentas = array_count_values(array_values($efectivos));
        $max = max($cuentas);
        $empatados = array_keys(array_filter($cuentas, static fn(int $n): bool => $n === $max));
        foreach ([$actual, 'fijo:0'] as $preferido) {
            if (in_array($preferido, $empatados, true)) {
                return $preferido;
            }
        }
        sort($empatados, SORT_STRING);

        return (string) $empatados[0];
    }

    /**
     * @param array<string, string> $efectivos referencia => precio que paga hoy
     * @param array<string, string> $propios   referencia => precio propio guardado
     * @return array{generico: string, guardar: array<string, string>, borrar: list<string>}
     */
    public static function planificar(array $efectivos, array $propios, string $actual): array
    {
        $generico = self::moda($efectivos, $actual);
        $guardar = [];
        $borrar = [];
        foreach ($efectivos as $referencia => $clave) {
            $referencia = (string) $referencia;
            if ($clave === $generico) {
                if (isset($propios[$referencia])) {
                    $borrar[] = $referencia;
                }
            } elseif (($propios[$referencia] ?? null) !== $clave) {
                $guardar[$referencia] = $clave;
            }
        }

        return ['generico' => $generico, 'guardar' => $guardar, 'borrar' => $borrar];
    }

    /**
     * Normaliza un opcional en una lista.
     *
     * @param ?string $genericoAnterior genérico antes de una importación: los artículos sin
     *        precio propio que la importación no ha tocado pagaban ese, no el actual
     * @param list<string> $siguenActual artículos que la importación dejó en el genérico actual
     * @return array{generico: string, guardados: int, borrados: int, error: string}
     */
    public function normalizar(int $idOpcional, string $codlista, ?string $genericoAnterior = null, array $siguenActual = []): array
    {
        $resultado = ['generico' => '', 'guardados' => 0, 'borrados' => 0, 'error' => ''];
        $previsto = $this->previsualizar($idOpcional, $codlista, $genericoAnterior, $siguenActual);
        if ($previsto === null) {
            $resultado['error'] = 'Opcional no encontrado';
            return $resultado;
        }
        ['opcional' => $opcional, 'actual' => $actual, 'plan' => $plan] = $previsto;
        $precios = new catalogo_articulo_opcional_precio();
        $resultado['generico'] = $plan['generico'];
        if ($plan['generico'] !== $actual && $this->tieneOtrasListas($idOpcional, $codlista)) {
            $resultado['error'] = 'El opcional tiene precios en otras tarifas: su precio genérico no se cambia';
            return $resultado;
        }

        foreach ($plan['guardar'] as $referencia => $clave) {
            $p = self::desdeClave($clave);
            $ok = $p['tipo'] === 'porcentaje'
                ? $precios->guardar_porcentaje($referencia, $idOpcional, $codlista, $p['valor'])
                : $precios->guardar($referencia, $idOpcional, $codlista, $p['valor']);
            if (!$ok) {
                $resultado['error'] = 'No se pudo guardar el precio del artículo ' . $referencia;
                return $resultado;
            }
            $resultado['guardados']++;
        }

        if ($plan['generico'] !== $actual || $opcional->es_precio_porcentaje() !== (self::desdeClave($plan['generico'])['tipo'] === 'porcentaje')) {
            $error = $this->fijarGenerico($opcional, $codlista, $plan['generico']);
            if ($error !== '') {
                $resultado['error'] = $error;
                return $resultado;
            }
        }

        foreach ($plan['borrar'] as $referencia) {
            if (!$precios->borrar($referencia, $idOpcional, $codlista)) {
                $resultado['error'] = 'No se pudo quitar el precio propio del artículo ' . $referencia;
                return $resultado;
            }
            $resultado['borrados']++;
        }

        return $resultado;
    }

    /**
     * Lo que haría normalizar(), sin escribir nada.
     *
     * @param list<string> $siguenActual
     * @return ?array{opcional: tarif_opcional, actual: string, efectivos: array<string, string>, plan: array{generico: string, guardar: array<string, string>, borrar: list<string>}}
     */
    public function previsualizar(int $idOpcional, string $codlista, ?string $genericoAnterior = null, array $siguenActual = []): ?array
    {
        $opcional = (new tarif_opcional())->get($idOpcional);
        if (!$opcional) {
            return null;
        }

        $actual = $this->genericoActual($opcional, $codlista);
        $propios = [];
        foreach ((new catalogo_articulo_opcional_precio())->de_opcional($idOpcional, $codlista) as $referencia => $p) {
            $propios[(string) $referencia] = self::clave($p['precio'], $p['porcentaje']);
        }

        $siguen = array_fill_keys(array_map('strval', $siguenActual), true);
        $efectivos = [];
        foreach (array_unique(array_merge($this->articulos($idOpcional), array_keys($propios))) as $referencia) {
            $referencia = (string) $referencia;
            $efectivos[$referencia] = $propios[$referencia]
                ?? ($genericoAnterior !== null && !isset($siguen[$referencia]) ? $genericoAnterior : $actual);
        }

        return [
            'opcional' => $opcional,
            'actual' => $actual,
            'efectivos' => $efectivos,
            'plan' => self::planificar($efectivos, $propios, $actual),
        ];
    }

    /** Clave del precio genérico del opcional en la lista. */
    public function genericoActual(tarif_opcional $opcional, string $codlista): string
    {
        if ($opcional->es_precio_porcentaje()) {
            return self::clave(0.0, $opcional->get_porcentaje($codlista));
        }
        $fila = $opcional->get_precio_tarifa($codlista);

        return self::clave($fila ? (float) $fila->precio : (float) $opcional->precio, null);
    }

    private function fijarGenerico(tarif_opcional $opcional, string $codlista, string $clave): string
    {
        $p = self::desdeClave($clave);
        if ($p['tipo'] === 'porcentaje') {
            $opcional->tipo_precio = 'porcentaje';
            $opcional->porcentaje = $p['valor'];
        } else {
            $opcional->tipo_precio = 'fijo';
            $opcional->porcentaje = null;
        }
        if (!$opcional->save()) {
            return implode(', ', $opcional->get_errors()) ?: 'No se pudo cambiar el tipo de precio del opcional';
        }
        $ok = $p['tipo'] === 'porcentaje'
            ? $opcional->set_porcentaje_tarifa($codlista, $p['valor'])
            : $opcional->set_precio_tarifa($codlista, $p['valor']);

        return $ok ? '' : 'No se pudo guardar el precio genérico del opcional';
    }

    /**
     * Artículos que llegan al opcional: asignación directa, grupos del
     * artículo, grupos y sueltos de su configurador.
     *
     * @return list<string>
     */
    private function articulos(int $idOpcional): array
    {
        $rows = $this->db->select(
            'SELECT referencia FROM catalogo_articulo_opcional WHERE id_opcional = ' . $idOpcional
            . ' UNION SELECT ag.referencia FROM catalogo_opcional_grupo_rel r'
            . ' INNER JOIN catalogo_articulo_opcional_grupo ag ON ag.id_grupo = r.id_grupo WHERE r.id_opcional = ' . $idOpcional
            . ' UNION SELECT ac.referencia FROM catalogo_opcional_grupo_rel r'
            . ' INNER JOIN catalogo_configurador_grupos cg ON cg.id_grupo = r.id_grupo'
            . ' INNER JOIN catalogo_articulo_configurador ac ON ac.id_configurador = cg.id_configurador WHERE r.id_opcional = ' . $idOpcional
            . ' UNION SELECT ac.referencia FROM catalogo_configurador_opcionales co'
            . ' INNER JOIN catalogo_articulo_configurador ac ON ac.id_configurador = co.id_configurador WHERE co.id_opcional = ' . $idOpcional . ';'
        ) ?: [];

        return array_values(array_unique(array_map(static fn(array $r): string => (string) $r['referencia'], $rows)));
    }

    private function tieneOtrasListas(int $idOpcional, string $codlista): bool
    {
        return (bool) $this->db->select('SELECT 1 FROM catalogo_opcional_precios WHERE id_opcional = ' . $idOpcional
            . ' AND codlista <> ' . $this->db->var2str($codlista) . ';');
    }

    private static function numero(float $valor): string
    {
        $texto = rtrim(rtrim(sprintf('%.4F', round($valor, 4)), '0'), '.');

        return $texto === '-0' ? '0' : $texto;
    }
}
