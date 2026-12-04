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

use FSFramework\model\catalogo_opcional_grupo;
use FSFramework\model\catalogo_opcional_grupo_equivalencia;

require_once __DIR__ . '/../model/core/catalogo_opcional_grupo_equivalencia.php';

/**
 * Planificador puro del import de un paquete de configurador (CFG-29): compara
 * el paquete (ConfiguradorPaqueteReader) con el estado actual
 * (ConfiguradorPaqueteEstado) y devuelve qué hay que crear o añadir, sin tocar
 * nada. Lo que ya existe nunca se cambia: sus diferencias van al log. Solo se
 * rellenan los campos vacíos de un valor (código externo, equivalencias).
 *
 * Los códigos se comparan sin distinguir mayúsculas. Una fila puede nombrar un
 * configurador o grupo por su código o por su código externo.
 *
 * Resultado: ['acciones' => list, 'log' => list, 'resumen' => array<string,int>].
 */
final class ConfiguradorPaquetePlanner
{
    public const DIFERENCIA = 'No se cambia: revisa cuál es el bueno.';

    /** @var list<array<string, mixed>> */
    private array $acciones = [];
    /** @var list<array<string, mixed>> */
    private array $log = [];
    /** @var array<string, int> */
    private array $resumen = ['creados' => 0, 'anadidos' => 0, 'completados' => 0, 'sin_cambios' => 0,
        'diferencias' => 0, 'rechazados' => 0, 'solo_en_fsframework' => 0];

    /** @var array<string, string> alias (código o código externo, en mayúsculas) => código del configurador */
    private array $cfgAlias = [];
    /** @var array<string, string> alias => código del grupo */
    private array $grupoAlias = [];
    /** @var array<string, true> códigos (mayúsculas) de grupos que el plan crea */
    private array $gruposNuevos = [];
    /** @var array<string, array<string, true>> configurador => grupos que el fichero menciona */
    private array $gruposEnFichero = [];
    /** @var array<string, array<string, true>> grupo => referencias (mayúsculas) del fichero */
    private array $valoresEnFichero = [];
        /** @var array<string, array<string, true>> configurador => artículos del fichero */
    private array $articulosEnFichero = [];

    /** @param array<string, mixed> $estado */
    private function __construct(private array $estado)
    {
    }

    /**
     * @param array<string, list<array<string, mixed>>> $paquete
     * @param array<string, mixed> $estado
     * @return array{acciones: list<array<string, mixed>>, log: list<array<string, mixed>>, resumen: array<string, int>}
     */
    public static function planificar(array $paquete, array $estado): array
    {
        $p = new self($estado + ['configuradores' => [], 'grupos' => [], 'configurador_grupos' => [], 'opcionales' => [],
            'valores' => [], 'articulos' => [], 'configurador_articulos' => []]);
        $p->indexarEstado();

        foreach ($paquete['configuradores'] ?? [] as $fila) {
            $p->configurador($fila);
        }
        foreach ($paquete['grupos'] ?? [] as $fila) {
            $p->grupo($fila);
        }
        foreach ($paquete['valores'] ?? [] as $fila) {
            $p->valor($fila);
        }
        foreach ($paquete['articulos'] ?? [] as $fila) {
            $p->articulo($fila);
        }
        $p->soloEnFsframework();

        return ['acciones' => $p->acciones, 'log' => $p->log, 'resumen' => $p->resumen];
    }

    private function indexarEstado(): void
    {
        foreach ($this->estado['configuradores'] as $codigo => $c) {
            $this->cfgAlias[self::k((string) $codigo)] = (string) $codigo;
        }
        foreach ($this->estado['configuradores'] as $codigo => $c) {
            $ext = (string) ($c['codigo_externo'] ?? '');
            if ($ext !== '') {
                $this->cfgAlias[self::k($ext)] ??= (string) $codigo;
            }
        }
        foreach ($this->estado['grupos'] as $codigo => $g) {
            $this->grupoAlias[self::k((string) $codigo)] = (string) $codigo;
        }
        foreach ($this->estado['grupos'] as $codigo => $g) {
            $ext = (string) ($g['codigo_externo'] ?? '');
            if ($ext !== '') {
                $this->grupoAlias[self::k($ext)] ??= (string) $codigo;
            }
        }
    }

