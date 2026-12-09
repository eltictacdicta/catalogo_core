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
 * Motor puro del configurador de opcionales (configurador-opcionales
 * CFG-03..CFG-08). Trabaja solo sobre arrays: no toca BD ni modelos.
 *
 * Entrada `$datos` (la prepara ConfiguradorLoader):
 *   precio_base: float
 *   grupos: list<{id, codigo, codigo_externo, nombre, exclusivo, obligatorio,
 *           opcionales: list<{id, codigo, nombre, codigo_externo, cantidad_min,
 *                             cantidad_max, precio_unitario}>}>
 *   sueltos: list<{id, codigo, nombre, obligatorio, cantidad_min, cantidad_max, precio_unitario}>
 *   grupos[].orden y sueltos[].orden (opcionales): orden del configurador, compartido (CFG-33)
 *   flujos: salida de FlujoResolver::get_aplicables() (ya en orden FLC-06)
 *
 * Entrada `$seleccion`: list<{id_grupo, id_opcional, cantidad}>; id_grupo 0 = suelto.
 *
 * Resultado (contrato CFG-08; añadir claves es compatible, quitar o renombrar no):
 *   grupos: list<{id, codigo, codigo_externo, nombre, exclusivo, visible,
 *           obligatorio, deshabilitado, origen, cantidad_min, cantidad_max,
 *           cantidad_total, codigo_externo_cantidad, opcionales: list<Nodo>}>
 *     cantidad_min/max nulos = el grupo no tiene rango de unidades
 *   sueltos: list<Nodo>
 *     Nodo = {id, codigo, codigo_externo, nombre, descripcion, visible, obligatorio,
 *             deshabilitado, preseleccionado, cantidad_min, cantidad_max,
 *             precio, cantidad, origen, equivalencias, composicion, componentes}
 *     composicion ∈ lote | alternativa | null; componentes = piezas de una unidad (OCO-04)
 *     origen ∈ configurador | articulo (CFG-17)
 *   errores: list<{codigo, id_grupo, id_opcional, mensaje}>
 *     codigo ∈ obligatorio_sin_elegir | exclusivo_multiple |
 *              cantidad_fuera_de_rango | cantidad_grupo_fuera_de_rango |
 *              no_disponible | desconocido
 *   valido: bool
 *   precio_base: float
 *   lineas: list<{id_opcional, cantidad, precio_unitario, importe, componentes}> (una por opcional)
 *     componentes: las piezas de un lote × la cantidad elegida; el importe es el
 *     del lote, no la suma de las piezas (OCO-04)
 *   precio_total: float (base + suma de importes ya redondeados)
 *   valores: list<{caracteristica, valor, cantidad, sin_equivalente_externo}>
 *   elementos: list<{tipo: 'grupo', grupo} | {tipo: 'sueltos', opcionales: list<Nodo>}>
 *     orden de pintado (CFG-33): grupos y sueltos juntos por `orden`; lo que no
 *     tiene orden va después, primero los grupos y luego los sueltos (como antes).
 *     Los sueltos seguidos comparten un bloque. Grupo y Nodo llevan `orden` (null = sin orden).
 *
 * Una sola pasada: las condiciones se evalúan contra la selección de entrada y
 * las preselecciones no disparan flujos (los ciclos ya se rechazan al guardar,
 * FLC-07). Es una diferencia consciente con los procedimientos de SAP, que se
 * encadenan.
 */
