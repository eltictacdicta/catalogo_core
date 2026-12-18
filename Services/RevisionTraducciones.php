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

use FSFramework\model\catalogo_traduccion_revision;

require_once __DIR__ . '/TraduccionesCatalogo.php';
require_once __DIR__ . '/TraduccionesCatalogoJson.php';
require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_traduccion_revision.php';

/**
 * Revisión, texto a texto, de las traducciones importadas.
 *
 * Las ha escrito un modelo de traducción: importar solo las deja pendientes, y
 * ninguna llega al catálogo hasta que alguien la valida. La lista sale siempre
 * de los textos del catálogo, en su orden, con lo importado encima: así el
 * original y la traducción actual son los de ahora, no los del fichero.
 */
class RevisionTraducciones
{
    /** Qué se ve: un estado, todo lo importado o todos los textos del catálogo. */
    public const VISTAS = [
        catalogo_traduccion_revision::PENDIENTE,
        catalogo_traduccion_revision::VALIDADA,
        catalogo_traduccion_revision::DESCARTADA,
        'importadas',
        'todo',
    ];

    private readonly catalogo_traduccion_revision $revisiones;

    public function __construct(
        private readonly TraduccionesCatalogo $catalogo,
        ?catalogo_traduccion_revision $revisiones = null
    ) {
        $this->revisiones = $revisiones ?? new catalogo_traduccion_revision();
    }

    /**
     * Deja pendientes las traducciones del fichero. Volver a importar lo mismo
     * no deshace lo validado.
     *
     * @return array{idioma: string, codidioma: string, pendientes: int, validadas: int, vacias: int, errores: list<array{clave: string, motivo: string, texto: string}>}
     * @throws \InvalidArgumentException ver TraduccionesCatalogoJson::analizar()
     */
    public function importar(string $json): array
    {
        $analisis = (new TraduccionesCatalogoJson($this->catalogo))->analizar($json);
        $idioma = $analisis['codidioma'];
        $anteriores = $this->revisiones->all_from_idioma($idioma);
        $informe = ['idioma' => $analisis['idioma'], 'codidioma' => $idioma, 'pendientes' => 0, 'validadas' => 0, 'vacias' => 0, 'errores' => []];

        foreach ($analisis['lineas'] as $linea) {
            if ($linea['fija']) {
                $informe['errores'][] = ['clave' => $linea['clave'], 'motivo' => $linea['motivo'], 'texto' => $linea['texto']];
                continue;
            }
            if ($linea['estado'] === 'vacia') {
                $informe['vacias']++;
                continue;
            }

            $revision = $anteriores[$linea['tipo']][$linea['clave']] ?? null;
            if ($revision !== null && $revision->estado === catalogo_traduccion_revision::VALIDADA
                && in_array($linea['texto'], [$revision->propuesta, $linea['actual']], true)) {
                $informe['validadas']++;
                continue;
            }
            $revision ??= $this->nueva($idioma, $linea['tipo'], $linea['clave']);
            $revision->origen = $linea['origen'];
            $revision->propuesta = $linea['texto'];
            $revision->estado = catalogo_traduccion_revision::PENDIENTE;
            if ($revision->save()) {
                $informe['pendientes']++;
            } else {
                $informe['errores'][] = ['clave' => $linea['clave'], 'motivo' => 'guardar', 'texto' => $linea['texto']];
            }
        }

        return $informe;
    }

    /** @return array<string, int> vista => cuántos textos */
    public function recuentos(string $idioma): array
    {
        return self::contar($this->filas($idioma));
    }

    /**
     * Un tramo de la lista. Se avanza desde el último texto visto (`tras`) y no
     * por número de página: al validar, lo pendiente mengua y las páginas se
     * moverían saltándose textos.
     *
     * @param string $tras id de fila, o vacío desde el principio
     * @return array{filas: list<array<string, mixed>>, recuentos: array<string, int>, encontradas: int, desde: int, anterior: ?string, siguiente: ?string}
     */
    public function listar(string $idioma, string $vista, string $tipo, string $query, string $tras, int $porPagina): array
    {
        $todas = $this->filas($idioma);
        $query = mb_strtolower(trim($query), 'UTF-8');
        $vistas = [];
        $inicio = 0;
        $pasada = $tras === '' || !in_array($tras, array_column($todas, 'id'), true);
        foreach ($todas as $fila) {
            if (self::en_vista($fila, $vista) && ($tipo === '' || $fila['tipo'] === $tipo) && self::contiene($fila, $query)) {
                $vistas[] = $fila;
                $inicio += $pasada ? 0 : 1;
            }
            $pasada = $pasada || $fila['id'] === $tras;
        }

        $tramo = array_slice($vistas, $inicio, $porPagina);
        $previo = $inicio - $porPagina;

        return [
            'filas' => $tramo,
            'recuentos' => self::contar($todas),
            'encontradas' => count($vistas),
            'desde' => $inicio + 1,
            'anterior' => $inicio === 0 ? null : ($previo > 0 ? $vistas[$previo - 1]['id'] : ''),
            'siguiente' => $inicio + count($tramo) < count($vistas) ? $tramo[count($tramo) - 1]['id'] : null,
        ];
    }

