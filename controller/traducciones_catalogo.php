<?php

/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2025 Javier Trujillo <mistertekcom@gmail.com>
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

require_once FS_FOLDER . '/plugins/catalogo_core/Services/TraduccionesCatalogo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/TraduccionesCatalogoJson.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/RevisionTraducciones.php';

use FSFramework\Controller\HtmxFragments;
use FSFramework\Plugins\catalogo_core\Services\RevisionTraducciones;
use FSFramework\Plugins\catalogo_core\Services\TraduccionesCatalogo;
use FSFramework\Plugins\catalogo_core\Services\TraduccionesCatalogoJson;
use FSFramework\Security\SafeRedirect;
use FSFramework\Translation\FSTranslator;

/**
 * Traducciones del contenido del catálogo: qué familias, artículos, grupos de
 * opcionales y opcionales faltan por traducir en cada idioma, y su edición.
 * Los textos de la interfaz son de admin_translations (core).
 */
class traducciones_catalogo extends fs_controller
{
    use HtmxFragments;

    private const POR_PAGINA = 50;

    /** @var array<string, array<string, array{total: int, faltan: int}>> tipo => idioma => recuento */
    public array $recuentos = [];

    /** @var array<string, string> código => nombre */
    public array $idiomas = [];

    public string $tipo = '';
    public string $idioma = '';

    /** @var array<string, mixed>|null ver partials/translations/editor.html.twig */
    public ?array $editor = null;

    /** @var array<string, mixed>|null ver TraduccionesCatalogoJson::analizar() */
    public ?array $previa = null;

    /** @var array<string, mixed>|null ver TraduccionesCatalogoJson::importar() y RevisionTraducciones::importar() */
    public ?array $informe = null;

    /** @var array<string, mixed>|null ver partials/traducciones/revision.html.twig */
    public ?array $revision = null;

    /** @var array<string, int> idioma => traducciones importadas sin validar */
    public array $por_revisar = [];

    public function __construct()
    {
        parent::__construct(__CLASS__, 'Traducciones del catálogo', 'catalogo', FALSE, TRUE);
    }

    protected function private_core()
    {
        $request = $this->getRequest();
        $servicio = new TraduccionesCatalogo();
        $this->idiomas = $servicio->idiomas();

        $tipo = (string) $request->query->get('tipo', '');
        $idioma = (string) $request->query->get('idioma', '');
        if ($request->query->get('action') === 'export' && isset($this->idiomas[$idioma])) {
            $this->exportar($servicio, $tipo, $idioma);

            return;
        }
        if (str_starts_with((string) $request->query->get('action', ''), 'review') && isset($this->idiomas[$idioma])) {
            $this->idioma = $idioma;
            $this->revisar(new RevisionTraducciones($servicio), (string) $request->query->get('action'));

            return;
        }
        if (!in_array($tipo, TraduccionesCatalogo::tipos(), true) || !isset($this->idiomas[$idioma])) {
            $accion = (string) $request->query->get('action', '');
            if ($request->isMethod('POST') && in_array($accion, ['preview', 'import', 'pending'], true)) {
                $this->importar($servicio, $accion);
                if ($this->previa !== null) {
                    return;
                }
            }
            foreach (TraduccionesCatalogo::tipos() as $t) {
                foreach (array_keys($this->idiomas) as $i) {
                    $this->recuentos[$t][$i] = $servicio->recuento($t, (string) $i);
                }
            }
            $revision = new RevisionTraducciones($servicio);
            foreach (array_keys($this->idiomas) as $i) {
                $this->por_revisar[$i] = $revision->recuentos((string) $i)['pendiente'];
            }

            return;
        }

        $this->tipo = $tipo;
        $this->idioma = $idioma;
        switch ((string) $request->query->get('action', '')) {
            case 'save':
                $this->guardar($servicio);
                break;
            case 'summary':
                $this->renderFragment('partials/translations/summary.html.twig', $servicio->recuento($tipo, $idioma) + [
                    'url_resumen' => $this->url_editor() . '&action=summary',
                ]);
                break;
            default:
                $this->cargar_editor($servicio);
        }
    }

    /** @return list<string> */
    public function tipos(): array
    {
        return TraduccionesCatalogo::tipos();
    }

