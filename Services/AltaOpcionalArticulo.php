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

require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_idioma.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo_rel.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional_grupo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ArticuloOpcionalAsignacionService.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/QuitarOpcionalArticulo.php';

use FSFramework\model\catalogo_articulo_opcional;
use FSFramework\model\catalogo_articulo_opcional_grupo;
use FSFramework\model\catalogo_configurador;
use FSFramework\model\catalogo_idioma;
use FSFramework\model\catalogo_opcional_grupo;
use FSFramework\model\catalogo_opcional_grupo_rel;
use FSFramework\model\tarif_opcional;

/**
 * Alta de un opcional en un artículo desde un modal: el de la celda del
 * catálogo de tarifas (R-TAR-CLS-007/008) y el de la pestaña Configurador
 * de la ficha del artículo.
 *
 * Opcional existente (buscador) o nuevo (nombre y descripción en cada idioma
 * activo, el del idioma por defecto obligatorio; precio en una lista), y
 * destino: suelto del artículo, un grupo del configurador que ve el artículo
 * o un grupo nuevo, del configurador (compartido) o solo del artículo.
 *
 * fs_db2 confirma cada sentencia: si falla el grupo nuevo se deshace a mano lo
 * creado en la petición para poder reintentar.
 */
final class AltaOpcionalArticulo
{
    /** @var ?array{0: catalogo_configurador, 1: array<string, mixed>} grupo desplazado al final por crear_grupo_nuevo() */
    private ?array $grupoMovido = null;

    public function __construct(private object $db)
    {
    }

    /**
     * Ejecuta el alta completa con los datos del formulario.
     *
     * @param array<string, mixed> $req campos del modal
     * @param ?array<string, mixed> $evaluado desglose del configurador del artículo (ConfiguradorService::evaluar)
     * @param ?string $grupoAlFinal código de un grupo del configurador que debe seguir siendo el último
     * @return array{0:int, 1:string, 2:bool} id del opcional, error y si cambió algo compartido (configurador)
     */
    public function ejecutar(string $referencia, array $req, string $codlista, string $codidiomaDefecto,
        ?array $evaluado, ?string $grupoAlFinal = null): array
    {
        $destino = (string) ($req['id_grupo'] ?? '0');
        $grupoNuevo = $destino === 'nuevo';
        if ($grupoNuevo) {
            $error = $this->validar_grupo_nuevo($referencia, $req);
            if ($error !== '') {
                return [0, $error, false];
            }
        }

        $idGrupo = $grupoNuevo ? 0 : (int) $destino;
        // El destino se comprueba antes de crear nada.
        if ($idGrupo > 0 && !in_array($idGrupo, array_column(self::grupos_destino($evaluado), 'id'), true)) {
            return [0, 'Ese grupo no está en el configurador de este artículo', false];
        }

        [$id, $error] = $this->alta($req, $codlista, $codidiomaDefecto);
        if ($error !== '') {
            return [$id, $error, false];
        }
        $idNuevo = (string) ($req['modo'] ?? 'nuevo') !== 'existente' ? $id : 0;

        if ($grupoNuevo) {
            [$idGrupo, $error] = $this->crear_grupo_nuevo($referencia, $req, $grupoAlFinal);
            if ($error === '' && !(new catalogo_opcional_grupo_rel())->add($id, $idGrupo)) {
                $error = 'No se pudo añadir el opcional al grupo nuevo';
            }
            if ($error !== '') {
                return [0, self::con_deshacer($error, $this->deshacer($idGrupo, $idNuevo)), false];
            }

            return [$id, '', self::datos_grupo_nuevo($req)['en'] === 'configurador'];
        }

        $error = $idGrupo > 0
            ? $this->anadir_a_grupo($id, $idGrupo, $evaluado)
            : ((new catalogo_articulo_opcional())->add($referencia, $id) ? '' : 'No se pudo asociar el opcional');
        if ($error !== '') {
            return [0, self::con_deshacer($error, $this->deshacer(0, $idNuevo)), false];
        }

        return [$id, '', $idGrupo > 0];
    }

