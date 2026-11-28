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

use FSFramework\model\catalogo_configurador;

/**
 * Asignación de configuradores a artículos (configurador-opcionales
 * CFG-15/16). Siempre explícita: la asignación por familia es una acción
 * puntual sobre sus artículos actuales, nunca herencia. En bloque nunca pisa
 * otro configurador; desde la ficha (`fijar`) sí lo sustituye.
 */
class ConfiguradorAsignacionService
{
    /**
     * @param list<string> $referencias
     * @return array{0:string, 1:array{asignados:int, ya:int, saltados:int, no_encontrados:int}}
     */
    public function asignar(int $idConfigurador, array $referencias): array
    {
        $cuenta = ['asignados' => 0, 'ya' => 0, 'saltados' => 0, 'no_encontrados' => 0];
        $modelo = $this->configurador_model();
        if (!$modelo->get($idConfigurador)) {
            return ['Configurador no encontrado.', $cuenta];
        }

        $refs = array_values(array_unique(array_filter(array_map('trim', array_map('strval', $referencias)), static fn ($r) => $r !== '')));
        $existentes = array_flip($this->articulos_existentes($refs));
        $actuales = $modelo->ids_de_articulos($refs);
        $fallos = 0;
        foreach ($refs as $ref) {
            if (!isset($existentes[$ref])) {
                $cuenta['no_encontrados']++;
            } elseif (($actuales[$ref] ?? 0) === $idConfigurador) {
                $cuenta['ya']++;
            } elseif (isset($actuales[$ref])) {
                $cuenta['saltados']++;
            } elseif ($modelo->set_de_articulo($ref, $idConfigurador)) {
                $cuenta['asignados']++;
            } else {
                $fallos++;
            }
        }

        return [$fallos > 0 ? 'No se pudo asignar en ' . $fallos . ' artículo(s).' : '', $cuenta];
    }

    /**
     * Asigna a los artículos que la familia tiene AHORA; los que entren después no lo reciben.
     *
     * @return array{0:string, 1:array{asignados:int, ya:int, saltados:int, no_encontrados:int}}
     */
    public function asignar_familia(int $idConfigurador, string $codfamilia): array
    {
        $codfamilia = trim($codfamilia);
        if ($codfamilia === '') {
            return ['Elige una familia.', ['asignados' => 0, 'ya' => 0, 'saltados' => 0, 'no_encontrados' => 0]];
        }

        return $this->asignar($idConfigurador, $this->referencias_familia($codfamilia));
    }

    /** Desde la ficha: fija (sustituyendo) o quita con null el configurador del artículo. */
    public function fijar(string $referencia, ?int $idConfigurador): string
    {
        $modelo = $this->configurador_model();
        if ($idConfigurador !== null && !$modelo->get($idConfigurador)) {
            return 'Configurador no encontrado.';
        }

        return $modelo->set_de_articulo($referencia, $idConfigurador) ? '' : 'No se pudo guardar el configurador del artículo.';
    }

    public function quitar(int $idConfigurador, string $referencia): string
    {
        $modelo = $this->configurador_model();
        if (($modelo->ids_de_articulos([$referencia])[$referencia] ?? 0) !== $idConfigurador) {
            return 'Ese artículo no usa este configurador.';
        }

        return $modelo->set_de_articulo($referencia, null) ? '' : 'No se pudo quitar el configurador.';
    }

    /** Texto para el usuario a partir del recuento. */
    public static function resumen(array $cuenta): string
    {
        $partes = [$cuenta['asignados'] . ' asignado(s)'];
        if ($cuenta['ya'] > 0) {
            $partes[] = $cuenta['ya'] . ' ya lo tenían';
        }
        if ($cuenta['saltados'] > 0) {
            $partes[] = $cuenta['saltados'] . ' saltado(s) porque ya usan otro configurador';
        }
        if ($cuenta['no_encontrados'] > 0) {
            $partes[] = $cuenta['no_encontrados'] . ' referencia(s) no encontrada(s)';
        }

        return implode(', ', $partes) . '.';
    }

    // ---- costuras (los tests las sustituyen) ----

    protected function configurador_model(): catalogo_configurador
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';

        return new catalogo_configurador();
    }

    /**
     * @param list<string> $referencias
     * @return list<string>
     */
    protected function articulos_existentes(array $referencias): array
    {
        if ($referencias === []) {
            return [];
        }
        $db = new \fs_db2();
        $data = $db->select('SELECT referencia FROM articulos WHERE referencia IN ('
            . implode(',', array_map([$db, 'var2str'], $referencias)) . ');');

        return array_map(static fn (array $r): string => (string) $r['referencia'], is_array($data) ? $data : []);
    }

    /** @return list<string> */
    protected function referencias_familia(string $codfamilia): array
    {
        $db = new \fs_db2();
        $data = $db->select('SELECT referencia FROM articulos WHERE codfamilia = ' . $db->var2str($codfamilia) . ' ORDER BY referencia ASC;');

        return array_map(static fn (array $r): string => (string) $r['referencia'], is_array($data) ? $data : []);
    }
}
