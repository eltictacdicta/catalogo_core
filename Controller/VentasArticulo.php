<?php
declare(strict_types=1);
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
 * Copyright (C) 2014-2017 Carlos Garcia Gomez <neorazorx@gmail.com>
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

namespace FSFramework\Plugins\catalogo_core\Controller;

require_once FS_FOLDER . '/plugins/catalogo_core/model/core/articulo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/familia.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/fabricante.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/impuesto.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_idioma.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_lista_precio.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_familia_estructura.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/CatalogoOptions.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo_rel.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_componente.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/OpcionalComposicionService.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_articulo_opcional_grupo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_tarifa.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_familia.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_tarifa_articulo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_tarifa_familia.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_tarifa_etiqueta_familia.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_tarifa_articulo_etiqueta.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_articulo_imagen.php';
require_once FS_FOLDER . '/plugins/catalogo_core/extras/CaracteristicaHookContextTrait.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/CaracteristicaResolver.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/CaracteristicaValorStore.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorService.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ArticuloOpcionalAsignacionService.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorAsignacionService.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_flujo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_flujo_articulo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/QuitarOpcionalArticulo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/AltaOpcionalArticulo.php';
require_once FS_FOLDER . '/model/fs_extension.php';
require_once FS_FOLDER . '/src/Controller/PageController.php';

use FSFramework\Event\FSEventDispatcher;
use FSFramework\Controller\PageController;
use FSFramework\Core\Html;
use FSFramework\model\catalogo_articulo_familia_estructura;
use FSFramework\model\catalogo_articulo_opcional;
use FSFramework\model\catalogo_articulo_opcional_grupo;
use FSFramework\model\catalogo_configurador;
use FSFramework\model\catalogo_flujo;
use FSFramework\model\catalogo_flujo_articulo;
use FSFramework\model\tarif_opcional;
use FSFramework\Plugins\catalogo_core\Services\AltaOpcionalArticulo;
use FSFramework\Plugins\catalogo_core\Services\QuitarOpcionalArticulo;
use FSFramework\model\catalogo_idioma;
use FSFramework\model\catalogo_lista_precio;
use FSFramework\model\catalogo_opcional;
use FSFramework\model\catalogo_opcional_componente;
use FSFramework\Plugins\catalogo_core\Services\OpcionalComposicionService;
use FSFramework\model\catalogo_opcional_grupo;
use FSFramework\model\tarif_articulo_imagen;
use FSFramework\model\tarif_tarifa;
use FSFramework\model\tarif_tarifa_articulo;
use FSFramework\model\tarif_tarifa_articulo_etiqueta;
use FSFramework\model\tarif_tarifa_etiqueta_familia;
use FSFramework\model\tarif_tarifa_familia;
use FSFramework\Plugins\catalogo_core\Event\ArticlePermissionFilterEvent;
use FSFramework\Plugins\catalogo_core\Services\CatalogoOptions;
use FSFramework\Plugins\catalogo_core\Services\CaracteristicaResolver;
use FSFramework\Plugins\catalogo_core\Services\CaracteristicaValorStore;
use FSFramework\Translation\FSTranslator;
use Symfony\Component\HttpFoundation\Request;

class VentasArticulo extends PageController
{
    use \CaracteristicaHookContextTrait;

    public ?\articulo $articulo = null;
    public array $familias = [];
    public array $fabricantes = [];
    public array $impuestos = [];
    public array $idiomas = [];

    /**
     * Language shown first in the editor's selector (GDI-11). Every active
     * language is rendered and switched client-side; this only picks the
     * visible one, so the editor reopens on the language that was being edited.
     */
    public string $codidioma = '';

    /**
     * Each language's OWN texts, keyed by codidioma, without the read fallback
     * chain: saving the editor must never materialise another language's text.
     *
     * @var array<string, array{descripcion: string, descripcion_larga: string}>
     */
    public array $descripciones_idioma = [];
    public array $articulo_opcionales = [];
    /**
     * Composición (lote o alternativa) de los opcionales sueltos, por id (OCO-01).
     *
     * @var array<int, array{tipo: string, componentes: list<array{referencia: string, cantidad: int}>}>
     */
    public array $composiciones = [];
    /** Configurador del artículo (CFG-19) y lo que aporta sin estar asignado directamente. */
    public ?catalogo_configurador $configurador_articulo = null;
    /** @var list<catalogo_configurador> */
    public array $configuradores_disponibles = [];
    /** @var list<array<string, mixed>> */
    public array $heredados_grupos = [];
    /** @var list<array<string, mixed>> */
    public array $heredados_sueltos = [];

    /** @var array<string, mixed>|null desglose del configurador para este artículo (CFG-34) */
    public ?array $desglose_configurador = null;

    /**
     * Reglas que aplican al artículo: las del configurador y las de su familia
     * se ven aquí y se editan donde viven; las propias del artículo se asignan
     * y quitan desde la pestaña.
     *
     * @var list<array<string, mixed>>
     */
    public array $flujos_configurador = [];
    /** @var list<array<string, mixed>> */
    public array $flujos_familia = [];
    /** @var list<array<string, mixed>> */
    public array $flujos_articulo = [];
    /** @var list<array<string, mixed>> reglas que se pueden asignar al artículo */
    public array $flujos_disponibles = [];

    /**
     * Fichas («chips») de los opcionales que ve el artículo con configurador,
     * como en la celda del catálogo: id => {id, nombre, codigo, precio, propio}.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $chips = [];
    /** @var list<array{id:int, nombre:string}> desactivados solo en este artículo (regla OCU_), reactivables */
    public array $desactivados = [];
    /** @var list<array{id:int, nombre:string, activado:bool}> desactivados en todo el configurador (regla OCC_); activado = aquí sí (MOS_) */
    public array $desactivados_configurador = [];
    /** @var array<string, mixed> datos del modal «Quitar opcional» */
    public array $quitar = [];
    /** @var array<string, mixed> datos del modal «Añadir opcional» */
    public array $alta = [];
    /** @var list<array{id:int, codigo:string, nombre:string}> resultados del buscador del alta */
    public array $busqueda = [];

    /**
     * Con configurador, la ficha no edita opciones: lo asignado al artículo se
     * ve y solo se puede quitar; el resto se edita en el configurador.
     */
    public const ACCIONES_SIN_CONFIGURADOR = [
        'add_opcional_articulo', 'add_grupo_articulo', 'editar_composicion', 'desglosar_lote',
        'convertir_alternativa', 'toggle_obligatorio_grupo', 'toggle_obligatorio_opcional',
        'set_cantidad_max_opcional', 'set_cantidad_min_opcional', 'set_rango_grupo',
        'crear_opcional_rapido', 'copiar_configuracion',
    ];

    /** @var array<int, object> grupos asignados al artículo, por id (controles de la lista única, CFG-35) */
    public array $grupos_directos = [];

    /** @var array<int, object> sueltos asignados al artículo, por id */
    public array $opcionales_directos = [];

    /** @var list<object> asignados que el desglose no muestra (grupo sin opcionales activos, opcional inactivo) */
    public array $grupos_sin_desglose = [];

    /** @var list<object> */
    public array $opcionales_sin_desglose = [];

    /** @var array<int, int> id_opcional => máximo por producto de los sueltos */
    public array $cantidades_max = [];
    /** @var array<int, ?int> id_opcional => mínimo por producto de los sueltos (null = se hereda) */
    public array $cantidades_min = [];
    /** @var array<int, array{0:?int, 1:?int}> id_grupo => rango de unidades en este artículo (null = se hereda) */
    public array $rangos_grupo = [];
    public array $articulo_grupos = [];
    public array $opcionales_disponibles = [];
    public array $grupos_disponibles = [];
    public string $lista_precio_defecto = catalogo_lista_precio::DEFAULT_CODE;
    public bool $allow_delete = false;

    // WU-2 absorbed state (ported 1:1 from tarifario's tarif_articulo_edit).
    public string $codtarifa = '';

    /**
     * Tarifa resolved for this render (AD-4); null when no active tarifa
     * exists. The view reads `$tarifa_seleccionada.codtarifa` to mark the
     * selector and to scope the per-tarifa pane (ART-09/ART-11).
     *
     * @var tarif_tarifa|null
     */
    public ?tarif_tarifa $tarifa_seleccionada = null;

    public array $tarifas = [];
    public array $imagenes = [];
    public array $articulo_etiquetas_disponibles = [];
    public array $articulo_etiquetas_seleccionadas = [];
    public bool $puede_editar = false;

    /** TRUE once an htmx fragment response was echoed; run() then skips the page. */
    protected bool $htmxHandled = false;

    /** TRUE al devolver la pestaña como fragmento htmx: el usuario está en ella. */
    public bool $opcionales_pane_activo = false;

    /** @var array<string, mixed>|null resultado del simulador del configurador (CFG-11) */
    public ?array $simulacion = null;
    /** @var list<catalogo_lista_precio> listas activas que ofrece el simulador */
    public array $sim_listas = [];
    public string $sim_codlista = '';

    /**
     * Family-structure capability flag (familias-jerarquia D3 lifecycle gate).
     * With the flag off the assignment block is neither rendered nor written.
     */
    public bool $family_structure = false;

    /** @var list<catalogo_lista_precio> active lists offered by the assignment selector */
    public array $listas_estructura = [];

    /** Price list the assignment block is scoped to (?codlista=), '' when none. */
    public string $codlista_estructura = '';

    /**
     * Assignment of the current article on the selected list only
     * (R-FJ-003 scenario 2: another list's assignment is never exposed).
     *
     * @var catalogo_articulo_familia_estructura|null
     */
    public ?catalogo_articulo_familia_estructura $asignacion_familia = null;

    public function __construct()
    {
        parent::__construct('VentasArticulo');
        $this->setTemplate('ventas_articulo');
        $this->allow_delete = $this->user->admin || $this->user->allow_delete_on($this->getPageData()['name']);
        $this->loadExtensions();
    }

    public function getPageData(): array
    {
        return [
            'name' => 'ventas_articulo',
            'title' => 'Artículo',
            'menu' => 'catalogo',
            'showonmenu' => false,
            'ordernum' => 125,
        ];
    }

    public function url(): string
    {
        if ($this->articulo !== null && $this->articulo->referencia !== null && $this->articulo->referencia !== '') {
            return $this->articulo->url();
        }

        return parent::url();
    }

