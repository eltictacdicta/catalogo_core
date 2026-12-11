<?php
declare(strict_types=1);
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 */
namespace FSFramework\Plugins\catalogo_core\Controller;

require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_configurador.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorAsignacionService.php';
foreach (['Reader', 'Planner', 'Estado', 'Writer', 'Importer', 'Exporter'] as $pieza) {
    require_once FS_FOLDER . '/plugins/catalogo_core/Services/ConfiguradorPaquete' . $pieza . '.php';
}
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo_rel.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_precio.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_lista_precio.php';
require_once FS_FOLDER . '/src/Controller/PageController.php';

use FSFramework\Controller\PageController;
use FSFramework\model\catalogo_configurador;
use FSFramework\model\catalogo_lista_precio;
use FSFramework\model\catalogo_opcional;
use FSFramework\model\catalogo_opcional_grupo_rel;
use FSFramework\Plugins\catalogo_core\Services\ConfiguradorAsignacionService;
use FSFramework\Plugins\catalogo_core\Services\ConfiguradorPaqueteExporter;
use FSFramework\Plugins\catalogo_core\Services\ConfiguradorPaqueteImporter;
use FSFramework\Plugins\catalogo_core\Services\ConfiguradorPaqueteReader;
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
    /** @var list<array{tipo: string, dato: array<string, mixed>}> grupos y sueltos en el orden del artículo */
    public array $contenido = [];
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
    /** @var array<string, mixed>|null resultado de simular o importar un paquete (CFG-30) */
    public ?array $resultado_paquete = null;
    /** CSV del log del paquete en base64, para descargarlo desde la página. */
    public string $log_paquete_csv = '';

    /** Tamaño máximo de un paquete subido (CFG-32). */
    private const MAX_PAQUETE = 5 * 1024 * 1024;
    /** Paquetes que se aceptan en una misma subida. */
    private const MAX_PAQUETES = 100;
    /** Entradas del log que se pintan; el CSV las lleva todas. */
    public const LOG_VISIBLE = 500;

    /**
     * Opcionales de cada grupo del configurador, para verlos y editarlos sin
     * salir de la página: id_grupo => list<{id, codigo, nombre, activo, precio}>.
     *
     * @var array<int, list<array<string, mixed>>>
     */
    public array $miembros = [];
    /** @var array<int, int> id_grupo => otros configuradores que usan el grupo */
    public array $grupo_compartido = [];
    /** @var array<int, string> id_opcional => precio genérico en la lista por defecto */
    public array $precios = [];
    /** @var list<array<string, mixed>> candidatos a añadir a un grupo: los que no están en el configurador */
    public array $todos_opcionales = [];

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

        if ($this->configurador !== null && $this->request->query->getBoolean('exportar')) {
            $this->exportar();
            return;
        }
        if ($this->configurador === null && $this->request->query->getBoolean('exportar_todos')) {
            $this->exportarTodos();
            if ($this->template === false) {
                return;
            }
        }

        if ($this->request->isMethod('POST')) {
            $this->procesar($this->request->request);
        }

        if ($this->configurador !== null) {
            $this->grupos = $this->configurador->grupos();
            $this->opcionales = $this->configurador->opcionales();
            $this->cargarMiembros();
            $this->contenido = self::contenido($this->grupos, $this->opcionales);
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
        if ($post->has('simular_paquete') || $post->has('importar_paquete')) {
            $this->paquete($post->has('importar_paquete'));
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
            $post->has('set_grupo') => $c->set_grupo($post->getInt('id_grupo'), $post->has('obligatorio'),
                $this->ordenGrupo($post), $min, $max),
            $post->has('ordenar_contenido') => $this->ordenar($post),
            $post->has('quitar_grupo') => $c->quitar_grupo($post->getInt('quitar_grupo')) ? '' : 'No se pudo quitar el grupo.',
            $post->has('set_opcional') => $c->set_opcional($post->getInt('id_opcional'), $post->has('obligatorio'), $min, $max,
                catalogo_configurador::entero_o_nulo($post->get('orden', ''))),
            $post->has('quitar_opcional') => $c->quitar_opcional($post->getInt('quitar_opcional')) ? '' : 'No se pudo quitar el opcional.',
            $post->has('add_miembro_grupo') => $this->miembroGrupo($post->getInt('id_grupo'), $post->getInt('id_opcional'), true),
            $post->has('quitar_miembro_grupo') => $this->miembroGrupo($post->getInt('id_grupo'), $post->getInt('quitar_miembro_grupo'), false),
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

    /**
     * Grupos y sueltos juntos, en el orden en que los ve el artículo (como
     * ConfiguradorEvaluador): sin orden al final; a igual orden, grupos antes.
     *
     * @param list<array<string, mixed>> $grupos
     * @param list<array<string, mixed>> $sueltos
     * @return list<array{tipo: string, dato: array<string, mixed>}>
     */
    public static function contenido(array $grupos, array $sueltos): array
    {
        $items = [];
        foreach ($grupos as $i => $g) {
            $items[] = ['tipo' => 'grupo', 'dato' => $g, 'clave' => [$g['orden'] === null ? 1 : 0, (int) $g['orden'], 0, $i]];
        }
        foreach ($sueltos as $i => $o) {
            $items[] = ['tipo' => 'suelto', 'dato' => $o, 'clave' => [$o['orden'] === null ? 1 : 0, (int) $o['orden'], 1, $i]];
        }
        usort($items, static fn (array $a, array $b): int => $a['clave'] <=> $b['clave']);

        return array_map(static fn (array $i): array => ['tipo' => $i['tipo'], 'dato' => $i['dato']], $items);
    }

    /**
     * Posición al guardar un grupo: la enviada; si no, la que ya tiene; y si
     * es nuevo, al final (el orden se edita con «Guardar orden»).
     */
    private function ordenGrupo(InputBag $post): int
    {
        if ((string) $post->get('orden', '') !== '') {
            return $post->getInt('orden');
        }
        foreach ($this->configurador->grupos() as $g) {
            if ((int) $g['id_grupo'] === $post->getInt('id_grupo')) {
                return (int) $g['orden'];
            }
        }

        return $this->configurador->siguiente_orden();
    }

    /**
     * «Guardar orden»: posiciones de grupos y sueltos (`orden_grupo[id]`,
     * `orden_suelto[id]`) y de los miembros de cada grupo
     * (`orden_miembro[id_grupo][id_opcional]`). Solo grupos de este
     * configurador; el orden de miembros es del grupo y vale en todos los
     * configuradores que lo usan.
     */
    private function ordenar(InputBag $post): string
    {
        $c = $this->configurador;
        $error = $c->ordenar(self::posiciones($post->all('orden_grupo')), self::posiciones($post->all('orden_suelto')));
        $propios = array_map(static fn (array $g): int => (int) $g['id_grupo'], $c->grupos());
        $rel = new catalogo_opcional_grupo_rel();
        foreach ($post->all('orden_miembro') as $idGrupo => $miembros) {
            if (!in_array((int) $idGrupo, $propios, true) || !is_array($miembros)) {
                continue;
            }
            if (!$rel->ordenar((int) $idGrupo, self::posiciones($miembros))) {
                $error = 'No se pudo guardar el orden de los opcionales del grupo.';
            }
        }

        return $error;
    }

    /**
     * id => posición, solo enteros (los vacíos o no numéricos se ignoran).
     *
     * @param array<mixed> $valores
     * @return array<int, int>
     */
    public static function posiciones(array $valores): array
    {
        $out = [];
        foreach ($valores as $id => $n) {
            if ((int) $id > 0 && is_scalar($n) && preg_match('/^-?\d+$/', trim((string) $n))) {
                $out[(int) $id] = (int) $n;
            }
        }

        return $out;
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

    /** Descarga el configurador abierto como paquete Excel (CFG-31). Solo lee. */
    private function exportar(): void
    {
        $hojas = ConfiguradorPaqueteExporter::hojas($this->db, (int) $this->configurador->id);
        if ($hojas === []) {
            $this->new_error_msg('Configurador no encontrado.');
            return;
        }
        $this->descargar(ConfiguradorPaqueteExporter::nombreFichero((string) $this->configurador->codigo), $hojas);
    }

    /**
     * Descarga en un ZIP el paquete de cada configurador con grupos o con
     * artículos que tienen opcionales (para completarlos en lote con SAP).
     * Solo lee.
     */
    private function exportarTodos(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'cfgzip');
        if ($tmp === false) {
            $this->new_error_msg('No se pudo preparar la exportación.');
            return;
        }
        try {
            $lote = ConfiguradorPaqueteExporter::zip($this->db, $tmp);
            if ($lote['incluidos'] === []) {
                $this->new_advice('Ningún configurador tiene grupos ni artículos con opcionales: no hay nada que exportar.');
                return;
            }
            $this->template = false;
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="configuradores_' . date('Ymd_Hi') . '.zip"');
            header('Content-Length: ' . (string) filesize($tmp));
            header('Cache-Control: max-age=0');
            readfile($tmp);
        } catch (\Throwable $e) {
            $this->new_error_msg('No se pudo exportar: ' . $e->getMessage());
        } finally {
            @unlink($tmp);
        }
    }

    /** @param array<string, list<list<mixed>>> $hojas */
    private function descargar(string $nombre, array $hojas): void
    {
        $this->template = false;
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . $nombre . '"');
        header('Cache-Control: max-age=0');
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx(ConfiguradorPaqueteExporter::libro($hojas)))->save('php://output');
    }

    /**
     * Simula o importa uno o varios paquetes subidos (CFG-29/30/32), uno tras
     * otro y en orden de nombre. Lo existente nunca se cambia. Un fichero que
     * no se puede leer se informa y no impide los demás.
     */
    private function paquete(bool $importar): void
    {
        $files = $this->request->files->get('paquete');
        $files = array_values(array_filter(is_array($files) ? $files : [$files]));
        if ($files === []) {
            $this->new_error_msg('No se recibió ningún fichero válido.');
            return;
        }
        if (count($files) > self::MAX_PAQUETES) {
            $this->new_error_msg('Como máximo ' . self::MAX_PAQUETES . ' paquetes por subida.');
            return;
        }
        usort($files, static fn ($a, $b): int => strnatcasecmp((string) $a->getClientOriginalName(), (string) $b->getClientOriginalName()));

        $importer = new ConfiguradorPaqueteImporter($this->db);
        $resultados = [];
        foreach ($files as $file) {
            $nombre = (string) $file->getClientOriginalName();
            $error = match (true) {
                !$file->isValid() => 'no se recibió bien',
                strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) !== 'xlsx' => 'debe ser un fichero .xlsx',
                (int) $file->getSize() > self::MAX_PAQUETE => 'supera el tamaño máximo (5 MB)',
                default => '',
            };
            if ($error === '') {
                try {
                    $paquete = ConfiguradorPaqueteReader::desdeFichero($file->getPathname());
                } catch (\Throwable $e) {
                    $error = 'no se pudo leer: ' . $e->getMessage();
                }
            }
            if ($error !== '') {
                $this->new_error_msg($nombre . ': ' . $error);
                continue;
            }
            $resultados[$nombre] = $importar ? $importer->importar($paquete) : $importer->simular($paquete);
        }
        if ($resultados === []) {
            return;
        }

        if (count($resultados) === 1) {
            $this->resultado_paquete = reset($resultados);
            $this->resultado_paquete['fichero'] = (string) array_key_first($resultados);
        } else {
            $this->resultado_paquete = ConfiguradorPaqueteImporter::combinar($resultados);
            $this->resultado_paquete['fichero'] = count($resultados) . ' paquetes';
        }
        $this->log_paquete_csv = base64_encode(ConfiguradorPaqueteImporter::csv($this->resultado_paquete['log']));

        $r = $this->resultado_paquete['resumen'];
        if ($importar) {
            $this->new_message('Paquete importado: ' . $r['creados'] . ' creados, ' . $r['anadidos'] . ' añadidos, '
                . $r['completados'] . ' completados. Revisa el log.');
        } else {
            $this->new_advice('Simulación: no se ha guardado nada. Si el resultado es correcto, vuelve a subir '
                . (count($resultados) > 1 ? 'los ficheros' : 'el fichero') . ' con «Importar».');
        }
    }

    /**
     * Añade o quita un opcional de un grupo del configurador. El grupo es
     * compartido: el cambio vale para todo lo que lo use. Un suelto de este
     * configurador no puede entrar en uno de sus grupos (OPG-11).
     */
    private function miembroGrupo(int $idGrupo, int $idOpcional, bool $anadir): string
    {
        $c = $this->configurador;
        $enConfigurador = array_filter($c->grupos(), static fn (array $g): bool => (int) $g['id_grupo'] === $idGrupo);
        if ($enConfigurador === []) {
            return 'El grupo no está en este configurador.';
        }
        $opcional = $idOpcional > 0 ? (new catalogo_opcional())->get($idOpcional) : false;
        if (!$opcional) {
            return 'Opcional no encontrado.';
        }

        if (!$anadir) {
            return $opcional->remove_from_grupo($idGrupo) ? '' : 'No se pudo quitar el opcional del grupo.';
        }
        foreach ($c->opcionales() as $suelto) {
            if ((int) $suelto['id_opcional'] === $idOpcional) {
                return 'Ese opcional ya es suelto en este configurador: quítalo de los sueltos antes de añadirlo al grupo.';
            }
        }
        if ($opcional->add_to_grupo($idGrupo)) {
            return '';
        }
        $errores = $opcional->get_errors();

        return $errores !== [] ? (string) $errores[0] : 'No se pudo añadir el opcional al grupo.';
    }

    /** Miembros de los grupos, precios genéricos y grupos compartidos, en pocas consultas. */
    private function cargarMiembros(): void
    {
        $idsGrupo = array_map(static fn (array $g): int => (int) $g['id_grupo'], $this->grupos);
        $this->miembros = array_fill_keys($idsGrupo, []);
        $this->grupo_compartido = array_fill_keys($idsGrupo, 0);
        $opcionales = [];
        if ($idsGrupo !== []) {
            $in = implode(',', $idsGrupo);
            // o.* trae la columna antigua id_grupo: la de la relación va con alias.
            foreach ($this->rows('SELECT o.*, r.id_grupo AS rel_id_grupo, r.orden AS rel_orden FROM catalogo_opcional_grupo_rel r INNER JOIN catalogo_opcionales o'
                . ' ON o.id = r.id_opcional WHERE r.id_grupo IN (' . $in . ') ORDER BY ' . catalogo_opcional_grupo_rel::ORDEN_SQL . ';') as $r) {
                $opcionales[(int) $r['id']] = $r;
                $this->miembros[(int) $r['rel_id_grupo']][] = ['id' => (int) $r['id'], 'codigo' => (string) $r['codigo'],
                    'nombre' => (string) $r['nombre'], 'activo' => (bool) $r['activo'],
                    'orden' => $r['rel_orden'] === null ? null : (int) $r['rel_orden']];
            }
            foreach ($this->rows('SELECT id_grupo, COUNT(*) AS n FROM ' . catalogo_configurador::T_GRUPOS
                . ' WHERE id_grupo IN (' . $in . ') AND id_configurador <> ' . (int) $this->configurador->id
                . ' GROUP BY id_grupo;') as $r) {
                $this->grupo_compartido[(int) $r['id_grupo']] = (int) $r['n'];
            }
        }
        $idsSuelto = array_map(static fn (array $o): int => (int) $o['id_opcional'], $this->opcionales);
        if ($idsSuelto !== []) {
            foreach ($this->rows('SELECT * FROM catalogo_opcionales WHERE id IN (' . implode(',', $idsSuelto) . ');') as $r) {
                $opcionales[(int) $r['id']] = $r;
            }
        }

        $default = (new catalogo_lista_precio())->get_default();
        $codlista = $default ? (string) $default->codlista : catalogo_lista_precio::DEFAULT_CODE;
        foreach ($opcionales as $id => $r) {
            $this->precios[$id] = self::texto_precio(new catalogo_opcional($r), $codlista);
        }

        $this->todos_opcionales = $this->rows('SELECT o.id, o.codigo, o.nombre FROM catalogo_opcionales o'
            . ' WHERE NOT EXISTS (SELECT 1 FROM ' . catalogo_configurador::T_OPCIONALES . ' co WHERE co.id_opcional = o.id'
            . ' AND co.id_configurador = ' . (int) $this->configurador->id . ')'
            . ' ORDER BY o.nombre ASC LIMIT 2000;');
    }

    /** Precio genérico legible: «+3 %», «150,00 €» o «—» si no tiene incremento. */
    public static function texto_precio(catalogo_opcional $o, string $codlista): string
    {
        if ($o->es_precio_porcentaje()) {
            $pct = (float) ($o->get_porcentaje($codlista) ?? 0);

            return $pct == 0.0 ? '—' : '+' . rtrim(rtrim(number_format($pct, 2, ',', '.'), '0'), ',') . ' %';
        }
        $precio = (float) $o->precio_en_lista($codlista);

        return $precio == 0.0 ? '—' : number_format($precio, 2, ',', '.') . ' €';
    }

    private function cargarOpciones(): void
    {
        // Candidatos a grupo: los que aún no están en el configurador.
        $this->todos_grupos = $this->rows('SELECT g.id, g.codigo, g.nombre FROM catalogo_opcional_grupos g'
            . ' WHERE NOT EXISTS (SELECT 1 FROM ' . catalogo_configurador::T_GRUPOS . ' cg WHERE cg.id_grupo = g.id'
            . ' AND cg.id_configurador = ' . (int) $this->configurador->id . ') ORDER BY g.nombre ASC;');
        // Candidatos a suelto del configurador: los que no están ya en uno de sus grupos (OPG-11).
        $this->todos_sueltos = $this->rows('SELECT o.id, o.codigo, o.nombre FROM catalogo_opcionales o'
            . ' WHERE NOT EXISTS (SELECT 1 FROM catalogo_opcional_grupo_rel r INNER JOIN catalogo_configurador_grupos cg'
            . ' ON cg.id_grupo = r.id_grupo WHERE r.id_opcional = o.id AND cg.id_configurador = ' . (int) $this->configurador->id . ')'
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