final class ConfiguradorEvaluador
{
    /**
     * @param array<string, mixed> $datos
     * @param list<array<string, mixed>> $seleccion
     * @return array<string, mixed>
     */
    public function evaluar(array $datos, array $seleccion): array
    {
        $sel = $this->normalizar($seleccion);

        // Estado base (CFG-03).
        $grupos = [];
        $grupoPorCodigo = [];
        foreach ((array) ($datos['grupos'] ?? []) as $g) {
            if (empty($g['opcionales'])) {
                continue;
            }
            $id = (int) $g['id'];
            $gMin = isset($g['cantidad_min']) ? (int) $g['cantidad_min'] : null;
            $gMax = isset($g['cantidad_max']) ? (int) $g['cantidad_max'] : null;
            $nodos = [];
            foreach ($g['opcionales'] as $o) {
                $nodo = $this->nodo($o + ['origen' => $g['origen'] ?? 'articulo'], false, $sel[$id . ':' . (int) $o['id']] ?? 0);
                if ($gMax !== null) {
                    // Las unidades del grupo pueden ir todas en un valor («3 baldas tipo A»).
                    $nodo['cantidad_max'] = max($nodo['cantidad_max'], $gMax);
                }
                $nodos[(int) $o['id']] = $nodo;
            }
            $grupos[$id] = [
                'id' => $id,
                'codigo' => (string) $g['codigo'],
                'codigo_externo' => $g['codigo_externo'] ?? null,
                'nombre' => (string) $g['nombre'],
                'exclusivo' => (bool) $g['exclusivo'],
                'visible' => true,
                'obligatorio' => (bool) $g['obligatorio'] || ($gMin !== null && $gMin >= 1),
                'deshabilitado' => false,
                'origen' => (string) ($g['origen'] ?? 'articulo'),
                'cantidad_min' => $gMin,
                'cantidad_max' => $gMax,
                'cantidad_total' => array_sum(array_column($nodos, 'cantidad')),
                'codigo_externo_cantidad' => $g['codigo_externo_cantidad'] ?? null,
                'opcionales' => $nodos,
                'orden' => isset($g['orden']) ? (int) $g['orden'] : null,
            ];
            $grupoPorCodigo[(string) $g['codigo']] = $id;
        }

        $sueltos = [];
        foreach ((array) ($datos['sueltos'] ?? []) as $o) {
            $sueltos[(int) $o['id']] = $this->nodo($o, (bool) ($o['obligatorio'] ?? false), $sel['0:' . (int) $o['id']] ?? 0)
                + ['orden' => isset($o['orden']) ? (int) $o['orden'] : null];
        }

        // Índices para condiciones y acciones sobre opcionales.
        $opcionalPorCodigo = [];
        $cantidadTotal = [];
        $codigosElegidosEnGrupo = [];
        foreach ($grupos as $gid => $g) {
            foreach ($g['opcionales'] as $oid => $n) {
                $opcionalPorCodigo[$n['codigo']] = $oid;
                $cantidadTotal[$oid] = ($cantidadTotal[$oid] ?? 0) + $n['cantidad'];
                if ($n['cantidad'] > 0) {
                    $codigosElegidosEnGrupo[$gid][] = $n['codigo'];
                }
            }
        }
        foreach ($sueltos as $oid => $n) {
            $opcionalPorCodigo[$n['codigo']] = $oid;
            $cantidadTotal[$oid] = ($cantidadTotal[$oid] ?? 0) + $n['cantidad'];
        }

        // Lo que un flujo aplicable puede «mostrar» empieza oculto: solo sale si alguno se cumple (como el «show» de TM EPO).
        foreach ((array) ($datos['flujos'] ?? []) as $flujo) {
            foreach ((array) ($flujo['acciones'] ?? []) as $accion) {
                if (($accion['accion'] ?? '') === 'mostrar') {
                    $this->aplicarAccion(['accion' => 'ocultar'] + $accion, $grupos, $sueltos, $grupoPorCodigo, $opcionalPorCodigo);
                }
            }
        }

        // Flujos (CFG-04): orden de entrada, el posterior gana en visibilidad.
        foreach ((array) ($datos['flujos'] ?? []) as $flujo) {
            $cierto = $this->flujoCierto(
                (array) ($flujo['condiciones'] ?? []),
                $grupoPorCodigo,
                $opcionalPorCodigo,
                $codigosElegidosEnGrupo,
                $cantidadTotal
            );
            if (!$cierto) {
                continue;
            }
            foreach ((array) ($flujo['acciones'] ?? []) as $accion) {
                $this->aplicarAccion($accion, $grupos, $sueltos, $grupoPorCodigo, $opcionalPorCodigo);
            }
        }

        // Un grupo oculto o deshabilitado arrastra a sus valores; oculto ⇒ no obligatorio.
        foreach ($grupos as $gid => &$g) {
            foreach ($g['opcionales'] as &$n) {
                $n['visible'] = $n['visible'] && $g['visible'];
                $n['deshabilitado'] = $n['deshabilitado'] || $g['deshabilitado'];
                $n['obligatorio'] = $n['obligatorio'] && $n['visible'];
            }
            unset($n);
            $g['obligatorio'] = $g['obligatorio'] && $g['visible'];
        }
        unset($g);
        foreach ($sueltos as &$n) {
            $n['obligatorio'] = $n['obligatorio'] && $n['visible'];
        }
        unset($n);

        [$errores, $conocidas] = $this->validar($sel, $grupos, $sueltos, $cantidadTotal);
        [$lineas, $total, $valores] = $this->precioYValores($conocidas, $grupos, $sueltos, (float) ($datos['precio_base'] ?? 0.0));

        $grupos = array_values(array_map(static function (array $g): array {
            $g['opcionales'] = array_values($g['opcionales']);

            return $g;
        }, $grupos));
        $sueltos = array_values($sueltos);

        return [
            'grupos' => $grupos,
            'sueltos' => $sueltos,
            'errores' => $errores,
            'valido' => $errores === [],
            'precio_base' => round((float) ($datos['precio_base'] ?? 0.0), 2),
            'lineas' => $lineas,
            'precio_total' => $total,
            'valores' => $valores,
            'elementos' => self::elementos($grupos, $sueltos),
        ];
    }

