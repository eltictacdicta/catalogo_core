<?php
/**
 * This file is part of the catalogo_core plugin
 * Copyright (C) 2026 FSFramework Team
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */
declare(strict_types=1);

namespace FSFramework\Plugins\catalogo_core\Services;

/**
 * Orden de los opcionales que ve un artículo y cambio de un opcional de grupo
 * (CFG-36): una sola lista con los grupos y los sueltos, del configurador o
 * propios del artículo.
 *
 * - El orden de grupos y sueltos del configurador es del configurador; el de
 *   los miembros de un grupo, del grupo. Solo lo propio del artículo guarda su
 *   posición en el artículo.
 * - Mover un opcional a un grupo, o sacarlo, cambia el grupo, que puede ser
 *   compartido: guardar() no escribe nada hasta que se confirme si otros
 *   artículos lo ganan o lo pierden.
 */
final class OrdenOpcionalesArticulo
{
    private const PASO = 10;
    private const CAMBIADO = 'Los opcionales de este producto han cambiado mientras tanto. Cierra y vuelve a abrir «Ordenar».';

    public function __construct(private object $db)
    {
    }

    /**
     * Lista plana en orden de pintado, también con lo oculto por reglas.
     *
     * @param ?array<string, mixed> $evaluado resultado de ConfiguradorService::evaluar
     * @return list<array{grupo: ?array{id: int, codigo: string, nombre: string, exclusivo: bool}, opcionales: list<array{id: int, codigo: string, nombre: string, visible: bool}>}>
     */
    public static function bloques(?array $evaluado): array
    {
        $opcional = static fn (array $o): array => [
            'id' => (int) $o['id'],
            'codigo' => (string) ($o['codigo'] ?? ''),
            'nombre' => self::texto($o['nombre'] ?? ''),
            'visible' => (bool) ($o['visible'] ?? true),
        ];
        $bloques = [];
        foreach ((array) ($evaluado['elementos'] ?? []) as $e) {
            if (($e['tipo'] ?? '') === 'grupo') {
                $g = $e['grupo'];
                $bloques[] = [
                    'grupo' => ['id' => (int) $g['id'], 'codigo' => (string) ($g['codigo'] ?? ''), 'nombre' => self::texto($g['nombre'] ?? ''),
                        'exclusivo' => (bool) ($g['exclusivo'] ?? false)],
                    'opcionales' => array_map($opcional, array_values((array) $g['opcionales'])),
                ];
                continue;
            }
            foreach ((array) $e['opcionales'] as $o) {
                $bloques[] = ['grupo' => null, 'opcionales' => [$opcional($o)]];
            }
        }

        return $bloques;
    }

    /**
     * El motor omite los grupos sin opcionales (CFG-01). Para editarlos hacen
     * falta: añade los activos que tienen el configurador o el artículo, cada
     * uno en su sitio del orden.
     *
     * @param ?array<string, mixed> $evaluado resultado de ConfiguradorService::evaluar
     * @return ?array<string, mixed>
     */
    public function con_grupos_vacios(string $referencia, ?array $evaluado): ?array
    {
        if ($evaluado === null) {
            return null;
        }
        $estan = [];
        $elementos = [];
        foreach ((array) ($evaluado['elementos'] ?? []) as $e) {
            if (($e['tipo'] ?? '') === 'grupo') {
                $estan[(int) $e['grupo']['id']] = true;
                $elementos[] = [$e['grupo']['orden'] ?? null, $e];
                continue;
            }
            foreach ((array) $e['opcionales'] as $o) {
                $elementos[] = [$o['orden'] ?? null, ['tipo' => 'sueltos', 'opcionales' => [$o]]];
            }
        }
        $cfg = $this->configurador_activo($referencia);
        $sql = static fn (string $tabla, string $donde): string => 'SELECT g.id, g.codigo, g.nombre, g.exclusivo, x.orden AS orden_aqui FROM catalogo_opcional_grupos g'
            . ' INNER JOIN ' . $tabla . ' x ON x.id_grupo = g.id WHERE g.activo = TRUE AND x.' . $donde . ' ORDER BY x.orden, g.id';
        $vacios = false;
        foreach (array_merge(
            $cfg > 0 ? $this->rows($sql('catalogo_configurador_grupos', 'id_configurador = ' . $cfg)) : [],
            $this->rows($sql('catalogo_articulo_opcional_grupo', 'referencia = ' . $this->str($referencia)))
        ) as $g) {
            if (isset($estan[(int) $g['id']])) {
                continue;
            }
            $estan[(int) $g['id']] = $vacios = true;
            $orden = self::entero($g['orden_aqui']);
            $sitio = count($elementos);
            foreach ($orden === null ? [] : $elementos as $i => [$otro]) {
                if ($otro === null || $otro > $orden) {
                    $sitio = $i;
                    break;
                }
            }
            array_splice($elementos, $sitio, 0, [[$orden, ['tipo' => 'grupo', 'grupo' => [
                'id' => (int) $g['id'], 'codigo' => (string) $g['codigo'], 'nombre' => (string) $g['nombre'],
                'exclusivo' => (bool) (int) $g['exclusivo'], 'visible' => true, 'orden' => $orden, 'opcionales' => [],
            ]]]]);
        }

        return $vacios ? ['elementos' => array_column($elementos, 1)] + $evaluado : $evaluado;
    }

    /**
     * Por qué no se puede borrar un grupo; '' si se puede: no tiene opcionales,
     * ni reglas, ni equivale a nada de un sistema externo.
     */
    public function motivo_no_borrar_grupo(int $id): string
    {
        $g = $this->rows('SELECT codigo, codigo_externo FROM catalogo_opcional_grupos WHERE id = ' . $id)[0] ?? null;
        if ($g === null) {
            return 'El grupo ya no existe';
        }
        if ($this->rows('SELECT id FROM catalogo_opcional_grupo_rel WHERE id_grupo = ' . $id) !== []) {
            return 'El grupo tiene opcionales';
        }
        if (trim((string) $g['codigo_externo']) !== '') {
            return 'El grupo tiene código externo (' . $g['codigo_externo'] . ')';
        }
        foreach (['catalogo_flujo_acciones', 'catalogo_flujo_condiciones'] as $tabla) {
            if ($this->rows('SELECT id_flujo FROM ' . $tabla . " WHERE sujeto_tipo = 'grupo' AND sujeto_codigo = " . $this->str((string) $g['codigo'])) !== []) {
                return 'Hay reglas que usan el grupo';
            }
        }

        return '';
    }

