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
 * Quitar un opcional de un artículo: celda del catálogo de tarifas
 * (R-TAR-CLS-009) y pestaña Configurador de la ficha del artículo.
 *
 * Un opcional llega a un artículo por varios caminos: asignado directamente
 * (suelto del artículo), suelto de su configurador o miembro de un grupo (del
 * configurador o del artículo). `origenes()` los averigua y `modos()` dice qué
 * se puede hacer:
 *
 * - `desactivar`: solo en este artículo. Quita la asignación directa y, si
 *   aún le llega por el configurador o un grupo, lo oculta con un flujo de
 *   ámbito artículo `OCU_{id}` (acción `ocultar`, FLC-03), el mismo mecanismo
 *   que el clasificador (R-TAR-CLS-002) pero con su propio flujo, que el
 *   clasificador no rehace. Se deshace con `mostrar()`.
 * - `configurador`: lo quita de los sueltos del configurador del artículo.
 * - `grupo`: lo saca del grupo (compartido: afecta a todos los configuradores
 *   y artículos que usan ese grupo).
 * - `borrar`: borra el opcional del catálogo (catalogo_opcional::delete(),
 *   que quita todas sus asignaciones). Exige confirmación en la vista.
 */
final class QuitarOpcionalArticulo
{
    public const PREFIJO_FLUJO = 'OCU_';
    /** Regla del configurador que oculta el opcional en todos sus artículos. */
    public const PREFIJO_CONFIGURADOR = 'OCC_';
    /** Regla del artículo que lo vuelve a mostrar donde el configurador lo oculta. */
    public const PREFIJO_MOSTRAR = 'MOS_';

    /** Un flujo de ocultación se aplica tras los demás del artículo (FLC-06: el posterior gana). */
    private const PRIORIDAD = 1000;

    public function __construct(private object $db)
    {
    }

    public static function codigo_flujo(int $idOpcional): string
    {
        return self::PREFIJO_FLUJO . $idOpcional;
    }