    // ---- hojas ----

    /** @param array<string, mixed> $f */
    private function configurador(array $f): void
    {
        $codigo = trim((string) ($f['codigo'] ?? ''));
        $ext = trim((string) ($f['codigo_externo'] ?? ''));
        $nombre = trim((string) ($f['nombre'] ?? ''));
        $descripcion = trim((string) ($f['descripcion'] ?? ''));
        $fila = (int) ($f['fila'] ?? 0);

        if ($codigo === '' && $ext === '') {
            $this->rechazar('Configuradores', $fila, $nombre, 'codigo_ausente', 'La fila no tiene código ni código externo.');
            return;
        }
        $existente = $this->resolverConfigurador($codigo !== '' ? $codigo : $ext) ?? ($ext !== '' ? $this->resolverConfigurador($ext) : null);
        if ($existente !== null && isset($this->estado['configuradores'][$existente])) {
            $this->alias($this->cfgAlias, [$codigo, $ext], $existente);
            $c = $this->estado['configuradores'][$existente];
            $antes = $this->resumen['diferencias'];
            $this->diferencia('Configuradores', $fila, $existente, 'código', (string) $c['codigo'], $codigo, true);
            $this->diferencia('Configuradores', $fila, $existente, 'nombre', (string) $c['nombre'], $nombre);
            $this->diferencia('Configuradores', $fila, $existente, 'descripción', (string) ($c['descripcion'] ?? ''), $descripcion);
            $this->diferencia('Configuradores', $fila, $existente, 'código externo', (string) ($c['codigo_externo'] ?? ''), $ext);
            $this->sinCambiosSi($antes);
            return;
        }
        if ($existente !== null) {
            $this->rechazar('Configuradores', $fila, $codigo ?: $ext, 'duplicado_en_fichero', 'El configurador ya aparece en otra fila.');
            return;
        }

        $codigo = $codigo !== '' ? $codigo : $ext;
        $error = self::validarCodigo($codigo) ?: self::validarNombre($nombre ?: $codigo) ?: catalogo_opcional_grupo::validar_codigo_externo($ext ?: null);
        if ($error !== '') {
            $this->rechazar('Configuradores', $fila, $codigo, 'datos_no_validos', $error);
            return;
        }
        $this->alias($this->cfgAlias, [$codigo, $ext], $codigo);
        $this->accion('crear_configurador', 'Configuradores', $fila, $codigo, [
            'codigo' => $codigo, 'nombre' => $nombre ?: $codigo, 'descripcion' => $descripcion, 'codigo_externo' => $ext,
        ], 'creados');
    }