    private function cargar_editor(TraduccionesCatalogo $servicio): void
    {
        foreach (TraduccionesCatalogo::tipos() as $t) {
            $this->recuentos[$t][$this->idioma] = $servicio->recuento($t, $this->idioma);
        }

        $query = $this->getRequest()->query;
        $texto = trim((string) $query->get('query', ''));
        $soloFaltan = $query->get('ver', 'faltan') !== 'todo';
        $pagina = max(1, $query->getInt('pagina', 1));
        $datos = $servicio->buscar($this->tipo, $this->idioma, $texto, $soloFaltan, $pagina, self::POR_PAGINA);
        $paginas = max(1, (int) ceil($datos['encontradas'] / self::POR_PAGINA));
        if ($pagina > $paginas) {
            // Al traducir lo que falta, la última página desaparece.
            $pagina = $paginas;
            $datos = $servicio->buscar($this->tipo, $this->idioma, $texto, $soloFaltan, $pagina, self::POR_PAGINA);
        }

        $this->editor = $datos + $this->recuentos[$this->tipo][$this->idioma] + [
            'pagina' => $pagina,
            'paginas' => $paginas,
            'query' => $texto,
            'solo_faltan' => $soloFaltan,
            'idioma_nombre' => $this->idiomas[$this->idioma],
            'url' => $this->url_editor(),
            'campos' => ['page' => __CLASS__, 'tipo' => $this->tipo, 'idioma' => $this->idioma],
        ];
    }