    /**
     * Por dónde le llega el opcional al artículo y cuánto afecta cada salida.
     *
     * @return array{id:int, codigo:string, nombre:string, directo:bool, n_directos:int,
     *   configurador:?array{id:int, codigo:string}, en_configurador:bool,
     *   grupos:list<array{id:int, codigo:string, nombre:string, origen:string, n_configuradores:int, n_articulos:int}>,
     *   oculto:bool}|null
     */
    public function origenes(string $referencia, int $idOpcional): ?array
    {
        $id = (int) $idOpcional;
        $opc = $this->rows('SELECT id, codigo, nombre FROM catalogo_opcionales WHERE id = ' . $id . ';');
        if ($opc === []) {
            return null;
        }
        $ref = $this->db->var2str($referencia);

        $cfg = $this->rows('SELECT c.id, c.codigo FROM catalogo_articulo_configurador ac'
            . ' INNER JOIN catalogo_configuradores c ON c.id = ac.id_configurador WHERE ac.referencia = ' . $ref . ';');
        $idCfg = $cfg === [] ? 0 : (int) $cfg[0]['id'];

        $grupos = [];
        $sqlGrupos = 'SELECT g.id, g.codigo, g.nombre, %s AS origen FROM catalogo_opcional_grupos g'
            . ' INNER JOIN catalogo_opcional_grupo_rel r ON r.id_grupo = g.id AND r.id_opcional = ' . $id;
        $filas = array_merge(
            $idCfg > 0 ? $this->rows(sprintf($sqlGrupos, "'configurador'")
                . ' INNER JOIN catalogo_configurador_grupos cg ON cg.id_grupo = g.id AND cg.id_configurador = ' . $idCfg . ';') : [],
            $this->rows(sprintf($sqlGrupos, "'articulo'")
                . ' INNER JOIN catalogo_articulo_opcional_grupo ag ON ag.id_grupo = g.id AND ag.referencia = ' . $ref . ';')
        );
        foreach ($filas as $g) {
            $gid = (int) $g['id'];
            if (isset($grupos[$gid])) {
                continue;
            }
            $grupos[$gid] = [
                'id' => $gid,
                'codigo' => (string) $g['codigo'],
                'nombre' => (string) $g['nombre'],
                'origen' => (string) $g['origen'],
                'n_configuradores' => $this->contar('SELECT COUNT(*) AS n FROM catalogo_configurador_grupos WHERE id_grupo = ' . $gid . ';'),
                'n_articulos' => $this->contar('SELECT COUNT(DISTINCT referencia) AS n FROM ('
                    . 'SELECT ac.referencia FROM catalogo_articulo_configurador ac INNER JOIN catalogo_configurador_grupos cg'
                    . ' ON cg.id_configurador = ac.id_configurador WHERE cg.id_grupo = ' . $gid
                    . ' UNION SELECT ag.referencia FROM catalogo_articulo_opcional_grupo ag WHERE ag.id_grupo = ' . $gid . ') t;'),
            ];
        }

        return [
            'id' => $id,
            'codigo' => (string) $opc[0]['codigo'],
            'nombre' => (string) $opc[0]['nombre'],
            'directo' => $this->rows('SELECT id FROM catalogo_articulo_opcional WHERE referencia = ' . $ref
                . ' AND id_opcional = ' . $id . ';') !== [],
            'n_directos' => $this->contar('SELECT COUNT(*) AS n FROM catalogo_articulo_opcional WHERE id_opcional = ' . $id . ';'),
            'configurador' => $idCfg > 0 ? ['id' => $idCfg, 'codigo' => (string) $cfg[0]['codigo']] : null,
            'en_configurador' => $idCfg > 0 && $this->rows('SELECT id FROM catalogo_configurador_opcionales WHERE id_configurador = '
                . $idCfg . ' AND id_opcional = ' . $id . ';') !== [],
            'grupos' => array_values($grupos),
            'oculto' => in_array($id, $this->ocultos($referencia), true),
            'oculto_configurador' => $idCfg > 0 && in_array($id, $this->ocultos_configurador($idCfg), true),
            'n_articulos_configurador' => $idCfg <= 0 ? 0 : $this->contar(
                'SELECT COUNT(*) AS n FROM catalogo_articulo_configurador WHERE id_configurador = ' . $idCfg . ';'),
        ];
    }

    /**
     * Salidas posibles para esos orígenes, en el orden del menú.
     *
     * @param array<string, mixed> $o resultado de origenes()
     * @return list<string> desactivar | desactivar_configurador | configurador | grupo:{id} | familia | borrar
     */
    public static function modos(array $o): array
    {
        $modos = ['desactivar'];
        // Ocultarlo en todos los artículos del configurador (reactivable por producto):
        // solo si le llega por el configurador (suelto o en uno de sus grupos).
        $porConfigurador = ($o['en_configurador'] ?? false)
            || array_filter($o['grupos'] ?? [], static fn (array $g): bool => ($g['origen'] ?? '') === 'configurador') !== [];
        if (($o['configurador'] ?? null) !== null && $porConfigurador && !($o['oculto_configurador'] ?? false)) {
            $modos[] = 'desactivar_configurador';
        }
        if ($o['en_configurador']) {
            $modos[] = 'configurador';
        }
        foreach ($o['grupos'] as $g) {
            $modos[] = 'grupo:' . $g['id'];
        }
        if ($o['directo']) {
            $modos[] = 'familia';
        }
        $modos[] = 'borrar';

        return $modos;
    }

    /**
     * Quita la asignación directa del opcional en esos artículos (p. ej. los
     * de la familia). Devuelve '' o el error.
     *
     * @param list<string> $referencias
     */
    public function quitar_de(int $idOpcional, array $referencias): string
    {
        $refs = array_values(array_unique(array_filter(array_map('strval', $referencias), static fn ($r) => $r !== '')));
        if ($refs === []) {
            return '';
        }

        return $this->db->exec('DELETE FROM catalogo_articulo_opcional WHERE id_opcional = ' . (int) $idOpcional
            . ' AND referencia IN (' . implode(',', array_map([$this->db, 'var2str'], $refs)) . ');')
            ? '' : 'No se pudo quitar el opcional en los artículos de la familia';
    }

