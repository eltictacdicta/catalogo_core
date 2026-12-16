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

declare(strict_types=1);

namespace FSFramework\Plugins\catalogo_core\Services;

use FSFramework\model\tarif_articulo_imagen;

require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_articulo_imagen.php';

/**
 * Importación de imágenes de artículos: sueltas (el navegador valida los
 * nombres y luego manda cada imagen en base64) o en un ZIP subido por trozos.
 * La referencia sale del nombre del fichero, o del manifest.json del ZIP que
 * exporta la propia herramienta.
 */
final class ArticuloImagenesImportService
{
    public const EXTENSIONES = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

    private const MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

    /** Máximo de detalles por fichero en la respuesta del ZIP. */
    private const MAX_DETALLES = 100;

    /** Tamaño máximo, ya descomprimido, de cada fichero del ZIP: se lee entero en memoria. */
    private const MAX_FICHERO = 64 * 1048576;

    /**
     * Comprueba, solo por el nombre, qué imágenes se pueden importar.
     *
     * @param list<mixed> $nombres
     * @return array<string, mixed>
     */
    public function validar(array $nombres, bool $omitirConImagen): array
    {
        $imagen_model = new tarif_articulo_imagen();
        $images_info = [];
        $valid_count = 0;
        $invalid_count = 0;

        foreach ($nombres as $filename) {
            if (empty($filename)) {
                continue;
            }
            $filename = (string) $filename;

            $referencia = tarif_articulo_imagen::extract_referencia_from_filename($filename);
            $articulo_exists = tarif_articulo_imagen::articulo_exists($referencia);
            $has_existing_image = $articulo_exists && $imagen_model->count_from_articulo($referencia) > 0;
            $valid_extension = in_array(strtolower(pathinfo($filename, PATHINFO_EXTENSION)), self::EXTENSIONES, true);

            $is_valid = $articulo_exists && $valid_extension && (!$omitirConImagen || !$has_existing_image);

            if (!$valid_extension) {
                $message = 'Extensión no válida';
            } elseif (!$articulo_exists) {
                $message = 'Artículo no encontrado';
            } elseif ($omitirConImagen && $has_existing_image) {
                $message = 'El artículo ya tiene imagen';
            } else {
                $message = 'OK';
            }

            $images_info[] = [
                'filename' => $filename,
                'referencia' => $referencia,
                'articulo_exists' => $articulo_exists,
                'has_existing_image' => $has_existing_image,
                'valid_extension' => $valid_extension,
                'valid' => $is_valid,
                'status' => $is_valid ? 'pending' : 'invalid',
                'message' => $message,
            ];

            if ($is_valid) {
                $valid_count++;
            } else {
                $invalid_count++;
            }
        }

        return [
            'success' => true,
            'total' => count($images_info),
            'valid' => $valid_count,
            'invalid' => $invalid_count,
            'images' => $images_info,
        ];
    }

    /**
     * Guarda una imagen enviada en base64 para un artículo.
     *
     * @return array<string, mixed>
     */
    public function guardar(string $filename, string $referencia, string $base64): array
    {
        if ($filename === '' || $referencia === '' || $base64 === '') {
            return ['success' => false, 'error' => 'Datos incompletos'];
        }

        if (!tarif_articulo_imagen::articulo_exists($referencia)) {
            return ['success' => false, 'error' => 'Artículo no encontrado para la referencia: ' . $referencia];
        }

        $error = null;
        $result = tarif_articulo_imagen::upload_from_base64($referencia, $base64, $filename, $error);
        if ($result) {
            return ['success' => true, 'message' => 'Imagen guardada correctamente', 'imagen_id' => $result->id];
        }

        return ['success' => false, 'error' => $error ? $error : 'Error al guardar la imagen'];
    }

    /**
     * Cuenta las imágenes de un ZIP recién subido y si trae manifest.json.
     *
     * @return array{total_images: int, has_manifest: bool}
     */
    public static function resumenZip(string $zipPath): array
    {
        $zip = new \ZipArchive();
        $image_count = 0;
        $has_manifest = false;

        if ($zip->open($zipPath) === true) {
            $has_manifest = self::leerManifest($zip) !== null;
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                if (in_array($ext, self::EXTENSIONES, true) && !str_starts_with(basename($name), '.')) {
                    $image_count++;
                }
            }
            $zip->close();
        }