    /**
     * Lee la lista enviada: `[{"g": 12, "o": [[5, 12], [7, 0]]}, {"g": 0, "o": [[9, 12]]}]`,
     * cada opcional con el grupo en el que estaba (0 = suelto). Null si no es válida.
     *
     * @return ?list<array{g: int, o: list<array{0: int, 1: int}>}>
     */
    public static function leer(string $json): ?array
    {
        $datos = json_decode($json, true);
        if (!is_array($datos) || $datos === []) {
            return null;
        }
        $lista = [];
        foreach ($datos as $b) {
            if (!is_array($b) || !is_int($b['g'] ?? null) || $b['g'] < 0 || !is_array($b['o'] ?? null) || ($b['g'] === 0 && count($b['o']) !== 1)) {
                return null;
            }
            $opcionales = [];
            foreach ($b['o'] as $par) {
                if (!is_array($par) || !is_int($par[0] ?? null) || !is_int($par[1] ?? null) || $par[0] <= 0 || $par[1] < 0) {
                    return null;
                }
                $opcionales[] = [$par[0], $par[1]];
            }
            $lista[] = ['g' => $b['g'], 'o' => $opcionales];
        }

        return $lista;
    }

    /**
     * Qué cambia entre lo que hay y lo enviado. Lo enviado debe tener los mismos
     * grupos y opcionales que hay ahora: si no, alguien lo cambió entretanto.
     *
     * @param list<array<string, mixed>> $bloques lo que hay (bloques())
     * @param list<array{g: int, o: list<array{0: int, 1: int}>}> $enviado
     * @return array{error: string, mueve: list<array{id: int, de: int, a: int}>, miembros: array<int, list<int>>, arriba: bool}
     */
    public static function plan(array $bloques, array $enviado): array
    {
        $plan = ['error' => '', 'mueve' => [], 'miembros' => [], 'arriba' => false];
        $antes = ['grupos' => [], 'pares' => [], 'arriba' => [], 'nombres' => []];
        $miembrosAntes = [];
        foreach ($bloques as $b) {
            $g = (int) ($b['grupo']['id'] ?? 0);
            $ids = array_column($b['opcionales'], 'id');
            if ($g > 0) {
                $antes['grupos'][] = $g;
                $miembrosAntes[$g] = $ids;
            }
            $antes['arriba'][] = $g > 0 ? 'g' . $g : 's' . $ids[0];
            foreach ($b['opcionales'] as $o) {
                $antes['pares'][] = $o['id'] . ':' . $g;
                $antes['nombres'][$o['id']] = $o['nombre'];
            }
        }

        $grupos = [];
        $pares = [];
        $arriba = [];
        $veces = [];
        foreach ($enviado as $b) {
            if ($b['g'] > 0) {
                $grupos[] = $b['g'];
                $plan['miembros'][$b['g']] = array_column($b['o'], 0);
            }
            $arriba[] = $b['g'] > 0 ? 'g' . $b['g'] : 's' . $b['o'][0][0];
            foreach ($b['o'] as [$id, $de]) {
                $pares[] = $id . ':' . $de;
                $veces[$id] = ($veces[$id] ?? 0) + 1;
                if ($de !== $b['g']) {
                    $plan['mueve'][] = ['id' => $id, 'de' => $de, 'a' => $b['g']];
                }
            }
        }
        if (self::ordenado($grupos) !== self::ordenado($antes['grupos']) || self::ordenado($pares) !== self::ordenado($antes['pares'])) {
            return ['error' => self::CAMBIADO,
                'mueve' => [], 'miembros' => [], 'arriba' => false];
        }
        foreach ($plan['mueve'] as $m) {
            if ($veces[$m['id']] > 1) {
                $plan['error'] = '«' . $antes['nombres'][$m['id']] . '» está en más de un grupo de este producto: quítalo de uno antes de moverlo.';

                return $plan;
            }
        }
        $plan['miembros'] = array_filter($plan['miembros'],
            static fn (array $ids, int $g): bool => $ids !== $miembrosAntes[$g], ARRAY_FILTER_USE_BOTH);
        $plan['arriba'] = $arriba !== $antes['arriba'];

        return $plan;
    }

