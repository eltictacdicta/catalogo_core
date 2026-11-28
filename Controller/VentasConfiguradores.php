<?php
declare(strict_types=1);
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\Plugins\catalogo_core\Controller;

require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorAsignacionService.php';
require_once FS_FOLDER . '/src/Controller/PageController.php';

use FSFramework\Controller\PageController;
use FSFramework\model\catalogo_configurador;
use FSFramework\Plugins\catalogo_core\Services\ConfiguradorAsignacionService;
use Symfony\Component\HttpFoundation\InputBag;

/**
 * Configuradores de opcionales (configurador-opcionales CFG-18): lista y, con
 * `?id=`, edición de cabecera, grupos, sueltos, reglas y artículos. La
 * validación es la del modelo; aquí se exige token y, para borrar, permiso.
 */
class VentasConfiguradores extends PageController
{
    /** @var list<catalogo_configurador> */
    public array $configuradores = [];
    public ?catalogo_configurador $configurador = null;
    /** @var list<array<string, mixed>> */
    public array $grupos = [];
    /** @var list<array<string, mixed>> */
    public array $opcionales = [];
    /** @var list<array<string, mixed>> */
    public array $flujos = [];
    /** @var list<string> */
    public array $articulos = [];
    /** @var list<array<string, mixed>> opciones de los selectores */
    public array $todos_grupos = [];
    /** @var list<array<string, mixed>> */
    public array $todos_sueltos = [];
    /** @var list<array<string, mixed>> */
    public array $todos_flujos = [];
    /** @var list<array<string, mixed>> */
    public array $familias = [];
    /** @var array<int, int> id_configurador => nº de artículos */
    public array $num_articulos = [];
    public bool $allow_delete = false;

    public function __construct()
    {
        parent::__construct('VentasConfiguradores');
        $this->setTemplate('ventas_configuradores');
        $this->allow_delete = $this->user->admin || $this->user->allow_delete_on($this->getPageData()['name']);
    }

    public function getPageData(): array
    {
        return [
            'name' => 'ventas_configuradores',
            'title' => 'Configuradores',
            'menu' => 'catalogo',
            'showonmenu' => true,
            'ordernum' => 107,
        ];
    }

    public function privateCore(&$response, $user, $permissions): void
    {
        $modelo = new catalogo_configurador();
        $id = $this->request->query->getInt('id');
        if ($id > 0) {
            $this->configurador = $modelo->get($id) ?: null;
            if ($this->configurador === null) {
                $this->new_error_msg('Configurador no encontrado.');
            }
        }

        if ($this->request->isMethod('POST')) {
            $this->procesar($this->request->request);
        }

        if ($this->configurador !== null) {
            $this->grupos = $this->configurador->grupos();
            $this->opcionales = $this->configurador->opcionales();
            $this->flujos = $this->configurador->flujos();
            $this->articulos = $this->configurador->articulos();
            $this->cargarOpciones();
        } else {
            $this->configuradores = $modelo->all();
            foreach ($this->rows('SELECT id_configurador, COUNT(*) AS n FROM ' . catalogo_configurador::T_ARTICULOS
                . ' GROUP BY id_configurador;') as $r) {
                $this->num_articulos[(int) $r['id_configurador']] = (int) $r['n'];
            }
        }
    }