    /** Descarga lo que falta en un idioma: de un tipo o, sin él, de todos. */
    private function exportar(TraduccionesCatalogo $servicio, string $tipo, string $idioma): void
    {
        $tipos = in_array($tipo, TraduccionesCatalogo::tipos(), true) ? [$tipo] : TraduccionesCatalogo::tipos();
        $maximo = max(0, $this->getRequest()->query->getInt('maximo'));
        $json = (new TraduccionesCatalogoJson($servicio))->exportar(
            $tipos,
            $idioma,
            $maximo,
            (new RevisionTraducciones($servicio))->pendientes($idioma)
        );

        $this->template = FALSE;
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="traducciones_' . (count($tipos) === 1 ? $tipo : 'catalogo')
            . '_' . $idioma . '_' . date('Ymd') . '.json"');
        echo $json;
    }

    /**
     * Recibe el JSON traducido, subido como fichero o pegado, y lo enseña
     * cotejado con el catálogo. Solo guarda al confirmar, y entonces llega ya
     * corregido y con lo elegido (View/js/traducciones-previa.js).
     *
     * @param string $accion `pending` (dejarlo para revisar uno a uno), `preview` o `import`
     */
    private function importar(TraduccionesCatalogo $servicio, string $accion): void
    {
        if (!$this->isCsrfValid()) {
            return; // pre_private_core ya ha dado el aviso
        }

        $request = $this->getRequest();
        $fichero = $request->files->get('fichero');
        $json = $fichero instanceof \Symfony\Component\HttpFoundation\File\UploadedFile && $fichero->isValid()
            ? (string) file_get_contents($fichero->getPathname())
            : (string) $request->request->get('json', '');
        if (trim($json) === '') {
            $this->new_error_msg(FSTranslator::trans('catalogo-traducciones-fichero-vacio'));

            return;
        }

        set_time_limit(300);
        try {
            $intercambio = new TraduccionesCatalogoJson($servicio);
            if ($accion === 'pending') {
                $this->informe = (new RevisionTraducciones($servicio))->importar($json);
            } elseif ($accion === 'import') {
                $this->informe = $intercambio->importar($json);
            } else {
                $this->previa = $intercambio->analizar($json);
            }
        } catch (\InvalidArgumentException $e) {
            $this->new_error_msg(FSTranslator::trans('catalogo-traducciones-fichero-' . $e->getMessage()));

            return;
        }
        if ($accion === 'pending' && $this->informe['errores'] === [] && $this->informe['pendientes'] > 0) {
            SafeRedirect::redirect($this->url_revision($this->informe['codidioma']), $this->url());
        }
    }

    /** Panel de revisión de lo importado y sus acciones htmx. */
    private function revisar(RevisionTraducciones $servicio, string $accion): void
    {
        switch ($accion) {
            case 'review_ok':
            case 'review_no':
                $this->resolver($servicio, $accion === 'review_ok');
                break;
            case 'review_clear':
                if ($this->getRequest()->isMethod('POST') && $this->isCsrfValid() && $servicio->descartar_pendientes($this->idioma)) {
                    header('HX-Redirect: ' . $this->url_revision($this->idioma));
                } else {
                    $this->new_error_msg(FSTranslator::trans('translations-save-error'));
                }
                $this->noContentWithFlash();
                break;
            case 'review_all':
                $this->validar_todas($servicio);
                break;
            case 'review_summary':
                $this->renderFragment('partials/traducciones/revision_resumen.html.twig', [
                    'recuentos' => $servicio->recuentos($this->idioma),
                    'vista' => $this->vista(),
                    'url' => $this->url_revision($this->idioma),
                ]);
                break;
            default:
                $query = $this->getRequest()->query;
                $tipo = (string) $query->get('contenido', '');
                $tipo = in_array($tipo, TraduccionesCatalogo::tipos(), true) ? $tipo : '';
                $texto = trim((string) $query->get('query', ''));
                $this->revision = $servicio->listar(
                    $this->idioma,
                    $this->vista(),
                    $tipo,
                    $texto,
                    (string) $query->get('tras', ''),
                    self::POR_PAGINA
                ) + [
                    'vista' => $this->vista(),
                    'contenido' => $tipo,
                    'query' => $texto,
                    'url' => $this->url_revision($this->idioma),
                ];
        }
    }

    /**
     * POST htmx: valida todas las pendientes de un idioma. Con `volver=inicio`
     * se vuelve al resumen (botón de la portada) y si no, al panel de revisión.
     */
    private function validar_todas(RevisionTraducciones $servicio): void
    {
        if (!$this->getRequest()->isMethod('POST') || !$this->isCsrfValid()) {
            $this->new_error_msg(FSTranslator::trans('translations-save-error'));
            $this->noContentWithFlash();

            return;
        }

        set_time_limit(300);
        $informe = $servicio->validar_pendientes($this->idioma);
        if ($informe['omitidas'] > 0) {
            $this->new_advice(FSTranslator::trans('catalogo-traducciones-validar-todas-omitidas', [
                '%validadas%' => $informe['validadas'],
                '%omitidas%' => $informe['omitidas'],
            ]));
        } else {
            $this->new_message(FSTranslator::trans('catalogo-traducciones-validar-todas-hecho', ['%validadas%' => $informe['validadas']]));
        }

        header('HX-Redirect: ' . ($this->getRequest()->query->get('volver') === 'inicio'
            ? $this->url()
            : $this->url_revision($this->idioma)));
        $this->noContentWithFlash();
    }

    /** POST htmx: valida o descarta un texto importado y devuelve su fila. */
    private function resolver(RevisionTraducciones $servicio, bool $validar): void
    {
        $request = $this->getRequest();
        $tipo = (string) $request->request->get('tipo', '');
        $clave = (string) $request->request->get('clave', '');
        $correcto = $request->isMethod('POST') && $this->isCsrfValid() && in_array($tipo, TraduccionesCatalogo::tipos(), true);
        $fila = $correcto ? $servicio->una($this->idioma, $tipo, $clave) : null;
        if ($fila === null) {
            $this->new_error_msg(FSTranslator::trans('translations-save-error'));
            $this->noContentWithFlash();

            return;
        }

        $texto = trim((string) $request->request->get('texto', ''));
        $motivo = $validar
            ? $servicio->validar($this->idioma, $tipo, $clave, $texto)
            : ($servicio->descartar($this->idioma, $tipo, $clave) ? '' : 'guardar');
        $fila = $motivo === ''
            ? $servicio->una($this->idioma, $tipo, $clave) ?? $fila
            : ['texto' => $texto, 'error' => $motivo] + $fila;

        $this->renderFragment(
            'partials/traducciones/revision_fila.html.twig',
            ['fila' => $fila, 'url' => $this->url_revision($this->idioma)],
            ['events' => $motivo === '' ? ['fs:translation-saved' => true] : []]
        );
    }

    private function vista(): string
    {
        $vista = (string) $this->getRequest()->query->get('ver', '');

        return in_array($vista, RevisionTraducciones::VISTAS, true) ? $vista : RevisionTraducciones::VISTAS[0];
    }

    /** Las acciones del panel son esta misma URL con un sufijo: review_ok, review_no… */
    private function url_revision(string $idioma): string
    {
        return $this->url() . '&idioma=' . rawurlencode($idioma) . '&action=review';
    }

    /** POST htmx: guarda una traducción y devuelve su fila. */
    private function guardar(TraduccionesCatalogo $servicio): void
    {
        $request = $this->getRequest();
        $clave = (string) $request->request->get('clave', '');
        $fila = $servicio->una($this->tipo, $this->idioma, $clave);
        if (!$request->isMethod('POST') || !$this->isCsrfValid() || $fila === null) {
            $this->new_error_msg(FSTranslator::trans('translations-save-error'));
            $this->noContentWithFlash();

            return;
        }

        $texto = trim((string) $request->request->get('texto', ''));
        $eventos = [];
        if (!TraduccionesCatalogo::cabe($this->tipo, $texto)) {
            $fila = ['texto' => $texto, 'error' => FSTranslator::trans('catalogo-traducciones-largo', ['%max%' => $fila['maximo']])] + $fila;
        } elseif ($servicio->guardar($this->tipo, $this->idioma, $clave, $texto)) {
            $fila = $servicio->una($this->tipo, $this->idioma, $clave) ?? $fila;
            $fila['guardada'] = !$fila['falta'];
            $eventos = ['fs:translation-saved' => true];
        } else {
            $errores = $this->get_errors();
            $fila = ['texto' => $texto, 'error' => $errores !== [] ? (string) end($errores) : FSTranslator::trans('translations-save-error')] + $fila;
        }

        $this->renderFragment('partials/translations/row.html.twig', [
            'fila' => $fila,
            'url_guardar' => $this->url_editor() . '&action=save',
        ], ['events' => $eventos]);
    }

    private function url_editor(): string
    {
        return $this->url() . '&tipo=' . $this->tipo . '&idioma=' . rawurlencode($this->idioma);
    }
}
