<?php
declare(strict_types=1);
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\Plugins\catalogo_core\Controller;

require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo_rel.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional_grupo.php';
require_once FS_FOLDER . '/model/fs_extension.php';
require_once FS_FOLDER . '/src/Controller/PageController.php';

use FSFramework\Controller\PageController;
use FSFramework\model\catalogo_articulo_opcional_grupo;
use FSFramework\model\catalogo_configurador;
use FSFramework\model\catalogo_idioma;
use FSFramework\model\catalogo_opcional;
use FSFramework\model\catalogo_opcional_grupo;
use FSFramework\model\catalogo_opcional_grupo_rel;
use Symfony\Component\HttpFoundation\Request;

class VentasOpcionalGrupo extends PageController
{
    public ?catalogo_opcional_grupo $grupo = null;
    public bool $is_new = true;
    public bool $allow_delete = false;
    /** @var array<int, catalogo_opcional> */
    public array $opcionales = [];
    /** @var array<int, catalogo_opcional> */
    public array $opcionales_disponibles = [];
    /** @var array<int, string> id_opcional => código externo del valor en este grupo */
    public array $codigos_externos = [];
    /** @var array<int, \articulo> */
    public array $articulos = [];
    /** @var array<int, catalogo_idioma> Idiomas activos (los de opciones_catalogo). */
    public array $idiomas = [];
    /** Idioma por defecto configurado: su nombre vive en la columna base. */
    public string $codidioma_edit = '';
    /** @var array<string, object|array<string, mixed>> Prefill del editor por codidioma. */
    public array $idiomas_grupo = [];

    public function __construct()
    {
        parent::__construct('VentasOpcionalGrupo');
        $this->setTemplate('ventas_opcional_grupo');
        $this->allow_delete = $this->user->admin || $this->user->allow_delete_on($this->getPageData()['name']);
        $this->loadExtensions();
    }

    public function getPageData(): array
    {
        return [
            'name' => 'ventas_opcional_grupo',
            'title' => 'Grupo de opcionales',
            'menu' => 'catalogo',
            'showonmenu' => false,
            'ordernum' => 107,
        ];
    }

    /**
     * Language registry seam. Overridable so the editor language block can be
     * exercised without a database.
     */
    protected function idioma_registry_model()
    {
        return new catalogo_idioma();
    }

    private function loadIdiomas(): void
    {
        $registry = $this->idioma_registry_model();
        $registry->ensure_defaults();
        $this->idiomas = $registry->all_activos();
        $this->codidioma_edit = (string) $registry->get_effective_default_code();
    }

    /**
     * Prefill uniforme: el idioma por defecto sale siempre de la columna base;
     * el resto, de su fila hija.
     */
    private function loadIdiomasGrupo(): void
    {
        $this->idiomas_grupo = [];

        if (
            $this->grupo === null
            || $this->is_new
            || $this->grupo->codigo === null
            || $this->grupo->codigo === ''
        ) {
            return;
        }

        foreach ($this->grupo->get_idiomas() as $row) {
            $this->idiomas_grupo[(string) $row->codidioma] = $row;
        }

        if ($this->codidioma_edit !== '') {
            $this->idiomas_grupo[$this->codidioma_edit] = [
                'codidioma' => $this->codidioma_edit,
                'nombre' => (string) $this->grupo->nombre,
            ];
        }
    }

    /**
     * Persiste el nombre de los idiomas NO por defecto (`idioma_nombre[cod]`).
     * El por defecto ya se reflejó en la columna base antes de save().
     */
    private function guardarIdiomas(Request $request): bool
    {
        if ($this->grupo === null) {
            return true;
        }

        $ok = true;
        foreach ((array) $request->request->all('idioma_nombre') as $codidioma => $nombre) {
            $codidioma = trim((string) $codidioma);
            if ($codidioma === '' || $codidioma === $this->codidioma_edit) {
                continue;
            }

            $ok = $this->grupo->set_idioma($codidioma, (string) $nombre) && $ok;
        }

        return $ok;
    }