    /**
     * Orden de pintado (CFG-33): grupos y sueltos por su `orden` compartido; a
     * igual orden, el grupo primero. Lo que no tiene orden va al final en el
     * orden de siempre (grupos y después sueltos). Los sueltos seguidos se
     * juntan en un bloque.
     *
     * @param list<array<string, mixed>> $grupos
     * @param list<array<string, mixed>> $sueltos
     * @return list<array<string, mixed>>
     */
    private static function elementos(array $grupos, array $sueltos): array
    {
        $items = [];
        foreach ($grupos as $i => $g) {
            $items[] = ['orden' => $g['orden'] ?? null, 'rango' => 0, 'pos' => $i, 'tipo' => 'grupo', 'dato' => $g];
        }
        foreach ($sueltos as $i => $o) {
            $items[] = ['orden' => $o['orden'] ?? null, 'rango' => 1, 'pos' => $i, 'tipo' => 'suelto', 'dato' => $o];
        }
        usort($items, static function (array $a, array $b): int {
            $sinOrden = ($a['orden'] === null) <=> ($b['orden'] === null);
            if ($sinOrden !== 0) {
                return $sinOrden;
            }

            return [$a['orden'] ?? 0, $a['rango'], $a['pos']] <=> [$b['orden'] ?? 0, $b['rango'], $b['pos']];
        });

        $elementos = [];
        foreach ($items as $item) {
            if ($item['tipo'] === 'grupo') {
                $elementos[] = ['tipo' => 'grupo', 'grupo' => $item['dato']];
                continue;
            }
            $ultimo = count($elementos) - 1;
            if ($ultimo >= 0 && $elementos[$ultimo]['tipo'] === 'sueltos') {
                $elementos[$ultimo]['opcionales'][] = $item['dato'];
            } else {
                $elementos[] = ['tipo' => 'sueltos', 'opcionales' => [$item['dato']]];
            }
        }

        return $elementos;
    }