    public function run(): void
    {
        $pageData = $this->getPageData();
        $this->title = $pageData['title'] ?? $this->className;

        $this->privateCore($this->response, $this->user, $this->permissions);

        if ($this->htmxHandled) {
            return;
        }

        if ($this->isAjaxRequest() && $this->request->query->get('partial') === 'configurador_simulador') {
            $this->renderSimulador();

            return;
        }
        $parcial = $this->isAjaxRequest() ? (string) $this->request->query->get('partial', '') : '';
        if (in_array($parcial, ['quitar_opcional', 'alta_opcional', 'buscar_opcionales'], true)) {
            $this->renderModalOpcional($parcial);

            return;
        }

        if ($this->isOpcionalesPartialRequest()) {
            if ($this->shouldRenderOpcionalesPartial()) {
                $this->renderOpcionalesPartial();
            } else {
                $this->sendAjaxJson([
                    'ok' => false,
                    'message' => 'Artículo no encontrado.',
                ], 404);
            }

            return;
        }

        if ($this->getTemplate() !== false) {
            $templateName = $this->getTemplate() ?? $this->className;
            echo Html::render($templateName, [
                'fsc' => $this,
                'user' => $this->user,
                'empresa' => $this->empresa,
                'i18n' => new FSTranslator(),
            ]);
        }
    }

    public function privateCore(&$response, $user, $permissions): void
    {
        $this->articulo = $this->articulo_model();

        $ref = $this->resolveArticuloReferenciaFromRequest();
        if ($ref !== null) {
            $art = $this->articulo->get($ref);
            if ($art) {
                $this->articulo = $art;
            } else {
                $this->new_error_msg('Artículo no encontrado.');
                return;
            }
        }

        $this->loadFilterOptions();
        $this->loadTarifarioState();
        $this->loadCatalogData();

        $bloqueada = $this->accionBloqueadaPorConfigurador($this->request);
        if ($bloqueada !== null) {
            $this->respondAjax(false, $bloqueada);
        } elseif ($this->request->request->has('quitar_opcional_modo')) {
            $this->quitarOpcionalModal($this->request);
        } elseif ($this->request->request->has('mostrar_opcional')) {
            $this->mostrarOpcional($this->request);
        } elseif ($this->request->request->has('activar_opcional_aqui')) {
            $this->activarOpcionalAqui($this->request);
        } elseif ($this->request->request->has('reactivar_opcional_configurador')) {
            $this->reactivarOpcionalConfigurador($this->request);
        } elseif ($this->request->request->has('alta_opcional_modal')) {
            $this->altaOpcionalModal($this->request);
        } elseif ($this->request->request->has('add_flujo_articulo')) {
            $this->flujoArticulo($this->request, true);
        } elseif ($this->request->request->has('quitar_flujo_articulo')) {
            $this->flujoArticulo($this->request, false);
        } elseif ($this->request->request->has('add_opcional_articulo')) {
            $this->addOpcionalArticulo($this->request);
        } elseif ($this->request->request->has('remove_opcional_articulo')) {
            $this->removeOpcionalArticulo($this->request);
        } elseif ($this->request->request->has('editar_composicion')) {
            $this->composicionOpcional($this->request, 'editar');
        } elseif ($this->request->request->has('desglosar_lote')) {
            $this->composicionOpcional($this->request, 'desglosar');
        } elseif ($this->request->request->has('convertir_alternativa')) {
            $this->composicionOpcional($this->request, 'convertir');
        } elseif ($this->request->request->has('add_grupo_articulo')) {
            $this->addGrupoArticulo($this->request);
        } elseif ($this->request->request->has('remove_grupo_articulo')) {
            $this->removeGrupoArticulo($this->request);
        } elseif ($this->request->request->has('toggle_obligatorio_grupo')) {
            $this->toggleObligatorioGrupo($this->request);
        } elseif ($this->request->request->has('toggle_obligatorio_opcional')) {
            $this->toggleObligatorioOpcional($this->request);
        } elseif ($this->request->request->has('set_cantidad_max_opcional')) {
            $this->setCantidadMaxOpcional($this->request);
        } elseif ($this->request->request->has('crear_opcional_rapido')) {
            $this->crearOpcionalRapido($this->request);
        } elseif ($this->request->request->has('copiar_configuracion')) {
            $this->copiarConfiguracion($this->request);
        } elseif ($this->request->request->has('set_configurador')) {
            $this->setConfigurador($this->request);
        } elseif ($this->request->request->has('set_rango_grupo')) {
            $this->setRangoGrupo($this->request);
        } elseif ($this->request->request->has('set_cantidad_min_opcional')) {
            $this->setCantidadMinOpcional($this->request);
        } elseif ($this->request->request->has('upload_imagen')) {
            $this->uploadImagen($this->articulo);
        } elseif ($this->request->request->has('delete_imagen')) {
            $this->deleteImagen($this->articulo);
        } elseif ($this->request->request->has('destacar_imagen')) {
            $this->destacarImagen($this->articulo);
        } elseif ($this->request->request->has('eliminar_articulo')) {
            $this->eliminarArticulo($this->request);
        } elseif ($this->request->request->has('guardar_asignacion_familia')) {
            $this->guardarAsignacionFamilia($this->request);
        } elseif ($this->request->request->has('sreferencia')) {
            $this->editarArticulo($this->request);
        }

        $this->loadCatalogData();
    }

    /**
     * Loads the tarifario state absorbed from tarif_articulo_edit: active
     * tarifas, the selected codtarifa, the loaded article's images and etiqueta
     * lists, and the neutral permission verdict for the edit surface.
     */
    protected function loadTarifarioState(): void
    {
        $tarifa = $this->tarifa_model();
        $this->tarifas = $tarifa->all_activas();
        $this->codtarifa = $this->resolveCodtarifa();
        $this->resolveTarifaSeleccionada();

        $this->puede_editar = false;
        $this->imagenes = [];
        $this->articulo_etiquetas_disponibles = [];
        $this->articulo_etiquetas_seleccionadas = [];

        if ($this->articulo === null || $this->articulo->referencia === null || $this->articulo->referencia === '') {
            return;
        }

        $this->puede_editar = $this->puedeEditarArticulo($this->articulo->referencia, $this->codtarifa);
        $this->loadImagenes($this->articulo);
        $this->articulo_etiquetas_disponibles = $this->getEtiquetasDisponiblesArticulo();
        $this->articulo_etiquetas_seleccionadas = $this->getEtiquetasSeleccionadasArticulo();
    }

    /**
     * Resolves the active codtarifa for the detail (AD-4): the supplied code is
     * kept only when it is part of the active set, otherwise the default tariff
     * when it is active, otherwise the first active tariff, otherwise ''.
     *
     * Ported 1:1 from tarif_opcional_edit::resolver_tarifa_seleccionada(): a
     * stale or unknown code can never scope the pane to a nonexistent tarifa.
     */
    protected function resolveCodtarifa(): string
    {
        $supplied = $this->suppliedCodtarifa();
        if ($supplied !== '' && $this->findActiveTarifa($supplied) !== null) {
            return $supplied;
        }

        $defecto = $this->tarifa_model()->get_default();
        if ($defecto && $this->findActiveTarifa((string) $defecto->codtarifa) !== null) {
            return (string) $defecto->codtarifa;
        }

        if (count($this->tarifas) > 0) {
            return (string) $this->tarifas[0]->codtarifa;
        }

        return '';
    }

    /**
     * Raw codtarifa supplied by the request (query first, then POST body).
     */
    protected function suppliedCodtarifa(): string
    {
        if ($this->request->query->has('codtarifa')) {
            return (string) $this->request->query->get('codtarifa');
        }

        if ($this->request->request->has('codtarifa')) {
            return (string) $this->request->request->get('codtarifa');
        }

        return '';
    }

    /**
     * The active tarifa matching $codtarifa, or null when it is not active.
     */
    protected function findActiveTarifa(string $codtarifa): ?tarif_tarifa
    {
        foreach ($this->tarifas as $tarifa) {
            if ((string) $tarifa->codtarifa === $codtarifa) {
                return $tarifa;
            }
        }

        return null;
    }

    /**
     * Raw codidioma supplied by the request (posted hidden field first, then the
     * selector's query parameter).
     */
    protected function suppliedCodidioma(Request $request): string
    {
        if ($request->request->has('codidioma')) {
            return (string) $request->request->get('codidioma');
        }

        if ($request->query->has('codidioma')) {
            return (string) $request->query->get('codidioma');
        }

        return '';
    }

    /**
     * Resolves the editor's selected language (GDI-11 / D-05): the supplied code
     * is kept only when it is part of the active set, otherwise the configured
     * effective default. A stale or unknown code can never select a
     * nonexistent/deactivated language, and the result is the single slot the
     * multi-language save writes.
     */
    protected function resolve_codidioma(Request $request): string
    {
        $candidate = $this->suppliedCodidioma($request);
        if ($candidate !== '') {
            foreach ($this->idiomas as $idioma) {
                if ((string) $idioma->codidioma === $candidate) {
                    return $candidate;
                }
            }
        }

        return (string) $this->idioma_model()->get_effective_default_code();
    }

    /**
     * Exposes the resolved tarifa to the view (AD-4). Runs after
     * resolveCodtarifa() normalized $codtarifa, so it only has to confirm the
     * normalized code against the active set; with no active tarifa the
     * selection stays null (ART-11).
     */
    protected function resolveTarifaSeleccionada(): void
    {
        $this->tarifa_seleccionada = $this->codtarifa !== ''
            ? $this->findActiveTarifa($this->codtarifa)
            : null;
    }

    // =====================================================================
    // WU-2 seams (protected, overridable by the DB-free test subclass).
    // =====================================================================

    protected function articulo_model(): \articulo
    {
        return new \articulo();
    }

    protected function idioma_model(): catalogo_idioma
    {
        return new catalogo_idioma();
    }

    protected function tarifa_model(): tarif_tarifa
    {
        return new tarif_tarifa();
    }

    protected function tarifa_articulo_model(): tarif_tarifa_articulo
    {
        return new tarif_tarifa_articulo();
    }

    protected function etiqueta_model(): tarif_tarifa_articulo_etiqueta
    {
        return new tarif_tarifa_articulo_etiqueta();
    }

    protected function etiqueta_familia_model(): tarif_tarifa_etiqueta_familia
    {
        return new tarif_tarifa_etiqueta_familia();
    }

    protected function imagen_model(): tarif_articulo_imagen
    {
        return new tarif_articulo_imagen();
    }

    protected function familia_model(): \familia
    {
        return new \familia();
    }

    protected function lista_precio_model(): catalogo_lista_precio
    {
        return new catalogo_lista_precio();
    }

    protected function articulo_familia_estructura_model(): catalogo_articulo_familia_estructura
    {
        return new catalogo_articulo_familia_estructura();
    }

    protected function catalogo_options(): CatalogoOptions
    {
        return new CatalogoOptions();
    }

    protected function tarifa_familia_model(): tarif_tarifa_familia
    {
        return new tarif_tarifa_familia();
    }

    /**
     * Referencia of the article loaded by the detail page (hook context).
     */
    protected function caracteristicas_host_referencia(): string
    {
        return (string) ($this->articulo?->referencia ?? '');
    }

    /**
     * codfamilia of the article loaded by the detail page (hook context).
     */
    protected function caracteristicas_host_familia(): string
    {
        return (string) ($this->articulo?->codfamilia ?? '');
    }