    /** Mensaje de error tras deshacer el alta: solo promete reintentar si se deshizo todo. */
    public static function con_deshacer(string $error, bool $deshecho): string
    {
        return $error . ($deshecho
            ? '. No se ha guardado nada; inténtalo de nuevo.'
            : '. No se pudo deshacer del todo lo creado: revisa el opcional y el grupo antes de reintentar.');
    }

    /**
     * Opcional existente (`modo=existente`, `id_opcional`) o nuevo con sus
     * textos por idioma y precio en la lista.
     *
     * @param array<string, mixed> $req
     * @return array{0:int, 1:string} id del opcional y error
     */
    public function alta(array $req, string $codlista, string $codidiomaDefecto): array
    {
        if (($req['modo'] ?? 'nuevo') === 'existente') {
            $id = (int) ($req['id_opcional'] ?? 0);
            if ($id <= 0 || !(new tarif_opcional())->get($id)) {
                return [0, 'Elige un opcional de la búsqueda'];
            }

            return [$id, ''];
        }

        $idiomas = $this->idiomas($codidiomaDefecto);
        $textos = self::textos_por_idioma($req, array_column($idiomas, 'codidioma'));
        $nombre = $textos[$codidiomaDefecto]['nombre'] ?? '';
        if ($nombre === '') {
            return [0, 'El nombre en ' . self::nombre_idioma($idiomas, $codidiomaDefecto) . ' es obligatorio'];
        }

        [$id, $error] = (new ArticuloOpcionalAsignacionService())->crear_opcional_rapido(
            $nombre,
            (string) ($req['precio'] ?? ''),
            $codlista
        );
        if ($error !== '') {
            return [0, $error];
        }

        $opc = (new tarif_opcional())->get($id);
        $fallos = [];
        foreach ($textos as $codidioma => $t) {
            if ($opc && !$opc->set_idioma($codidioma, $t['nombre'] !== '' ? $t['nombre'] : $nombre, $t['descripcion'])) {
                $fallos[] = self::nombre_idioma($idiomas, $codidioma);
            }
        }
        if ($fallos !== []) {
            // Un opcional a medias no se queda en el catálogo: reintentar lo crearía otra vez.
            return [0, self::con_deshacer('No se pudo guardar el texto en: ' . implode(', ', $fallos), $this->deshacer(0, $id))];
        }

        return [$id, ''];
    }

    /**
     * Nombre y descripción enviados por idioma (`nombre_<cod>`, `descripcion_<cod>`).
     * Solo idiomas conocidos y con algún texto; el nombre se recorta a 100.
     *
     * @param array<string, mixed> $req
     * @param list<string> $codigos
     * @return array<string, array{nombre: string, descripcion: string}>
     */
    public static function textos_por_idioma(array $req, array $codigos): array
    {
        $textos = [];
        foreach ($codigos as $cod) {
            $nombre = mb_substr(trim((string) ($req['nombre_' . $cod] ?? '')), 0, 100);
            $descripcion = trim((string) ($req['descripcion_' . $cod] ?? ''));
            if ($nombre !== '' || $descripcion !== '') {
                $textos[$cod] = ['nombre' => $nombre, 'descripcion' => $descripcion];
            }
        }

        return $textos;
    }

    /**
     * Idiomas activos para el modal, el de por defecto primero.
     *
     * @return list<array{codidioma: string, nombre: string, defecto: bool}>
     */
    public function idiomas(string $codidiomaDefecto): array
    {
        $defecto = catalogo_idioma::normalize_code($codidiomaDefecto);
        $lista = [];
        foreach ((new catalogo_idioma())->all_activos() as $i) {
            $cod = catalogo_idioma::normalize_code((string) $i->codidioma);
            $lista[$cod] = ['codidioma' => $cod, 'nombre' => (string) $i->nombre, 'defecto' => $cod === $defecto];
        }
        if (!isset($lista[$defecto])) {
            $lista[$defecto] = ['codidioma' => $defecto, 'nombre' => $defecto, 'defecto' => true];
        }
        uasort($lista, static fn (array $a, array $b): int => [$b['defecto'], $a['nombre']] <=> [$a['defecto'], $b['nombre']]);

        return array_values($lista);
    }