    /** true si, sin la asignación directa, el opcional le seguiría llegando al artículo. */
    public static function llega_por_otro_camino(array $o): bool
    {
        return $o['en_configurador'] || $o['grupos'] !== [];
    }

    /**
     * Desactiva el opcional solo en este artículo. Devuelve '' o el error.
     *
     * @param array<string, mixed> $o resultado de origenes()
     */
    public function desactivar(string $referencia, array $o): string
    {
        $id = (int) $o['id'];
        // Activado aquí a pesar del configurador: basta con quitar esa excepción.
        if ($o['oculto_configurador'] ?? false) {
            $quitada = $this->quitar_articulo_de(self::PREFIJO_MOSTRAR, $referencia, $id);
            if ($quitada < 0) {
                return 'No se pudo desactivar el opcional en este artículo';
            }
            if ($quitada > 0) {
                return '';
            }
        }
        $porRegla = self::llega_por_otro_camino($o);
        // Antes de tocar nada: sin código no hay regla que lo oculte.
        if ($porRegla && trim((string) $o['codigo']) === '') {
            return 'El opcional no tiene código: no se puede ocultar con una regla. Dale un código en su ficha.';
        }
        if ($o['directo'] && !$this->db->exec('DELETE FROM catalogo_articulo_opcional WHERE referencia = '
            . $this->db->var2str($referencia) . ' AND id_opcional = ' . $id . ';')) {
            return 'No se pudo quitar el opcional del artículo';
        }

        return $porRegla ? $this->ocultar($referencia, $id, (string) $o['codigo'], (string) $o['nombre']) : '';
    }

    /** Añade el artículo al flujo `OCU_{id}` (lo crea si no existe). */
    public function ocultar(string $referencia, int $idOpcional, string $codigoOpcional, string $nombre): string
    {
        [$idFlujo, $error] = $this->asegurar_flujo(self::PREFIJO_FLUJO, $idOpcional, 'ocultar', $codigoOpcional,
            'Ocultar ' . $nombre, 'Desactivado solo en algunos artículos (quitar opcional).');
        if ($idFlujo === null) {
            return $error;
        }
        // Ocultarlo aquí deja sin efecto un «activar en este producto» anterior.
        if ($this->quitar_articulo_de(self::PREFIJO_MOSTRAR, $referencia, $idOpcional) < 0) {
            return 'No se pudo ocultar el opcional en el artículo';
        }

        return $this->enlazar_articulo($idFlujo, $referencia) ? '' : 'No se pudo ocultar el opcional en el artículo';
    }

    /**
     * Desactiva el opcional en todo el configurador del artículo: regla
     * `OCC_{id}` (ocultar) enlazada al configurador. Sale en sus «Reglas» y se
     * puede activar luego en el producto que se quiera (activar_aqui()).
     *
     * @param array<string, mixed> $o resultado de origenes()
     */
    public function desactivar_configurador(array $o): string
    {
        $idCfg = (int) ($o['configurador']['id'] ?? 0);
        if ($idCfg <= 0) {
            return 'El artículo no tiene configurador';
        }
        if (trim((string) $o['codigo']) === '') {
            return 'El opcional no tiene código: no se puede ocultar con una regla. Dale un código en su ficha.';
        }
        [$idFlujo, $error] = $this->asegurar_flujo(self::PREFIJO_CONFIGURADOR, (int) $o['id'], 'ocultar', (string) $o['codigo'],
            'Desactivar ' . $o['nombre'], 'Desactivado en todo el configurador; se activa por producto con «Activar en este producto».');
        if ($idFlujo === null) {
            return $error;
        }
        if ($this->rows('SELECT id FROM catalogo_configurador_flujos WHERE id_configurador = ' . $idCfg . ' AND id_flujo = ' . $idFlujo . ';') === []
            && !$this->db->exec('INSERT INTO catalogo_configurador_flujos (id_configurador, id_flujo) VALUES (' . $idCfg . ',' . $idFlujo . ');')) {
            return 'No se pudo desactivar el opcional en el configurador';
        }

        return '';
    }

