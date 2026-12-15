<?php

declare(strict_types=1);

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

namespace FSFramework\Plugins\catalogo_core\Services;

use FSFramework\model\articulo_descripcion;
use FSFramework\model\catalogo_idioma;
use FSFramework\model\catalogo_opcional;
use FSFramework\model\catalogo_opcional_grupo;
use FSFramework\model\catalogo_opcional_grupo_idioma;
use FSFramework\model\catalogo_opcional_idioma;
use FSFramework\model\familia_descripcion;

require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_idioma.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/familia_descripcion.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/articulo_descripcion.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_idioma.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_opcional_grupo_idioma.php';

/**
 * Qué contenido del catálogo está traducido y qué falta, por tipo e idioma.
 * Solo cuenta lo que tiene texto en el idioma por defecto. Lee con una consulta
 * por pantalla y escribe por los modelos, que son los dueños de las reglas.
 */
class TraduccionesCatalogo
{
    /** @var array<string, array{tabla: string, clave: string, texto: string, idiomas: string, clave_idioma: string, texto_idioma: string, maximo: int, url: string}> */
    private const TIPOS = [
        'familias' => [
            'tabla' => 'familias', 'clave' => 'codfamilia', 'texto' => 'descripcion',
            'idiomas' => 'familia_descripciones', 'clave_idioma' => 'codfamilia', 'texto_idioma' => 'descripcion',
            'maximo' => 100, 'url' => 'index.php?page=ventas_familia&cod=',
        ],
        'articulos' => [
            'tabla' => 'articulos', 'clave' => 'referencia', 'texto' => 'descripcion',
            'idiomas' => 'articulo_descripciones', 'clave_idioma' => 'referencia', 'texto_idioma' => 'descripcion',
            'maximo' => 0, 'url' => 'index.php?page=ventas_articulo&ref=',
        ],
        'grupos' => [
            'tabla' => 'catalogo_opcional_grupos', 'clave' => 'codigo', 'texto' => 'nombre',
            'idiomas' => 'catalogo_opcional_grupo_idiomas', 'clave_idioma' => 'codigo', 'texto_idioma' => 'nombre',
            'maximo' => 100, 'url' => '',
        ],
        'opcionales' => [
            'tabla' => 'catalogo_opcionales', 'clave' => 'codigo', 'texto' => 'nombre',
            'idiomas' => 'catalogo_opcional_idiomas', 'clave_idioma' => 'codigo', 'texto_idioma' => 'nombre',
            'maximo' => 100, 'url' => '',
        ],
    ];

    /** @var object fs_db2 o un doble */
    private object $db;

    private string $defecto;

    public function __construct(?object $db = null, ?string $defecto = null)
    {
        if ($db === null) {
            // Los modelos crean su tabla si aún no existe.
            new familia_descripcion();
            new articulo_descripcion();
            new catalogo_opcional_idioma();
            new catalogo_opcional_grupo_idioma();
        }
        $this->db = $db ?? new \fs_db2();
        $this->defecto = $defecto ?? (new catalogo_idioma())->get_effective_default_code();
    }

    /** @return list<string> */
    public static function tipos(): array
    {
        return array_keys(self::TIPOS);
    }

    /**
     * Idiomas a los que se traduce: los activos menos el de por defecto.
     *
     * @return array<string, string> código => nombre
     */
    public function idiomas(): array
    {
        $idiomas = [];
        foreach ((new catalogo_idioma())->all_activos() as $idioma) {
            if ((string) $idioma->codidioma !== $this->defecto) {
                $idiomas[(string) $idioma->codidioma] = (string) $idioma->nombre;
            }
        }

        return $idiomas;
    }

    /** @return array{total: int, faltan: int} */
    public function recuento(string $tipo, string $idioma): array
    {
        [$desde, $base, $traduccion] = $this->consulta($tipo, $idioma);
        $fila = $this->db->select("SELECT COUNT(*) AS total, SUM(CASE WHEN $traduccion = '' THEN 1 ELSE 0 END) AS faltan"
            . " $desde WHERE $base <> '';");

        return ['total' => (int) ($fila[0]['total'] ?? 0), 'faltan' => (int) ($fila[0]['faltan'] ?? 0)];
    }

    /**
     * Textos de un tipo para traducirlos.
     *
     * @return array{filas: list<array<string, mixed>>, encontradas: int} filas de partials/translations/row.html.twig
     */
    public function buscar(string $tipo, string $idioma, string $query, bool $soloFaltan, int $pagina, int $porPagina): array
    {
        [$desde, $base, $traduccion, $clave] = $this->consulta($tipo, $idioma);
        $donde = " WHERE $base <> ''";
        if ($soloFaltan) {
            $donde .= " AND $traduccion = ''";
        }
        $query = mb_strtolower(trim($query), 'UTF-8');
        if ($query !== '') {
            $like = $this->db->var2str('%' . $query . '%');
            $donde .= " AND (LOWER($clave) LIKE $like OR LOWER($base) LIKE $like OR LOWER($traduccion) LIKE $like)";
        }

        $total = $this->db->select("SELECT COUNT(*) AS total $desde$donde;");
        $filas = $this->db->select_limit(
            "SELECT $clave AS clave, $base AS origen, $traduccion AS texto $desde$donde ORDER BY $base ASC, $clave ASC",
            $porPagina,
            max(0, $pagina - 1) * $porPagina
        );

        return [
            'filas' => array_map(fn (array $f): array => $this->fila($tipo, $f), $filas ?: []),
            'encontradas' => (int) ($total[0]['total'] ?? 0),
        ];
    }