    /**
     * Tarifa selected by the detail page (hook context).
     */
    protected function caracteristicas_tarifa_seleccionada(): string
    {
        return (string) $this->codtarifa;
    }

    /**
     * Neutral permission gate (AD-W2-2): admins short-circuit, otherwise the
     * plugin-agnostic ArticlePermissionFilterEvent resolves the verdict
     * (default-allow with zero listeners; tarifario's listener enforces RBAC
     * transitively when active).
     */
    protected function puedeEditarArticulo(string $referencia, string $codtarifa): bool
    {
        if (!empty($this->user->admin)) {
            return true;
        }

        $event = new ArticlePermissionFilterEvent(
            $referencia,
            ArticlePermissionFilterEvent::ACTION_EDIT_ARTICLE,
            (string) ($this->user->nick ?? ''),
            $codtarifa
        );

        try {
            FSEventDispatcher::getInstance()->dispatch($event, ArticlePermissionFilterEvent::NAME);
        } catch (\Throwable $e) {
            error_log('ArticlePermissionFilterEvent listener error: ' . $e->getMessage());
            return false;
        }

        return $event->isAllowed();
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

    private function loadFilterOptions(): void
    {
        $familia = new \familia();
        $this->familias = $familia->all();

        $fabricante = new \fabricante();
        $this->fabricantes = $fabricante->all();

        $impuesto = new \impuesto();
        $this->impuestos = $impuesto->all();
    }

    protected function editarArticulo(Request $request): void
    {
        if (!$this->validateFormToken()) {
            $this->new_error_msg('Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        $referencia = (string) $request->request->get('sreferencia', '');
        if (!$this->puedeEditarArticulo($referencia, $this->codtarifa)) {
            $this->new_error_msg('No tienes permiso para editar este artículo.');
            return;
        }

        $art = $this->articulo->get($referencia);

        if (!$art) {
            $art = $this->articulo_model();
            $art->referencia = $referencia;
        }

        // Reference rename rides a distinct field so a plain field save never
        // renames by accident (AD-W2-2). A rejected rename aborts before save.
        $nuevaReferencia = trim((string) $request->request->get('snueva_referencia', $referencia));
        if ($nuevaReferencia !== '' && $nuevaReferencia !== $art->referencia) {
            if (!$art->set_referencia($nuevaReferencia)) {
                $this->new_error_msg('No se pudo cambiar la referencia del artículo.');
                return;
            }
        }

        // AD-5 (C1): with an active tarifa selected the per-tarifa price row is
        // the truth, so the base price must not be overwritten from the form.
        // With no active tarifa (codtarifa === '', normalized by AD-4) the
        // base-price path is unchanged and pvp stays editable (ART-01/ART-11).
        if ($this->codtarifa === '') {
            $art->pvp = (float) $request->request->get('spvp', 0);
        }

        $codfamilia = $request->request->get('scodfamilia');
        $art->codfamilia = ($codfamilia !== null && $codfamilia !== '') ? (string) $codfamilia : null;

        $codfabricante = $request->request->get('scodfabricante');
        $art->codfabricante = ($codfabricante !== null && $codfabricante !== '') ? (string) $codfabricante : null;

        $codimpuesto = $request->request->get('scodimpuesto');
        $art->codimpuesto = ($codimpuesto !== null && $codimpuesto !== '') ? (string) $codimpuesto : null;

        $art->stockfis = (float) $request->request->get('sstockfis', 0);
        $art->stockmin = (float) $request->request->get('sstockmin', 0);
        $art->stockmax = (float) $request->request->get('sstockmax', 0);

        $art->bloqueado = $request->request->getBoolean('sbloqueado');
        $art->sevende = $request->request->getBoolean('ssevende', true);
        $art->secompra = $request->request->getBoolean('ssecompra', true);
        $art->publico = $request->request->getBoolean('spublico');
        $art->nostock = $request->request->getBoolean('snostock');

        $art->observaciones = (string) $request->request->get('sobservaciones', '');
        $art->codbarras = (string) $request->request->get('scodbarras', '');
        $art->equivalencia = (string) $request->request->get('sequivalencia', '');
        $art->partnumber = (string) $request->request->get('spartnumber', '');

        if ($art->save()) {
            $this->saveMultiidiomaDescriptions($art, $request);

            // A per-tarifa/etiqueta failure reports an error but never discards
            // the successful article save (ART-01/AD-W2-2).
            if (!$this->syncTarifaArticulo($art)) {
                $this->new_error_msg('Datos guardados, pero no se pudo sincronizar el artículo con la tarifa actual.');
                $this->articulo = $art;
                return;
            }

            if (!$this->saveEtiquetasArticulo($art)) {
                $this->new_error_msg('Datos guardados, pero no se pudieron guardar las etiquetas del artículo.');
                $this->articulo = $art;
                return;
            }

            $this->new_message('Artículo ' . $art->referencia . ' guardado correctamente.');
            $this->articulo = $art;
            return;
        }

        $this->new_error_msg('¡Imposible guardar el artículo!');
    }

    /**
     * Sincroniza el artículo con la tarifa activa (ported 1:1 from
     * tarif_articulo_edit::sync_tarifa_articulo_actual).
     *
     * ART-01/ART-02: the per-tarifa visibility is persisted as articulo-scope
     * feature values through the feature store, never on the legacy
     * `tarif_tarifa_articulo` visibility columns. The visibility step is
     * skipped when the request carries no visibility control at all, so a plain
     * article save never clears an existing feature value.
     */
    protected function syncTarifaArticulo(\articulo $art): bool
    {
        if (empty($this->codtarifa) || empty($art->referencia)) {
            return true;
        }

        if (!$this->ensureTarifaFamilyAvailable($art->codfamilia)) {
            return false;
        }

        $this->persist_articulo_visibility((string) $art->referencia, (string) $this->codtarifa);

        $model = $this->tarifa_articulo_model();
        $row = $model->get($this->codtarifa, $art->referencia);

        if ($row) {
            $row->codfamilia = $art->codfamilia;
            return $row->save();
        }

        return false !== $model->add_articulo_to_tarifa($this->codtarifa, $art->referencia, $art->codfamilia);
    }

    /**
     * Feature-value store seam (ART-01/ART-02 write path). Overridable so the
     * per-tarifa visibility persistence is unit-testable without a live
     * database.
     *
     * @return CaracteristicaValorStore
     */
    protected function caracteristica_store()
    {
        return new CaracteristicaValorStore();
    }

    /**
     * Persists the posted `en_tarifa` as an articulo-scope feature value for
     * the tarifa. `en_catalogo` is never written here: it is assigned from
     * tarif_catalogo_view.
     *
     * Best-effort by design: the definitions are registered by the tarifario
     * plugin (`caracteristicas-producto` WU-6), so a catalogo_core-only install
     * has nothing to write and the article save must still succeed. The legacy
     * visibility columns are never touched.
     */
    protected function persist_articulo_visibility(string $referencia, string $codtarifa): void
    {
        if ($referencia === '' || $codtarifa === '') {
            return;
        }

        $request = $this->request;
        if ($request === null) {
            return;
        }

        if (!$request->request->has('en_tarifa')) {
            return;
        }

        $this->caracteristica_store()->assign_bool(
            CaracteristicaResolver::SCOPE_ARTICULO,
            $codtarifa,
            ['referencia' => $referencia],
            'en_tarifa',
            true
        );
    }

    /**
     * Asegura que la familia elegida exista en la tarifa activa, creando sus
     * ancestros para mantener la jerarquía navegable (ported 1:1).
     */
    protected function ensureTarifaFamilyAvailable(?string $codfamilia): bool
    {
        if (empty($this->codtarifa) || empty($codfamilia)) {
            return true;
        }

        $tarifaFamilia = $this->tarifa_familia_model();
        if ($tarifaFamilia->get($this->codtarifa, $codfamilia)) {
            return true;
        }

        $familia = $this->familia_model()->get($codfamilia);
        if (!$familia) {
            return false;
        }

        if (!empty($familia->madre) && !$this->ensureTarifaFamilyAvailable($familia->madre)) {
            return false;
        }

        return false !== $tarifaFamilia->add_familia_to_tarifa(
            $this->codtarifa,
            $codfamilia,
            $familia->madre ?: null
        );
    }

    /**
     * Guarda las etiquetas del artículo para la tarifa activa (ported 1:1):
     * only etiquetas previously defined for the selected family may persist.
     */
    protected function saveEtiquetasArticulo(\articulo $art): bool
    {
        if (empty($this->codtarifa) || empty($art->referencia)) {
            return true;
        }

        $selected = $this->request->request->all('etiquetas');
        if (!is_array($selected)) {
            $selected = [];
        }

        if (empty($art->codfamilia)) {
            return $this->etiqueta_model()->replace_etiquetas_articulo(
                $this->codtarifa,
                $art->referencia,
                []
            );
        }

        $allowed = $this->etiqueta_familia_model()->get_etiquetas_familia($this->codtarifa, $art->codfamilia);
        $allowedIndex = [];
        foreach ((array) $allowed as $tag) {
            $allowedIndex[(string) $tag] = true;
        }

        $filtered = [];
        foreach ($selected as $tag) {
            $tag = trim((string) $tag);
            if ($tag !== '' && isset($allowedIndex[$tag])) {
                $filtered[] = $tag;
            }
        }

        return $this->etiqueta_model()->replace_etiquetas_articulo(
            $this->codtarifa,
            $art->referencia,
            $filtered
        );
    }

    /**
     * Etiquetas definidas para la familia actual del artículo en la tarifa
     * seleccionada (view API, ported 1:1).
     *
     * @return array
     */
    public function getEtiquetasDisponiblesArticulo(): array
    {
        if (empty($this->articulo) || empty($this->articulo->codfamilia) || empty($this->codtarifa)) {
            return [];
        }

        return $this->etiqueta_familia_model()->get_etiquetas_familia(
            $this->codtarifa,
            $this->articulo->codfamilia
        );
    }

    /**
     * Etiquetas actualmente asignadas al artículo en la tarifa seleccionada
     * (view API, ported 1:1).
     *
     * @return array
     */
    public function getEtiquetasSeleccionadasArticulo(): array
    {
        if (empty($this->articulo) || empty($this->articulo->referencia) || empty($this->codtarifa)) {
            return [];
        }

        return $this->etiqueta_model()->get_etiquetas_articulo(
            $this->codtarifa,
            $this->articulo->referencia
        );
    }

    // =====================================================================
    // Images entry point (ported 1:1 from tarif_articulo_edit, AD-W2-7).
    // =====================================================================

    protected function loadImagenes(\articulo $art): void
    {
        if (empty($art->referencia)) {
            $this->imagenes = [];
            return;
        }

        $this->imagenes = $this->imagen_model()->all_from_articulo($art->referencia);
    }

    protected function uploadImagen(\articulo $art): void
    {
        if (!$this->validateFormToken()) {
            $this->new_error_msg('Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        if (!$this->puedeEditarArticulo((string) $art->referencia, $this->codtarifa)) {
            $this->new_error_msg('No tienes permiso para modificar este artículo.');
            return;
        }

        if (!isset($_FILES['imagen']) || $_FILES['imagen']['error'] !== UPLOAD_ERR_OK) {
            $this->new_error_msg('Error al subir la imagen.');
            return;
        }

        $imagesPath = tarif_articulo_imagen::IMAGES_DIR;
        if (!file_exists($imagesPath) && !@mkdir($imagesPath, 0755, true)) {
            $this->new_error_msg('No se pudo crear el directorio de imágenes. Verifica los permisos del servidor.');
            return;
        }

        if (!is_writable($imagesPath)) {
            $this->new_error_msg('El directorio de imágenes no tiene permisos de escritura: ' . $imagesPath);
            return;
        }

        $imagen = tarif_articulo_imagen::upload((string) $art->referencia, $_FILES['imagen']);
        if ($imagen) {
            $this->new_message('Imagen subida correctamente.');
        } else {
            $this->new_error_msg('Error al guardar la imagen. Asegúrate de que sea un archivo de imagen válido (JPG, PNG, GIF o WEBP).');
        }

        $this->respondHtmx(true, 'Imagen procesada.');
    }

    protected function deleteImagen(\articulo $art): void
    {
        if (!$this->validateFormToken()) {
            $this->new_error_msg('Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        if (!$this->allow_delete) {
            $this->new_error_msg('No tienes permiso para eliminar.');
            return;
        }

        if (!$this->puedeEditarArticulo((string) $art->referencia, $this->codtarifa)) {
            $this->new_error_msg('No tienes permiso para modificar este artículo.');
            return;
        }

        $id = (int) $this->request->request->get('delete_imagen', 0);
        $imagen = $this->imagen_model()->get($id);

        if ($imagen && $imagen->referencia == $art->referencia) {
            if ($imagen->delete()) {
                $this->new_message('Imagen eliminada correctamente.');
                $this->respondHtmx(true, 'Imagen eliminada correctamente.');
            } else {
                $this->new_error_msg('Error al eliminar la imagen.');
            }
            return;
        }

        $this->new_error_msg('Imagen no encontrada.');
    }

    protected function destacarImagen(\articulo $art): void
    {
        if (!$this->validateFormToken()) {
            $this->new_error_msg('Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        if (!$this->puedeEditarArticulo((string) $art->referencia, $this->codtarifa)) {
            $this->new_error_msg('No tienes permiso para modificar este artículo.');
            return;
        }

        $id = (int) $this->request->request->get('destacar_imagen', 0);
        $imagen = $this->imagen_model()->get($id);

        if ($imagen && $imagen->referencia == $art->referencia) {
            if ($imagen->set_destacada()) {
                $this->new_message('Imagen marcada como destacada.');
                $this->respondHtmx(true, 'Imagen marcada como destacada.');
            } else {
                $this->new_error_msg('Error al marcar la imagen como destacada.');
            }
            return;
        }

        $this->new_error_msg('Imagen no encontrada.');
    }

    /**
     * Persists the short / long description pair of every active language the
     * editor posted (GDI-11): all languages are rendered at once and switched
     * client-side, so one save carries them all.
     *
     * Each pair is read from its own `descripcion_<cod>` fields and written to
     * its own slot; a language whose field was not posted is left untouched.
     * The empty-pair clearing decision and the search-cache invalidation live in
     * `articulo::set_descripcion_idioma()` / `articulo_descripcion::save()`
     * (GDI-06, GDI-07); this method does not reimplement them.
     */
    private function saveMultiidiomaDescriptions(\articulo $art, Request $request): void
    {
        if ($art->referencia === null || $art->referencia === '') {
            return;
        }

        foreach ($this->idiomas as $idioma) {
            $codidioma = (string) $idioma->codidioma;
            if (!$request->request->has('descripcion_' . $codidioma)) {
                continue;
            }

            $descripcionLarga = (string) $request->request->get('descripcion_larga_' . $codidioma, '');
            $art->set_descripcion_idioma(
                $codidioma,
                (string) $request->request->get('descripcion_' . $codidioma, ''),
                $descripcionLarga !== '' ? $descripcionLarga : null
            );
        }
    }

    /**
     * Editor prefill. The default language without a row of its own shows the
     * frozen legacy `articulos.descripcion`, exactly what every reader falls
     * back to; any other language without a row stays empty.
     */
    private function loadDescripcionesIdioma(): void
    {
        $this->descripciones_idioma = [];
        if ($this->articulo === null || $this->articulo->referencia === null || $this->articulo->referencia === '') {
            return;
        }

        foreach ($this->articulo->get_descripciones() as $row) {
            $this->descripciones_idioma[(string) $row->codidioma] = [
                'descripcion' => (string) $row->descripcion,
                'descripcion_larga' => (string) ($row->descripcion_larga ?? ''),
            ];
        }

        $defaultCode = (string) $this->idioma_model()->get_effective_default_code();
        if ($defaultCode !== '' && !isset($this->descripciones_idioma[$defaultCode])) {
            $this->descripciones_idioma[$defaultCode] = [
                'descripcion' => (string) $this->articulo->descripcion,
                'descripcion_larga' => '',
            ];
        }
    }

    private function loadCatalogData(): void
    {
        $idioma = $this->idioma_model();
        $idioma->ensure_defaults();
        $this->idiomas = $idioma->all_activos();
        $this->codidioma = $this->resolve_codidioma($this->request);
        $this->loadDescripcionesIdioma();

        $lista = new catalogo_lista_precio();
        $lista->ensure_defaults();
        $defaultLista = $lista->get_default();
        $this->lista_precio_defecto = $defaultLista
            ? (string) $defaultLista->codlista
            : catalogo_lista_precio::DEFAULT_CODE;

        $this->articulo_opcionales = [];
        $this->articulo_grupos = [];
        $this->opcionales_disponibles = [];
        $this->grupos_disponibles = [];

        if ($this->articulo === null || $this->articulo->referencia === null || $this->articulo->referencia === '') {
            return;
        }

        $rel = new catalogo_articulo_opcional();
        $this->articulo_opcionales = $rel->get_opcionales_sueltos_from_articulo($this->articulo->referencia);
        $this->composiciones = (new catalogo_opcional_componente())->para_opcionales(
            array_map(static fn ($o): int => (int) $o->id, $this->articulo_opcionales)
        );
        $this->cantidades_max = $rel->get_cantidades_max_from_articulo((string) $this->articulo->referencia);
        $this->loadRangos();

        $grupoRel = new catalogo_articulo_opcional_grupo();
        $this->articulo_grupos = $grupoRel->get_grupos_from_articulo($this->articulo->referencia);
        // Después de los grupos directos: lo heredado los descuenta.
        $this->loadConfigurador();

        $this->loadOpcionalesDisponibles();
        $this->loadGruposDisponibles();
        $this->loadAsignacionFamilias();
    }

    /**
     * Family assignment block (familias-jerarquia D5, R-FJ-003).
     *
     * Exposes the active price lists, the list the block is scoped to and the
     * current assignment of THIS article on THAT list. The assignment is read
     * with a single query for the article (no per-list round-trip, no N+1) and
     * filtered in memory, so a sibling list's row is never exposed.
     *
     * Inert when `CatalogoOptions::familyStructureEnabled()` is off: no list, no
     * assignment and zero reads.
     */
    protected function loadAsignacionFamilias(): void
    {
        $this->family_structure = $this->catalogo_options()->familyStructureEnabled();
        $this->listas_estructura = [];
        $this->codlista_estructura = '';
        $this->asignacion_familia = null;

        if (!$this->family_structure) {
            return;
        }

        foreach ($this->lista_precio_model()->all() as $lista) {
            if ($lista->activa) {
                $this->listas_estructura[] = $lista;
            }
        }

        $this->codlista_estructura = $this->resolveCodlistaEstructura();

        $referencia = (string) ($this->articulo?->referencia ?? '');
        if ($this->codlista_estructura === '' || $referencia === '') {
            return;
        }

        // ONE query for the article; the selected list scopes the exposed row.
        foreach ($this->articulo_familia_estructura_model()->all_from_article($referencia) as $asignacion) {
            if ((string) $asignacion->codlista === $this->codlista_estructura) {
                $this->asignacion_familia = $asignacion;
                break;
            }
        }
    }

    /**
     * Resolves the list the assignment block is scoped to: the supplied code is
     * kept only when it is an ACTIVE list, otherwise the default list, otherwise
     * the first active list, otherwise '' (mirrors resolveCodtarifa()).
     */
    protected function resolveCodlistaEstructura(): string
    {
        $supplied = $this->suppliedCodlistaEstructura();
        if ($supplied !== '' && $this->findListaEstructura($supplied) !== null) {
            return $supplied;
        }

        foreach ($this->listas_estructura as $lista) {
            if ($lista->por_defecto) {
                return (string) $lista->codlista;
            }
        }

        return $this->listas_estructura === [] ? '' : (string) $this->listas_estructura[0]->codlista;
    }

    /**
     * Raw codlista supplied by the request (query first, then POST body).
     */
    protected function suppliedCodlistaEstructura(): string
    {
        if ($this->request->query->has('codlista')) {
            return trim((string) $this->request->query->get('codlista'));
        }

        if ($this->request->request->has('codlista')) {
            return trim((string) $this->request->request->get('codlista'));
        }

        return '';
    }

    /**
     * The active list matching $codlista, or null when it is not offered.
     */
    protected function findListaEstructura(string $codlista): ?catalogo_lista_precio
    {
        foreach ($this->listas_estructura as $lista) {
            if ((string) $lista->codlista === $codlista) {
                return $lista;
            }
        }

        return null;
    }

    /**
     * The loaded familia matching $codfamilia, or null when it does not exist.
     * Reuses the already-loaded family list, so the guard costs no query.
     */
    protected function findFamilia(string $codfamilia): ?\familia
    {
        foreach ($this->familias as $familia) {
            if ((string) $familia->codfamilia === $codfamilia) {
                return $familia;
            }
        }

        return null;
    }

    /**
     * Family-assignment dispatch helper (D6): the write path reuses the EXISTING
     * event with ACTION_EDIT_ARTICLE + referencia, exactly like the per-list
     * price save. Public static so the dispatch semantics are unit-testable
     * without a Kernel.
     *
     * @return ArticlePermissionFilterEvent|null the dispatched event (null on transport error)
     */
    public static function dispatchFamilyAssignmentFilter(string $referencia, string $nick): ?ArticlePermissionFilterEvent
    {
        $filterEvent = new ArticlePermissionFilterEvent(
            $referencia,
            ArticlePermissionFilterEvent::ACTION_EDIT_ARTICLE,
            $nick
        );

        try {
            FSEventDispatcher::getInstance()->dispatch($filterEvent, ArticlePermissionFilterEvent::NAME);
        } catch (\Throwable $e) {
            error_log('ArticlePermissionFilterEvent listener error: ' . $e->getMessage());
            $filterEvent->deny('permission filter error');
        }

        return $filterEvent;
    }

    /**
     * Upserts the article's family assignment for ONE price list
     * (R-FJ-003): writes `catalogo_articulo_familia_estructura` for
     * (codlista, referencia) only, never a legacy `tarif_*` table.
     *
     * An empty family clears the assignment of the selected list. The permission
     * filter is dispatched BEFORE persistence; a deny blocks the write and
     * surfaces the listener reason. Inert (zero writes) when the family
     * structure flag is off.
     */
    protected function guardarAsignacionFamilia(Request $request): void
    {
        if (!$this->family_structure) {
            return;
        }

        if (!$this->validateFormToken()) {
            $this->new_error_msg('Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        $referencia = (string) ($this->articulo?->referencia ?? '');
        if ($referencia === '') {
            $this->new_error_msg('No se pudo identificar el artículo de la asignación.');
            return;
        }

        $codlista = trim((string) $request->request->get('codlista', ''));
        if ($codlista === '' || $this->findListaEstructura($codlista) === null) {
            $this->new_error_msg('Lista de precio no válida para la asignación.');
            return;
        }

        $filterEvent = self::dispatchFamilyAssignmentFilter($referencia, (string) $this->user->nick);
        if ($filterEvent === null || !$filterEvent->isAllowed()) {
            $this->new_error_msg('No tienes permisos para asignar familias a este artículo: '
                . ($filterEvent !== null ? $filterEvent->getDenialReason() : 'error del filtro'));
            return;
        }

        $model = $this->articulo_familia_estructura_model();
        $codfamilia = trim((string) $request->request->get('codfamilia', ''));

        if ($codfamilia === '') {
            $existing = $model->get($codlista, $referencia);
            if ($existing === false) {
                $this->new_message('El artículo no tenía familia asignada en la lista ' . $codlista . '.');
                return;
            }

            if (!$existing->delete()) {
                $this->new_error_msg('No se pudo quitar la asignación de familia de la lista ' . $codlista . '.');
                return;
            }

            $this->new_message('Asignación de familia eliminada de la lista ' . $codlista . '.');
            return;
        }

        if ($this->findFamilia($codfamilia) === null) {
            $this->new_error_msg('Familia no válida para la asignación.');
            return;
        }

        $asignacion = $model->get($codlista, $referencia);
        if ($asignacion === false) {
            $asignacion = $this->articulo_familia_estructura_model();
        }

        $asignacion->codlista = $codlista;
        $asignacion->referencia = $referencia;
        $asignacion->codfamilia = $codfamilia;
        // en_catalogo is owned by tarif_catalogo_view: new rows keep the model default, existing ones their value.
        $asignacion->en_tarifa = $request->request->getBoolean('en_tarifa');
        $asignacion->orden = $request->request->getInt('orden');

        if (!$asignacion->save()) {
            $this->new_error_msg('No se pudo guardar la asignación de familia de la lista ' . $codlista . '.');
            return;
        }

        $this->new_message('Asignación de familia guardada para la lista ' . $codlista . '.');
    }

    private function loadGruposDisponibles(): void
    {
        $asignados = [];
        foreach ($this->articulo_grupos as $grupo) {
            $asignados[(int) $grupo->id] = true;
        }

        $grupoModel = new catalogo_opcional_grupo();
        $this->grupos_disponibles = [];
        foreach ($grupoModel->all_activos(0, 500) as $grupo) {
            if (!isset($asignados[(int) $grupo->id])) {
                $this->grupos_disponibles[] = $grupo;
            }
        }
    }

    private function loadOpcionalesDisponibles(): void
    {
        $asignados = [];
        foreach ($this->articulo_opcionales as $opcional) {
            $asignados[(int) $opcional->id] = true;
        }

        $opcionalModel = new catalogo_opcional();
        $this->opcionales_disponibles = [];
        foreach ($opcionalModel->all_activos(0, 500) as $opcional) { // también agrupados (OPG-11)
            if (!isset($asignados[(int) $opcional->id])) {
                $this->opcionales_disponibles[] = $opcional;
            }
        }
    }

    private function addOpcionalArticulo(Request $request): void
    {
        if (!$this->validateFormToken()) {
            $this->respondAjax(false, 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        if (!$this->puedeEditarArticulo((string) $request->request->get('sreferencia', ''), $this->codtarifa)) {
            $this->respondAjax(false, 'No tienes permiso para modificar este artículo.');
            return;
        }

        $referencia = (string) $request->request->get('sreferencia', '');
        $idOpcional = $request->request->getInt('id_opcional');
        $art = $this->articulo->get($referencia);

        if (!$art) {
            $this->respondAjax(false, 'Artículo no encontrado.');
            return;
        }

        if ($idOpcional <= 0) {
            $this->respondAjax(false, 'Selecciona un opcional.');
            return;
        }

        $rel = new catalogo_articulo_opcional();
        $obligatorio = $request->request->getBoolean('obligatorio');
        if ($rel->add($referencia, $idOpcional, $obligatorio)) {
            $this->articulo = $art;
            $this->respondAjax(true, 'Opcional añadido correctamente.', ['reload_opcionales_tab' => true]);
            return;
        }

        $errors = $rel->get_errors();
        if ($errors !== []) {
            $this->respondAjax(false, (string) $errors[0]);
            return;
        }

        $this->respondAjax(false, 'No se pudo añadir el opcional.');
    }

    private function addGrupoArticulo(Request $request): void
    {
        if (!$this->validateFormToken()) {
            $this->respondAjax(false, 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        if (!$this->puedeEditarArticulo((string) $request->request->get('sreferencia', ''), $this->codtarifa)) {
            $this->respondAjax(false, 'No tienes permiso para modificar este artículo.');
            return;
        }

        $referencia = (string) $request->request->get('sreferencia', '');
        $idGrupo = $request->request->getInt('id_grupo');
        $art = $this->articulo->get($referencia);

        if (!$art) {
            $this->respondAjax(false, 'Artículo no encontrado.');
            return;
        }

        if ($idGrupo <= 0) {
            $this->respondAjax(false, 'Selecciona un grupo.');
            return;
        }

        $rel = new catalogo_articulo_opcional_grupo();
        $obligatorio = $request->request->getBoolean('obligatorio');
        if ($rel->add($referencia, $idGrupo, $obligatorio)) {
            $this->articulo = $art;
            $this->respondAjax(true, 'Grupo de opcionales añadido correctamente.', ['reload_opcionales_tab' => true]);
            return;
        }

        $this->respondAjax(false, 'No se pudo añadir el grupo de opcionales.');
    }

    private function removeGrupoArticulo(Request $request): void
    {
        if (!$this->validateFormToken()) {
            $this->respondAjax(false, 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        if (!$this->puedeEditarArticulo((string) $request->request->get('sreferencia', ''), $this->codtarifa)) {
            $this->respondAjax(false, 'No tienes permiso para modificar este artículo.');
            return;
        }

        $referencia = (string) $request->request->get('sreferencia', '');
        $idGrupo = $request->request->getInt('id_grupo');
        $art = $this->articulo->get($referencia);

        if (!$art) {
            $this->respondAjax(false, 'Artículo no encontrado.');
            return;
        }

        $rel = new catalogo_articulo_opcional_grupo();
        if ($rel->remove($referencia, $idGrupo)) {
            $this->articulo = $art;
            $this->respondAjax(true, 'Grupo de opcionales eliminado correctamente.', ['reload_opcionales_tab' => true]);
            return;
        }

        $this->respondAjax(false, 'No se pudo eliminar el grupo de opcionales.');
    }

    /**
     * Lotes y alternativas (OCO-05..07): editar la composición, desglosar un
     * lote en sus piezas o convertir una alternativa en un grupo exclusivo.
     */
    private function composicionOpcional(Request $request, string $accion): void
    {
        if (!$this->validateFormToken()) {
            $this->respondAjax(false, 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }
        $referencia = (string) $request->request->get('sreferencia', '');
        if (!$this->puedeEditarArticulo($referencia, $this->codtarifa)) {
            $this->respondAjax(false, 'No tienes permiso para modificar este artículo.');
            return;
        }
        $art = $this->articulo->get($referencia);
        $idOpcional = $request->request->getInt('id_opcional');
        if (!$art || $idOpcional <= 0) {
            $this->respondAjax(false, 'Artículo u opcional no encontrado.');
            return;
        }

        $service = new OpcionalComposicionService();
        $mensaje = '';
        if ($accion === 'editar') {
            $tipo = (string) $request->request->get('composicion_tipo_' . $idOpcional, catalogo_opcional_componente::LOTE);
            $error = $service->editar($idOpcional, $tipo, (string) $request->request->get('composicion_texto_' . $idOpcional, ''));
            $mensaje = 'Composición guardada.';
        } elseif ($accion === 'desglosar') {
            [$mensaje, $error] = $service->desglosar($referencia, $idOpcional);
        } else {
            [$mensaje, $error] = $service->convertir_en_grupo($referencia, $idOpcional, $this->lista_precio_defecto);
        }

        $this->articulo = $art;
        if ($error !== '') {
            $this->respondAjax(false, $error);
            return;
        }
        $this->respondAjax(true, $mensaje, ['reload_opcionales_tab' => true]);
    }

    private function removeOpcionalArticulo(Request $request): void
    {
        if (!$this->validateFormToken()) {
            $this->respondAjax(false, 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        if (!$this->puedeEditarArticulo((string) $request->request->get('sreferencia', ''), $this->codtarifa)) {
            $this->respondAjax(false, 'No tienes permiso para modificar este artículo.');
            return;
        }

        $referencia = (string) $request->request->get('sreferencia', '');
        $idOpcional = $request->request->getInt('id_opcional');
        $art = $this->articulo->get($referencia);

        if (!$art) {
            $this->respondAjax(false, 'Artículo no encontrado.');
            return;
        }

        $rel = new catalogo_articulo_opcional();
        if ($rel->remove($referencia, $idOpcional)) {
            $this->articulo = $art;
            $this->respondAjax(true, 'Opcional eliminado correctamente.', ['reload_opcionales_tab' => true]);
            return;
        }

        $this->respondAjax(false, 'No se pudo eliminar el opcional.');
    }

    private function toggleObligatorioGrupo(Request $request): void
    {
        if (!$this->validateFormToken()) {
            $this->respondToggleObligatorio(false, 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        if (!$this->puedeEditarArticulo((string) $request->request->get('sreferencia', ''), $this->codtarifa)) {
            $this->respondToggleObligatorio(false, 'No tienes permiso para modificar este artículo.');
            return;
        }

        $referencia = (string) $request->request->get('sreferencia', '');
        $idGrupo = $request->request->getInt('id_grupo');
        $obligatorio = $request->request->getBoolean('obligatorio');

        $rel = new catalogo_articulo_opcional_grupo();
        if (!$rel->exists_relation($referencia, $idGrupo)) {
            $this->respondToggleObligatorio(false, 'El grupo no está asignado a este artículo.');
            return;
        }

        if ($rel->set_obligatorio($referencia, $idGrupo, $obligatorio)) {
            $this->respondToggleObligatorio(
                true,
                $obligatorio
                    ? 'Grupo marcado como obligatorio en TPV.'
                    : 'Grupo marcado como opcional en TPV.',
                $obligatorio
            );
            return;
        }

        $this->respondToggleObligatorio(false, 'No se pudo actualizar la obligatoriedad del grupo.');
    }

    private function toggleObligatorioOpcional(Request $request): void
    {
        if (!$this->validateFormToken()) {
            $this->respondToggleObligatorio(false, 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        if (!$this->puedeEditarArticulo((string) $request->request->get('sreferencia', ''), $this->codtarifa)) {
            $this->respondToggleObligatorio(false, 'No tienes permiso para modificar este artículo.');
            return;
        }

        $referencia = (string) $request->request->get('sreferencia', '');
        $idOpcional = $request->request->getInt('id_opcional');
        $obligatorio = $request->request->getBoolean('obligatorio');

        $rel = new catalogo_articulo_opcional();
        if (!$rel->exists_relation($referencia, $idOpcional)) {
            $this->respondToggleObligatorio(false, 'El opcional no está asignado a este artículo.');
            return;
        }

        if ($rel->set_obligatorio($referencia, $idOpcional, $obligatorio)) {
            $this->respondToggleObligatorio(
                true,
                $obligatorio
                    ? 'Opcional marcado como obligatorio en TPV.'
                    : 'Opcional marcado como no obligatorio en TPV.',
                $obligatorio
            );
            return;
        }

        $this->respondToggleObligatorio(false, 'No se pudo actualizar la obligatoriedad del opcional.');
    }

    /** Rangos propios del artículo (CFG-23): una lectura por tabla. */
    private function loadRangos(): void
    {
        $ref = $this->db->var2str((string) $this->articulo->referencia);
        $this->rangos_grupo = [];
        $this->cantidades_min = [];
        $data = $this->db->select('SELECT id_grupo, cantidad_min, cantidad_max FROM ' . catalogo_articulo_opcional_grupo::TABLE . ' WHERE referencia = ' . $ref . ';');
        foreach (is_array($data) ? $data : [] as $r) {
            $this->rangos_grupo[(int) $r['id_grupo']] = [
                catalogo_configurador::entero_o_nulo($r['cantidad_min'] ?? ''),
                catalogo_configurador::entero_o_nulo($r['cantidad_max'] ?? ''),
            ];
        }
        $data = $this->db->select('SELECT id_opcional, cantidad_min FROM ' . catalogo_articulo_opcional::TABLE . ' WHERE referencia = ' . $ref . ';');
        foreach (is_array($data) ? $data : [] as $r) {
            $this->cantidades_min[(int) $r['id_opcional']] = catalogo_configurador::entero_o_nulo($r['cantidad_min'] ?? '');
        }
    }

    private function setRangoGrupo(Request $request): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }

        $error = (new catalogo_articulo_opcional_grupo())->set_rango(
            $referencia,
            $request->request->getInt('id_grupo'),
            catalogo_configurador::entero_o_nulo($request->request->get('cantidad_min', '')),
            catalogo_configurador::entero_o_nulo($request->request->get('cantidad_max', ''))
        );
        $this->respondAjax($error === '', $error ?: 'Rango guardado.', ['reload_opcionales_tab' => true]);
    }

    private function setCantidadMinOpcional(Request $request): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }

        $error = $this->asignacion_service()->set_cantidad_min(
            $referencia,
            $request->request->getInt('id_opcional'),
            (string) $request->request->get('cantidad_min', '')
        );
        $this->respondAjax($error === '', $error ?: 'Mínimo guardado.', ['reload_opcionales_tab' => true]);
    }

    /** Configurador del artículo y lo heredado que no está asignado directamente (solo lectura). */
    private function loadConfigurador(): void
    {
        $modelo = new catalogo_configurador();
        $this->configuradores_disponibles = $modelo->all();
        $this->configurador_articulo = $modelo->de_articulo((string) $this->articulo->referencia) ?: null;
        $this->heredados_grupos = [];
        $this->heredados_sueltos = [];
        $this->desglose_configurador = null;
        try {
            // Lista única de la pestaña (CFG-34/35): lo que ve el artículo, en el orden del configurador.
            $this->desglose_configurador = (new \FSFramework\Plugins\catalogo_core\Services\ConfiguradorService())
                ->evaluar((string) $this->articulo->referencia, '', []);
        } catch (\Throwable $e) {
            error_log('[catalogo_core] desglose del configurador: ' . $e->getMessage());
        }
        $this->marcar_directos();
        $this->loadFlujos();
        $this->loadChips();
        if ($this->configurador_articulo === null) {
            return;
        }

        $directosGrupo = array_map(static fn ($g): int => (int) $g->id, $this->articulo_grupos);
        $directosSuelto = array_map(static fn ($o): int => (int) $o->id, $this->articulo_opcionales);
        $this->heredados_grupos = array_values(array_filter(
            $this->configurador_articulo->grupos(),
            static fn (array $g): bool => !in_array((int) $g['id_grupo'], $directosGrupo, true)
        ));
        $this->heredados_sueltos = array_values(array_filter(
            $this->configurador_articulo->opcionales(),
            static fn (array $o): bool => !in_array((int) $o['id_opcional'], $directosSuelto, true)
        ));
    }

    /**
     * Mapas de lo asignado directamente y lo que el desglose no muestra, para
     * que todo lo editable salga una sola vez en la lista única (CFG-35).
     */
    private function marcar_directos(): void
    {
        $this->grupos_directos = [];
        $this->opcionales_directos = [];
        foreach ($this->articulo_grupos as $g) {
            $this->grupos_directos[(int) $g->id] = $g;
        }
        foreach ($this->articulo_opcionales as $o) {
            $this->opcionales_directos[(int) $o->id] = $o;
        }
        [$enGrupos, $enSueltos] = \FSFramework\Plugins\catalogo_core\Services\ConfiguradorEvaluador::ids_del_desglose($this->desglose_configurador);
        $this->grupos_sin_desglose = array_values(array_diff_key($this->grupos_directos, $enGrupos));
        $this->opcionales_sin_desglose = array_values(array_diff_key($this->opcionales_directos, $enSueltos));
    }

    /** Reglas del configurador, de la familia y propias del artículo, más las asignables. */
    private function loadFlujos(): void
    {
        $ref = $this->db->var2str((string) $this->articulo->referencia);
        $this->flujos_configurador = $this->configurador_articulo !== null ? $this->configurador_articulo->flujos() : [];
        $this->flujos_familia = [];
        if ((string) ($this->articulo->codfamilia ?? '') !== '') {
            $this->flujos_familia = $this->filas('SELECT f.id, f.codigo, f.nombre, f.activo FROM catalogo_flujos f'
                . ' INNER JOIN catalogo_flujo_familias ff ON ff.id_flujo = f.id WHERE ff.codfamilia = '
                . $this->db->var2str((string) $this->articulo->codfamilia) . ' ORDER BY f.prioridad ASC, f.id ASC;');
        }
        $this->flujos_articulo = $this->filas('SELECT f.id, f.codigo, f.nombre, f.activo FROM catalogo_flujos f'
            . ' INNER JOIN catalogo_flujo_articulos fa ON fa.id_flujo = f.id WHERE fa.referencia = ' . $ref
            . ' ORDER BY f.prioridad ASC, f.id ASC;');
        $this->flujos_disponibles = $this->filas('SELECT f.id, f.codigo, f.nombre FROM catalogo_flujos f'
            . ' WHERE NOT EXISTS (SELECT 1 FROM catalogo_flujo_articulos fa WHERE fa.id_flujo = f.id AND fa.referencia = ' . $ref . ')'
            . ' ORDER BY f.codigo ASC;');
    }

    /** @return list<array<string, mixed>> */
    private function filas(string $sql): array
    {
        $data = $this->db->select($sql);

        return is_array($data) ? $data : [];
    }

    /**
     * Mensaje de error si la petición edita opciones de un artículo con
     * configurador (solo se permite quitar lo asignado y tocar sus reglas).
     */
    private function accionBloqueadaPorConfigurador(Request $request): ?string
    {
        $post = $request->request;
        $accion = null;
        foreach (self::ACCIONES_SIN_CONFIGURADOR as $nombre) {
            if ($post->has($nombre)) {
                $accion = $nombre;
                break;
            }
        }
        if ($accion === null) {
            return null;
        }

        $referencia = (string) $post->get('sreferencia', (string) ($this->articulo->referencia ?? ''));
        $configurador = $referencia !== '' ? (new catalogo_configurador())->de_articulo($referencia) : false;
        if (!$configurador) {
            return null;
        }

        return 'Este artículo usa el configurador ' . $configurador->codigo
            . ': sus opcionales se editan en el configurador. Aquí solo puedes quitar lo asignado y cambiar sus reglas.';
    }

    /** Asigna o quita una regla (flujo) propia del artículo. */
    private function flujoArticulo(Request $request, bool $asignar): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }

        $idFlujo = $request->request->getInt($asignar ? 'id_flujo' : 'quitar_flujo_articulo');
        if ($idFlujo <= 0 || !(new catalogo_flujo())->get($idFlujo)) {
            $this->respondAjax(false, 'Regla no encontrada.');
            return;
        }

        $rel = new catalogo_flujo_articulo();
        $ok = $asignar ? $rel->add($idFlujo, $referencia) : $rel->remove($idFlujo, $referencia);
        $this->respondAjax(
            $ok,
            $ok ? ($asignar ? 'Regla asignada al artículo.' : 'Regla quitada del artículo.') : 'No se pudo guardar la regla.',
            ['reload_opcionales_tab' => true]
        );
    }

    /** Fichas de los opcionales visibles del desglose y los desactivados en el artículo. */
    private function loadChips(): void
    {
        $this->chips = [];
        foreach ((array) ($this->desglose_configurador['elementos'] ?? []) as $e) {
            $nodos = ($e['tipo'] ?? '') === 'grupo' ? (array) ($e['grupo']['opcionales'] ?? []) : (array) ($e['opcionales'] ?? []);
            foreach ($nodos as $o) {
                // Lo que las reglas ocultan no es un chip (el desglose tampoco lo pinta).
                if (!($o['visible'] ?? true)) {
                    continue;
                }
                $id = (int) $o['id'];
                $this->chips[$id] = [
                    'id' => $id,
                    'nombre' => (string) $o['nombre'],
                    'codigo' => (string) ($o['codigo'] ?? ''),
                    'precio' => (float) ($o['precio'] ?? 0),
                    'propio' => isset($this->opcionales_directos[$id]),
                ];
            }
        }

        $this->desactivados = [];
        $ids = $this->quitar_service()->ocultos((string) $this->articulo->referencia);
        if ($ids !== []) {
            foreach ($this->filas('SELECT id, nombre FROM catalogo_opcionales WHERE id IN (' . implode(',', $ids) . ') ORDER BY nombre ASC;') as $r) {
                $this->desactivados[] = ['id' => (int) $r['id'], 'nombre' => (string) $r['nombre']];
            }
        }

        $this->desactivados_configurador = [];
        $estado = [];
        foreach ($this->quitar_service()->estado_configurador((string) $this->articulo->referencia) as $e) {
            $estado[$e['id']] = $e['activado'];
        }
        if ($estado !== []) {
            foreach ($this->filas('SELECT id, nombre FROM catalogo_opcionales WHERE id IN (' . implode(',', array_keys($estado)) . ') ORDER BY nombre ASC;') as $r) {
                $this->desactivados_configurador[] = ['id' => (int) $r['id'], 'nombre' => (string) $r['nombre'], 'activado' => $estado[(int) $r['id']]];
            }
        }
    }

    private ?QuitarOpcionalArticulo $quitar_service_instance = null;

    private function quitar_service(): QuitarOpcionalArticulo
    {
        return $this->quitar_service_instance ??= new QuitarOpcionalArticulo($this->db);
    }

    private function alta_service(): AltaOpcionalArticulo
    {
        return new AltaOpcionalArticulo($this->db);
    }

    /** Contenido de los modales «Quitar opcional» / «Añadir opcional» y del buscador. Solo lectura. */
    private function renderModalOpcional(string $parcial): void
    {
        $referencia = (string) ($this->articulo->referencia ?? '');
        if ($referencia === '') {
            $this->sendAjaxJson(['ok' => false, 'message' => 'Artículo no encontrado.'], 404);
        }

        if ($parcial === 'quitar_opcional') {
            $o = $this->quitar_service()->origenes($referencia, $this->request->query->getInt('id_opcional'));
            $this->quitar = [
                'origenes' => $o,
                'modos' => $o === null ? [] : $this->modosQuitar($o),
                'por_otro_camino' => $o !== null && QuitarOpcionalArticulo::llega_por_otro_camino($o),
            ];
            $plantilla = 'partials/articulos/opcional_quitar';
        } elseif ($parcial === 'alta_opcional') {
            $this->alta = [
                'idiomas' => $this->alta_service()->idiomas($this->codidioma_defecto()),
                'grupos' => AltaOpcionalArticulo::grupos_destino($this->desglose_configurador),
                'configurador' => $this->configurador_articulo ? (string) $this->configurador_articulo->codigo : '',
            ];
            $plantilla = 'partials/articulos/opcional_alta';
        } else {
            $this->busqueda = $this->alta_service()->buscar($referencia, (string) $this->request->query->get('q', ''));
            $plantilla = 'partials/articulos/opcional_alta_buscar';
        }

        header('Content-Type: text/html; charset=UTF-8');
        echo $this->renderPartialHtml($plantilla);
        $this->htmxHandled = true;
    }

    private function codidioma_defecto(): string
    {
        return (string) $this->idioma_model()->get_effective_default_code();
    }

    /**
     * Ejecuta la salida elegida en el modal «Quitar opcional». Solo se aceptan
     * las que ofrece QuitarOpcionalArticulo::modos(); borrar exige `confirmar=1`.
     */
    private function quitarOpcionalModal(Request $request): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }
        $svc = $this->quitar_service();
        $id = $request->request->getInt('id_opcional');
        $o = $svc->origenes($referencia, $id);
        $modo = (string) $request->request->get('quitar_opcional_modo', '');
        if ($o === null || !in_array($modo, $this->modosQuitar($o), true)) {
            $this->respondAjax(false, $o === null ? 'Opcional no encontrado.' : 'Esa opción no está disponible para este opcional.');
            return;
        }

        $mensaje = 'Opcional quitado.';
        if ($modo === 'desactivar') {
            $error = $svc->desactivar($referencia, $o);
            $mensaje = 'Opcional desactivado en este artículo.';
        } elseif ($modo === 'desactivar_configurador') {
            $error = $svc->desactivar_configurador($o);
            $mensaje = 'Opcional desactivado en todo el configurador. Actívalo en el producto que quieras.';
        } elseif ($modo === 'configurador') {
            $cfg = (new catalogo_configurador())->get((int) $o['configurador']['id']);
            $error = $cfg && $cfg->quitar_opcional($id) ? '' : 'No se pudo quitar el opcional del configurador.';
        } elseif (str_starts_with($modo, 'grupo:')) {
            $error = (new \FSFramework\model\catalogo_opcional_grupo_rel())->remove($id, (int) substr($modo, 6))
                ? '' : 'No se pudo sacar el opcional del grupo.';
        } elseif ($modo === 'familia') {
            $error = $this->quitarEnFamilia($referencia, $id);
        } else {
            $error = $this->borrarOpcional($request, $id);
            $mensaje = 'Opcional eliminado.';
        }

        $this->respondAjax($error === '', $error ?: $mensaje, ['reload_opcionales_tab' => true]);
    }

    /**
     * Salidas del modal «Quitar» para este usuario: borrar del catálogo
     * exige además permiso de borrado en la página.
     *
     * @param array<string, mixed> $o orígenes del opcional (QuitarOpcionalArticulo::origenes)
     * @return list<string>
     */
    private function modosQuitar(array $o): array
    {
        $modos = QuitarOpcionalArticulo::modos($o);

        return $this->allow_delete ? $modos : array_values(array_diff($modos, ['borrar']));
    }

    /**
     * Quita la asignación directa en los artículos de la familia que la
     * tienen. Si el usuario no puede editar alguno de ellos no se toca ninguno.
     */
    private function quitarEnFamilia(string $referencia, int $id): string
    {
        $refs = [$referencia];
        $codfamilia = (string) ($this->articulo->codfamilia ?? '');
        if ($codfamilia !== '') {
            foreach ($this->filas('SELECT ao.referencia FROM catalogo_articulo_opcional ao'
                . ' JOIN articulos a ON a.referencia = ao.referencia'
                . ' WHERE a.codfamilia = ' . $this->db->var2str($codfamilia) . ' AND ao.id_opcional = ' . $id . ';') as $r) {
                $refs[] = (string) $r['referencia'];
            }
        }
        $refs = array_values(array_unique($refs));
        foreach ($refs as $ref) {
            if (!$this->puedeEditarArticulo($ref, $this->codtarifa)) {
                return 'No tienes permiso para modificar todos los artículos de la familia que lo tienen (' . $ref . '). No se ha quitado de ninguno.';
            }
        }

        return $this->quitar_service()->quitar_de($id, $refs);
    }

    /** Borra el opcional del catálogo con sus asignaciones; exige la segunda confirmación. */
    private function borrarOpcional(Request $request, int $id): string
    {
        if (!$this->allow_delete) {
            return 'No tienes permiso para eliminar.';
        }
        if ((string) $request->request->get('confirmar', '') !== '1') {
            return 'Confirma el borrado del opcional.';
        }
        $opc = (new tarif_opcional())->get($id);
        if (!$opc) {
            return 'Opcional no encontrado.';
        }
        // Primero el opcional: sus asignaciones y precios caen en cascada (FK),
        // así un fallo no deja el opcional vivo sin ellas. Después, su regla.
        if (!$opc->delete()) {
            return 'No se pudo borrar el opcional.';
        }

        return $this->quitar_service()->olvidar_opcional($id);
    }

    /** Deshace «desactivar solo en este producto». */
    /** Activa aquí un opcional desactivado en todo el configurador (regla MOS_ del artículo). */
    private function activarOpcionalAqui(Request $request): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }
        $error = $this->quitar_service()->activar_aqui($referencia, $request->request->getInt('activar_opcional_aqui'));
        $this->respondAjax($error === '', $error ?: 'Opcional activado en este artículo.', ['reload_opcionales_tab' => true]);
    }

    /** Lo vuelve a activar en todos los artículos del configurador del artículo. */
    private function reactivarOpcionalConfigurador(Request $request): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }
        $id = $request->request->getInt('reactivar_opcional_configurador');
        $o = $this->quitar_service()->origenes($referencia, $id);
        if ($o === null || $o['configurador'] === null) {
            $this->respondAjax(false, 'El artículo no tiene configurador.');
            return;
        }
        $error = $this->quitar_service()->reactivar_configurador((int) $o['configurador']['id'], $id);
        $this->respondAjax($error === '', $error ?: 'Opcional activado de nuevo en todo el configurador.', ['reload_opcionales_tab' => true]);
    }

    private function mostrarOpcional(Request $request): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }
        $error = $this->quitar_service()->mostrar($referencia, $request->request->getInt('mostrar_opcional'));
        $this->respondAjax($error === '', $error ?: 'Opcional reactivado en este artículo.', ['reload_opcionales_tab' => true]);
    }

    /** Alta del modal «Añadir opcional»: existente o nuevo, suelto o en un grupo (nuevo o del configurador). */
    private function altaOpcionalModal(Request $request): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }
        $evaluado = null;
        try {
            $evaluado = (new \FSFramework\Plugins\catalogo_core\Services\ConfiguradorService())->evaluar($referencia, '', []);
        } catch (\Throwable $e) {
            error_log('[catalogo_core] desglose para el alta: ' . $e->getMessage());
        }
        [, $error] = $this->alta_service()->ejecutar(
            $referencia,
            $request->request->all(),
            $this->lista_precio_defecto,
            $this->codidioma_defecto(),
            $evaluado
        );
        $this->respondAjax($error === '', $error ?: 'Opcional añadido.', ['reload_opcionales_tab' => true]);
    }

    private function setConfigurador(Request $request): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }

        $id = $request->request->getInt('id_configurador');
        $error = (new \FSFramework\Plugins\catalogo_core\Services\ConfiguradorAsignacionService())
            ->fijar($referencia, $id > 0 ? $id : null);
        $this->respondAjax($error === '', $error ?: ($id > 0 ? 'Configurador asignado.' : 'Configurador quitado.'), ['reload_opcionales_tab' => true]);
    }

    /**
     * Guard común de las mutaciones del configurador: token, permiso y artículo.
     * Devuelve la referencia o null tras responder con el error.
     */
    private function referenciaEditable(Request $request): ?string
    {
        if (!$this->validateFormToken()) {
            $this->respondAjax(false, 'Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return null;
        }

        $referencia = (string) $request->request->get('sreferencia', '');
        if (!$this->puedeEditarArticulo($referencia, $this->codtarifa)) {
            $this->respondAjax(false, 'No tienes permiso para modificar este artículo.');
            return null;
        }

        $art = $this->articulo->get($referencia);
        if (!$art) {
            $this->respondAjax(false, 'Artículo no encontrado.');
            return null;
        }
        $this->articulo = $art;

        return $referencia;
    }

    protected function asignacion_service(): \FSFramework\Plugins\catalogo_core\Services\ArticuloOpcionalAsignacionService
    {
        return new \FSFramework\Plugins\catalogo_core\Services\ArticuloOpcionalAsignacionService();
    }

    private function setCantidadMaxOpcional(Request $request): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }

        $error = $this->asignacion_service()->set_cantidad_max(
            $referencia,
            $request->request->getInt('id_opcional'),
            (string) $request->request->get('cantidad_max', '')
        );
        $this->respondAjax($error === '', $error ?: 'Máximo guardado.', ['reload_opcionales_tab' => true]);
    }

    private function crearOpcionalRapido(Request $request): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }

        [$id, $error] = $this->asignacion_service()->crear_opcional_rapido(
            (string) $request->request->get('nombre_opcional_rapido', ''),
            (string) $request->request->get('precio_opcional_rapido', ''),
            $this->lista_precio_defecto
        );
        if ($error === '') {
            $rel = new catalogo_articulo_opcional();
            $error = $rel->add($referencia, $id) ? '' : ((string) ($rel->get_errors()[0] ?? 'No se pudo asociar el opcional'));
        }
        $this->respondAjax($error === '', $error ?: 'Opcional creado y añadido al artículo.', ['reload_opcionales_tab' => true]);
    }