    /** @param array<string, mixed> $f */
    private function grupo(array $f): void
    {
        $fila = (int) ($f['fila'] ?? 0);
        $codigo = trim((string) ($f['grupo'] ?? ''));
        $ext = trim((string) ($f['codigo_externo'] ?? ''));
        $extCantidad = trim((string) ($f['codigo_externo_cantidad'] ?? ''));
        $nombre = trim((string) ($f['nombre'] ?? ''));
        $min = $f['minimo'] ?? null;
        $max = $f['maximo'] ?? null;

        $cfg = $this->resolverConfigurador(trim((string) ($f['configurador'] ?? '')));
        if ($cfg === null) {
            $this->rechazar('Grupos', $fila, $codigo ?: $ext, 'configurador_inexistente', 'El configurador "' . ($f['configurador'] ?? '') . '" no está en el fichero ni en FSFramework.');
            return;
        }
        if ($codigo === '' && $ext === '') {
            $this->rechazar('Grupos', $fila, $nombre, 'codigo_ausente', 'La fila no tiene código ni código externo.');
            return;
        }

        $grupo = $this->resolverGrupo($codigo !== '' ? $codigo : $ext) ?? ($ext !== '' ? $this->resolverGrupo($ext) : null);
        if ($grupo !== null && isset($this->estado['grupos'][$grupo])) {
            $this->alias($this->grupoAlias, [$codigo, $ext], $grupo);
            $g = $this->estado['grupos'][$grupo];
            $antes = $this->resumen['diferencias'];
            $this->diferencia('Grupos', $fila, $grupo, 'código', (string) $g['codigo'], $codigo, true);
            $this->diferencia('Grupos', $fila, $grupo, 'nombre', (string) $g['nombre'], $nombre);
            if ($f['exclusivo'] ?? null) {
                $this->diferencia('Grupos', $fila, $grupo, 'exclusivo', self::siNo((bool) $g['exclusivo']), self::siNo(true));
            } elseif (($f['exclusivo'] ?? null) === false) {
                $this->diferencia('Grupos', $fila, $grupo, 'exclusivo', self::siNo((bool) $g['exclusivo']), self::siNo(false));
            }
            $this->diferencia('Grupos', $fila, $grupo, 'código externo', (string) ($g['codigo_externo'] ?? ''), $ext);
            $this->diferencia('Grupos', $fila, $grupo, 'código externo cantidad', (string) ($g['codigo_externo_cantidad'] ?? ''), $extCantidad);
            $this->sinCambiosSi($antes);
        } elseif ($grupo === null) {
            $grupo = $codigo !== '' ? $codigo : $ext;
            $error = self::validarCodigo($grupo) ?: self::validarNombre($nombre ?: $grupo)
                ?: catalogo_opcional_grupo::validar_codigo_externo($ext ?: null)
                ?: catalogo_opcional_grupo::validar_codigo_externo($extCantidad ?: null)
                ?: self::validarRango($min, $max);
            if ($error !== '') {
                $this->rechazar('Grupos', $fila, $grupo, 'datos_no_validos', $error);
                return;
            }
            $this->alias($this->grupoAlias, [$codigo, $ext], $grupo);
            $this->gruposNuevos[self::k($grupo)] = true;
            $this->accion('crear_grupo', 'Grupos', $fila, $grupo, [
                'codigo' => $grupo, 'nombre' => $nombre ?: $grupo, 'exclusivo' => ($f['exclusivo'] ?? null) ?? true,
                'cantidad_min' => $min, 'cantidad_max' => $max, 'codigo_externo' => $ext, 'codigo_externo_cantidad' => $extCantidad,
            ], 'creados');
        }
        // Un grupo nuevo que se repite (en otro configurador) no se vuelve a crear: solo se enlaza.

        $this->enlace($fila, $cfg, $grupo, $f);
    }

    /** @param array<string, mixed> $f */
    private function enlace(int $fila, string $cfg, string $grupo, array $f): void
    {
        if (isset($this->gruposEnFichero[$cfg][self::k($grupo)])) {
            $this->rechazar('Grupos', $fila, $cfg . ' · ' . $grupo, 'duplicado_en_fichero', 'El grupo ya está en otra fila de este configurador.');
            return;
        }
        $this->gruposEnFichero[$cfg][self::k($grupo)] = true;

        $actual = $this->estado['configurador_grupos'][$cfg][$grupo] ?? null;
        $elemento = $cfg . ' · ' . $grupo;
        if ($actual === null) {
            $error = self::validarRango($f['minimo'] ?? null, $f['maximo'] ?? null);
            if ($error !== '') {
                $this->rechazar('Grupos', $fila, $elemento, 'datos_no_validos', $error);
                return;
            }
            $this->accion('enlazar_grupo', 'Grupos', $fila, $elemento, [
                'configurador' => $cfg, 'grupo' => $grupo, 'obligatorio' => (bool) ($f['obligatorio'] ?? false),
                'orden' => (int) ($f['orden'] ?? 0), 'cantidad_min' => $f['minimo'] ?? null, 'cantidad_max' => $f['maximo'] ?? null,
            ], 'anadidos');
            return;
        }

        $antes = $this->resumen['diferencias'];
        if (($f['obligatorio'] ?? null) !== null) {
            $this->diferencia('Grupos', $fila, $elemento, 'obligatorio', self::siNo((bool) $actual['obligatorio']), self::siNo((bool) $f['obligatorio']));
        }
        foreach (['orden' => 'orden', 'minimo' => 'cantidad_min', 'maximo' => 'cantidad_max'] as $campo => $columna) {
            if (($f[$campo] ?? null) !== null) {
                $this->diferencia('Grupos', $fila, $elemento, $campo, self::texto($actual[$columna] ?? null), (string) $f[$campo]);
            }
        }
        $this->sinCambiosSi($antes);
    }