    /**
     * Guarda el orden y los cambios de grupo, todo o nada.
     *
     * @param ?array<string, mixed> $evaluado resultado de ConfiguradorService::evaluar
     * @param string $ajustes lo demás que se cambia en el modal, como lo lee ajustes()
     * @param ?callable(): ?array<string, mixed> $evaluar vuelve a evaluar el artículo con lo ya escrito; hace falta para ocultar o mostrar
     * @return array{error: string, confirmar: list<string>, cambios: bool, compartido: bool} con `confirmar`, no se ha guardado nada;
     *   `compartido`: lo cambiado puede verse en otros artículos
     */
    public function guardar(string $referencia, ?array $evaluado, string $json, bool $confirmado, string $ajustes = '', ?callable $evaluar = null): array
    {
        $resultado = ['error' => '', 'confirmar' => [], 'cambios' => false, 'compartido' => false];
        $enviado = self::leer($json);
        if ($enviado === null) {
            return ['error' => 'No se ha recibido un orden válido.'] + $resultado;
        }
        $bloques = self::bloques($evaluado);
        $plan = self::plan($bloques, $enviado);
        if ($plan['error'] !== '') {
            return ['error' => $plan['error']] + $resultado;
        }
        $ajuste = self::ajustes($bloques, $ajustes);
        if ($ajuste === null || ($ajuste['visibles'] !== [] && $evaluar === null)) {
            return ['error' => self::CAMBIADO] + $resultado;
        }
        // Las unidades de un opcional dependen de dónde queda: suelto (s) o en un grupo (o).
        $colocados = [];
        foreach ($enviado as $b) {
            foreach ($b['o'] as [$id]) {
                $colocados[($b['g'] > 0 ? 'o' : 's') . $id] = true;
            }
        }
        foreach (array_keys($ajuste['rangos']) as $clave) {
            if ($clave[0] !== 'g' && !isset($colocados[$clave])) {
                return ['error' => self::CAMBIADO] + $resultado;
            }
        }
        if ($ajuste['referencias'] !== []) {
            $ahora = $this->referencias(array_keys($ajuste['referencias']));
            $ajuste['referencias'] = array_filter($ajuste['referencias'],
                static fn (string $nueva, int $id): bool => trim($nueva) !== trim($ahora[$id] ?? ''), ARRAY_FILTER_USE_BOTH);
        }
        $compartido = $plan['mueve'] !== [] || $plan['miembros'] !== [] || $plan['arriba'] || $ajuste['exclusivos'] !== [] || $ajuste['referencias'] !== [];
        if (!$compartido && $ajuste['visibles'] === [] && $ajuste['rangos'] === []) {
            return $resultado;
        }

        $cfg = $this->configurador_activo($referencia);
        $gruposCfg = $cfg > 0 ? $this->ids('SELECT id_grupo AS v FROM catalogo_configurador_grupos WHERE id_configurador = ' . $cfg) : [];
        $rangosCfg = $ajuste['rangos'] === [] ? [] : $this->rangos_del_configurador($referencia, $bloques, $plan['mueve'], $ajuste['rangos'], $cfg, $gruposCfg);
        $compartido = $compartido || $rangosCfg !== [] || preg_grep('/^o/', array_keys($ajuste['rangos'])) !== [];
        if (!$confirmado) {
            $avisos = [];
            $nombres = [];
            foreach ($bloques as $b) {
                $nombres += array_column($b['opcionales'], 'nombre', 'id');
            }
            foreach ($plan['mueve'] as $m) {
                array_push($avisos, ...$this->avisos($referencia, $m, $nombres[$m['id']], $cfg, $gruposCfg));
            }
            foreach ($ajuste['exclusivos'] as $grupo => $exclusivo) {
                $refs = array_values(array_diff($this->articulos([$grupo], [], []), [$referencia]));
                if ($refs !== []) {
                    $nombre = array_column(array_filter(array_column($bloques, 'grupo')), 'nombre', 'id')[$grupo];
                    $avisos[] = '«' . $nombre . '» pasará a «' . ($exclusivo ? 'elige uno' : 'varios') . '» también en '
                        . (count($refs) === 1 ? 'el producto ' . $refs[0] : count($refs) . ' productos') . $this->de_configuradores($refs) . '.';
                }
            }
            foreach (array_keys($ajuste['rangos']) as $clave) {
                $refs = $clave[0] === 'o' ? array_values(array_diff($this->articulos_del_opcional((int) substr($clave, 1)), [$referencia])) : [];
                if ($refs !== []) {
                    $avisos[] = '«' . self::nombres($bloques)[$clave] . '» cambiará sus unidades también en '
                        . (count($refs) === 1 ? 'el producto ' . $refs[0] : count($refs) . ' productos') . $this->de_configuradores($refs) . '.';
                }
            }
            $refs = $rangosCfg === [] ? [] : array_values(array_diff($this->articulos([], [$cfg], []), [$referencia]));
            foreach ($refs === [] ? [] : $rangosCfg as $clave) {
                $avisos[] = '«' . self::nombres($bloques)[$clave] . '» cambiará sus unidades o si es obligatorio también en '
                    . (count($refs) === 1 ? 'el producto ' . $refs[0] : count($refs) . ' productos') . $this->de_configuradores($refs) . '.';
            }
            if ($avisos !== []) {
                return ['confirmar' => $avisos] + $resultado;
            }
        }

        if (!$this->db->begin_transaction()) {
            return ['error' => 'No se pudo guardar el orden. No se ha cambiado nada.'] + $resultado;
        }
        try {
            foreach ($plan['mueve'] as $m) {
                $this->mover($referencia, $m, $cfg, $gruposCfg);
            }
            foreach ($plan['miembros'] as $grupo => $ids) {
                foreach ($ids as $i => $id) {
                    $this->exec('UPDATE catalogo_opcional_grupo_rel SET orden = ' . (($i + 1) * self::PASO)
                        . ' WHERE id_grupo = ' . $grupo . ' AND id_opcional = ' . $id);
                }
            }
            if ($plan['arriba']) {
                $this->ordenar_arriba($referencia, $enviado, $cfg, $gruposCfg);
            }
            foreach ($ajuste['exclusivos'] as $grupo => $exclusivo) {
                $this->exec('UPDATE catalogo_opcional_grupos SET exclusivo = ' . ($exclusivo ? 'TRUE' : 'FALSE') . ' WHERE id = ' . $grupo);
            }
            if ($ajuste['rangos'] !== []) {
                $this->poner_rangos($referencia, $bloques, $ajuste['rangos'], $cfg);
            }
            foreach ($ajuste['referencias'] as $id => $nueva) {
                $this->escribir_referencia($id, $nueva);
            }
            if ($ajuste['visibles'] !== []) {
                $this->poner_visibles($referencia, $bloques, $ajuste['visibles'], $evaluar);
            }
            if (!$this->db->commit()) {
                throw new \RuntimeException('No se pudo guardar el orden.');
            }
        } catch (\Throwable $e) {
            $this->db->rollback();
            if (!$e instanceof \RuntimeException) {
                error_log('[catalogo_core] ordenar opcionales: ' . $e->getMessage());
            }

            return ['error' => $e instanceof \RuntimeException ? $e->getMessage() : 'No se pudo guardar el orden. No se ha cambiado nada.'] + $resultado;
        }

        return ['cambios' => true, 'compartido' => $compartido] + $resultado;
    }