    private function copiarConfiguracion(Request $request): void
    {
        $referencia = $this->referenciaEditable($request);
        if ($referencia === null) {
            return;
        }

        [$error, $cuenta] = $this->asignacion_service()->copiar(
            trim((string) $request->request->get('referencia_origen', '')),
            $referencia
        );
        $copiados = $cuenta['grupos'] + $cuenta['sueltos'] + $cuenta['flujos'] + $cuenta['configurador'];
        $mensaje = $error !== '' ? $error : ($copiados === 0
            ? 'No había nada nuevo que copiar.'
            : 'Copiados: ' . $cuenta['grupos'] . ' grupo(s), ' . $cuenta['sueltos'] . ' opcional(es) y ' . $cuenta['flujos'] . ' regla(s)'
                . ($cuenta['configurador'] > 0 ? ', y el configurador.' : '.'));
        $this->respondAjax($error === '', $mensaje, ['reload_opcionales_tab' => true]);
    }

    /**
     * Simulador del configurador (CFG-11): solo lectura, sin permiso de edición.
     * La primera carga (sin `s=1`) parte de los preseleccionados.
     */
    private function renderSimulador(): void
    {
        $referencia = (string) ($this->articulo->referencia ?? '');
        if ($referencia === '') {
            $this->sendAjaxJson(['ok' => false, 'message' => 'Artículo no encontrado.'], 404);
        }

        $this->sim_listas = array_values(array_filter(
            (new catalogo_lista_precio())->all(),
            static fn ($l): bool => (bool) $l->activa
        ));
        $pedida = (string) $this->request->query->get('codlista', '');
        $this->sim_codlista = $this->lista_precio_defecto;
        foreach ($this->sim_listas as $lista) {
            if ((string) $lista->codlista === $pedida) {
                $this->sim_codlista = $pedida;
            }
        }

        $servicio = new \FSFramework\Plugins\catalogo_core\Services\ConfiguradorService();
        if ($this->request->query->get('s') === '1') {
            $seleccion = self::seleccionDesdeQuery($this->request->query->all());
        } else {
            $seleccion = self::preseleccion($servicio->evaluar($referencia, $this->sim_codlista, []));
        }
        $this->simulacion = $servicio->evaluar($referencia, $this->sim_codlista, $seleccion);

        header('Content-Type: text/html; charset=UTF-8');
        echo $this->renderPartialHtml('partials/articulos/configurador_simulador');
        $this->htmxHandled = true;
    }