    /** @param array<string, mixed> $f */
    private function valor(array $f): void
    {
        $fila = (int) ($f['fila'] ?? 0);
        $referencia = trim((string) ($f['referencia'] ?? ''));
        $ext = trim((string) ($f['codigo_externo'] ?? ''));
        $textoGrupo = trim((string) ($f['grupo'] ?? ''));

        $grupo = $this->resolverGrupo($textoGrupo);
        if ($grupo === null) {
            $this->rechazar('Valores', $fila, $textoGrupo . ' · ' . $referencia, 'grupo_inexistente', 'El grupo "' . $textoGrupo . '" no está en el fichero ni en FSFramework.');
            return;
        }
        $elemento = $grupo . ' · ' . $referencia;
        if ($referencia === '') {
            $this->rechazar('Valores', $fila, $elemento, 'referencia_ausente', 'La fila no tiene referencia de opcional.');
            return;
        }
        $opcional = $this->estado['opcionales'][self::k($referencia)] ?? null;
        if ($opcional === null) {
            $this->rechazar('Valores', $fila, $elemento, 'opcional_inexistente', 'No existe un opcional con esa referencia. Créalo con el Excel de opcionales.');
            return;
        }
        [$pares, $error] = catalogo_opcional_grupo_equivalencia::parsear((string) ($f['equivalencias'] ?? ''));
        if ($error !== '') {
            $this->rechazar('Valores', $fila, $elemento, 'equivalencias_no_validas', $error);
            return;
        }
        $error = catalogo_opcional_grupo::validar_codigo_externo($ext ?: null);
        if ($error !== '') {
            $this->rechazar('Valores', $fila, $elemento, 'datos_no_validos', $error);
            return;
        }
        $kref = self::k($referencia);
        if (isset($this->valoresEnFichero[$grupo][$kref])) {
            $this->rechazar('Valores', $fila, $elemento, 'duplicado_en_fichero', 'El opcional ya está en otra fila de este grupo.');
            return;
        }
        if ($ext !== '' && $this->codigoExternoOcupado($grupo, $ext, $kref)) {
            $this->rechazar('Valores', $fila, $elemento, 'codigo_externo_repetido', 'Otro valor del grupo ya usa el código externo ' . $ext . '.');
            return;
        }
        $this->valoresEnFichero[$grupo][$kref] = true;

        $actual = $this->estado['valores'][$grupo][$kref] ?? null;
        $base = ['grupo' => $grupo, 'id_opcional' => (int) $opcional['id'], 'referencia' => (string) $opcional['referencia']];
        // OPG-11: un opcional suelto en artículos puede agruparse; esos artículos lo siguen viendo suelto.
        if ($actual === null) {
            $this->accion('anadir_valor', 'Valores', $fila, $elemento, $base + ['codigo_externo' => $ext, 'equivalencias' => $pares], 'anadidos');
            return;
        }

        $elemento = $grupo . ' · ' . $actual['referencia'];
        $antes = $this->resumen['diferencias'];
        $nuevoExt = null;
        $nuevasEq = null;
        $actualExt = (string) ($actual['codigo_externo'] ?? '');
        if ($actualExt === '' && $ext !== '') {
            $nuevoExt = $ext;
        } else {
            $this->diferencia('Valores', $fila, (string) $actual['referencia'], 'código externo', $actualExt, $ext);
        }
        $actualEq = catalogo_opcional_grupo_equivalencia::formatear($actual['equivalencias'] ?? []);
        $ficheroEq = catalogo_opcional_grupo_equivalencia::formatear($pares);
        if ($actualEq === '' && $ficheroEq !== '') {
            $nuevasEq = $pares;
        } else {
            $this->diferencia('Valores', $fila, (string) $actual['referencia'], 'equivalencias', $actualEq, $ficheroEq);
        }
        if ($nuevoExt !== null || $nuevasEq !== null) {
            $this->accion('completar_valor', 'Valores', $fila, $elemento, $base + ['codigo_externo' => $nuevoExt, 'equivalencias' => $nuevasEq], 'completados');
            return;
        }
        $this->sinCambiosSi($antes);
    }