    /**
     * Lee `{"visibles": {"12": false}, "exclusivos": {"10": true}, "referencias": {"12": "R-2"},
     * "rangos": {"g10": {"min": 1, "max": null, "obligatorio": true}, "s12": …}}`:
     * opcionales que se muestran u ocultan en el artículo, grupos que pasan a «elige uno» o a
     * «varios», opcionales que cambian de referencia y unidades y obligatorio de grupos (g) y sueltos (s);
     * de un opcional dentro de un grupo (o), solo las unidades.
     * Solo devuelve lo que cambia; null si no es válido o ya no está en el artículo.
     *
     * @param list<array<string, mixed>> $bloques
     * @return ?array{visibles: array<int, bool>, exclusivos: array<int, bool>, referencias: array<int, string>, rangos: array<string, array{min: ?int, max: ?int, obligatorio: bool}>}
     */
    public static function ajustes(array $bloques, string $json): ?array
    {
        $cambios = ['visibles' => [], 'exclusivos' => [], 'referencias' => [], 'rangos' => []];
        if ($json === '') {
            return $cambios;
        }
        $hay = ['visibles' => [], 'exclusivos' => []];
        foreach ($bloques as $b) {
            if ($b['grupo'] !== null) {
                $hay['exclusivos'][$b['grupo']['id']] = $b['grupo']['exclusivo'];
            }
            foreach ($b['opcionales'] as $o) {
                // Puede estar en dos grupos: se ve si se ve en alguno.
                $hay['visibles'][$o['id']] = $o['visible'] || ($hay['visibles'][$o['id']] ?? false);
            }
        }
        $datos = json_decode($json, true);
        if (!is_array($datos)) {
            return null;
        }
        foreach ($hay as $que => $actual) {
            if (!is_array($datos[$que] ?? [])) {
                return null;
            }
            foreach ($datos[$que] ?? [] as $id => $valor) {
                if (!isset($actual[$id]) || !is_bool($valor)) {
                    return null;
                }
                if ($actual[$id] !== $valor) {
                    $cambios[$que][(int) $id] = $valor;
                }
            }
        }
        if (!is_array($datos['referencias'] ?? [])) {
            return null;
        }
        foreach ($datos['referencias'] ?? [] as $id => $valor) {
            if (!isset($hay['visibles'][$id]) || !is_string($valor)) {
                return null;
            }
            $cambios['referencias'][(int) $id] = $valor;
        }
        if (!is_array($datos['rangos'] ?? [])) {
            return null;
        }
        $unidades = static fn (mixed $v): bool => $v === null || (is_int($v) && $v >= 0 && $v <= 9999);
        foreach ($datos['rangos'] ?? [] as $clave => $r) {
            if (!isset(self::nombres($bloques)[$clave]) || !is_array($r) || !$unidades($r['min'] ?? null) || !$unidades($r['max'] ?? null)
                || !is_bool($r['obligatorio'] ?? null)) {
                return null;
            }
            $cambios['rangos'][(string) $clave] = ['min' => $r['min'] ?? null, 'max' => $r['max'] ?? null, 'obligatorio' => $r['obligatorio']];
        }

        return $cambios;
    }

    /**
     * Nombres por clave: `g<id>` los grupos; los opcionales, `s<id>` como sueltos y `o<id>` dentro de un grupo.
     *
     * @param list<array<string, mixed>> $bloques
     * @return array<string, string>
     */
    private static function nombres(array $bloques): array
    {
        $nombres = [];
        foreach ($bloques as $b) {
            if ($b['grupo'] !== null) {
                $nombres['g' . $b['grupo']['id']] = $b['grupo']['nombre'];
            }
            foreach ($b['opcionales'] as $o) {
                $nombres['s' . $o['id']] = $nombres['o' . $o['id']] = $o['nombre'];
            }
        }

        return $nombres;
    }

    /**
     * Unidades y «obligatorio» de cada grupo (`g<id>`) y opcional como suelto
     * (`s<id>`), en el nivel donde se editan: la asignación directa del artículo
     * si la tiene, y si no la de su configurador. `hereda_*` es lo que vale un
     * campo vacío (CFG-23); `nivel` es '' si hoy no está asignado así. Dentro de un
     * grupo (`o<id>`) las unidades son las del propio opcional, en todos los productos.
     *
     * @param list<array<string, mixed>> $bloques
     * @return array<string, array{nivel: string, min: ?int, max: ?int, obligatorio: bool, hereda_min: ?int, hereda_max: ?int}>
     */
    public function rangos(string $referencia, array $bloques): array
    {
        $cfg = $this->configurador_activo($referencia);
        $ids = ['g' => [], 's' => [], 'o' => []];
        foreach (array_keys(self::nombres($bloques)) as $clave) {
            $ids[$clave[0]][] = (int) substr($clave, 1);
        }
        $rangos = [];
        foreach ([
            'g' => ['id_grupo', 'catalogo_opcional_grupos', 'catalogo_configurador_grupos', 'catalogo_articulo_opcional_grupo'],
            's' => ['id_opcional', 'catalogo_opcionales', 'catalogo_configurador_opcionales', 'catalogo_articulo_opcional'],
        ] as $tipo => [$campo, $tBase, $tCfg, $tArt]) {
            if ($ids[$tipo] === []) {
                continue;
            }
            $en = ' IN (' . implode(',', $ids[$tipo]) . ')';
            $leer = fn (string $campo, string $tabla, string $mas, string $donde): array => array_column(
                $this->rows('SELECT ' . $campo . ' AS v, cantidad_min, cantidad_max' . $mas . ' FROM ' . $tabla . ' WHERE ' . $campo . $en . $donde), null, 'v');
            $base = $leer('id', $tBase, '', '');
            $deCfg = $cfg > 0 ? $leer($campo, $tCfg, ', obligatorio', ' AND id_configurador = ' . $cfg) : [];
            $deArt = $leer($campo, $tArt, ', obligatorio', ' AND referencia = ' . $this->str($referencia));
            foreach ($ids[$tipo] as $id) {
                $propio = $deArt[$id] ?? $deCfg[$id] ?? null;
                $hereda = isset($deArt[$id]) ? [$deCfg[$id] ?? [], $base[$id] ?? []] : [$base[$id] ?? []];
                $rangos[$tipo . $id] = [
                    'nivel' => isset($deArt[$id]) ? 'articulo' : (isset($deCfg[$id]) ? 'configurador' : ''),
                    'min' => self::entero($propio['cantidad_min'] ?? null),
                    'max' => self::entero($propio['cantidad_max'] ?? null),
                    'obligatorio' => (bool) (int) ($propio['obligatorio'] ?? 0),
                    'hereda_min' => self::primero(array_column($hereda, 'cantidad_min')),
                    // El máximo directo de un suelto no se hereda: siempre tiene valor, y sin indicarlo es 1.
                    'hereda_max' => $tipo === 's' && isset($deArt[$id]) ? 1 : self::primero(array_column($hereda, 'cantidad_max')),
                ];
                if ($tipo === 's') {
                    $min = self::entero($base[$id]['cantidad_min'] ?? null) ?? 1;
                    $max = self::entero($base[$id]['cantidad_max'] ?? null) ?? 1;
                    $rangos['o' . $id] = ['nivel' => 'opcional', 'min' => $min, 'max' => $max, 'obligatorio' => false, 'hereda_min' => $min, 'hereda_max' => $max];
                }
            }
        }

        return $rangos;
    }