    /**
     * `sel[<id_grupo>_<id_opcional>]=cantidad` y, para grupos exclusivos,
     * `sel_g[<id_grupo>]=<id_opcional>` con `sel_q[<id_grupo>]=cantidad` opcional.
     *
     * @param array<string, mixed> $query
     * @return list<array{id_grupo:int, id_opcional:int, cantidad:int}>
     */
    public static function seleccionDesdeQuery(array $query): array
    {
        $seleccion = [];
        foreach ((array) ($query['sel'] ?? []) as $clave => $cantidad) {
            if (preg_match('/^(\d+)_(\d+)$/', (string) $clave, $m) === 1) {
                $seleccion[] = ['id_grupo' => (int) $m[1], 'id_opcional' => (int) $m[2], 'cantidad' => (int) $cantidad];
            }
        }
        $cantidades = (array) ($query['sel_q'] ?? []);
        foreach ((array) ($query['sel_g'] ?? []) as $idGrupo => $idOpcional) {
            if ((int) $idOpcional > 0) {
                // Grupo exclusivo con unidades: el tipo y su número («3 baldas tipo A»).
                $cantidad = isset($cantidades[$idGrupo]) ? (int) $cantidades[$idGrupo] : 1;
                $seleccion[] = ['id_grupo' => (int) $idGrupo, 'id_opcional' => (int) $idOpcional, 'cantidad' => $cantidad];
            }
        }

        return $seleccion;
    }

