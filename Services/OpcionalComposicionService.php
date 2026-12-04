<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 Javier Trujillo <mistertekcom@gmail.com>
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

use FSFramework\model\catalogo_articulo_opcional;
use FSFramework\model\catalogo_articulo_opcional_grupo;
use FSFramework\model\catalogo_opcional;
use FSFramework\model\catalogo_opcional_componente;
use FSFramework\model\catalogo_opcional_grupo;
use FSFramework\model\catalogo_opcional_grupo_rel;

require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_precio.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_lista_precio.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_componente.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo_rel.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional_grupo.php';

/**
 * Lotes y alternativas en la ficha del artículo (OCO-05..OCO-07).
 *
 * - Editar: cambia las piezas y cantidades de la composición de un opcional.
 * - Desglosar un lote: en ESTE artículo el lote se sustituye por sus piezas
 *   sueltas, cada una con su cantidad como máximo y a su propio precio.
 * - Convertir una alternativa: en ESTE artículo se sustituye por un grupo
 *   exclusivo con una pieza por valor. El grupo es uno por alternativa
 *   (código ALT<id>), así que los demás artículos que la conviertan lo reutilizan.
 *
 * Las piezas son opcionales con la referencia de la pieza; si no existen se
 * crean (las de un lote sin precio hasta que lo traiga SAP; las de una
 * alternativa con el precio de la alternativa, que es el de una pieza).
 * Nunca se borra el opcional del lote o de la alternativa: otros artículos
 * pueden seguir usándolo.
 */
final class OpcionalComposicionService
{
    /** Prefijo del código del grupo exclusivo de una alternativa. */
    public const PREFIJO_GRUPO = 'ALT';

    /**
     * «705X16=2, 705X17 × 2» o una pieza por línea («705X16 2»). Sin cantidad, 1.
     *
     * @return list<array{referencia: string, cantidad: int}>|string la lista o el error
     */
    public static function leer_piezas(string $texto): array|string
    {
        $piezas = [];
        foreach (preg_split('/[\r\n,;+]+/u', $texto) ?: [] as $trozo) {
            $trozo = trim($trozo);
            if ($trozo === '') {
                continue;
            }
            if (preg_match('/^(\S+?)(?:\s*[=×*]\s*|\s+)(\d+)$/u', $trozo, $m) === 1) {
                $piezas[] = ['referencia' => mb_strtoupper($m[1]), 'cantidad' => (int) $m[2]];
            } elseif (preg_match('/^\S+$/u', $trozo) === 1) {
                $piezas[] = ['referencia' => mb_strtoupper($trozo), 'cantidad' => 1];
            } else {
                return 'No se entiende «' . $trozo . '». Escribe la pieza y la cantidad, p. ej. 705X16=2.';
            }
        }

        return $piezas;
    }

    /** @return string error; vacío si se guardó */
    public function editar(int $idOpcional, string $tipo, string $texto): string
    {
        if (!(new catalogo_opcional())->get($idOpcional)) {
            return 'Opcional no encontrado.';
        }
        $piezas = self::leer_piezas($texto);
        if (is_string($piezas)) {
            return $piezas;
        }
        if ($tipo === catalogo_opcional_componente::ALTERNATIVA) {
            $piezas = array_map(static fn (array $p): array => ['referencia' => $p['referencia'], 'cantidad' => 1], $piezas);
            if (count($piezas) === 1) {
                return 'Una alternativa necesita al menos dos piezas.';
            }
        }
        $error = $piezas === [] ? '' : catalogo_opcional_componente::validar($tipo, $piezas);
        if ($error !== '') {
            return $error;
        }

        return (new catalogo_opcional_componente())->set_para($idOpcional, $tipo, $piezas)
            ? '' : 'No se pudo guardar la composición.';
    }

    /**
     * @return array{0: string, 1: string} mensaje y error
     */
    public function desglosar(string $referencia, int $idOpcional): array
    {
        $rel = new catalogo_articulo_opcional();
        $lote = $this->composicion_asignada($rel, $referencia, $idOpcional, catalogo_opcional_componente::LOTE);
        if (is_string($lote)) {
            return ['', $lote];
        }
        [$opcional, $piezas] = $lote;

        $sinPrecio = [];
        foreach ($piezas as $p) {
            $pieza = $this->pieza($p['referencia'], (string) $opcional->nombre, null, '');
            if ($pieza === null) {
                return ['', 'No se pudo crear la pieza ' . $p['referencia'] . '.'];
            }
            if (!$rel->add($referencia, (int) $pieza->id, false, $p['cantidad'])) {
                return ['', 'No se pudo asignar la pieza ' . $p['referencia'] . '.'];
            }
            if ((float) $pieza->precio_en_lista() <= 0.0) {
                $sinPrecio[] = $p['referencia'];
            }
        }
        $rel->remove($referencia, $idOpcional);

        return [
            'Lote desglosado en ' . count($piezas) . ' pieza(s).'
                . ($sinPrecio === [] ? '' : ' Sin precio todavía: ' . implode(', ', $sinPrecio) . '.'),
            '',
        ];
    }