    /** @return array<string, mixed>|null fila de partials/traducciones/revision_fila.html.twig; solo lo importado */
    public function una(string $idioma, string $tipo, string $clave): ?array
    {
        $revision = $this->revision($idioma, $tipo, $clave);
        $texto = $revision === null ? null : $this->catalogo->una($tipo, $idioma, $clave);

        return $texto === null ? null : self::fila($tipo, $texto, $revision);
    }

    /**
     * Da por buena una traducción, corregida o no, y la pasa al catálogo.
     *
     * @return string vacío si se ha guardado, o el final de una clave catalogo-traducciones-motivo-*
     */
    public function validar(string $idioma, string $tipo, string $clave, string $texto): string
    {
        return $this->publicar($this->revision($idioma, $tipo, $clave), $idioma, $tipo, $clave, $texto);
    }

    private function publicar(?catalogo_traduccion_revision $revision, string $idioma, string $tipo, string $clave, string $texto): string
    {
        $texto = trim($texto);
        if ($revision === null) {
            return 'no-existe';
        }
        if ($texto === '') {
            return 'vacia';
        }
        if (!TraduccionesCatalogo::cabe($tipo, $texto)) {
            return 'largo';
        }
        if (!$this->catalogo->guardar($tipo, $idioma, $clave, $texto)) {
            return 'guardar';
        }
        $revision->estado = catalogo_traduccion_revision::VALIDADA;

        return $revision->save() ? '' : 'guardar';
    }

    /**
     * Valida de golpe todas las traducciones pendientes de un idioma, tal y
     * como se importaron. Las que no se pueden publicar (vacía, demasiado larga,
     * ya fuera del catálogo…) se quedan pendientes para revisarlas una a una.
     *
     * @return array{validadas: int, omitidas: int}
     */
    public function validar_pendientes(string $idioma): array
    {
        $informe = ['validadas' => 0, 'omitidas' => 0];
        foreach ($this->revisiones->all_from_idioma($idioma) as $tipo => $revisiones) {
            foreach ($revisiones as $clave => $revision) {
                if ($revision->estado !== catalogo_traduccion_revision::PENDIENTE) {
                    continue;
                }
                if ($this->publicar($revision, $idioma, (string) $tipo, (string) $clave, (string) $revision->propuesta) === '') {
                    $informe['validadas']++;
                } else {
                    $informe['omitidas']++;
                }
            }
        }

        return $informe;
    }

    /**
     * Da por revisada una traducción cuyo texto ya ha guardado quien llama
     * (un editor con sus propias reglas).
     */
    public function marcar_validada(string $idioma, string $tipo, string $clave): bool
    {
        $revision = $this->revision($idioma, $tipo, $clave);
        if ($revision === null) {
            return false;
        }
        $revision->estado = catalogo_traduccion_revision::VALIDADA;

        return (bool) $revision->save();
    }

    /** Rechaza una traducción que aún no se ha validado: el catálogo no cambia. */
    public function descartar(string $idioma, string $tipo, string $clave): bool
    {
        $revision = $this->revision($idioma, $tipo, $clave);
        if ($revision === null || $revision->estado === catalogo_traduccion_revision::VALIDADA) {
            return false;
        }
        $revision->estado = catalogo_traduccion_revision::DESCARTADA;

        return (bool) $revision->save();
    }

    public function descartar_pendientes(string $idioma): bool
    {
        return $this->revisiones->descartar_pendientes($idioma);
    }

    /**
     * Lo que un texto tiene por revisar en cada idioma, para validarlo donde se edita.
     *
     * @return array<string, array<string, mixed>> idioma => fila, como una()
     */
    public function propuestas(string $tipo, string $clave): array
    {
        $propuestas = [];
        foreach (array_keys($this->catalogo->idiomas()) as $idioma) {
            $fila = $this->una((string) $idioma, $tipo, $clave);
            if ($fila !== null && $fila['estado'] === catalogo_traduccion_revision::PENDIENTE) {
                $propuestas[(string) $idioma] = $fila;
            }
        }

        return $propuestas;
    }

