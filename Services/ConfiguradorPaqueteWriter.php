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
use FSFramework\model\catalogo_opcional_grupo;
use FSFramework\model\catalogo_opcional_grupo_equivalencia;
use FSFramework\model\catalogo_opcional_grupo_rel;

/**
 * Aplica las acciones de un plan (ConfiguradorPaquetePlanner) con los modelos
 * de siempre, así sus validaciones siguen mandando. Solo crea y añade: el plan
 * nunca contiene cambios ni borrados. Devuelve una entrada de log por cada
 * acción que falla; una acción cuyo padre no llegó a crearse también falla.
 */
class ConfiguradorPaqueteWriter
{
    /** @var array<string, int> código de configurador (mayúsculas) => id */
    private array $cfgIds = [];
    /** @var array<string, int> código de grupo (mayúsculas) => id */
    private array $grupoIds = [];

    public function __construct()
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';
    }

    /**
     * @param list<array<string, mixed>> $acciones
     * @param array<string, mixed> $estado ConfiguradorPaqueteEstado::cargar()
     * @return list<array<string, mixed>> errores, con la forma de una entrada de log
     */
    public function aplicar(array $acciones, array $estado): array
    {
        foreach ($estado['configuradores'] ?? [] as $codigo => $c) {
            $this->cfgIds[mb_strtoupper((string) $codigo)] = (int) $c['id'];
        }
        foreach ($estado['grupos'] ?? [] as $codigo => $g) {
            $this->grupoIds[mb_strtoupper((string) $codigo)] = (int) $g['id'];
        }

        $errores = [];
        foreach ($acciones as $a) {
            $error = match ($a['tipo']) {
                'crear_configurador' => $this->crearConfigurador($a),
                'crear_grupo' => $this->crearGrupo($a),
                'enlazar_grupo' => $this->enlazarGrupo($a),
                'anadir_valor', 'completar_valor' => $this->valor($a),
                'asignar_articulo' => $this->asignarArticulo($a),
                default => 'Acción desconocida: ' . $a['tipo'],
            };
            if ($error !== '') {
                $errores[] = ['hoja' => (string) $a['hoja'], 'fila' => $a['fila'] ?? null, 'elemento' => self::elemento($a),
                    'tipo' => 'error', 'en_fsframework' => '', 'en_fichero' => '', 'motivo' => $error];
            }
        }

        return $errores;
    }

    /** @param array<string, mixed> $a */
    private function crearConfigurador(array $a): string
    {
        $c = new catalogo_configurador();
        $c->codigo = (string) $a['codigo'];
        $c->nombre = (string) $a['nombre'];
        $c->descripcion = (string) $a['descripcion'] !== '' ? (string) $a['descripcion'] : null;
        $c->codigo_externo = (string) $a['codigo_externo'];
        if (!$c->save()) {
            return 'No se pudo crear el configurador.';
        }
        $this->cfgIds[mb_strtoupper((string) $a['codigo'])] = (int) $c->id;

        return '';
    }

    /** @param array<string, mixed> $a */
    private function crearGrupo(array $a): string
    {
        $g = new catalogo_opcional_grupo();
        $g->codigo = (string) $a['codigo'];
        $g->nombre = (string) $a['nombre'];
        $g->exclusivo = (bool) $a['exclusivo'];
        $g->activo = true;
        $g->orden = 0;
        $g->codigo_externo = (string) $a['codigo_externo'];
        $g->codigo_externo_cantidad = (string) $a['codigo_externo_cantidad'];
        $g->cantidad_min = $a['cantidad_min'];
        $g->cantidad_max = $a['cantidad_max'];
        if (!$g->save()) {
            return 'No se pudo crear el grupo.';
        }
        $this->grupoIds[mb_strtoupper((string) $a['codigo'])] = (int) $g->id;

        return '';
    }

    /** @param array<string, mixed> $a */
    private function enlazarGrupo(array $a): string
    {
        $cfg = $this->configurador((string) $a['configurador']);
        $idGrupo = $this->grupoIds[mb_strtoupper((string) $a['grupo'])] ?? 0;
        if ($cfg === null || $idGrupo === 0) {
            return 'El configurador o el grupo no se llegó a crear.';
        }

        return $cfg->set_grupo($idGrupo, (bool) $a['obligatorio'], (int) $a['orden'], $a['cantidad_min'], $a['cantidad_max']);
    }

    /** @param array<string, mixed> $a */
    private function valor(array $a): string
    {
        $idGrupo = $this->grupoIds[mb_strtoupper((string) $a['grupo'])] ?? 0;
        if ($idGrupo === 0) {
            return 'El grupo no se llegó a crear.';
        }
        $idOpcional = (int) $a['id_opcional'];
        $rel = new catalogo_opcional_grupo_rel();
        if ($a['tipo'] === 'anadir_valor' && !$rel->add($idOpcional, $idGrupo)) {
            return 'No se pudo añadir el opcional al grupo.';
        }
        $ext = (string) ($a['codigo_externo'] ?? '');
        if ($ext !== '') {
            $error = $rel->set_codigo_externo($idOpcional, $idGrupo, $ext);
            if ($error !== '') {
                return $error;
            }
        }
        $pares = $a['equivalencias'] ?? null;
        if (is_array($pares) && $pares !== [] && !(new catalogo_opcional_grupo_equivalencia())->set_para($idGrupo, $idOpcional, $pares)) {
            return 'No se pudieron guardar las equivalencias.';
        }

        return '';
    }

    /** @param array<string, mixed> $a */
    private function asignarArticulo(array $a): string
    {
        $cfg = $this->configurador((string) $a['configurador']);
        if ($cfg === null) {
            return 'El configurador no se llegó a crear.';
        }

        return $cfg->set_de_articulo((string) $a['referencia'], (int) $cfg->id) ? '' : 'No se pudo asignar el configurador al artículo.';
    }

    private function configurador(string $codigo): ?catalogo_configurador
    {
        $id = $this->cfgIds[mb_strtoupper($codigo)] ?? 0;
        if ($id === 0) {
            return null;
        }
        $c = (new catalogo_configurador())->get($id);

        return $c ?: null;
    }

    /** @param array<string, mixed> $a */
    private static function elemento(array $a): string
    {
        return match ($a['tipo']) {
            'crear_configurador', 'crear_grupo' => (string) $a['codigo'],
            'enlazar_grupo' => $a['configurador'] . ' · ' . $a['grupo'],
            'anadir_valor', 'completar_valor' => $a['grupo'] . ' · ' . $a['referencia'],
            'asignar_articulo' => (string) $a['referencia'],
            default => '',
        };
    }
}