    /**
     * Activa en este artículo un opcional desactivado en su configurador:
     * regla del artículo `MOS_{id}` (mostrar), que gana a la del configurador.
     * También deshace un «desactivar solo en este producto».
     */
    public function activar_aqui(string $referencia, int $idOpcional): string
    {
        $fila = $this->rows('SELECT codigo, nombre FROM catalogo_opcionales WHERE id = ' . (int) $idOpcional . ';');
        if ($fila === []) {
            return 'Opcional no encontrado';
        }
        $error = $this->mostrar($referencia, $idOpcional);
        if ($error !== '') {
            return $error;
        }
        [$idFlujo, $error] = $this->asegurar_flujo(self::PREFIJO_MOSTRAR, $idOpcional, 'mostrar', (string) $fila[0]['codigo'],
            'Activar ' . $fila[0]['nombre'], 'Activado en algunos artículos aunque su configurador lo tenga desactivado.');
        if ($idFlujo === null) {
            return $error;
        }

        return $this->enlazar_articulo($idFlujo, $referencia) ? '' : 'No se pudo activar el opcional en el artículo';
    }

    /**
     * Lo vuelve a activar en todos los artículos del configurador: quita la
     * regla OCC_ de ese configurador y las excepciones MOS_ de sus artículos,
     * que ya no hacen falta (y no deben sobrevivir a una nueva desactivación).
     */
    public function reactivar_configurador(int $idConfigurador, int $idOpcional): string
    {
        $idMostrar = $this->flujo_de(self::PREFIJO_MOSTRAR, $idOpcional);
        if ($idMostrar !== null) {
            if (!$this->db->exec('DELETE FROM catalogo_flujo_articulos WHERE id_flujo = ' . $idMostrar
                . ' AND referencia IN (SELECT referencia FROM catalogo_articulo_configurador WHERE id_configurador = ' . (int) $idConfigurador . ');')) {
                return 'No se pudieron quitar las activaciones por producto';
            }
            if ($this->contar('SELECT COUNT(*) AS n FROM catalogo_flujo_articulos WHERE id_flujo = ' . $idMostrar . ';') === 0) {
                $this->borrar_flujo($idMostrar);
            }
        }
        $idFlujo = $this->flujo_de(self::PREFIJO_CONFIGURADOR, $idOpcional);
        if ($idFlujo === null) {
            return '';
        }
        if (!$this->db->exec('DELETE FROM catalogo_configurador_flujos WHERE id_configurador = ' . (int) $idConfigurador
            . ' AND id_flujo = ' . $idFlujo . ';')) {
            return 'No se pudo reactivar el opcional en el configurador';
        }
        if ($this->contar('SELECT COUNT(*) AS n FROM catalogo_configurador_flujos WHERE id_flujo = ' . $idFlujo . ';') === 0) {
            $this->borrar_flujo($idFlujo);
        }

        return '';
    }

    /**
     * Opcionales desactivados en el configurador (OCC_).
     *
     * @return list<int>
     */
    public function ocultos_configurador(int $idConfigurador): array
    {
        $ids = [];
        foreach ($this->rows('SELECT f.codigo FROM catalogo_flujos f INNER JOIN catalogo_configurador_flujos cf ON cf.id_flujo = f.id'
            . ' WHERE cf.id_configurador = ' . (int) $idConfigurador
            . ' AND f.codigo LIKE ' . $this->db->var2str(self::PREFIJO_CONFIGURADOR . '%') . ';') as $f) {
            $id = self::id_de_codigo(self::PREFIJO_CONFIGURADOR, (string) $f['codigo']);
            if ($id !== null) {
                $ids[] = $id;
            }
        }
        sort($ids);

        return $ids;
    }

    /**
     * Desactivados en el configurador del artículo y en qué situación está
     * cada uno aquí: `activado` = el artículo tiene su excepción MOS_.
     *
     * @return list<array{id:int, activado:bool}>
     */
    public function estado_configurador(string $referencia): array
    {
        return $this->estados_configurador_de([$referencia])[$referencia] ?? [];
    }

