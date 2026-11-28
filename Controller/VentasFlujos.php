<?php
declare(strict_types=1);
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\Plugins\catalogo_core\Controller;

require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_flujo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_flujo_condicion.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_flujo_accion.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_flujo_articulo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_flujo_familia.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';
require_once FS_FOLDER . '/src/Controller/PageController.php';

use FSFramework\Controller\PageController;
use FSFramework\model\catalogo_configurador;
use FSFramework\model\catalogo_flujo;
use FSFramework\model\catalogo_flujo_accion;
use FSFramework\model\catalogo_flujo_articulo;
use FSFramework\model\catalogo_flujo_condicion;
use FSFramework\model\catalogo_flujo_familia;
use Symfony\Component\HttpFoundation\Request;

/**
 * Editor de reglas (flujos) de opcionales: configurador-opcionales FLC-10.
 * Lista, filtrada opcionalmente por artículo, y edición de cabecera,
 * condiciones, acciones y asignaciones. La validación (vocabularios cerrados,
 * ciclos) es la de los modelos; aquí solo se exige token y, para borrar el
 * flujo, permiso de borrado.
 */
class VentasFlujos extends PageController
{
    /** @var list<catalogo_flujo> */
    public array $flujos = [];
    public ?catalogo_flujo $flujo = null;
    /** @var list<catalogo_flujo_condicion> */
    public array $condiciones = [];
    /** @var list<catalogo_flujo_accion> */
    public array $acciones = [];
    /** @var list<string> */
    public array $articulos = [];
    /** @var list<string> asignaciones heredadas a familias: solo se pueden quitar (FLC-04) */
    public array $familias = [];
    /** @var list<array<string, mixed>> configuradores de la regla */
    public array $configuradores = [];
    /** @var list<catalogo_configurador> opciones del selector */
    public array $todos_configuradores = [];
    /** Filtro y configurador al que se asigna una regla nueva. */
    public int $id_configurador = 0;
    /** Filtro y artículo al que se asigna un flujo nuevo. */
    public string $referencia = '';
    /** @var list<array{tipo:string, codigo:string, nombre:string}> sujetos para el datalist */
    public array $sujetos = [];
    public bool $allow_delete = false;

    public function __construct()
    {
        parent::__construct('VentasFlujos');
        $this->setTemplate('ventas_flujos');
        $this->allow_delete = $this->user->admin || $this->user->allow_delete_on($this->getPageData()['name']);
    }

    public function getPageData(): array
    {
        return [
            'name' => 'ventas_flujos',
            'title' => 'Reglas de opcionales',
            'menu' => 'catalogo',
            'showonmenu' => true,
            'ordernum' => 108,
        ];
    }

    public function privateCore(&$response, $user, $permissions): void
    {
        $this->referencia = trim((string) ($this->request->query->get('referencia') ?? $this->request->request->get('referencia', '')));
        $this->id_configurador = $this->request->query->getInt('configurador') ?: $this->request->request->getInt('configurador');
        $id = $this->request->query->getInt('id');
        if ($id > 0) {
            $this->flujo = (new catalogo_flujo())->get($id) ?: null;
            if ($this->flujo === null) {
                $this->new_error_msg('Regla no encontrada.');
            }
        }

        if ($this->request->isMethod('POST')) {
            $this->procesar($this->request);
        }

        if ($this->flujo !== null) {
            $idFlujo = (int) $this->flujo->id;
            $this->condiciones = (new catalogo_flujo_condicion())->all_from_flujo($idFlujo);
            $this->acciones = (new catalogo_flujo_accion())->all_from_flujo($idFlujo);
            $this->articulos = (new catalogo_flujo_articulo())->referencias_for_flujo($idFlujo);
            $this->familias = (new catalogo_flujo_familia())->familias_for_flujo($idFlujo);
            $this->configuradores = (new catalogo_configurador())->de_flujo($idFlujo);
            $this->todos_configuradores = (new catalogo_configurador())->all();
            $this->sujetos = $this->cargarSujetos();
        } elseif ($this->id_configurador > 0) {
            $this->flujos = $this->flujosDeConfigurador($this->id_configurador);
        } else {
            $this->flujos = $this->referencia !== '' ? $this->flujosDeArticulo($this->referencia) : (new catalogo_flujo())->all();
        }
    }