    /**
     * Grupos del configurador que ve el artículo: destino posible del alta.
     *
     * @param ?array<string, mixed> $evaluado
     * @return list<array{id: int, codigo: string, nombre: string}>
     */
    public static function grupos_destino(?array $evaluado): array
    {
        $grupos = [];
        foreach ((array) ($evaluado['elementos'] ?? []) as $e) {
            if (($e['tipo'] ?? '') === 'grupo' && ($e['grupo']['visible'] ?? true)) {
                $g = $e['grupo'];
                $grupos[] = ['id' => (int) $g['id'], 'codigo' => (string) $g['codigo'], 'nombre' => (string) $g['nombre']];
            }
        }

        return $grupos;
    }

    /**
     * Mete el opcional en un grupo que ve el artículo. El grupo es compartido:
     * lo verán todos los artículos que lo tengan.
     *
     * @param ?array<string, mixed> $evaluado
     */
    public function anadir_a_grupo(int $idOpcional, int $idGrupo, ?array $evaluado): string
    {
        if ($idOpcional <= 0) {
            return 'Opcional no indicado';
        }
        if (!in_array($idGrupo, array_column(self::grupos_destino($evaluado), 'id'), true)) {
            return 'Ese grupo no está en el configurador de este artículo';
        }
        $rel = new catalogo_opcional_grupo_rel();
        if ($rel->exists_relation($idOpcional, $idGrupo)) {
            return '';
        }

        return $rel->add($idOpcional, $idGrupo) ? '' : 'No se pudo añadir el opcional al grupo';
    }

    /**
     * Datos del grupo nuevo: `grupo_codigo`, `grupo_nombre`, `grupo_exclusivo`
     * y `grupo_en` (configurador | articulo).
     *
     * @param array<string, mixed> $req
     * @return array{codigo: string, nombre: string, exclusivo: bool, en: string}
     */
    public static function datos_grupo_nuevo(array $req): array
    {
        return [
            'codigo' => mb_strtoupper(trim((string) ($req['grupo_codigo'] ?? ''))),
            'nombre' => trim((string) ($req['grupo_nombre'] ?? '')),
            'exclusivo' => !empty($req['grupo_exclusivo']),
            'en' => (string) ($req['grupo_en'] ?? '') === 'configurador' ? 'configurador' : 'articulo',
        ];
    }

    /**
     * Valida el grupo nuevo antes de crear nada. Devuelve '' o el error.
     *
     * @param array<string, mixed> $req
     */
    public function validar_grupo_nuevo(string $referencia, array $req): string
    {
        $g = self::datos_grupo_nuevo($req);
        if ($g['codigo'] === '' || mb_strlen($g['codigo']) > 20) {
            return 'El código del grupo es obligatorio (20 caracteres como máximo)';
        }
        if ($g['nombre'] === '' || mb_strlen($g['nombre']) > 100) {
            return 'El nombre del grupo es obligatorio (100 caracteres como máximo)';
        }
        if ((new catalogo_opcional_grupo())->get_by_codigo($g['codigo'])) {
            return 'Ya existe un grupo con el código ' . $g['codigo'] . ': elígelo en la lista';
        }
        if ($g['en'] === 'configurador' && !(new catalogo_configurador())->de_articulo($referencia)) {
            return 'Este artículo no tiene configurador: el grupo solo puede ser del artículo';
        }

        return '';
    }