    /**
     * estado_configurador() de varios artículos en tres consultas (celdas de una familia).
     *
     * @param list<string> $referencias
     * @return array<string, list<array{id:int, activado:bool}>>
     */
    public function estados_configurador_de(array $referencias): array
    {
        $refs = array_values(array_unique(array_filter(array_map('strval', $referencias), static fn ($r) => $r !== '')));
        if ($refs === []) {
            return [];
        }
        $in = implode(',', array_map([$this->db, 'var2str'], $refs));
        $cfgDe = [];
        foreach ($this->rows('SELECT referencia, id_configurador FROM catalogo_articulo_configurador WHERE referencia IN (' . $in . ');') as $r) {
            $cfgDe[(string) $r['referencia']] = (int) $r['id_configurador'];
        }
        if ($cfgDe === []) {
            return [];
        }
        $ocultos = [];
        foreach ($this->rows('SELECT cf.id_configurador, f.codigo FROM catalogo_flujos f INNER JOIN catalogo_configurador_flujos cf ON cf.id_flujo = f.id'
            . ' WHERE cf.id_configurador IN (' . implode(',', array_unique($cfgDe)) . ')'
            . ' AND f.codigo LIKE ' . $this->db->var2str(self::PREFIJO_CONFIGURADOR . '%') . ' ORDER BY f.codigo ASC;') as $f) {
            $id = self::id_de_codigo(self::PREFIJO_CONFIGURADOR, (string) $f['codigo']);
            if ($id !== null) {
                $ocultos[(int) $f['id_configurador']][] = $id;
            }
        }
        if ($ocultos === []) {
            return [];
        }
        $activados = [];
        foreach ($this->rows('SELECT fa.referencia, f.codigo FROM catalogo_flujos f INNER JOIN catalogo_flujo_articulos fa ON fa.id_flujo = f.id'
            . ' WHERE fa.referencia IN (' . $in . ')'
            . ' AND f.codigo LIKE ' . $this->db->var2str(self::PREFIJO_MOSTRAR . '%') . ';') as $f) {
            $id = self::id_de_codigo(self::PREFIJO_MOSTRAR, (string) $f['codigo']);
            if ($id !== null) {
                $activados[(string) $f['referencia']][$id] = true;
            }
        }

        $mapa = [];
        foreach ($cfgDe as $ref => $idCfg) {
            $ids = $ocultos[$idCfg] ?? [];
            sort($ids);
            foreach ($ids as $id) {
                $mapa[$ref][] = ['id' => $id, 'activado' => isset($activados[$ref][$id])];
            }
        }

        return $mapa;
    }

    /**
     * Regla `{prefijo}{id}` con una sola acción sobre el opcional; la crea si
     * no existe y rehace la acción solo si cambió (la nueva antes de quitar
     * la vieja: nunca queda sin efecto).
     *
     * @return array{0: ?int, 1: string} id de la regla y error
     */
    private function asegurar_flujo(string $prefijo, int $idOpcional, string $accion, string $codigoOpcional,
        string $nombre, string $descripcion): array
    {
        $idFlujo = $this->flujo_de($prefijo, $idOpcional);
        if ($idFlujo === null) {
            $this->db->exec('INSERT INTO catalogo_flujos (codigo, nombre, descripcion, activo, prioridad) VALUES ('
                . $this->db->var2str($prefijo . $idOpcional) . ','
                . $this->db->var2str(mb_substr($nombre, 0, 100)) . ','
                . $this->db->var2str($descripcion) . ',TRUE,' . self::PRIORIDAD . ');');
            $idFlujo = $this->flujo_de($prefijo, $idOpcional);
            if ($idFlujo === null) {
                return [null, 'No se pudo crear la regla del opcional'];
            }
        }
        $codigo = $this->db->var2str($codigoOpcional);
        $tipo = $this->db->var2str($accion);
        $vigente = $this->rows('SELECT id FROM catalogo_flujo_acciones WHERE id_flujo = ' . $idFlujo
            . ' AND accion = ' . $tipo . " AND sujeto_tipo = 'opcional' AND sujeto_codigo = " . $codigo . ';');
        if ($vigente === []) {
            if (!$this->db->exec('INSERT INTO catalogo_flujo_acciones (id_flujo, accion, sujeto_tipo, sujeto_codigo) VALUES ('
                . $idFlujo . ',' . $tipo . ",'opcional'," . $codigo . ');')) {
                return [null, 'No se pudo guardar la regla del opcional'];
            }
            $this->db->exec('DELETE FROM catalogo_flujo_acciones WHERE id_flujo = ' . $idFlujo
                . ' AND NOT (sujeto_codigo = ' . $codigo . ' AND accion = ' . $tipo . " AND sujeto_tipo = 'opcional');");
        }

        return [$idFlujo, ''];
    }

