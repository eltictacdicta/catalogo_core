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

use FSFramework\model\catalogo_articulo_opcional;
use FSFramework\model\catalogo_articulo_opcional_grupo;
use FSFramework\model\catalogo_flujo_articulo;
use FSFramework\model\tarif_opcional;

/**
 * Operaciones compuestas de asignación de la configuración de un artículo
 * (configurador-opcionales CFG-09/CFG-10). Las altas, bajas y el
 * «obligatorio» sueltos son una llamada al modelo y se quedan en cada
 * controlador. Aquí no se comprueban permisos ni CSRF: eso es del llamante.
 *
 * Cada operación devuelve '' si se aplicó o el mensaje de error.
 */
class ArticuloOpcionalAsignacionService
{
    /** Máximo de unidades POR PRODUCTO: vive en la relación artículo-opcional. */
    public function set_cantidad_max(string $referencia, int $idOpcional, string $valor): string
    {
        $valor = trim($valor);
        if (preg_match('/^\d{1,4}$/', $valor) !== 1 || (int) $valor < 1) {
            return 'El máximo debe ser un número entero mayor o igual a 1';
        }
        $minimo = $referencia === '' ? null : ($this->articulo_opcional()->get_cantidades_min_from_articulo($referencia)[$idOpcional] ?? null);
        if ($minimo !== null && (int) $valor < $minimo) {
            return 'El máximo no puede ser menor que el mínimo (' . $minimo . ')';
        }
        if ($referencia === '' || !$this->articulo_opcional()->set_cantidad_max($referencia, $idOpcional, (int) $valor)) {
            return 'No se pudo guardar el máximo';
        }

        return '';
    }

    /**
     * Mínimo de unidades POR PRODUCTO (si se elige el opcional). Vacío = se
     * hereda del configurador o del opcional (CFG-23); si no, 1..máximo.
     */
    public function set_cantidad_min(string $referencia, int $idOpcional, string $valor): string
    {
        $valor = trim($valor);
        $minimo = null;
        if ($valor !== '') {
            if (preg_match('/^\d{1,4}$/', $valor) !== 1 || (int) $valor < 1) {
                return 'El mínimo debe ser un número entero mayor o igual a 1, o vacío para heredarlo';
            }
            $minimo = (int) $valor;
            $maximo = $referencia === '' ? null : ($this->articulo_opcional()->get_cantidades_max_from_articulo($referencia)[$idOpcional] ?? null);
            if ($maximo !== null && $minimo > $maximo) {
                return 'El mínimo no puede ser mayor que el máximo (' . $maximo . ')';
            }
        }
        if ($referencia === '' || !$this->articulo_opcional()->set_cantidad_min($referencia, $idOpcional, $minimo)) {
            return 'No se pudo guardar el mínimo';
        }

        return '';
    }

    /**
     * Crea un opcional activo con código nuevo y, si hay precio, lo fija en la lista.
     *
     * @return array{0:int, 1:string} id del opcional creado y error
     */
    public function crear_opcional_rapido(string $nombre, string $precio, string $codlista): array
    {
        $nombre = trim($nombre);
        if ($nombre === '') {
            return [0, 'El nombre es obligatorio'];
        }

        $importe = (float) str_replace(',', '.', trim($precio) === '' ? '0' : $precio);
        $opc = $this->nuevo_opcional();
        $opc->codigo = $opc->get_new_codigo();
        $opc->nombre = $nombre;
        $opc->precio = $importe;
        $opc->activo = true;
        if (!$opc->save()) {
            return [0, implode(', ', $opc->get_errors()) ?: 'Error al guardar el opcional'];
        }
        if ($importe > 0 && $codlista !== '') {
            $opc->set_precio_tarifa($codlista, $importe);
        }

        return [(int) $opc->id, ''];
    }