    /**
     * Crea el grupo y lo enlaza al configurador del artículo (compartido, al
     * final del orden, pero antes de `$grupoAlFinal` si lo hay) o solo al artículo.
     *
     * @param array<string, mixed> $req
     * @return array{0: int, 1: string} id del grupo y error
     */
    public function crear_grupo_nuevo(string $referencia, array $req, ?string $grupoAlFinal = null): array
    {
        $g = self::datos_grupo_nuevo($req);
        $grupo = new catalogo_opcional_grupo();
        $grupo->codigo = $g['codigo'];
        $grupo->nombre = $g['nombre'];
        $grupo->exclusivo = $g['exclusivo'];
        $grupo->activo = true;
        if (!$grupo->save()) {
            return [0, implode(', ', $grupo->get_errors()) ?: 'No se pudo crear el grupo'];
        }
        $id = (int) $grupo->id;

        if ($g['en'] === 'articulo') {
            return (new catalogo_articulo_opcional_grupo())->add($referencia, $id)
                ? [$id, '']
                : [$id, 'No se pudo asignar el grupo al artículo'];
        }

        $cfg = (new catalogo_configurador())->de_articulo($referencia);
        if (!$cfg) {
            return [$id, 'El artículo no tiene configurador'];
        }
        // El orden es común a grupos y sueltos (CFG-33).
        $maximo = 0;
        $final = null;
        foreach ($cfg->grupos() as $cg) {
            if ($grupoAlFinal !== null && (string) $cg['codigo'] === $grupoAlFinal) {
                $final = $cg;
                continue;
            }
            $maximo = max($maximo, (int) $cg['orden']);
        }
        foreach ($cfg->opcionales() as $co) {
            $maximo = max($maximo, (int) $co['orden']);
        }
        $error = $cfg->set_grupo($id, false, $maximo + 1);
        if ($error === '' && $final !== null && (int) $final['orden'] <= $maximo + 1) {
            $error = $this->ordenar_grupo($cfg, $final, $maximo + 2);
            if ($error === '') {
                // Si el alta falla después, deshacer() le devuelve su orden.
                $this->grupoMovido = [$cfg, $final];
            }
        }

        return [$id, $error];
    }

    /** Borra el grupo recién creado (en cascada) y, si se indica, el opcional recién creado. */
    public function deshacer(int $idGrupo, int $idOpcionalNuevo): bool
    {
        $ok = true;
        if ($idGrupo > 0) {
            $grupo = (new catalogo_opcional_grupo())->get($idGrupo);
            $ok = !$grupo || $grupo->delete();
        }
        if ($this->grupoMovido !== null) {
            [$cfg, $final] = $this->grupoMovido;
            $this->grupoMovido = null;
            $ok = $this->ordenar_grupo($cfg, $final, (int) $final['orden']) === '' && $ok;
        }
        if ($idOpcionalNuevo > 0) {
            $opc = (new tarif_opcional())->get($idOpcionalNuevo);
            if ($opc) {
                $ok = (new QuitarOpcionalArticulo($this->db))->olvidar_opcional($idOpcionalNuevo) === ''
                    && $opc->delete() && $ok;
            }
        }

        return $ok;
    }

    /** @param array<string, mixed> $grupo fila de catalogo_configurador::grupos() */
    private function ordenar_grupo(catalogo_configurador $cfg, array $grupo, int $orden): string
    {
        return $cfg->set_grupo((int) $grupo['id_grupo'], (bool) $grupo['obligatorio'], $orden,
            catalogo_configurador::entero_o_nulo($grupo['cantidad_min']), catalogo_configurador::entero_o_nulo($grupo['cantidad_max']));
    }

    /**
     * Opcionales para el buscador «existente»: por código, nombre o referencia,
     * sin los que el artículo ya tiene asignados directamente.
     *
     * @return list<array{id:int, codigo:string, nombre:string}>
     */
    public function buscar(string $referencia, string $query, int $limite = 15): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }
        $like = $this->db->var2str('%' . mb_strtolower($query) . '%');
        $data = $this->db->select('SELECT o.id, o.codigo, o.nombre FROM catalogo_opcionales o'
            . ' WHERE (LOWER(o.codigo) LIKE ' . $like . ' OR LOWER(o.nombre) LIKE ' . $like . ')'
            . ' AND NOT EXISTS (SELECT 1 FROM catalogo_articulo_opcional ao WHERE ao.id_opcional = o.id'
            . ' AND ao.referencia = ' . $this->db->var2str($referencia) . ')'
            . ' ORDER BY o.nombre ASC LIMIT ' . max(1, $limite) . ';');

        return array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'codigo' => (string) $r['codigo'], 'nombre' => (string) $r['nombre']],
            is_array($data) ? $data : []
        );
    }

    /** @param list<array{codidioma: string, nombre: string, defecto: bool}> $idiomas */
    private static function nombre_idioma(array $idiomas, string $codidioma): string
    {
        foreach ($idiomas as $i) {
            if ($i['codidioma'] === $codidioma) {
                return $i['nombre'];
            }
        }

        return $codidioma;
    }
}