    /** @param array<string, mixed> $f */
    private function articulo(array $f): void
    {
        $fila = (int) ($f['fila'] ?? 0);
        $referencia = trim((string) ($f['referencia'] ?? ''));
        $cfg = $this->resolverConfigurador(trim((string) ($f['configurador'] ?? '')));
        if ($cfg === null) {
            $this->rechazar('Articulos', $fila, $referencia, 'configurador_inexistente', 'El configurador "' . ($f['configurador'] ?? '') . '" no está en el fichero ni en FSFramework.');
            return;
        }
        $articulo = $referencia === '' ? null : ($this->estado['articulos'][self::k($referencia)] ?? $this->estado['articulos'][$referencia] ?? null);
        if ($articulo === null) {
            $this->rechazar('Articulos', $fila, $referencia, $referencia === '' ? 'referencia_ausente' : 'articulo_inexistente', 'No existe un artículo con esa referencia.');
            return;
        }
        $ref = (string) $articulo['referencia'];
        foreach ($this->articulosEnFichero as $otro => $refs) {
            if (isset($refs[self::k($ref)])) {
                $this->rechazar('Articulos', $fila, $ref, 'duplicado_en_fichero', $otro === $cfg
                    ? 'El artículo ya está en otra fila.' : 'El artículo ya se asigna en otra fila al configurador ' . $otro . '.');
                return;
            }
        }
        $this->articulosEnFichero[$cfg][self::k($ref)] = true;

        $actual = (string) ($articulo['configurador'] ?? '');
        if ($actual === '') {
            $this->accion('asignar_articulo', 'Articulos', $fila, $ref, ['configurador' => $cfg, 'referencia' => $ref], 'anadidos');
        } elseif (self::k($actual) === self::k($cfg)) {
            $this->resumen['sin_cambios']++;
        } else {
            $this->diferencia('Articulos', $fila, $ref, 'configurador', $actual, $cfg);
        }
    }

    /** Lo que está en FSFramework y no en el fichero, solo donde el fichero trae filas de ese padre. */
    private function soloEnFsframework(): void
    {
        foreach ($this->gruposEnFichero as $cfg => $grupos) {
            foreach (array_keys($this->estado['configurador_grupos'][$cfg] ?? []) as $grupo) {
                if (!isset($grupos[self::k((string) $grupo)])) {
                    $this->entrada('Grupos', null, $cfg . ' · ' . $grupo, 'solo_en_fsframework', 'Está en FSFramework y no en el fichero; no se quita.');
                }
            }
        }
        foreach ($this->valoresEnFichero as $grupo => $refs) {
            foreach ($this->estado['valores'][$grupo] ?? [] as $kref => $v) {
                if (!isset($refs[self::k((string) $kref)])) {
                    $this->entrada('Valores', null, $grupo . ' · ' . $v['referencia'], 'solo_en_fsframework', 'Está en FSFramework y no en el fichero; no se quita.');
                }
            }
        }
        foreach ($this->articulosEnFichero as $cfg => $refs) {
            foreach ($this->estado['configurador_articulos'][$cfg] ?? [] as $ref) {
                if (!isset($refs[self::k((string) $ref)])) {
                    $this->entrada('Articulos', null, $cfg . ' · ' . $ref, 'solo_en_fsframework', 'Está en FSFramework y no en el fichero; no se quita.');
                }
            }
        }
    }

    // ---- ayudas ----

    private function resolverConfigurador(string $texto): ?string
    {
        return $texto === '' ? null : ($this->cfgAlias[self::k($texto)] ?? null);
    }

    private function resolverGrupo(string $texto): ?string
    {
        return $texto === '' ? null : ($this->grupoAlias[self::k($texto)] ?? null);
    }

    /**
     * @param array<string, string> $mapa
     * @param list<string> $claves
     */
    private function alias(array &$mapa, array $claves, string $codigo): void
    {
        foreach ($claves as $clave) {
            if ($clave !== '') {
                $mapa[self::k($clave)] ??= $codigo;
            }
        }
    }