    /**
     * @param array<string, mixed> $resultado
     * @return list<array{id_grupo:int, id_opcional:int, cantidad:int}>
     */
    public static function preseleccion(array $resultado): array
    {
        $seleccion = [];
        foreach ($resultado['grupos'] as $g) {
            foreach ($g['opcionales'] as $o) {
                if ($o['preseleccionado'] && $o['visible'] && !$o['deshabilitado']) {
                    $seleccion[] = ['id_grupo' => $g['id'], 'id_opcional' => $o['id'], 'cantidad' => max(1, $o['cantidad_min'])];
                }
            }
        }
        foreach ($resultado['sueltos'] as $o) {
            if ($o['preseleccionado'] && $o['visible'] && !$o['deshabilitado']) {
                $seleccion[] = ['id_grupo' => 0, 'id_opcional' => $o['id'], 'cantidad' => max(1, $o['cantidad_min'])];
            }
        }

        return $seleccion;
    }

    private function isAjaxRequest(): bool
    {
        return $this->request->isXmlHttpRequest()
            || $this->request->query->getBoolean('ajax');
    }

    /**
     * TRUE when the request comes from htmx (AD-W2-4): answers then carry the
     * re-rendered fragment instead of the full page.
     */
    protected function isHtmxRequest(): bool
    {
        return $this->request->headers->has('HX-Request');
    }