    private function procesar(Request $request): void
    {
        if (!$this->validateFormToken()) {
            $this->new_error_msg('Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        $post = $request->request;
        if ($post->has('nuevo_flujo')) {
            $this->crearFlujo($post->all());
            return;
        }
        if ($post->has('delete')) {
            $this->eliminarFlujo($post->getInt('delete'));
            return;
        }
        if ($this->flujo === null) {
            return;
        }

        $idFlujo = (int) $this->flujo->id;
        $error = match (true) {
            $post->has('save_flujo') => $this->guardarCabecera($post->all()),
            $post->has('add_condicion') => $this->guardarModelo(self::rellenar(new catalogo_flujo_condicion(), [
                'id_flujo' => $idFlujo,
                'grupo_and_or' => (string) $post->get('grupo_and_or', 'AND'),
                'sujeto_tipo' => (string) $post->get('sujeto_tipo', ''),
                'sujeto_codigo' => (string) $post->get('sujeto_codigo', ''),
                'operador' => (string) $post->get('operador', ''),
                'valor' => (string) $post->get('valor', ''),
            ])),
            $post->has('add_accion') => $this->guardarModelo(self::rellenar(new catalogo_flujo_accion(), [
                'id_flujo' => $idFlujo,
                'accion' => (string) $post->get('accion', ''),
                'sujeto_tipo' => (string) $post->get('sujeto_tipo', ''),
                'sujeto_codigo' => (string) $post->get('sujeto_codigo', ''),
            ])),
            $post->has('del_condicion') => $this->borrarHijo(new catalogo_flujo_condicion(), $post->getInt('del_condicion'), $idFlujo),
            $post->has('del_accion') => $this->borrarHijo(new catalogo_flujo_accion(), $post->getInt('del_accion'), $idFlujo),
            $post->has('add_articulo') => $this->asignarArticulo($idFlujo, trim((string) $post->get('referencia_asignar', ''))),
            $post->has('del_articulo') => (new catalogo_flujo_articulo())->remove($idFlujo, (string) $post->get('del_articulo')) ? '' : 'No se pudo quitar el artículo.',
            $post->has('add_configurador') => $this->asignarConfigurador($idFlujo, $post->getInt('id_configurador')),
            $post->has('del_configurador') => $this->quitarConfigurador($idFlujo, $post->getInt('del_configurador')),
            // Las familias ya no se asignan (FLC-04): solo se pueden quitar las que existan.
            $post->has('del_familia') => (new catalogo_flujo_familia())->remove($idFlujo, (string) $post->get('del_familia')) ? '' : 'No se pudo quitar la familia.',
            default => null,
        };

        if ($error === '') {
            $this->new_message('Regla guardada.');
        } elseif ($error !== null) {
            $this->new_error_msg($error);
        }
    }

    /** @param array<string, mixed> $datos */
    private function crearFlujo(array $datos): void
    {
        $flujo = new catalogo_flujo();
        $flujo->codigo = (string) ($datos['codigo'] ?? '');
        $flujo->nombre = (string) ($datos['nombre'] ?? '');
        $flujo->activo = true;
        $flujo->prioridad = 0;
        if (!$flujo->save()) {
            $this->new_error_msg('No se pudo crear la regla.');
            return;
        }

        // Creada desde un artículo o un configurador: queda asignada a él.
        if ($this->referencia !== '') {
            $this->asignarArticulo((int) $flujo->id, $this->referencia);
        }
        if ($this->id_configurador > 0) {
            $this->asignarConfigurador((int) $flujo->id, $this->id_configurador);
        }
        $this->redirect('ventas_flujos&id=' . (int) $flujo->id
            . ($this->referencia !== '' ? '&referencia=' . rawurlencode($this->referencia) : '')
            . ($this->id_configurador > 0 ? '&configurador=' . $this->id_configurador : ''));
    }

    /** @param array<string, mixed> $datos */
    private function guardarCabecera(array $datos): string
    {
        $this->flujo->codigo = (string) ($datos['codigo'] ?? $this->flujo->codigo);
        $this->flujo->nombre = (string) ($datos['nombre'] ?? $this->flujo->nombre);
        $this->flujo->descripcion = (string) ($datos['descripcion'] ?? '');
        $this->flujo->prioridad = (int) ($datos['prioridad'] ?? 0);
        $this->flujo->activo = isset($datos['activo']);

        return $this->flujo->save() ? '' : 'No se pudo guardar la regla.';
    }

    /**
     * @template T of object
     * @param T $modelo
     * @param array<string, mixed> $campos
     * @return T
     */
    private static function rellenar(object $modelo, array $campos): object
    {
        foreach ($campos as $campo => $valor) {
            $modelo->$campo = $valor;
        }

        return $modelo;
    }

    /** Guarda una condición o acción; sus errores (vocabulario, ciclo) ya van al log. */
    private function guardarModelo(object $modelo): string
    {
        return $modelo->save() ? '' : 'No se pudo añadir: revisa los mensajes.';
    }

    private function borrarHijo(object $modelo, int $id, int $idFlujo): string
    {
        $item = $modelo->get($id);
        if (!$item || (int) $item->id_flujo !== $idFlujo) {
            return 'Elemento no encontrado en esta regla.';
        }

        return $item->delete() ? '' : 'No se pudo borrar.';
    }

    private function asignarArticulo(int $idFlujo, string $referencia): string
    {
        if ($referencia === '' || !$this->existe('articulos', 'referencia', $referencia)) {
            return 'Artículo no encontrado.';
        }

        return (new catalogo_flujo_articulo())->add($idFlujo, $referencia) ? '' : 'No se pudo asignar el artículo.';
    }

    private function asignarConfigurador(int $idFlujo, int $idConfigurador): string
    {
        $configurador = (new catalogo_configurador())->get($idConfigurador);

        return $configurador ? $configurador->add_flujo($idFlujo) : 'Configurador no encontrado.';
    }

    private function quitarConfigurador(int $idFlujo, int $idConfigurador): string
    {
        $configurador = (new catalogo_configurador())->get($idConfigurador);

        return $configurador && $configurador->quitar_flujo($idFlujo) ? '' : 'No se pudo quitar el configurador.';
    }

    private function eliminarFlujo(int $id): void
    {
        if (!$this->allow_delete) {
            $this->new_error_msg('No tienes permiso para eliminar reglas.');
            return;
        }

        $flujo = (new catalogo_flujo())->get($id);
        if (!$flujo) {
            $this->new_error_msg('Regla no encontrada.');
            return;
        }

        if ($flujo->delete()) {
            $this->new_message('Regla ' . $flujo->codigo . ' eliminada.');
            $this->flujo = null;
        } else {
            $this->new_error_msg('No se pudo eliminar la regla.');
        }
    }

    /** @return list<catalogo_flujo> */
    private function flujosDeArticulo(string $referencia): array
    {
        $list = [];
        $data = $this->db->select('SELECT f.* FROM ' . catalogo_flujo::TABLE . ' f INNER JOIN '
            . catalogo_flujo_articulo::TABLE . ' a ON a.id_flujo = f.id WHERE a.referencia = '
            . $this->db->var2str($referencia) . ' ORDER BY f.prioridad ASC, f.id ASC;');
        foreach (is_array($data) ? $data : [] as $row) {
            $list[] = new catalogo_flujo($row);
        }

        return $list;
    }

    /** @return list<catalogo_flujo> */
    private function flujosDeConfigurador(int $idConfigurador): array
    {
        $list = [];
        $data = $this->db->select('SELECT f.* FROM ' . catalogo_flujo::TABLE . ' f INNER JOIN '
            . catalogo_configurador::T_FLUJOS . ' c ON c.id_flujo = f.id WHERE c.id_configurador = '
            . $idConfigurador . ' ORDER BY f.prioridad ASC, f.id ASC;');
        foreach (is_array($data) ? $data : [] as $row) {
            $list[] = new catalogo_flujo($row);
        }

        return $list;
    }

    /** @return list<array{tipo:string, codigo:string, nombre:string}> */
    private function cargarSujetos(): array
    {
        $sujetos = [];
        foreach (['grupo' => 'catalogo_opcional_grupos', 'opcional' => 'catalogo_opcionales'] as $tipo => $tabla) {
            $data = $this->db->select('SELECT codigo, nombre FROM ' . $tabla . ' ORDER BY codigo ASC LIMIT 2000;');
            foreach (is_array($data) ? $data : [] as $row) {
                $sujetos[] = ['tipo' => $tipo, 'codigo' => (string) $row['codigo'], 'nombre' => (string) $row['nombre']];
            }
        }

        return $sujetos;
    }

    private function existe(string $tabla, string $columna, string $valor): bool
    {
        return (bool) $this->db->select('SELECT 1 FROM ' . $tabla . ' WHERE ' . $columna . ' = '
            . $this->db->var2str($valor) . ' LIMIT 1;');
    }
}