    /**
     * Claves con algo por revisar, sin leer los textos: para señalarlas en una
     * lista. Puede incluir claves que ya no están en el catálogo (pendientes() no).
     *
     * @return array<string, array<string, true>> tipo => clave => true
     */
    public function claves_pendientes(string $idioma): array
    {
        $claves = [];
        foreach ($this->revisiones->all_from_idioma($idioma) as $tipo => $revisiones) {
            foreach ($revisiones as $clave => $revision) {
                if ($revision->estado === catalogo_traduccion_revision::PENDIENTE) {
                    $claves[$tipo][$clave] = true;
                }
            }
        }

        return $claves;
    }

    /** @return array<string, list<string>> tipo => claves con una traducción por revisar */
    public function pendientes(string $idioma): array
    {
        $claves = [];
        foreach ($this->filas($idioma) as $fila) {
            if ($fila['estado'] === catalogo_traduccion_revision::PENDIENTE) {
                $claves[$fila['tipo']][] = $fila['clave'];
            }
        }

        return $claves;
    }

    private function revision(string $idioma, string $tipo, string $clave): ?catalogo_traduccion_revision
    {
        return $this->revisiones->all_from_idioma($idioma)[$tipo][$clave] ?? null;
    }

    private function nueva(string $idioma, string $tipo, string $clave): catalogo_traduccion_revision
    {
        $revision = clone $this->revisiones;
        $revision->codidioma = $idioma;
        $revision->tipo = $tipo;
        $revision->clave = $clave;

        return $revision;
    }

    /** @return list<array<string, mixed>> todos los textos del catálogo con lo importado */
    private function filas(string $idioma): array
    {
        $revisiones = $this->revisiones->all_from_idioma($idioma);
        if ($revisiones === []) {
            return [];
        }
        $filas = [];
        foreach (TraduccionesCatalogo::tipos() as $tipo) {
            foreach ($this->catalogo->textos($tipo, $idioma, false) as $texto) {
                $filas[] = self::fila($tipo, $texto, $revisiones[$tipo][$texto['clave']] ?? null);
            }
        }

        return $filas;
    }

    /**
     * @param array<string, mixed> $texto fila de TraduccionesCatalogo
     * @return array<string, mixed>
     */
    private static function fila(string $tipo, array $texto, ?catalogo_traduccion_revision $revision): array
    {
        $estado = $revision === null ? '' : $revision->estado;
        $propuesta = $revision === null ? '' : $revision->propuesta;
        $validada = $estado === catalogo_traduccion_revision::VALIDADA;

        $avisos = [];
        if ($estado === catalogo_traduccion_revision::PENDIENTE) {
            $avisos = array_keys(array_filter([
                'origen-cambiado' => TraduccionesCatalogoJson::normal($revision->origen) !== TraduccionesCatalogoJson::normal($texto['origen']),
                'largo' => !TraduccionesCatalogo::cabe($tipo, $propuesta),
                'numeros' => TraduccionesCatalogoJson::numeros($texto['origen']) !== TraduccionesCatalogoJson::numeros($propuesta),
            ]));
        }

        return [
            'id' => $tipo . '|' . $texto['clave'],
            'tipo' => $tipo,
            'clave' => $texto['clave'],
            'url' => $texto['url'] ?? '',
            'origen' => $texto['origen'],
            'actual' => $texto['texto'],
            'propuesta' => $propuesta,
            'texto' => $validada || $revision === null ? $texto['texto'] : $propuesta,
            'estado' => $estado,
            'avisos' => $avisos,
            'maximo' => $texto['maximo'],
        ];
    }

    /** @param array<string, mixed> $fila */
    private static function en_vista(array $fila, string $vista): bool
    {
        return match ($vista) {
            'todo' => true,
            'importadas' => $fila['estado'] !== '',
            default => $fila['estado'] === $vista,
        };
    }

    /** @param array<string, mixed> $fila */
    private static function contiene(array $fila, string $query): bool
    {
        return $query === '' || str_contains(
            mb_strtolower($fila['clave'] . "\n" . $fila['origen'] . "\n" . $fila['actual'] . "\n" . $fila['propuesta'], 'UTF-8'),
            $query
        );
    }

    /**
     * @param list<array<string, mixed>> $filas
     * @return array<string, int>
     */
    private static function contar(array $filas): array
    {
        $recuentos = [];
        foreach (self::VISTAS as $vista) {
            $recuentos[$vista] = count(array_filter($filas, static fn (array $f): bool => self::en_vista($f, $vista)));
        }

        return $recuentos;
    }
}