    /**
     * Echoes a re-rendered htmx fragment (AD-W2-4) and marks the request done
     * so run() skips the full-page template. Returns TRUE when it handled the
     * response.
     */
    protected function respondHtmx(bool $ok, string $message, string $template = 'partials/articulos/tab_opcionales'): bool
    {
        if (!$this->isHtmxRequest()) {
            return false;
        }

        $this->opcionales_pane_activo = true;
        header('Content-Type: text/html; charset=UTF-8');
        header('HX-Trigger: ' . json_encode([
            'tarifarioMessage' => ['ok' => $ok, 'message' => $message],
        ], JSON_UNESCAPED_UNICODE));
        echo $this->renderPartialHtml($template);
        $this->htmxHandled = true;

        return true;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function sendAjaxJson(array $payload, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function respondToggleObligatorio(bool $ok, string $message, ?bool $obligatorio = null): void
    {
        $extra = $obligatorio !== null ? ['obligatorio' => $obligatorio] : [];
        $this->respondAjax($ok, $message, $extra);
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function respondAjax(bool $ok, string $message, array $extra = []): void
    {
        if ($this->isHtmxRequest()) {
            if ($ok && !empty($extra['reload_opcionales_tab'])) {
                $this->loadCatalogData();
            }
            $this->respondHtmx($ok, $message);
            return;
        }

        if ($this->isAjaxRequest()) {
            $reloadTab = !empty($extra['reload_opcionales_tab']);
            unset($extra['reload_opcionales_tab']);

            if ($ok && $reloadTab) {
                $this->loadCatalogData();
                $extra['html'] = $this->renderOpcionalesPartialHtml();
            }

            $payload = array_merge([
                'ok' => $ok,
                'message' => $message,
            ], $extra);

            $this->sendAjaxJson($payload, $ok ? 200 : 400);
        }

        if ($ok) {
            $this->new_message($message);
            return;
        }

        $this->new_error_msg($message);
    }

    private function isOpcionalesPartialRequest(): bool
    {
        return $this->isAjaxRequest()
            && $this->request->query->get('partial') === 'opcionales';
    }

    private function resolveArticuloReferenciaFromRequest(): ?string
    {
        $ref = $this->request->query->get('ref');
        if ($ref !== null && $ref !== '') {
            return (string) $ref;
        }

        $id = $this->request->query->get('id');
        if ($id !== null && $id !== '') {
            return (string) $id;
        }

        return null;
    }

    private function shouldRenderOpcionalesPartial(): bool
    {
        if (!$this->isAjaxRequest()) {
            return false;
        }

        if ($this->request->query->get('partial') !== 'opcionales') {
            return false;
        }

        return $this->articulo !== null
            && $this->articulo->referencia !== null
            && $this->articulo->referencia !== '';
    }

    private function renderOpcionalesPartial(): void
    {
        header('Content-Type: text/html; charset=UTF-8');
        echo $this->renderOpcionalesPartialHtml();
        exit;
    }

    private function renderOpcionalesPartialHtml(): string
    {
        return $this->renderPartialHtml('partials/articulos/tab_opcionales');
    }

    /**
     * Renders a view partial through Html::renderAjax and strips any embedded
     * script tags so htmx only swaps markup (AD-W2-4).
     */
    protected function renderPartialHtml(string $template): string
    {
        $html = Html::renderAjax($template, [
            'fsc' => $this,
            'user' => $this->user,
            'empresa' => $this->empresa,
            'i18n' => new FSTranslator(),
        ]);

        $withoutScripts = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $html);

        return trim($withoutScripts ?? $html);
    }

    protected function eliminarArticulo(Request $request): void
    {
        if (!$this->allow_delete) {
            $this->new_error_msg('No tienes permiso para eliminar en esta página.');
            return;
        }

        if (!$this->validateFormToken()) {
            $this->new_error_msg('Token de seguridad inválido. Recarga la página e inténtalo de nuevo.');
            return;
        }

        $ref = (string) $request->request->get('sreferencia', '');
        if (!$this->puedeEditarArticulo($ref, $this->codtarifa)) {
            $this->new_error_msg('No tienes permiso para eliminar este artículo.');
            return;
        }

        $art = $this->articulo->get($ref);

        if (!$art) {
            $this->new_error_msg('¡Artículo no encontrado!');
            return;
        }

        if ($art->delete()) {
            $this->new_message('Artículo ' . $art->referencia . ' eliminado correctamente.');
            $this->redirect('ventas_articulos');
            return;
        }

        $this->new_error_msg('¡Imposible eliminar el artículo!');
    }
}