    private function enlazar_articulo(int $idFlujo, string $referencia): bool
    {
        $ref = $this->db->var2str($referencia);

        return $this->rows('SELECT id FROM catalogo_flujo_articulos WHERE id_flujo = ' . $idFlujo . ' AND referencia = ' . $ref . ';') !== []
            || (bool) $this->db->exec('INSERT INTO catalogo_flujo_articulos (id_flujo, referencia) VALUES (' . $idFlujo . ',' . $ref . ');');
    }

    /**
     * Quita el artículo de la regla `{prefijo}{id}`; la regla se borra al
     * quedarse sin artículos.
     *
     * @return int 1 quitado, 0 no estaba, -1 no se pudo quitar
     */
    private function quitar_articulo_de(string $prefijo, string $referencia, int $idOpcional): int
    {
        $idFlujo = $this->flujo_de($prefijo, $idOpcional);
        $ref = $this->db->var2str($referencia);
        if ($idFlujo === null
            || $this->rows('SELECT id FROM catalogo_flujo_articulos WHERE id_flujo = ' . $idFlujo . ' AND referencia = ' . $ref . ';') === []) {
            return 0;
        }
        if (!$this->db->exec('DELETE FROM catalogo_flujo_articulos WHERE id_flujo = ' . $idFlujo . ' AND referencia = ' . $ref . ';')) {
            return -1;
        }
        if ($this->contar('SELECT COUNT(*) AS n FROM catalogo_flujo_articulos WHERE id_flujo = ' . $idFlujo . ';') === 0) {
            $this->borrar_flujo($idFlujo);
        }

        return 1;
    }

    private static function id_de_codigo(string $prefijo, string $codigo): ?int
    {
        // En LIKE «_» es comodín: se comprueba el prefijo exacto.
        $resto = substr($codigo, strlen($prefijo));

        return str_starts_with($codigo, $prefijo) && ctype_digit($resto) ? (int) $resto : null;
    }

    /** Vuelve a mostrar el opcional en el artículo; el flujo se borra cuando ya no oculta nada. */
    public function mostrar(string $referencia, int $idOpcional): string
    {
        $idFlujo = $this->flujo($idOpcional);
        if ($idFlujo === null) {
            return '';
        }
        if (!$this->db->exec('DELETE FROM catalogo_flujo_articulos WHERE id_flujo = ' . $idFlujo
            . ' AND referencia = ' . $this->db->var2str($referencia) . ';')) {
            return 'No se pudo reactivar el opcional';
        }
        if ($this->contar('SELECT COUNT(*) AS n FROM catalogo_flujo_articulos WHERE id_flujo = ' . $idFlujo . ';') === 0) {
            $this->borrar_flujo($idFlujo);
        }

        return '';
    }

    /** Deshace un «activar en este producto» (regla MOS_). Devuelve '' o el error. */
    public function no_mostrar(string $referencia, int $idOpcional): string
    {
        return $this->quitar_articulo_de(self::PREFIJO_MOSTRAR, $referencia, $idOpcional) < 0 ? 'No se pudo ocultar el opcional en el artículo' : '';
    }