    public function privateCore(&$response, $user, $permissions): void
    {
        $this->loadIdiomas();
        $id = $this->request->query->getInt('id');
        if ($id > 0) {
            $model = new catalogo_opcional_grupo();
            $item = $model->get($id);
            if ($item) {
                $this->grupo = $item;
                $this->is_new = false;
            } else {
                $this->new_error_msg('Grupo no encontrado.');
                return;
            }
        } else {
            $model = new catalogo_opcional_grupo();
            $this->grupo = $model;
            $this->grupo->codigo = $model->get_new_codigo();
            $this->is_new = true;
        }

        if ($this->request->request->has('save_grupo')) {
            $this->guardarGrupo($this->request);
        } elseif ($this->request->request->has('add_opcional_grupo')) {
            $this->addOpcionalAlGrupo($this->request);
        } elseif ($this->request->request->has('remove_opcional_grupo')) {
            $this->removeOpcionalDelGrupo($this->request);
        } elseif ($this->request->request->has('set_codigo_externo_miembro')) {
            $this->guardarCodigoExternoMiembro($this->request);
        } elseif ($this->request->request->has('delete') && $this->allow_delete) {
            $this->eliminarGrupo($this->request);
        }

        if ($this->grupo !== null && !$this->is_new) {
            $this->loadGrupoRelations();
        }

        $this->loadIdiomasGrupo();
    }

    private function loadGrupoRelations(): void
    {
        if ($this->grupo === null) {
            return;
        }

        $this->opcionales = $this->grupo->get_opcionales();
        $this->codigos_externos = (new catalogo_opcional_grupo_rel())
            ->codigos_externos_for_grupos([(int) $this->grupo->id])[(int) $this->grupo->id] ?? [];

        $asignados = [];
        foreach ($this->opcionales as $opcional) {
            $asignados[(int) $opcional->id] = true;
        }

        $opcionalModel = new catalogo_opcional();
        $this->opcionales_disponibles = [];
        foreach ($opcionalModel->all_not_in_grupo((int) $this->grupo->id, 0, 500) as $opcional) {
            if (!isset($asignados[(int) $opcional->id])) {
                $this->opcionales_disponibles[] = $opcional;
            }
        }

        $rel = new catalogo_articulo_opcional_grupo();
        $this->articulos = $rel->get_articulos_from_grupo((int) $this->grupo->id);
    }

    private function loadExtensions(): void
    {
        $pageName = $this->getPageData()['name'];
        $fsext = new \fs_extension();
        foreach ($fsext->all() as $ext) {
            if (!in_array($ext->to, [null, $pageName], true)) {
                continue;
            }

            if ($ext->type !== 'config' && !$this->user->have_access_to($ext->from)) {
                continue;
            }

            $this->extensions[] = $ext;
        }
    }