    /**
     * @param list<array<string, mixed>> $seleccion
     * @return array<string, int> "id_grupo:id_opcional" => cantidad, en orden de llegada
     */
    private function normalizar(array $seleccion): array
    {
        $sel = [];
        foreach ($seleccion as $e) {
            $cantidad = (int) ($e['cantidad'] ?? 0);
            $idOpcional = (int) ($e['id_opcional'] ?? 0);
            if ($cantidad <= 0 || $idOpcional <= 0) {
                continue;
            }
            $clave = max(0, (int) ($e['id_grupo'] ?? 0)) . ':' . $idOpcional;
            $sel[$clave] = ($sel[$clave] ?? 0) + $cantidad;
        }

        return $sel;
    }

    /**
     * @param array<string, mixed> $o
     * @return array<string, mixed>
     */
    private function nodo(array $o, bool $obligatorio, int $cantidad): array
    {
        return [
            'id' => (int) $o['id'],
            'codigo' => (string) $o['codigo'],
            'codigo_externo' => $o['codigo_externo'] ?? null,
            'nombre' => (string) $o['nombre'],
            'descripcion' => (string) ($o['descripcion'] ?? ''),
            'visible' => true,
            'obligatorio' => $obligatorio,
            'deshabilitado' => false,
            'preseleccionado' => false,
            'cantidad_min' => (int) ($o['cantidad_min'] ?? 1),
            'cantidad_max' => max(1, (int) ($o['cantidad_max'] ?? 1)),
            'precio' => (float) ($o['precio_unitario'] ?? 0.0),
            'cantidad' => $cantidad,
            'origen' => (string) ($o['origen'] ?? 'articulo'),
            'equivalencias' => array_values((array) ($o['equivalencias'] ?? [])),
            'composicion' => isset($o['composicion']) && $o['composicion'] !== '' ? (string) $o['composicion'] : null,
            'componentes' => array_values((array) ($o['componentes'] ?? [])),
        ];
    }

    /**
     * AND: todas ciertas; OR: al menos una cuando existen. Sin condiciones, cierto.
     *
     * @param list<array<string, mixed>> $condiciones
     * @param array<string, int> $grupoPorCodigo
     * @param array<string, int> $opcionalPorCodigo
     * @param array<int, list<string>> $codigosElegidosEnGrupo
     * @param array<int, int> $cantidadTotal
     */
    private function flujoCierto(
        array $condiciones,
        array $grupoPorCodigo,
        array $opcionalPorCodigo,
        array $codigosElegidosEnGrupo,
        array $cantidadTotal
    ): bool {
        $hayOr = false;
        $algunOr = false;
        foreach ($condiciones as $c) {
            $codigo = (string) ($c['sujeto_codigo'] ?? '');
            if (($c['sujeto_tipo'] ?? '') === 'grupo') {
                $gid = $grupoPorCodigo[$codigo] ?? null;
                $cierta = $this->condicionGrupo((string) $c['operador'], $c['valor'] ?? null, $gid === null ? [] : ($codigosElegidosEnGrupo[$gid] ?? []));
            } else {
                $oid = $opcionalPorCodigo[$codigo] ?? null;
                $cierta = $this->condicionOpcional((string) $c['operador'], $c['valor'] ?? null, $oid === null ? 0 : ($cantidadTotal[$oid] ?? 0));
            }

            if (strtoupper((string) ($c['grupo_and_or'] ?? 'AND')) === 'OR') {
                $hayOr = true;
                $algunOr = $algunOr || $cierta;
            } elseif (!$cierta) {
                return false;
            }
        }

        return !$hayOr || $algunOr;
    }