        return ['total_images' => $image_count, 'has_manifest' => $has_manifest];
    }

    /**
     * Importa las imágenes de un ZIP y lo borra al terminar. Con manifest.json
     * se respetan referencia, destacada y orden; sin él, la referencia es el
     * nombre del fichero.
     *
     * @return array<string, mixed>
     */
    public function procesarZip(string $zipPath, bool $omitirConImagen): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($zipPath) !== true) {
            return ['success' => false, 'error' => 'No se puede abrir el archivo ZIP'];
        }

        $manifest = self::leerManifest($zip);

        $imagen_model = new tarif_articulo_imagen();
        tarif_articulo_imagen::ensure_images_dir();
        $images_dir = tarif_articulo_imagen::get_images_path();
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $tenia = [];

        $stats = [
            'total' => 0,
            'imported' => 0,
            'skipped_existing' => 0,
            'skipped_no_article' => 0,
            'skipped_invalid' => 0,
            'errors' => 0,
            'details' => [],
        ];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry_name = (string) $zip->getNameIndex($i);
            $basename = basename($entry_name);

            // Directorios, ocultos y el manifest no son imágenes.
            if ($basename === '' || $basename === 'manifest.json' || str_starts_with($basename, '.') || str_ends_with($entry_name, '/')) {
                continue;
            }

            $ext = strtolower(pathinfo($basename, PATHINFO_EXTENSION));
            if (!in_array($ext, self::EXTENSIONES, true)) {
                continue;
            }

            $stats['total']++;

            if ($manifest !== null && isset($manifest[$basename])) {
                $referencia = (string) $manifest[$basename]['referencia'];
                $destacada = !empty($manifest[$basename]['destacada']);
                $orden = intval($manifest[$basename]['orden'] ?? 0);
            } else {
                $referencia = tarif_articulo_imagen::extract_referencia_from_filename($basename);
                $destacada = false;
                $orden = 0;
            }

            if (!tarif_articulo_imagen::articulo_exists($referencia)) {
                $stats['skipped_no_article']++;
                $stats['details'][] = ['file' => $basename, 'status' => 'skipped', 'reason' => 'Artículo no encontrado: ' . $referencia];
                continue;
            }

            // Cuentan las que tenía al empezar, no las que acaba de traer este ZIP.
            $tenia[$referencia] ??= $imagen_model->count_from_articulo($referencia) > 0;
            if ($omitirConImagen && $tenia[$referencia]) {
                $stats['skipped_existing']++;
                $stats['details'][] = ['file' => $basename, 'status' => 'skipped', 'reason' => 'Ya tiene imagen'];
                continue;
            }

            if ((int) ($zip->statIndex($i)['size'] ?? 0) > self::MAX_FICHERO) {
                $stats['skipped_invalid']++;
                $stats['details'][] = ['file' => $basename, 'status' => 'skipped', 'reason' => 'Pesa más de ' . (self::MAX_FICHERO / 1048576) . ' MB'];
                continue;
            }

            $image_data = $zip->getFromIndex($i);
            if ($image_data === false) {
                $stats['errors']++;
                $stats['details'][] = ['file' => $basename, 'status' => 'error', 'reason' => 'No se pudo extraer del ZIP'];
                continue;
            }

            // El tipo real, no la extensión.
            $mime = (string) $finfo->buffer($image_data);
            if (!in_array($mime, self::MIMES, true)) {
                $stats['skipped_invalid']++;
                $stats['details'][] = ['file' => $basename, 'status' => 'skipped', 'reason' => 'Tipo MIME no válido: ' . $mime];
                continue;
            }

            $nombre_archivo = tarif_articulo_imagen::generar_nombre_archivo($referencia, $ext);
            $ruta_destino = $images_dir . $nombre_archivo;

            if (file_put_contents($ruta_destino, $image_data) === false) {
                $stats['errors']++;
                $stats['details'][] = ['file' => $basename, 'status' => 'error', 'reason' => 'No se pudo guardar en disco'];
                continue;
            }

            $nueva_imagen = new tarif_articulo_imagen();
            $nueva_imagen->referencia = $referencia;
            $nueva_imagen->nombre_archivo = $nombre_archivo;
            $nueva_imagen->orden = $orden;

            if ($nueva_imagen->save()) {
                if ($destacada) {
                    $nueva_imagen->set_destacada();
                }
                $stats['imported']++;
                $stats['details'][] = ['file' => $basename, 'status' => 'ok', 'reason' => 'Importada para ' . $referencia];
            } else {
                @unlink($ruta_destino);
                $stats['errors']++;
                $stats['details'][] = ['file' => $basename, 'status' => 'error', 'reason' => 'Error al guardar en BD'];
            }
        }

        $zip->close();
        @unlink($zipPath);

        if (count($stats['details']) > self::MAX_DETALLES) {
            $stats['details'] = array_slice($stats['details'], 0, self::MAX_DETALLES);
            $stats['details_truncated'] = true;
        }

        return [
            'success' => true,
            'stats' => $stats,
            'message' => sprintf(
                'Importación completada: %d importadas, %d omitidas, %d errores',
                $stats['imported'],
                $stats['skipped_existing'] + $stats['skipped_no_article'] + $stats['skipped_invalid'],
                $stats['errors']
            ),
        ];
    }

    private static function indiceManifest(\ZipArchive $zip): ?int
    {
        $indice = $zip->locateName('manifest.json');
        $indice = $indice !== false ? $indice : $zip->locateName('manifest.json', \ZipArchive::FL_NODIR);

        return $indice !== false ? $indice : null;
    }

    /**
     * manifest.json (en cualquier carpeta del ZIP) indexado por nombre de fichero.
     *
     * @return array<string, array<string, mixed>>|null
     */
    private static function leerManifest(\ZipArchive $zip): ?array
    {
        $indice = self::indiceManifest($zip);
        if ($indice === null || (int) ($zip->statIndex($indice)['size'] ?? 0) > self::MAX_FICHERO) {
            return null;
        }
        $contenido = (string) $zip->getFromIndex($indice);

        $datos = json_decode($contenido, true);
        if (!$datos || !isset($datos['images']) || !is_array($datos['images'])) {
            return null;
        }

        $manifest = [];
        foreach ($datos['images'] as $entry) {
            if (is_array($entry) && isset($entry['nombre_archivo'], $entry['referencia'])) {
                $manifest[(string) $entry['nombre_archivo']] = $entry;
            }
        }

        return $manifest;
    }
}