    private function codigoExternoOcupado(string $grupo, string $ext, string $kref): bool
    {
        foreach ($this->estado['valores'][$grupo] ?? [] as $otra => $v) {
            if ($otra !== $kref && self::k((string) ($v['codigo_externo'] ?? '')) === self::k($ext)) {
                return true;
            }
        }
        foreach ($this->acciones as $a) {
            if (in_array($a['tipo'], ['anadir_valor', 'completar_valor'], true) && $a['grupo'] === $grupo
                && self::k((string) $a['referencia']) !== $kref && self::k((string) ($a['codigo_externo'] ?? '')) === self::k($ext)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $datos */
    private function accion(string $tipo, string $hoja, int $fila, string $elemento, array $datos, string $contador): void
    {
        $this->acciones[] = ['tipo' => $tipo, 'hoja' => $hoja, 'fila' => $fila] + $datos;
        $this->resumen[$contador]++;
        $tipoLog = ['creados' => 'creado', 'anadidos' => 'anadido', 'completados' => 'completado'][$contador];
        $this->entrada($hoja, $fila, $elemento, $tipoLog, '');
    }

    /** Anota una diferencia si el fichero trae un valor y no coincide (sin distinguir mayúsculas en los códigos). */
    private function diferencia(string $hoja, int $fila, string $elemento, string $campo, string $enFs, string $enFichero, bool $esCodigo = false): void
    {
        $enFs = html_entity_decode($enFs, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($enFichero === '' || ($esCodigo ? self::k($enFs) === self::k($enFichero) : trim($enFs) === $enFichero)) {
            return;
        }
        $this->log[] = ['hoja' => $hoja, 'fila' => $fila, 'elemento' => $elemento . ' · ' . $campo, 'tipo' => 'diferencia',
            'en_fsframework' => $enFs, 'en_fichero' => $enFichero, 'motivo' => self::DIFERENCIA];
        $this->resumen['diferencias']++;
    }

    private function sinCambiosSi(int $diferenciasAntes): void
    {
        if ($this->resumen['diferencias'] === $diferenciasAntes) {
            $this->resumen['sin_cambios']++;
        }
    }

    private function rechazar(string $hoja, int $fila, string $elemento, string $codigo, string $mensaje): void
    {
        $this->entrada($hoja, $fila, $elemento, 'rechazado', $codigo . ': ' . $mensaje);
        $this->resumen['rechazados']++;
    }

    private function entrada(string $hoja, ?int $fila, string $elemento, string $tipo, string $motivo): void
    {
        $this->log[] = ['hoja' => $hoja, 'fila' => $fila, 'elemento' => $elemento, 'tipo' => $tipo,
            'en_fsframework' => '', 'en_fichero' => '', 'motivo' => $motivo];
        if ($tipo === 'solo_en_fsframework') {
            $this->resumen['solo_en_fsframework']++;
        }
    }

    private static function k(string $codigo): string
    {
        return mb_strtoupper(trim($codigo));
    }

    private static function siNo(bool $v): string
    {
        return $v ? 'Sí' : 'No';
    }

    private static function texto(mixed $v): string
    {
        return $v === null ? '' : (string) $v;
    }

    private static function validarCodigo(string $codigo): string
    {
        return mb_strlen($codigo) < 1 || mb_strlen($codigo) > 20 ? 'El código "' . $codigo . '" debe tener entre 1 y 20 caracteres.' : '';
    }

    private static function validarNombre(string $nombre): string
    {
        return mb_strlen($nombre) > 100 ? 'El nombre no puede superar 100 caracteres.' : '';
    }

    /** Mismas reglas que catalogo_configurador::validar_rango(). */
    private static function validarRango(?int $min, ?int $max): string
    {
        if ($min !== null && $min < 0) {
            return 'El mínimo no puede ser negativo.';
        }
        if ($max !== null && $max < 1) {
            return 'El máximo debe ser al menos 1.';
        }
        if ($min !== null && $max !== null && $min > $max) {
            return 'El mínimo no puede ser mayor que el máximo.';
        }

        return '';
    }
}