    /** @param list<string> $valores códigos elegidos en el grupo */
    private function condicionGrupo(string $op, $valor, array $valores): bool
    {
        $valor = (string) $valor;

        return match ($op) {
            'is' => in_array($valor, $valores, true),
            'isnot' => !in_array($valor, $valores, true),
            'isempty' => $valores === [],
            'isnotempty' => $valores !== [],
            'startswith' => $this->alguno($valores, static fn (string $v): bool => $valor !== '' && str_starts_with($v, $valor)),
            'endswith' => $this->alguno($valores, static fn (string $v): bool => $valor !== '' && str_ends_with($v, $valor)),
            default => $this->comparar($op, (float) count($valores), $valor),
        };
    }

    private function condicionOpcional(string $op, $valor, int $cantidad): bool
    {
        $valor = trim((string) $valor);

        return match ($op) {
            'is' => is_numeric($valor) && (float) $cantidad === (float) $valor,
            'isnot' => !is_numeric($valor) || (float) $cantidad !== (float) $valor,
            'isempty' => $cantidad === 0,
            'isnotempty' => $cantidad > 0,
            'startswith' => $valor !== '' && str_starts_with((string) $cantidad, $valor),
            'endswith' => $valor !== '' && str_ends_with((string) $cantidad, $valor),
            default => $this->comparar($op, (float) $cantidad, $valor),
        };
    }

    private function comparar(string $op, float $actual, string $valor): bool
    {
        if (!is_numeric(trim($valor))) {
            return false;
        }
        $v = (float) trim($valor);

        return match ($op) {
            'greaterthan' => $actual > $v,
            'lessthan' => $actual < $v,
            'greaterthanequal' => $actual >= $v,
            'lessthanequal' => $actual <= $v,
            default => false,
        };
    }