    /**
     * Asigna a cada referencia el opcional que ya tiene el artículo de origen.
     * Las que ya lo tienen se saltan: add() reescribiría su «obligatorio».
     *
     * @param list<string> $referencias
     */
    public function propagar(string $referenciaOrigen, int $idOpcional, array $referencias): string
    {
        $rel = $this->articulo_opcional();
        if (!$rel->exists_relation($referenciaOrigen, $idOpcional)) {
            return 'El opcional no está asignado a este artículo';
        }

        $fallos = 0;
        foreach ($referencias as $ref) {
            if ($rel->exists_relation($ref, $idOpcional)) {
                continue;
            }
            if (!$rel->add($ref, $idOpcional)) {
                $fallos++;
            }
        }

        return $fallos > 0 ? 'No se pudo asignar el opcional en ' . $fallos . ' artículo(s) de la familia' : '';
    }

    /**
     * Para ofrecer «propagar» solo donde hace algo: qué artículos de la lista
     * van sin configurador (con él, los opcionales los pone el configurador) y,
     * por opcional que tenga alguno de ellos, a cuáles les falta. Tenerlo por un
     * grupo del artículo también cuenta.
     *
     * @param list<string> $referencias
     * @return array{referencias: array<string, true>, faltan: array<int, list<string>>}
     */
    public function propagables(array $referencias): array
    {
        $referencias = array_values(array_unique(array_map('strval', $referencias)));
        $conConfigurador = $referencias === [] ? [] : $this->configuradores_de($referencias);
        $sueltas = array_values(array_filter($referencias, static fn (string $r): bool => !isset($conConfigurador[$r])));
        if ($sueltas === []) {
            return ['referencias' => [], 'faltan' => []];
        }

        $tienen = [];
        foreach ($this->opcionales_de($sueltas) as $f) {
            $tienen[(int) $f['id_opcional']][(string) $f['referencia']] = true;
        }
        $faltan = [];
        foreach ($tienen as $id => $con) {
            $sin = array_values(array_filter($sueltas, static fn (string $r): bool => !isset($con[$r])));
            if ($sin !== []) {
                $faltan[$id] = $sin;
            }
        }

        return ['referencias' => array_fill_keys($sueltas, true), 'faltan' => $faltan];
    }

    /** @param list<string> $referencias */
    public function quitar_de(int $idOpcional, array $referencias): string
    {
        $rel = $this->articulo_opcional();
        $fallos = 0;
        foreach (array_unique($referencias) as $ref) {
            if (!$rel->remove((string) $ref, $idOpcional)) {
                $fallos++;
            }
        }

        return $fallos > 0 ? 'No se pudo quitar el opcional en ' . $fallos . ' artículo(s) de la familia' : '';
    }

    /**
     * Copia de A a B los grupos, los opcionales sueltos y los flujos de artículo
     * que B no tiene, sin tocar lo que ya tiene. Aditiva: repetirla completa lo
     * que haya fallado.
     *
     * @return array{0:string, 1:array{grupos:int, sueltos:int, flujos:int, configurador:int, fallos:int}}
     */
    public function copiar(string $origen, string $destino): array
    {
        $cuenta = ['grupos' => 0, 'sueltos' => 0, 'flujos' => 0, 'configurador' => 0, 'fallos' => 0];
        $origen = trim($origen);
        $destino = trim($destino);
        if ($origen === '' || $origen === $destino) {
            return ['Elige un artículo de origen distinto de este.', $cuenta];
        }
        if (!$this->existe_articulo($origen) || !$this->existe_articulo($destino)) {
            return ['Artículo no encontrado.', $cuenta];
        }

        $grupos = $this->articulo_grupo();
        $yaGrupos = $this->ids('id_grupo', catalogo_articulo_opcional_grupo::TABLE, $destino);
        foreach ($this->filas(catalogo_articulo_opcional_grupo::TABLE, 'id_grupo, obligatorio', $origen) as $f) {
            if (isset($yaGrupos[(int) $f['id_grupo']])) {
                continue;
            }
            $grupos->add($destino, (int) $f['id_grupo'], self::bool($f['obligatorio'])) ? $cuenta['grupos']++ : $cuenta['fallos']++;
        }

        $sueltos = $this->articulo_opcional();
        $yaSueltos = $this->ids('id_opcional', catalogo_articulo_opcional::TABLE, $destino);
        foreach ($this->filas(catalogo_articulo_opcional::TABLE, 'id_opcional, obligatorio, cantidad_max', $origen) as $f) {
            if (isset($yaSueltos[(int) $f['id_opcional']])) {
                continue;
            }
            $sueltos->add($destino, (int) $f['id_opcional'], self::bool($f['obligatorio']), max(1, (int) $f['cantidad_max']))
                ? $cuenta['sueltos']++
                : $cuenta['fallos']++;
        }

        $flujos = $this->flujo_articulo();
        $yaFlujos = $this->ids('id_flujo', catalogo_flujo_articulo::TABLE, $destino);
        foreach ($this->filas(catalogo_flujo_articulo::TABLE, 'id_flujo', $origen) as $f) {
            if (isset($yaFlujos[(int) $f['id_flujo']])) {
                continue;
            }
            $flujos->add((int) $f['id_flujo'], $destino) ? $cuenta['flujos']++ : $cuenta['fallos']++;
        }

        // El configurador se copia solo si el destino no tiene ninguno (CFG-20).
        $configuradores = $this->configuradores_de([$origen, $destino]);
        if (isset($configuradores[$origen]) && !isset($configuradores[$destino])) {
            $this->fijar_configurador($destino, $configuradores[$origen]) ? $cuenta['configurador']++ : $cuenta['fallos']++;
        }

        $error = $cuenta['fallos'] > 0
            ? 'No se pudieron copiar ' . $cuenta['fallos'] . ' elemento(s); vuelve a copiar para completar.'
            : '';

        return [$error, $cuenta];
    }