    /** Artículos que tienen el opcional, suelto o en un grupo. @return list<string> */
    private function articulos_del_opcional(int $id): array
    {
        return $this->articulos(
            $this->ids('SELECT id_grupo AS v FROM catalogo_opcional_grupo_rel WHERE id_opcional = ' . $id),
            $this->ids('SELECT id_configurador AS v FROM catalogo_configurador_opcionales WHERE id_opcional = ' . $id),
            array_map('strval', array_column($this->rows('SELECT referencia FROM catalogo_articulo_opcional WHERE id_opcional = ' . $id), 'referencia'))
        );
    }

    /** @param array<mixed> $valores */
    private static function primero(array $valores): ?int
    {
        foreach ($valores as $v) {
            if (self::entero($v) !== null) {
                return self::entero($v);
            }
        }

        return null;
    }

    private static function entero(mixed $v): ?int
    {
        return $v === null || $v === '' ? null : (int) $v;
    }

    /**
     * De los cambios de unidades u obligatorio, los que se guardan en el
     * configurador y por tanto llegan a sus demás artículos.
     *
     * @param list<array<string, mixed>> $bloques
     * @param list<array{id: int, de: int, a: int}> $mueve
     * @param array<string, array<string, mixed>> $cambios
     * @param list<int> $gruposCfg
     * @return list<string> claves
     */
    private function rangos_del_configurador(string $referencia, array $bloques, array $mueve, array $cambios, int $cfg, array $gruposCfg): array
    {
        $de = array_column($mueve, 'de', 'id');
        $ahora = $this->rangos($referencia, $bloques);

        // Lo que sale de un grupo del configurador pasa a ser suelto suyo (mover()).
        return array_values(array_filter(array_keys($cambios), static fn (string $clave): bool => $ahora[$clave]['nivel'] === 'configurador'
            || ($ahora[$clave]['nivel'] === '' && $cfg > 0 && in_array($de[(int) substr($clave, 1)] ?? 0, $gruposCfg, true))));
    }

    /**
     * Guarda unidades y obligatorio, después de mover: cada uno en la fila que
     * lo asigna entonces (artículo o configurador).
     *
     * @param list<array<string, mixed>> $bloques
     * @param array<string, array{min: ?int, max: ?int, obligatorio: bool}> $cambios
     */
    private function poner_rangos(string $referencia, array $bloques, array $cambios, int $cfg): void
    {
        $ahora = $this->rangos($referencia, $bloques);
        $nombres = self::nombres($bloques);
        foreach ($cambios as $clave => ['min' => $min, 'max' => $max, 'obligatorio' => $obligatorio]) {
            $grupo = $clave[0] === 'g';
            $nivel = $ahora[$clave]['nivel'];
            if ($nivel === '') {
                throw new \RuntimeException(self::CAMBIADO);
            }
            $tope = $max ?? $ahora[$clave]['hereda_max'] ?? 1;
            $suelo = $min ?? $ahora[$clave]['hereda_min'];
            $mal = match (true) {
                $max !== null && $max < 1 => 'El máximo de «' . $nombres[$clave] . '» debe ser al menos 1',
                !$grupo && $min !== null && $min < 1 => 'El mínimo de «' . $nombres[$clave] . '» debe ser al menos 1, o vacío',
                $suelo !== null && $suelo > $tope => 'El mínimo de «' . $nombres[$clave] . '» (' . $suelo . ($min === null ? ', heredado' : '') . ') no puede ser mayor que su máximo (' . $tope . ')',
                default => '',
            };
            self::sin_error($mal);
            if ($nivel === 'opcional') {
                $this->exec('UPDATE catalogo_opcionales SET cantidad_min = ' . ($min ?? $ahora[$clave]['min']) . ', cantidad_max = ' . $tope
                    . ' WHERE id = ' . (int) substr($clave, 1));
                continue;
            }
            if (!$grupo && $nivel === 'articulo') {
                $max ??= 1;
            }
            $tabla = $nivel === 'articulo'
                ? ($grupo ? 'catalogo_articulo_opcional_grupo' : 'catalogo_articulo_opcional')
                : ($grupo ? 'catalogo_configurador_grupos' : 'catalogo_configurador_opcionales');
            $this->exec('UPDATE ' . $tabla . ' SET cantidad_min = ' . ($min ?? 'NULL') . ', cantidad_max = ' . ($max ?? 'NULL')
                . ', obligatorio = ' . ($obligatorio ? 'TRUE' : 'FALSE')
                . ' WHERE ' . ($nivel === 'articulo' ? 'referencia = ' . $this->str($referencia) : 'id_configurador = ' . $cfg)
                . ' AND ' . ($grupo ? 'id_grupo' : 'id_opcional') . ' = ' . (int) substr($clave, 1));
        }
    }

    /**
     * Referencias (REF-04) de unos opcionales; el `codigo` es interno y no se enseña.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    public function referencias(array $ids): array
    {
        return $ids === [] ? [] : array_map('strval', array_column($this->rows(
            'SELECT id, referencia FROM catalogo_opcionales WHERE id IN (' . implode(',', array_map('intval', $ids)) . ')'), 'referencia', 'id'));
    }

    /**
     * Cambia la referencia del opcional (REF-04), o la quita si llega vacía. Es
     * suya: vale en todos los artículos, y las reglas no se enteran.
     *
     * @throws \RuntimeException con el motivo, sin haber cambiado nada
     */
    public function cambiar_referencia(int $id, string $nueva): void
    {
        if (!$this->db->begin_transaction()) {
            throw new \RuntimeException('No se pudo guardar la referencia. No se ha cambiado nada.');
        }
        try {
            $this->escribir_referencia($id, $nueva);
            if (!$this->db->commit()) {
                throw new \RuntimeException('No se pudo guardar la referencia. No se ha cambiado nada.');
            }
        } catch (\Throwable $e) {
            $this->db->rollback();
            throw $e;
        }
    }