    /** @param list<string> $valores */
    private function alguno(array $valores, callable $fn): bool
    {
        foreach ($valores as $v) {
            if ($fn($v)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $accion
     * @param array<int, array<string, mixed>> $grupos
     * @param array<int, array<string, mixed>> $sueltos
     * @param array<string, int> $grupoPorCodigo
     * @param array<string, int> $opcionalPorCodigo
     */
    private function aplicarAccion(array $accion, array &$grupos, array &$sueltos, array $grupoPorCodigo, array $opcionalPorCodigo): void
    {
        $tipo = (string) ($accion['accion'] ?? '');
        $codigo = (string) ($accion['sujeto_codigo'] ?? '');
        [$campo, $valor] = match ($tipo) {
            'mostrar' => ['visible', true],
            'ocultar' => ['visible', false],
            'requerir' => ['obligatorio', true],
            'deshabilitar' => ['deshabilitado', true],
            'preseleccionar' => ['preseleccionado', true],
            default => [null, null],
        };
        if ($campo === null) {
            return;
        }

        if (($accion['sujeto_tipo'] ?? '') === 'grupo') {
            $gid = $grupoPorCodigo[$codigo] ?? null;
            if ($gid !== null && $campo !== 'preseleccionado') {
                $grupos[$gid][$campo] = $valor;
            }

            return;
        }

        $oid = $opcionalPorCodigo[$codigo] ?? null;
        if ($oid === null) {
            return;
        }
        // Sobre todas las apariciones del opcional (en cada grupo y como suelto).
        foreach ($grupos as $gid => $g) {
            if (isset($g['opcionales'][$oid])) {
                $grupos[$gid]['opcionales'][$oid][$campo] = $valor;
            }
        }
        if (isset($sueltos[$oid])) {
            $sueltos[$oid][$campo] = $valor;
        }
    }

    /**
     * @param array<string, int> $sel
     * @param array<int, array<string, mixed>> $grupos
     * @param array<int, array<string, mixed>> $sueltos
     * @param array<int, int> $cantidadTotal
     * @return array{0: list<array<string, mixed>>, 1: array<string, int>} errores y selección conocida
     */
    private function validar(array $sel, array $grupos, array $sueltos, array $cantidadTotal): array
    {
        $errores = [];
        $conocidas = [];
        $elegidosPorGrupo = [];

        foreach ($sel as $clave => $cantidad) {
            [$gid, $oid] = array_map('intval', explode(':', $clave));
            $nodo = $gid === 0 ? ($sueltos[$oid] ?? null) : ($grupos[$gid]['opcionales'][$oid] ?? null);
            if ($nodo === null) {
                $errores[] = $this->error('desconocido', $gid, $oid, 'La opción elegida no está disponible para este artículo.');
                continue;
            }
            $conocidas[$clave] = $cantidad;
            if ($gid > 0) {
                $elegidosPorGrupo[$gid] = ($elegidosPorGrupo[$gid] ?? 0) + 1;
            }

            if (!$nodo['visible'] || $nodo['deshabilitado']) {
                $errores[] = $this->error('no_disponible', $gid, $oid, 'La opción «' . $nodo['nombre'] . '» no se puede elegir con esta configuración.');
                continue;
            }
            $min = max(1, $nodo['cantidad_min']);
            if ($cantidad < $min || $cantidad > $nodo['cantidad_max']) {
                $errores[] = $this->error(
                    'cantidad_fuera_de_rango',
                    $gid,
                    $oid,
                    'La cantidad de «' . $nodo['nombre'] . '» debe estar entre ' . $min . ' y ' . $nodo['cantidad_max'] . '.'
                );
            }
        }

        $opcionalObligatorio = [];
        foreach ($grupos as $gid => $g) {
            if ($g['exclusivo'] && ($elegidosPorGrupo[$gid] ?? 0) > 1) {
                $errores[] = $this->error('exclusivo_multiple', $gid, 0, 'En «' . $g['nombre'] . '» solo se puede elegir una opción.');
            }
            if ($g['obligatorio'] && ($elegidosPorGrupo[$gid] ?? 0) === 0) {
                $errores[] = $this->error('obligatorio_sin_elegir', $gid, 0, 'Hay que elegir una opción en «' . $g['nombre'] . '».');
            }
            if ($g['cantidad_max'] !== null && $g['visible'] && $g['cantidad_total'] > 0) {
                $min = max(1, (int) $g['cantidad_min']);
                if ($g['cantidad_total'] < $min || $g['cantidad_total'] > $g['cantidad_max']) {
                    $errores[] = $this->error(
                        'cantidad_grupo_fuera_de_rango',
                        $gid,
                        0,
                        'Las unidades de «' . $g['nombre'] . '» deben estar entre ' . $min . ' y ' . $g['cantidad_max'] . '.'
                    );
                }
            }
            foreach ($g['opcionales'] as $oid => $n) {
                if ($n['obligatorio'] && !isset($opcionalObligatorio[$oid])) {
                    $opcionalObligatorio[$oid] = [$gid, $n['nombre']];
                }
            }
        }
        foreach ($sueltos as $oid => $n) {
            if ($n['obligatorio'] && !isset($opcionalObligatorio[$oid])) {
                $opcionalObligatorio[$oid] = [0, $n['nombre']];
            }
        }
        foreach ($opcionalObligatorio as $oid => [$gid, $nombre]) {
            if (($cantidadTotal[$oid] ?? 0) === 0) {
                $errores[] = $this->error('obligatorio_sin_elegir', $gid, $oid, 'Hay que elegir «' . $nombre . '».');
            }
        }

        return [$errores, $conocidas];
    }

    /** @return array{codigo:string, id_grupo:int, id_opcional:int, mensaje:string} */
    private function error(string $codigo, int $gid, int $oid, string $mensaje): array
    {
        return ['codigo' => $codigo, 'id_grupo' => $gid, 'id_opcional' => $oid, 'mensaje' => $mensaje];
    }

    /**
     * @param array<string, int> $conocidas
     * @param array<int, array<string, mixed>> $grupos
     * @param array<int, array<string, mixed>> $sueltos
     * @return array{0: list<array<string, mixed>>, 1: float, 2: list<array<string, mixed>>}
     */
    private function precioYValores(array $conocidas, array $grupos, array $sueltos, float $base): array
    {
        $porOpcional = [];
        $valores = [];
        foreach ($conocidas as $clave => $cantidad) {
            [$gid, $oid] = array_map('intval', explode(':', $clave));
            $nodo = $gid === 0 ? $sueltos[$oid] : $grupos[$gid]['opcionales'][$oid];

            // Un opcional elegido en varios grupos se cobra una vez, con su mayor cantidad (OPG-09).
            if (!isset($porOpcional[$oid]) || $cantidad > $porOpcional[$oid]['cantidad']) {
                $porOpcional[$oid] = ['cantidad' => $cantidad, 'precio' => $nodo['precio'], 'nodo' => $nodo] + ($porOpcional[$oid] ?? []);
            }

            // Grupo exclusivo con código de cantidad: tipo = valor y, aparte, cantidad = N (CFG-25).
            $cantidadAparte = $gid > 0 && $grupos[$gid]['exclusivo'] && ($grupos[$gid]['codigo_externo_cantidad'] ?? null) !== null;
            $sinEquivalente = $gid === 0 || ($cantidad > 1 && !$cantidadAparte);
            // Un valor con equivalencias se expresa con todos sus pares, en orden (CFG-27).
            $pares = $gid === 0 ? [] : ($nodo['equivalencias'] ?? []);
            if ($pares === []) {
                $pares = [[
                    'caracteristica' => $gid === 0 ? null : (($grupos[$gid]['codigo_externo'] ?? null) ?: $grupos[$gid]['codigo']),
                    'valor' => ($nodo['codigo_externo'] ?? null) ?: $nodo['codigo'],
                ]];
            }
            foreach ($pares as $par) {
                $valores[] = [
                    'caracteristica' => $par['caracteristica'],
                    'valor' => $par['valor'],
                    'cantidad' => $cantidad,
                    'sin_equivalente_externo' => $sinEquivalente,
                ];
            }
            if ($cantidadAparte) {
                $valores[] = [
                    'caracteristica' => $grupos[$gid]['codigo_externo_cantidad'],
                    'valor' => (string) $cantidad,
                    'cantidad' => $cantidad,
                    'sin_equivalente_externo' => false,
                ];
            }
        }

        $lineas = [];
        $total = round($base, 2);
        foreach ($porOpcional as $oid => $l) {
            $importe = round($l['precio'] * $l['cantidad'], 2);
            $lineas[] = [
                'id_opcional' => $oid,
                'cantidad' => $l['cantidad'],
                'precio_unitario' => $l['precio'],
                'importe' => $importe,
                // Elegir el lote elige todas sus piezas (OCO-04).
                'componentes' => ($l['nodo']['composicion'] ?? null) === 'lote'
                    ? array_map(static fn (array $c): array => [
                        'referencia' => (string) $c['referencia'],
                        'cantidad' => (int) $c['cantidad'] * $l['cantidad'],
                    ], $l['nodo']['componentes'])
                    : [],
            ];
            $total += $importe;
        }

        return [$lineas, round($total, 2), $valores];
    }

    /**
     * @param ?array<string, mixed> $desglose
     * @return array{0: array<int, true>, 1: array<int, true>} ids de grupos y de sueltos que pinta el desglose
     */
    public static function ids_del_desglose(?array $desglose): array
    {
        $grupos = [];
        $sueltos = [];
        foreach ((array) ($desglose['elementos'] ?? []) as $e) {
            if (($e['tipo'] ?? '') === 'grupo') {
                $grupos[(int) $e['grupo']['id']] = true;
            } else {
                foreach ((array) ($e['opcionales'] ?? []) as $o) {
                    $sueltos[(int) $o['id']] = true;
                }
            }
        }

        return [$grupos, $sueltos];
    }
}