    private function procesar(InputBag $post): void
    {
        if (!$this->validateFormToken()) {
            $this->new_error_msg('Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        if ($post->has('nuevo_configurador')) {
            $this->crear($post);
            return;
        }
        if ($post->has('delete')) {
            $this->eliminar($post->getInt('delete'));
            return;
        }
        if ($this->configurador === null) {
            return;
        }

        $c = $this->configurador;
        $min = catalogo_configurador::entero_o_nulo($post->get('cantidad_min', ''));
        $max = catalogo_configurador::entero_o_nulo($post->get('cantidad_max', ''));
        $asignacion = new ConfiguradorAsignacionService();

        $error = match (true) {
            $post->has('save_configurador') => $this->guardarCabecera($post),
            $post->has('set_grupo') => $c->set_grupo($post->getInt('id_grupo'), $post->has('obligatorio'), $post->getInt('orden'), $min, $max),
            $post->has('quitar_grupo') => $c->quitar_grupo($post->getInt('quitar_grupo')) ? '' : 'No se pudo quitar el grupo.',
            $post->has('set_opcional') => $c->set_opcional($post->getInt('id_opcional'), $post->has('obligatorio'), $min, $max),
            $post->has('quitar_opcional') => $c->quitar_opcional($post->getInt('quitar_opcional')) ? '' : 'No se pudo quitar el opcional.',
            $post->has('add_flujo') => $c->add_flujo($post->getInt('id_flujo')),
            $post->has('quitar_flujo') => $c->quitar_flujo($post->getInt('quitar_flujo')) ? '' : 'No se pudo quitar la regla.',
            $post->has('quitar_articulo') => $asignacion->quitar((int) $c->id, (string) $post->get('quitar_articulo')),
            $post->has('asignar_articulos') => $this->asignarEnBloque(
                $asignacion->asignar((int) $c->id, preg_split('/[\s,;]+/', (string) $post->get('referencias', '')) ?: [])
            ),
            $post->has('asignar_familia') => $this->asignarEnBloque(
                $asignacion->asignar_familia((int) $c->id, (string) $post->get('codfamilia', ''))
            ),
            default => null,
        };

        if ($error === '') {
            $this->new_message('Configurador guardado.');
        } elseif ($error !== null) {
            $this->new_error_msg($error);
        }
    }

    private function crear(InputBag $post): void
    {
        $c = new catalogo_configurador();
        $c->codigo = (string) $post->get('codigo', '');
        $c->nombre = (string) $post->get('nombre', '');
        if (!$c->save()) {
            $this->new_error_msg('No se pudo crear el configurador.');
            return;
        }

        $this->redirect('ventas_configuradores&id=' . (int) $c->id);
    }

    private function guardarCabecera(InputBag $post): string
    {
        $c = $this->configurador;
        $c->codigo = (string) $post->get('codigo', $c->codigo);
        $c->nombre = (string) $post->get('nombre', $c->nombre);
        $c->descripcion = (string) $post->get('descripcion', '');
        $c->codigo_externo = (string) $post->get('codigo_externo', '');
        $c->activo = $post->has('activo');

        return $c->save() ? '' : 'No se pudo guardar el configurador.';
    }

    /** @param array{0:string, 1:array<string, int>} $resultado */
    private function asignarEnBloque(array $resultado): ?string
    {
        [$error, $cuenta] = $resultado;
        if ($error !== '') {
            return $error;
        }
        $this->new_message(ConfiguradorAsignacionService::resumen($cuenta));

        return null;
    }

    private function eliminar(int $id): void
    {
        if (!$this->allow_delete) {
            $this->new_error_msg('No tienes permiso para eliminar configuradores.');
            return;
        }

        $c = (new catalogo_configurador())->get($id);
        if (!$c) {
            $this->new_error_msg('Configurador no encontrado.');
            return;
        }

        if ($c->delete()) {
            $this->new_message('Configurador ' . $c->codigo . ' eliminado. Sus artículos ya no lo usan.');
            $this->configurador = null;
        } else {
            $this->new_error_msg('No se pudo eliminar el configurador.');
        }
    }

    private function cargarOpciones(): void
    {
        $this->todos_grupos = $this->rows('SELECT id, codigo, nombre FROM catalogo_opcional_grupos ORDER BY nombre ASC;');
        $this->todos_sueltos = $this->rows('SELECT o.id, o.codigo, o.nombre FROM catalogo_opcionales o'
            . ' WHERE NOT EXISTS (SELECT 1 FROM catalogo_opcional_grupo_rel r WHERE r.id_opcional = o.id)'
            . ' ORDER BY o.nombre ASC LIMIT 2000;');
        $this->todos_flujos = $this->rows('SELECT id, codigo, nombre FROM catalogo_flujos ORDER BY codigo ASC;');
        $this->familias = $this->rows('SELECT codfamilia, descripcion FROM familias ORDER BY descripcion ASC;');
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $data = $this->db->select($sql);

        return is_array($data) ? $data : [];
    }
}