    private function escribir_referencia(int $id, string $nueva): void
    {
        $nueva = ReferenciasMigration::referenciaSinEscapar($nueva);
        if (mb_strlen($nueva) > 18) {
            throw new \RuntimeException('La referencia «' . $nueva . '» no es válida: 18 caracteres como máximo. No se ha cambiado nada.');
        }
        foreach ($nueva === '' ? [] : $this->rows('SELECT id, nombre FROM catalogo_opcionales WHERE referencia = ' . $this->str($nueva)) as $otro) {
            if ((int) $otro['id'] !== $id) {
                throw new \RuntimeException('La referencia «' . $nueva . '» ya es de «' . self::texto($otro['nombre']) . '». No se ha cambiado nada.');
            }
        }
        $this->exec('UPDATE catalogo_opcionales SET referencia = ' . ($nueva === '' ? 'NULL' : $this->str($nueva)) . ' WHERE id = ' . $id);
    }

    /**
     * Oculta o muestra opcionales solo en este artículo, con las reglas de
     * QuitarOpcionalArticulo. No quita asignaciones: lo oculto sigue en la lista
     * y se puede volver a mostrar.
     *
     * @param list<array<string, mixed>> $bloques
     * @param array<int, bool> $visibles
     */
    private function poner_visibles(string $referencia, array $bloques, array $visibles, callable $evaluar): void
    {
        // Las mismas sentencias, dentro de esta transacción; un fallo la deshace entera.
        $db = new class ($this->db) {
            public function __construct(private object $db)
            {
            }

            public function var2str(mixed $valor): string
            {
                return (string) $this->db->var2str($valor);
            }

            public function select(string $sql): mixed
            {
                return $this->db->select($sql);
            }

            public function exec(string $sql): bool
            {
                if (!$this->db->exec($sql, false)) {
                    throw new \RuntimeException('No se pudo ocultar o mostrar el opcional. No se ha cambiado nada.');
                }

                return true;
            }
        };
        $reglas = new QuitarOpcionalArticulo($db);
        $opcionales = [];
        foreach ($bloques as $b) {
            $opcionales += array_column($b['opcionales'], null, 'id');
        }
        $mal = static function (array $visibles) use ($evaluar): array {
            $ahora = [];
            foreach (self::bloques($evaluar()) as $b) {
                foreach ($b['opcionales'] as $o) {
                    $ahora[$o['id']] = $o['visible'] || ($ahora[$o['id']] ?? false);
                }
            }

            return array_filter($visibles, static fn (bool $v, int $id): bool => ($ahora[$id] ?? null) !== $v, ARRAY_FILTER_USE_BOTH);
        };

        // Primero se quita la excepción contraria; si no basta, hace falta regla propia.
        foreach ($visibles as $id => $visible) {
            self::sin_error($visible ? $reglas->mostrar($referencia, $id) : $reglas->no_mostrar($referencia, $id));
        }
        foreach ($mal($visibles) as $id => $visible) {
            $o = $opcionales[$id];
            if (trim($o['codigo']) === '') {
                throw new \RuntimeException('«' . $o['nombre'] . '» no tiene código: no se puede ocultar ni mostrar con una regla.');
            }
            self::sin_error($visible ? $reglas->activar_aqui($referencia, $id) : $reglas->ocultar($referencia, $id, $o['codigo'], $o['nombre']));
        }
        foreach ($mal($visibles) as $id => $visible) {
            throw new \RuntimeException('«' . $opcionales[$id]['nombre'] . '» no se puede ' . ($visible ? 'mostrar' : 'ocultar')
                . ' aquí: lo impide otra regla' . ($visible ? ', que oculta todo su grupo' : '') . '. No se ha cambiado nada.');
        }
    }

    private static function sin_error(string $error): void
    {
        if ($error !== '') {
            throw new \RuntimeException($error . '. No se ha cambiado nada.');
        }
    }

    /**
     * Configuradores y artículos que usan cada grupo, para avisar de los compartidos.
     *
     * @param list<int> $grupos
     * @return array<int, array{configuradores: int, articulos: int}>
     */
    public function usos(array $grupos): array
    {
        $usos = [];
        foreach ($grupos as $g) {
            $usos[$g] = [
                'configuradores' => count($this->ids('SELECT id_configurador AS v FROM catalogo_configurador_grupos WHERE id_grupo = ' . (int) $g)),
                'articulos' => count($this->articulos([$g], [], [])),
            ];
        }

        return $usos;
    }

    /**
     * Lo que el movimiento cambia fuera de este artículo, en frases.
     *
     * @param array{id: int, de: int, a: int} $m
     * @param list<int> $gruposCfg
     * @return list<string>
     */
    private function avisos(string $referencia, array $m, string $nombre, int $cfg, array $gruposCfg): array
    {
        $grupos = $this->ids('SELECT id_grupo AS v FROM catalogo_opcional_grupo_rel WHERE id_opcional = ' . $m['id']);
        $cfgs = $this->ids('SELECT id_configurador AS v FROM catalogo_configurador_opcionales WHERE id_opcional = ' . $m['id']);
        $directos = array_map('strval', array_column($this->rows(
            'SELECT referencia FROM catalogo_articulo_opcional WHERE id_opcional = ' . $m['id']), 'referencia'));
        $antes = $this->articulos($grupos, $cfgs, $directos);

        $grupos = array_diff($grupos, [$m['de']]);
        if ($m['a'] > 0) {
            $grupos[] = $m['a'];
            if (in_array($m['a'], $gruposCfg, true)) {
                $cfgs = array_diff($cfgs, [$cfg]);
            }
        } elseif ($cfg > 0 && in_array($m['de'], $gruposCfg, true)) {
            $cfgs[] = $cfg;
        } else {
            $directos[] = $referencia;
        }
        $despues = $this->articulos(array_values($grupos), array_values($cfgs), $directos);

        $avisos = [];
        foreach ([['dejará de salir en', array_diff($antes, $despues)], ['saldrá también en', array_diff($despues, $antes)]] as [$frase, $refs]) {
            $refs = array_values(array_diff($refs, [$referencia]));
            if ($refs !== []) {
                $avisos[] = '«' . $nombre . '» ' . $frase . ' ' . (count($refs) === 1 ? 'el producto ' . $refs[0] : count($refs) . ' productos')
                    . $this->de_configuradores($refs) . '.';
            }
        }
        if ($m['de'] > 0 && $m['a'] === 0) {
            $codigos = $this->codigos($m['id'], $m['de']);
            if ($codigos !== []) {
                $avisos[] = '«' . $nombre . '» perderá su código externo (' . implode(', ', $codigos) . '), que es del grupo.';
            }
        } elseif ($m['de'] > 0) {
            [$propio, $equivalencias] = $this->codigos_de($m['id'], $m['de']);
            if ($propio !== '' && ($equivalencias !== [] || $this->caracteristica($m['de']) === '')) {
                $avisos[] = '«' . $nombre . '» perderá su código externo (' . $propio . '), que es del grupo.';
            }
        }

        return $avisos;
    }

