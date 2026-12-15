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

/**
 * Fichero JSON para traducir el catálogo fuera, con un modelo de traducción:
 * sale con lo que falta en un idioma y vuelve con `traduccion` rellena.
 *
 * El fichero de vuelta lo ha escrito un modelo, así que no se da nada por
 * bueno: cada texto se coteja con el catálogo y lo que no cuadra se rechaza
 * con su motivo, sin parar el resto.
 */
class TraduccionesCatalogoJson
{
    private const FORMATO = 'traducciones_catalogo';

    private const VERSION = 1;

    public function __construct(
        private readonly TraduccionesCatalogo $catalogo
    ) {
    }

    /**
     * @param list<string> $tipos
     * @param int $maximo textos por fichero; 0 = todos
     * @param array<string, list<string>> $excluir tipo => claves que no hay que traducir otra vez
     */
    public function exportar(array $tipos, string $idioma, int $maximo = 0, array $excluir = []): string
    {
        $textos = [];
        foreach ($tipos as $tipo) {
            $fuera = array_flip($excluir[$tipo] ?? []);
            foreach ($this->catalogo->textos($tipo, $idioma, true) as $fila) {
                if (isset($fuera[$fila['clave']])) {
                    continue;
                }
                $texto = ['tipo' => $tipo, 'clave' => $fila['clave'], 'origen' => $fila['origen'], 'traduccion' => ''];
                if ($fila['maximo'] > 0) {
                    $texto['maximo'] = $fila['maximo'];
                }
                $textos[] = $texto;
            }
        }
        if ($maximo > 0) {
            $textos = array_slice($textos, 0, $maximo);
        }

        $origen = $this->catalogo->idioma_defecto();
        $destino = ['codigo' => $idioma, 'nombre' => $this->catalogo->idiomas()[$idioma] ?? $idioma];
        $cabecera = [
            'formato' => self::FORMATO,
            'version' => self::VERSION,
            'instrucciones' => "Traduce del {$origen['nombre']} ({$origen['codigo']}) al {$destino['nombre']} ({$destino['codigo']})"
                . ' los textos de un catálogo de productos. Escribe cada traducción en "traduccion" y no cambies nada más:'
                . ' ni "tipo", ni "clave", ni "origen", ni el número de textos.'
                . ' Conserva tal cual números, medidas, referencias, códigos, marcas y signos.'
                . ' Usa el mismo término para el mismo concepto en todo el fichero.'
                . ' Si hay "maximo", la traducción no puede superar ese número de caracteres.'
                . ' Si no sabes traducir un texto, deja "traduccion" vacía.'
                . ' Devuelve solo el JSON completo, sin comentarios.',
            'idioma_origen' => $origen,
            'idioma_destino' => $destino,
        ];

        // Un texto por línea: ocupa menos y se puede repasar a ojo.
        $opciones = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;
        $lineas = array_map(static fn (array $t): string => '    ' . json_encode($t, $opciones), $textos);

        return substr((string) json_encode($cabecera, $opciones | JSON_PRETTY_PRINT), 0, -2)
            . ",\n    \"textos\": [\n" . implode(",\n", $lineas) . "\n    ]\n}\n";
    }