    /**
     * @return array{0: string, 1: string} mensaje y error
     */
    public function convertir_en_grupo(string $referencia, int $idOpcional, string $codlista): array
    {
        $rel = new catalogo_articulo_opcional();
        $alt = $this->composicion_asignada($rel, $referencia, $idOpcional, catalogo_opcional_componente::ALTERNATIVA);
        if (is_string($alt)) {
            return ['', $alt];
        }
        [$opcional, $piezas] = $alt;

        $grupoModel = new catalogo_opcional_grupo();
        $grupo = $grupoModel->get_by_codigo(self::PREFIJO_GRUPO . $idOpcional);
        if (!$grupo) {
            $grupo = new catalogo_opcional_grupo();
            $grupo->codigo = self::PREFIJO_GRUPO . $idOpcional;
            $grupo->nombre = self::nombre_base((string) $opcional->nombre);
            $grupo->exclusivo = true;
            $grupo->activo = true;
            if (!$grupo->save()) {
                return ['', implode(', ', $grupo->get_errors()) ?: 'No se pudo crear el grupo.'];
            }
        }

        $precio = (float) $opcional->precio_en_lista($codlista);
        $miembros = new catalogo_opcional_grupo_rel();
        foreach ($piezas as $p) {
            $pieza = $this->pieza($p['referencia'], (string) $opcional->nombre, $precio, $codlista);
            if ($pieza === null) {
                return ['', 'No se pudo crear la pieza ' . $p['referencia'] . '.'];
            }
            if (!$miembros->exists_relation((int) $pieza->id, (int) $grupo->id) && !$miembros->add((int) $pieza->id, (int) $grupo->id)) {
                return ['', 'No se pudo añadir ' . $p['referencia'] . ' al grupo.'];
            }
        }

        $obligatorio = false;
        foreach ($rel->get_opcionales_sueltos_from_articulo($referencia) as $directo) {
            if ((int) $directo->id === $idOpcional) {
                $obligatorio = (bool) ($directo->obligatorio_en_articulo ?? false);
            }
        }
        $asignacion = new catalogo_articulo_opcional_grupo();
        // Si ya lo tenía (reimportación), se respeta su «obligatorio».
        if (!$asignacion->exists_relation($referencia, (int) $grupo->id) && !$asignacion->add($referencia, (int) $grupo->id, $obligatorio)) {
            return ['', 'No se pudo asignar el grupo al artículo.'];
        }
        $rel->remove($referencia, $idOpcional);

        return ['Convertido en el grupo exclusivo «' . $grupo->nombre . '» (' . $grupo->codigo . ').', ''];
    }

    /**
     * Crea los opcionales de las piezas que aún no existen, sin asignarlos a
     * ningún artículo (OCO-08, importación de la tarifa).
     *
     * @return list<string> referencias de las piezas creadas
     */
    public function asegurar_piezas(int $idOpcional): array
    {
        $opcional = (new catalogo_opcional())->get($idOpcional);
        $comp = (new catalogo_opcional_componente())->de_opcional($idOpcional);
        if (!$opcional || $comp === null) {
            return [];
        }
        $creadas = [];
        foreach ($comp['componentes'] as $p) {
            if ((new catalogo_opcional())->get_by_referencia($p['referencia'])) {
                continue;
            }
            if ($this->pieza($p['referencia'], (string) $opcional->nombre, null, '') !== null) {
                $creadas[] = $p['referencia'];
            }
        }

        return $creadas;
    }

    /**
     * @return array{0: catalogo_opcional, 1: list<array{referencia: string, cantidad: int}>}|string
     */
    private function composicion_asignada(catalogo_articulo_opcional $rel, string $referencia, int $idOpcional, string $tipo): array|string
    {
        if (!$rel->exists_relation($referencia, $idOpcional)) {
            return 'El opcional no está asignado a este artículo.';
        }
        $opcional = (new catalogo_opcional())->get($idOpcional);
        $comp = (new catalogo_opcional_componente())->de_opcional($idOpcional);
        if (!$opcional || $comp === null || $comp['tipo'] !== $tipo) {
            return $tipo === catalogo_opcional_componente::LOTE ? 'El opcional no es un lote.' : 'El opcional no es una alternativa.';
        }

        return [$opcional, $comp['componentes']];
    }

    /** El opcional de la pieza (por su referencia); se crea si no existe. */
    private function pieza(string $referencia, string $nombreLote, ?float $precio, string $codlista): ?catalogo_opcional
    {
        $model = new catalogo_opcional();
        $pieza = $model->get_by_referencia($referencia);
        if ($pieza) {
            return $pieza;
        }
        $pieza = new catalogo_opcional();
        $pieza->codigo = $model->get_new_codigo();
        $pieza->referencia = $referencia;
        $pieza->nombre = mb_substr(self::nombre_base($nombreLote) . ' (' . $referencia . ')', 0, 100);
        $pieza->precio = (float) ($precio ?? 0.0);
        $pieza->activo = true;
        if (!$pieza->save()) {
            return null;
        }
        if ($precio !== null && $precio > 0.0 && $codlista !== '') {
            $pieza->set_precio_lista($codlista, $precio);
        }

        return $pieza;
    }

    /** «Ruedas (705X16=2; 705X17=2)» → «Ruedas». */
    public static function nombre_base(string $nombre): string
    {
        $base = trim((string) preg_replace('/\s*\([^()]*\)\s*$/u', '', $nombre));

        return $base !== '' ? $base : trim($nombre);
    }
}