    private function guardarGrupo(Request $request): void
    {
        if (!$this->validateFormToken() || $this->grupo === null) {
            $this->new_error_msg('Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        $codigo = trim((string) $request->request->get('scodigo', ''));
        if ($codigo === '') {
            $codigo = $this->grupo->get_new_codigo();
        }

        $this->grupo->codigo = $codigo;
        // Semántica espejo: el idioma por defecto configurado es la columna base.
        $idiomaNombres = (array) $request->request->all('idioma_nombre');
        if ($this->codidioma_edit !== '' && array_key_exists($this->codidioma_edit, $idiomaNombres)) {
            $this->grupo->nombre = (string) $idiomaNombres[$this->codidioma_edit];
        } else {
            $this->grupo->nombre = (string) $request->request->get('snombre', '');
        }
        $this->grupo->orden = $request->request->getInt('sorden');
        $this->grupo->exclusivo = $request->request->has('sexclusivo');
        $this->grupo->activo = $request->request->has('sactivo');
        $this->grupo->codigo_externo = (string) $request->request->get('scodigo_externo', '');
        // Unidades del grupo (CFG-24): vacío = sin rango.
        $this->grupo->cantidad_min = catalogo_configurador::entero_o_nulo($request->request->get('scantidad_min', ''));
        $this->grupo->cantidad_max = catalogo_configurador::entero_o_nulo($request->request->get('scantidad_max', ''));
        $this->grupo->codigo_externo_cantidad = (string) $request->request->get('scodigo_externo_cantidad', '');

        if (!$this->grupo->save()) {
            $this->new_error_msg('No se pudo guardar el grupo.');
            return;
        }

        if (!$this->guardarIdiomas($request)) {
            $this->new_error_msg('No se pudieron guardar los idiomas del grupo.');
        }

        $this->new_message('Grupo ' . $this->grupo->codigo . ' guardado correctamente.');
        $this->is_new = false;

        if ($this->request->query->getInt('id') !== (int) $this->grupo->id) {
            $this->redirect('ventas_opcional_grupo&id=' . (int) $this->grupo->id);
        }
    }

    private function addOpcionalAlGrupo(Request $request): void
    {
        if (!$this->validateFormToken() || $this->is_new || $this->grupo === null) {
            return;
        }

        $idOpcional = $request->request->getInt('id_opcional');
        if ($idOpcional <= 0) {
            return;
        }

        $opcional = new catalogo_opcional();
        $item = $opcional->get($idOpcional);
        if (!$item) {
            $this->new_error_msg('Opcional no encontrado.');
            return;
        }

        if ($item->add_to_grupo((int) $this->grupo->id)) {
            $this->new_message('Opcional ' . $item->codigo . ' añadido al grupo.');
            return;
        }

        $errors = $item->get_errors();
        if ($errors !== []) {
            $this->new_error_msg((string) $errors[0]);
            return;
        }

        $this->new_error_msg('No se pudo añadir el opcional al grupo.');
    }

    private function removeOpcionalDelGrupo(Request $request): void
    {
        if (!$this->validateFormToken() || $this->is_new || $this->grupo === null) {
            return;
        }

        $idOpcional = $request->request->getInt('id_opcional');
        if ($idOpcional <= 0) {
            return;
        }

        $opcional = new catalogo_opcional();
        $item = $opcional->get($idOpcional);
        if (!$item || !in_array((int) $this->grupo->id, $item->grupo_ids(), true)) {
            $this->new_error_msg('Opcional no encontrado en este grupo.');
            return;
        }

        if ($item->remove_from_grupo((int) $this->grupo->id)) {
            $this->new_message('Opcional ' . $item->codigo . ' quitado del grupo.');
            return;
        }

        $this->new_error_msg('No se pudo quitar el opcional del grupo.');
    }

    private function guardarCodigoExternoMiembro(Request $request): void
    {
        if (!$this->validateFormToken() || $this->is_new || $this->grupo === null) {
            $this->new_error_msg('Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        $error = (new catalogo_opcional_grupo_rel())->set_codigo_externo(
            $request->request->getInt('id_opcional'),
            (int) $this->grupo->id,
            (string) $request->request->get('codigo_externo', '')
        );
        if ($error !== '') {
            $this->new_error_msg($error);
            return;
        }

        $this->new_message('Código externo guardado.');
    }

    private function eliminarGrupo(Request $request): void
    {
        if (!$this->validateFormToken() || $this->is_new || $this->grupo === null) {
            return;
        }

        $id = $request->request->getInt('delete');
        if ($id !== (int) $this->grupo->id) {
            return;
        }

        if ($this->grupo->delete()) {
            $this->new_message('Grupo eliminado.');
            $this->redirect('ventas_opcional_grupos');
        } else {
            $this->new_error_msg('No se pudo eliminar el grupo.');
        }
    }
}