    /**
     * Coteja el fichero con el catálogo sin guardar nada.
     *
     * Estados: `nueva` (no había traducción), `cambia` (había otra), `igual`,
     * `vacia` y `error`. `motivo` es el final de una clave
     * catalogo-traducciones-motivo-*; sin ser error, pide repasar el texto.
     * `fija`: no se puede arreglar corrigiendo la traducción.
     *
     * @return array{idioma: string, codidioma: string, lineas: list<array{tipo: string, clave: string, origen: string, actual: string, texto: string, estado: string, motivo: string, fija: bool}>}
     * @throws \InvalidArgumentException el fichero no vale; el mensaje es el final de una clave catalogo-traducciones-fichero-*
     */
    public function analizar(string $json): array
    {
        $datos = self::leer($json);
        $destino = $datos['idioma_destino'] ?? '';
        $idioma = is_array($destino) ? ($destino['codigo'] ?? '') : $destino;
        if (!is_string($idioma) || !isset($this->catalogo->idiomas()[$idioma])) {
            throw new \InvalidArgumentException('idioma');
        }

        $actuales = [];
        $vistas = [];
        $lineas = [];
        foreach ($datos['textos'] as $texto) {
            $campo = static fn (string $c): string => is_array($texto) && is_scalar($texto[$c] ?? null) ? trim((string) $texto[$c]) : '';
            [$tipo, $clave, $origen] = [$campo('tipo'), $campo('clave'), $campo('origen')];
            if (in_array($tipo, TraduccionesCatalogo::tipos(), true)) {
                $actuales[$tipo] ??= array_column($this->catalogo->textos($tipo, $idioma, false), null, 'clave');
            }
            $fila = $actuales[$tipo][$clave] ?? null;
            $traduccion = TraduccionesCatalogo::plano($campo('traduccion'));

            $linea = [
                'tipo' => $tipo, 'clave' => $clave, 'origen' => $fila['origen'] ?? $origen, 'actual' => $fila['texto'] ?? '',
                'texto' => $traduccion, 'estado' => 'error', 'motivo' => '', 'fija' => false,
            ];
            if ($fila === null) {
                $linea = ['motivo' => 'no-existe', 'fija' => true] + $linea;
            } elseif (isset($vistas[$tipo][$clave])) {
                $linea = ['motivo' => 'repetida', 'fija' => true] + $linea;
            } elseif ($origen !== '' && self::normal($origen) !== self::normal($fila['origen'])) {
                // El modelo ha cruzado textos, o el original cambió después de exportar.
                $linea = ['motivo' => 'origen', 'fija' => true] + $linea;
            } elseif ($traduccion === '') {
                $linea['estado'] = 'vacia';
            } elseif ($fila['texto'] === $traduccion) {
                $linea['estado'] = 'igual';
            } elseif (!TraduccionesCatalogo::cabe($tipo, $traduccion)) {
                $linea['motivo'] = 'largo';
            } else {
                $linea['estado'] = $fila['falta'] ? 'nueva' : 'cambia';
                $linea['motivo'] = self::numeros($fila['origen']) !== self::numeros($traduccion) ? 'numeros' : '';
            }
            $vistas[$tipo][$clave] = true;
            $lineas[] = $linea;
        }

        return ['idioma' => $this->catalogo->idiomas()[$idioma], 'codidioma' => $idioma, 'lineas' => $lineas];
    }

    /**
     * Guarda las traducciones del fichero, también donde ya había otra: quien
     * llama solo manda lo que se ha elegido en la previsualización.
     *
     * @return array{idioma: string, guardadas: int, errores: list<array{clave: string, motivo: string, texto: string}>}
     * @throws \InvalidArgumentException ver analizar()
     */
    public function importar(string $json): array
    {
        $analisis = $this->analizar($json);
        $informe = ['idioma' => $analisis['idioma'], 'guardadas' => 0, 'errores' => []];
        foreach ($analisis['lineas'] as $linea) {
            if (in_array($linea['estado'], ['nueva', 'cambia'], true)) {
                if ($this->catalogo->guardar($linea['tipo'], $analisis['codidioma'], $linea['clave'], $linea['texto'])) {
                    $informe['guardadas']++;
                    continue;
                }
                $linea = ['estado' => 'error', 'motivo' => 'guardar'] + $linea;
            }
            if ($linea['estado'] === 'error') {
                $informe['errores'][] = ['clave' => $linea['clave'], 'motivo' => $linea['motivo'], 'texto' => $linea['texto']];
            }
        }

        return $informe;
    }

    /**
     * Los modelos suelen envolver el JSON en ```json o añadir una frase: se lee
     * desde la primera llave hasta la última.
     *
     * @return array<string, mixed> con `textos` como lista
     */
    private static function leer(string $json): array
    {
        $desde = strpos($json, '{');
        $hasta = strrpos($json, '}');
        $datos = $desde === false || $hasta === false ? null : json_decode(substr($json, $desde, $hasta - $desde + 1), true);
        if (!is_array($datos)) {
            throw new \InvalidArgumentException('json');
        }
        if (($datos['formato'] ?? '') !== self::FORMATO || !is_array($datos['textos'] ?? null)) {
            throw new \InvalidArgumentException('formato');
        }

        return $datos;
    }

    public static function normal(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', TraduccionesCatalogo::plano($texto)));
    }

    /**
     * Los números de un texto, ordenados: una medida cambiada se nota aquí.
     * Con sus decimales (12.5 no es 5.12); coma y punto valen lo mismo, que
     * cada idioma usa el suyo.
     *
     * @return list<string>
     */
    public static function numeros(string $texto): array
    {
        preg_match_all('/\d+(?:[.,]\d+)*/', $texto, $m);
        $numeros = str_replace(',', '.', $m[0]);
        sort($numeros, SORT_STRING);

        return $numeros;
    }
}