    /**
     * @param array{id: int, de: int, a: int} $m
     * @param list<int> $gruposCfg
     */
    private function mover(string $referencia, array $m, int $cfg, array $gruposCfg): void
    {
        ['id' => $id, 'de' => $de, 'a' => $a] = $m;
        $pertenencia = ' WHERE id_grupo = ' . $de . ' AND id_opcional = ' . $id;

        if ($de > 0) {
            // Bloquea la pertenencia y comprueba que sigue ahí: otro pudo moverla entretanto.
            $this->exec('UPDATE catalogo_opcional_grupo_rel SET orden = orden' . $pertenencia);
            if ($this->rows('SELECT id FROM catalogo_opcional_grupo_rel' . $pertenencia) === []) {
                throw new \RuntimeException(self::CAMBIADO);
            }
        }
        if ($de > 0 && $a > 0) {
            $this->cambiar_codigos($id, $de, $a);
            $this->exec('UPDATE catalogo_opcional_grupo_rel SET id_grupo = ' . $a . $pertenencia);
        } elseif ($a > 0) {
            $this->exec('INSERT INTO catalogo_opcional_grupo_rel (id_opcional, id_grupo) VALUES (' . $id . ', ' . $a . ')');
        } else {
            $this->exec('DELETE FROM catalogo_opcional_grupo_equivalencias' . $pertenencia);
            $this->exec('DELETE FROM catalogo_opcional_grupo_rel' . $pertenencia);
            // Sigue saliendo suelto en todos los artículos del configurador o, si el grupo era solo del artículo, en él.
            if ($cfg > 0 && in_array($de, $gruposCfg, true)) {
                if ($this->rows('SELECT id FROM catalogo_configurador_opcionales WHERE id_configurador = ' . $cfg . ' AND id_opcional = ' . $id) === []) {
                    $this->exec('INSERT INTO catalogo_configurador_opcionales (id_configurador, id_opcional, obligatorio) VALUES ('
                        . $cfg . ', ' . $id . ', FALSE)');
                }
            } elseif ($this->rows('SELECT id FROM catalogo_articulo_opcional WHERE referencia = ' . $this->str($referencia) . ' AND id_opcional = ' . $id) === []) {
                $this->exec('INSERT INTO catalogo_articulo_opcional (referencia, id_opcional, obligatorio, cantidad_max) VALUES ('
                    . $this->str($referencia) . ', ' . $id . ', FALSE, 1)');
            }
        }
        // En un grupo del configurador deja de ser suelto suyo (OPG-11). La asignación directa del
        // artículo se queda: el grupo la tapa, y vuelve a verse si el opcional sale del grupo.
        if ($a > 0 && $cfg > 0 && in_array($a, $gruposCfg, true)) {
            $this->exec('DELETE FROM catalogo_configurador_opcionales WHERE id_configurador = ' . $cfg . ' AND id_opcional = ' . $id);
        }
    }

    /**
     * El código externo de un miembro es un valor de la característica de SU
     * grupo. En otro grupo se conserva como equivalencia (CFG-27), que dice de
     * qué característica es, y al volver al grupo de origen se restaura.
     */
    private function cambiar_codigos(int $id, int $de, int $a): void
    {
        [$propio, $equivalencias] = $this->codigos_de($id, $de);
        $externo = $this->caracteristica($de);

        $nuevo = null;
        // Solo si era su única equivalencia: con varias, mandan todas juntas.
        if ($propio === '' && count($equivalencias) === 1 && (string) $equivalencias[0]['caracteristica'] === $this->caracteristica($a)
            && $this->rows('SELECT id FROM catalogo_opcional_grupo_rel WHERE id_grupo = ' . $a . ' AND codigo_externo = '
                . $this->str((string) $equivalencias[0]['valor'])) === []) {
            $nuevo = (string) $equivalencias[0]['valor'];
            $this->exec('DELETE FROM catalogo_opcional_grupo_equivalencias WHERE id = ' . (int) $equivalencias[0]['id']);
        } elseif ($propio !== '' && $equivalencias === [] && $externo !== '') {
            $this->exec('INSERT INTO catalogo_opcional_grupo_equivalencias (id_grupo, id_opcional, caracteristica, valor, orden) VALUES ('
                . $de . ', ' . $id . ', ' . $this->str($externo) . ', ' . $this->str($propio) . ', 1)');
        }
        $pertenencia = ' WHERE id_grupo = ' . $de . ' AND id_opcional = ' . $id;
        $this->exec('UPDATE catalogo_opcional_grupo_equivalencias SET id_grupo = ' . $a . $pertenencia);
        $this->exec('UPDATE catalogo_opcional_grupo_rel SET codigo_externo = ' . ($nuevo === null ? 'NULL' : $this->str($nuevo)) . $pertenencia);
    }

    /** Código externo (la característica) de un grupo; '' si no tiene. */
    private function caracteristica(int $grupo): string
    {
        return (string) ($this->rows('SELECT codigo_externo FROM catalogo_opcional_grupos WHERE id = ' . $grupo)[0]['codigo_externo'] ?? '');
    }