    /**
     * Opcionales desactivados en el artículo con `OCU_*`.
     *
     * @return list<int>
     */
    public function ocultos(string $referencia): array
    {
        return $this->ocultos_de([$referencia])[$referencia] ?? [];
    }

    /**
     * ocultos() de varios artículos en una sola consulta (familia entera).
     *
     * @param list<string> $referencias
     * @return array<string, list<int>> referencia => ids (solo los que tienen alguno)
     */
    public function ocultos_de(array $referencias): array
    {
        $refs = array_values(array_unique(array_filter(array_map('strval', $referencias), static fn ($r) => $r !== '')));
        if ($refs === []) {
            return [];
        }
        $mapa = [];
        foreach ($this->rows('SELECT fa.referencia, f.codigo FROM catalogo_flujos f INNER JOIN catalogo_flujo_articulos fa ON fa.id_flujo = f.id'
            . ' WHERE fa.referencia IN (' . implode(',', array_map([$this->db, 'var2str'], $refs)) . ')'
            . ' AND f.codigo LIKE ' . $this->db->var2str(self::PREFIJO_FLUJO . '%') . ';') as $f) {
            // En LIKE «_» es comodín: se comprueba el prefijo exacto.
            $resto = substr((string) $f['codigo'], strlen(self::PREFIJO_FLUJO));
            if (str_starts_with((string) $f['codigo'], self::PREFIJO_FLUJO) && ctype_digit($resto)) {
                $mapa[(string) $f['referencia']][] = (int) $resto;
            }
        }
        foreach ($mapa as &$ids) {
            sort($ids);
        }

        return $mapa;
    }

    /**
     * Antes de borrar el opcional: quita sus asignaciones a artículos (con sus
     * precios propios) sin fiarse de que existan las claves foráneas en
     * cascada, y su flujo de ocultación, que se quedaría sin sujeto.
     */
    public function olvidar_opcional(int $idOpcional): string
    {
        $id = (int) $idOpcional;
        foreach (['catalogo_articulo_opcional_precios', 'catalogo_articulo_opcional'] as $tabla) {
            if (!$this->db->exec('DELETE FROM ' . $tabla . ' WHERE id_opcional = ' . $id . ';')) {
                return 'No se pudieron quitar las asignaciones del opcional';
            }
        }
        foreach ([self::PREFIJO_FLUJO, self::PREFIJO_CONFIGURADOR, self::PREFIJO_MOSTRAR] as $prefijo) {
            $idFlujo = $this->flujo_de($prefijo, $id);
            if ($idFlujo !== null && !$this->borrar_flujo($idFlujo)) {
                return 'No se pudo borrar la regla de ocultación del opcional';
            }
        }

        return '';
    }

    private function flujo(int $idOpcional): ?int
    {
        return $this->flujo_de(self::PREFIJO_FLUJO, $idOpcional);
    }

    private function flujo_de(string $prefijo, int $idOpcional): ?int
    {
        $fila = $this->rows('SELECT id FROM catalogo_flujos WHERE codigo = ' . $this->db->var2str($prefijo . (int) $idOpcional) . ';');

        return $fila === [] ? null : (int) $fila[0]['id'];
    }

    /** Borra la regla y sus enlaces; false si alguna sentencia falla. */
    private function borrar_flujo(int $idFlujo): bool
    {
        $ok = true;
        foreach (['catalogo_flujo_condiciones', 'catalogo_flujo_acciones', 'catalogo_flujo_articulos', 'catalogo_flujo_familias', 'catalogo_configurador_flujos'] as $tabla) {
            $ok = (bool) $this->db->exec('DELETE FROM ' . $tabla . ' WHERE id_flujo = ' . $idFlujo . ';') && $ok;
        }

        return (bool) $this->db->exec('DELETE FROM catalogo_flujos WHERE id = ' . $idFlujo . ';') && $ok;
    }

    private function contar(string $sql): int
    {
        $fila = $this->rows($sql);

        return $fila === [] ? 0 : (int) $fila[0]['n'];
    }

    /** fs_db2::select() devuelve false cuando no hay filas. @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $data = $this->db->select($sql);

        return is_array($data) ? $data : [];
    }
}