    /** @return array<int, true> */
    private function ids(string $columna, string $tabla, string $referencia): array
    {
        $ids = [];
        foreach ($this->filas($tabla, $columna, $referencia) as $f) {
            $ids[(int) $f[$columna]] = true;
        }

        return $ids;
    }

    private static function bool($v): bool
    {
        return $v === true || in_array(strtolower(trim((string) $v)), ['1', 't', 'true'], true);
    }

    // ---- costuras (los tests las sustituyen) ----

    /** @return list<array<string, mixed>> */
    protected function filas(string $tabla, string $columnas, string $referencia): array
    {
        $db = new \fs_db2();
        $data = $db->select('SELECT ' . $columnas . ' FROM ' . $tabla . ' WHERE referencia = ' . $db->var2str($referencia) . ';');

        return is_array($data) ? $data : [];
    }

    /**
     * Opcionales de cada artículo, directos o por sus grupos.
     *
     * @param non-empty-list<string> $referencias
     * @return list<array<string, mixed>> referencia, id_opcional
     */
    protected function opcionales_de(array $referencias): array
    {
        $db = new \fs_db2();
        $en = ' IN (' . implode(',', array_map([$db, 'var2str'], $referencias)) . ')';
        $data = $db->select('SELECT referencia, id_opcional FROM catalogo_articulo_opcional WHERE referencia' . $en
            . ' UNION SELECT g.referencia, r.id_opcional FROM catalogo_articulo_opcional_grupo g'
            . ' INNER JOIN catalogo_opcional_grupo_rel r ON r.id_grupo = g.id_grupo WHERE g.referencia' . $en . ';');

        return is_array($data) ? $data : [];
    }

    protected function existe_articulo(string $referencia): bool
    {
        $db = new \fs_db2();

        return (bool) $db->select('SELECT referencia FROM articulos WHERE referencia = ' . $db->var2str($referencia) . ';');
    }

    /**
     * @param list<string> $referencias
     * @return array<string, int>
     */
    protected function configuradores_de(array $referencias): array
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';

        return (new \FSFramework\model\catalogo_configurador())->ids_de_articulos($referencias);
    }

    protected function fijar_configurador(string $referencia, int $idConfigurador): bool
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';

        return (new \FSFramework\model\catalogo_configurador())->set_de_articulo($referencia, $idConfigurador);
    }

    protected function articulo_opcional(): catalogo_articulo_opcional
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional.php';

        return new catalogo_articulo_opcional();
    }

    protected function articulo_grupo(): catalogo_articulo_opcional_grupo
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional_grupo.php';

        return new catalogo_articulo_opcional_grupo();
    }

    protected function flujo_articulo(): catalogo_flujo_articulo
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_flujo_articulo.php';

        return new catalogo_flujo_articulo();
    }

    protected function nuevo_opcional(): tarif_opcional
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_opcional.php';

        return new tarif_opcional();
    }
}