    /** @return array{0: string, 1: list<array<string, mixed>>} código propio de una pertenencia y sus equivalencias */
    private function codigos_de(int $id, int $grupo): array
    {
        $donde = ' WHERE id_grupo = ' . $grupo . ' AND id_opcional = ' . $id;

        return [
            (string) ($this->rows('SELECT codigo_externo FROM catalogo_opcional_grupo_rel' . $donde)[0]['codigo_externo'] ?? ''),
            $this->rows('SELECT id, caracteristica, valor FROM catalogo_opcional_grupo_equivalencias' . $donde . ' ORDER BY orden, id'),
        ];
    }

    /** @return list<string> códigos externos y equivalencias de una pertenencia */
    private function codigos(int $id, int $grupo): array
    {
        [$propio, $equivalencias] = $this->codigos_de($id, $grupo);
        $codigos = $propio === '' ? [] : [$propio];
        foreach ($equivalencias as $e) {
            $codigos[] = $e['caracteristica'] . '=' . $e['valor'];
        }

        return $codigos;
    }

    /**
     * Posiciones de grupos y sueltos: en el configurador las suyas y en el
     * artículo las de lo que solo tiene él, con la misma numeración.
     *
     * @param list<array{g: int, o: list<array{0: int, 1: int}>}> $enviado
     * @param list<int> $gruposCfg
     */
    private function ordenar_arriba(string $referencia, array $enviado, int $cfg, array $gruposCfg): void
    {
        $sueltosCfg = $cfg > 0 ? $this->ids('SELECT id_opcional AS v FROM catalogo_configurador_opcionales WHERE id_configurador = ' . $cfg) : [];
        foreach ($enviado as $i => $b) {
            $grupo = $b['g'] > 0;
            $id = $grupo ? $b['g'] : $b['o'][0][0];
            $deCfg = in_array($id, $grupo ? $gruposCfg : $sueltosCfg, true);
            $tabla = match (true) {
                $deCfg => $grupo ? 'catalogo_configurador_grupos' : 'catalogo_configurador_opcionales',
                default => $grupo ? 'catalogo_articulo_opcional_grupo' : 'catalogo_articulo_opcional',
            };
            $this->exec('UPDATE ' . $tabla . ' SET orden = ' . (($i + 1) * self::PASO)
                . ' WHERE ' . ($deCfg ? 'id_configurador = ' . $cfg : 'referencia = ' . $this->str($referencia))
                . ' AND ' . ($grupo ? 'id_grupo' : 'id_opcional') . ' = ' . $id);
        }
    }

    /** Configurador activo del artículo; 0 si no tiene. */
    private function configurador_activo(string $referencia): int
    {
        return $this->ids('SELECT c.id AS v FROM catalogo_configuradores c INNER JOIN catalogo_articulo_configurador ac ON ac.id_configurador = c.id'
            . ' WHERE c.activo = TRUE AND ac.referencia = ' . $this->str($referencia))[0] ?? 0;
    }

    /**
     * Artículos a los que llega un opcional por esos grupos, por ser suelto de
     * esos configuradores o por asignación directa.
     *
     * @param array<int> $grupos
     * @param array<int> $configuradores
     * @param list<string> $directos
     * @return list<string>
     */
    private function articulos(array $grupos, array $configuradores, array $directos): array
    {
        $refs = array_fill_keys($directos, true);
        $porCfg = 'SELECT ac.referencia FROM catalogo_articulo_configurador ac INNER JOIN catalogo_configuradores c ON c.id = ac.id_configurador'
            . ' WHERE c.activo = TRUE AND ac.id_configurador IN (';
        $consultas = [];
        if ($grupos !== []) {
            // Un grupo inactivo no llega a ningún artículo (igual que ConfiguradorLoader).
            $in = 'SELECT id FROM catalogo_opcional_grupos WHERE activo = TRUE AND id IN (' . implode(',', array_map('intval', $grupos)) . ')';
            $consultas[] = 'SELECT referencia FROM catalogo_articulo_opcional_grupo WHERE id_grupo IN (' . $in . ')';
            $consultas[] = $porCfg . 'SELECT id_configurador FROM catalogo_configurador_grupos WHERE id_grupo IN (' . $in . '))';
        }
        if ($configuradores !== []) {
            $consultas[] = $porCfg . implode(',', array_map('intval', $configuradores)) . ')';
        }
        foreach ($consultas as $sql) {
            foreach ($this->rows($sql) as $r) {
                $refs[(string) $r['referencia']] = true;
            }
        }

        return array_map('strval', array_keys($refs));
    }

    /** @param list<string> $refs */
    private function de_configuradores(array $refs): string
    {
        $codigos = [];
        foreach (array_chunk($refs, 500) as $lote) {
            foreach ($this->rows('SELECT DISTINCT c.codigo FROM catalogo_configuradores c INNER JOIN catalogo_articulo_configurador ac'
                . ' ON ac.id_configurador = c.id WHERE ac.referencia IN (' . implode(',', array_map([$this, 'str'], $lote)) . ')') as $r) {
                $codigos[(string) $r['codigo']] = self::texto($r['codigo']);
            }
        }
        if ($codigos === []) {
            return '';
        }
        sort($codigos);
        $resto = count($codigos) - 8;

        return ' (configurador ' . implode(', ', array_slice($codigos, 0, 8)) . ($resto > 0 ? ' y ' . $resto . ' más' : '') . ')';
    }

    /**
     * @param list<int|string> $valores
     * @return list<int|string>
     */
    private static function ordenado(array $valores): array
    {
        sort($valores);

        return $valores;
    }

    private static function texto(mixed $valor): string
    {
        return html_entity_decode((string) $valor, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function str(string $valor): string
    {
        return (string) $this->db->var2str($valor);
    }

    private function exec(string $sql): void
    {
        if (!$this->db->exec($sql . ';', false)) {
            throw new \RuntimeException('No se pudo guardar el orden. No se ha cambiado nada.');
        }
    }

    /** @return list<int> columna `v` */
    private function ids(string $sql): array
    {
        return array_map('intval', array_column($this->rows($sql), 'v'));
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $data = $this->db->select($sql . ';');

        return is_array($data) ? array_values($data) : [];
    }
}