    /**
     * Todos los textos de un tipo, sin paginar.
     *
     * @return list<array<string, mixed>>
     */
    public function textos(string $tipo, string $idioma, bool $soloFaltan): array
    {
        return $this->buscar($tipo, $idioma, '', $soloFaltan, 1, PHP_INT_MAX)['filas'];
    }

    /** @return array{codigo: string, nombre: string} */
    public function idioma_defecto(): array
    {
        $nombre = $this->defecto;
        foreach ((new catalogo_idioma())->all_activos() as $idioma) {
            if ((string) $idioma->codidioma === $this->defecto) {
                $nombre = (string) $idioma->nombre;
            }
        }

        return ['codigo' => $this->defecto, 'nombre' => $nombre];
    }

    /** El límite es de la columna, que guarda el texto con las entidades de no_html(). */
    public static function cabe(string $tipo, string $texto): bool
    {
        $maximo = self::TIPOS[$tipo]['maximo'];
        $guardado = str_replace(['&', '"', "'", '<', '>'], ['&amp;', '&quot;', '&#39;', '&lt;', '&gt;'], trim($texto));

        return $maximo === 0 || mb_strlen($guardado, 'UTF-8') <= $maximo;
    }

    /** @return array<string, mixed>|null */
    public function una(string $tipo, string $idioma, string $clave): ?array
    {
        [$desde, $base, $traduccion, $columna] = $this->consulta($tipo, $idioma);
        $filas = $this->db->select("SELECT $columna AS clave, $base AS origen, $traduccion AS texto $desde"
            . " WHERE $columna = " . $this->db->var2str($clave) . ';');

        return $filas ? $this->fila($tipo, $filas[0]) : null;
    }

    /** Guarda una traducción; vacía = quitarla. */
    public function guardar(string $tipo, string $idioma, string $clave, string $texto): bool
    {
        $texto = trim($texto);
        switch ($tipo) {
            case 'familias':
                $familia = (new \familia())->get($clave);

                return $familia && $familia->set_descripcion_idioma($idioma, $texto);
            case 'articulos':
                $articulo = (new \articulo())->get($clave);
                if (!$articulo) {
                    return false;
                }
                // La descripción larga del idioma no se edita aquí: se conserva.
                $larga = self::plano((string) $articulo->get_descripcion_larga_idioma($idioma));

                return $articulo->set_descripcion_idioma($idioma, $texto, $larga !== '' ? $larga : null);
            case 'grupos':
                $grupo = (new catalogo_opcional_grupo())->get_by_codigo($clave);

                return $grupo && $grupo->set_idioma($idioma, $texto);
            case 'opcionales':
                $opcional = (new catalogo_opcional())->get_by_codigo($clave);
                if (!$opcional) {
                    return false;
                }
                $fila = (new catalogo_opcional_idioma())->get_by_opcional_idioma($clave, $idioma);

                // Sin nombre no queda traducción: tampoco su descripción.
                return $opcional->set_idioma($idioma, $texto, $fila && $texto !== '' ? self::plano((string) $fila->descripcion) : '');
        }

        return false;
    }

    /**
     * Los modelos guardan comillas y signos como entidades (36&quot;) y las
     * plantillas ya escapan: se edita el texto plano, o cada guardado volvería
     * a codificar lo codificado.
     */
    public static function plano(string $texto): string
    {
        return html_entity_decode($texto, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @param array<string, mixed> $fila clave, origen y texto
     * @return array<string, mixed>
     */
    private function fila(string $tipo, array $fila): array
    {
        $def = self::TIPOS[$tipo];
        $texto = self::plano((string) $fila['texto']);

        return [
            'clave' => (string) $fila['clave'],
            'etiqueta' => (string) $fila['clave'],
            'origen' => self::plano((string) $fila['origen']),
            'texto' => $texto,
            'falta' => trim($texto) === '',
            'maximo' => $def['maximo'],
            'url' => $def['url'] === '' ? '' : $def['url'] . rawurlencode((string) $fila['clave']),
        ];
    }

    /**
     * FROM y las expresiones del texto base, de la traducción y de la clave.
     * La descripción de un artículo en el idioma por defecto puede estar en su
     * fila de idioma o en `articulos.descripcion` (articulo::get_descripcion_idioma).
     *
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function consulta(string $tipo, string $idioma): array
    {
        $d = self::TIPOS[$tipo] ?? throw new \InvalidArgumentException('Tipo de contenido desconocido: ' . $tipo);
        $union = fn (string $alias, string $codigo): string => " LEFT JOIN {$d['idiomas']} $alias ON $alias.{$d['clave_idioma']} = b.{$d['clave']}"
            . " AND $alias.codidioma = " . $this->db->var2str($codigo);
        $desde = "FROM {$d['tabla']} b" . $union('t', $idioma);
        $base = "COALESCE(b.{$d['texto']}, '')";
        if ($tipo === 'articulos') {
            $desde .= $union('p', $this->defecto);
            $base = "COALESCE(NULLIF(p.{$d['texto_idioma']}, ''), b.{$d['texto']}, '')";
        }

        return [$desde, $base, "COALESCE(t.{$d['texto_idioma']}, '')", "b.{$d['clave']}"];
    }
}
