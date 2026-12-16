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
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

require_once FS_FOLDER . '/plugins/catalogo_core/model/tarif_articulo_imagen.php';
require_once __DIR__ . '/ArticuloImagenesImportService.php';

/**
 * Acciones de imágenes del listado de artículos (ALC-09): importar imágenes
 * sueltas o en un ZIP y exportarlas todas en un ZIP que se puede reimportar.
 * Importar es solo de administradores; exportar, de quien puede exportar a
 * Excel. Toda escritura exige POST con el token CSRF.
 */
final class ArticuloImagenesActions
{
    public const ACCIONES = [
        'imagenes_validar', 'imagenes_guardar', 'imagenes_zip_trozo', 'imagenes_zip_importar', 'imagenes_zip_exportar',
    ];

    private const SESION_ZIP = 'articulos_imagenes_zip';

    /** Tamaño máximo del ZIP en MB. */
    private const MAX_ZIP = 2048;

    /** Segundos que se guarda un ZIP subido y sin importar. */
    private const CADUCA = 86400;

    /** @param \Closure(string): bool $tokenValido comprueba el token CSRF */
    public function __construct(
        private object $db,
        private bool $puedeImportar,
        private bool $puedeExportar,
        private \Closure $tokenValido
    ) {
    }

    public function atender(string $accion, Request $request): Response
    {
        if ($accion === 'imagenes_zip_exportar') {
            return $this->puedeExportar ? $this->exportar() : new Response('No tienes permiso para exportar las imágenes.', 403);
        }
        if (!$this->puedeImportar) {
            return $this->error('Solo un administrador puede importar imágenes.', 403);
        }
        // La subida por trozos pregunta por GET qué trozos tiene ya el servidor.
        $consulta = $accion === 'imagenes_zip_trozo' && $request->isMethod('GET');
        if (!$consulta && (!$request->isMethod('POST')
            || !($this->tokenValido)($request->request->getString('_csrf_token')))) {
            return $this->error('Token de seguridad caducado. Recarga la página.', 403);
        }

        @ini_set('display_errors', '0');
        try {
            $datos = match ($accion) {
                'imagenes_validar' => $this->validar($request),
                'imagenes_guardar' => (new ArticuloImagenesImportService())->guardar(
                    $request->request->getString('filename'),
                    $request->request->getString('referencia'),
                    $request->request->getString('image_data')
                ),
                'imagenes_zip_trozo' => $this->recibirTrozo(),
                'imagenes_zip_importar' => $this->importarZip($request),
                default => ['success' => false, 'error' => 'Acción desconocida.'],
            };
        } catch (\Throwable $e) {
            error_log('[catalogo_core] imágenes de artículos: ' . $e->getMessage());

            return $this->error('Error interno al importar las imágenes.', 500);
        }

        // fs_chunked_upload contesta 404 con http_response_code() si aún no tiene
        // el trozo: sin ese estado el navegador lo daría por subido.
        $estado = http_response_code();

        return new JsonResponse($datos, is_int($estado) && $estado >= 200 ? $estado : 200);
    }

    /** @return array<string, mixed> */
    private function validar(Request $request): array
    {
        $nombres = json_decode($request->request->getString('image_names', '[]'), true);
        if (!is_array($nombres) || $nombres === []) {
            return ['success' => false, 'error' => 'No se recibieron nombres de archivos'];
        }

        return (new ArticuloImagenesImportService())->validar(array_values($nombres), $this->omitir($request));
    }

    /** @return array<string, mixed> */
    private function recibirTrozo(): array
    {
        require_once FS_FOLDER . '/base/fs_chunked_upload.php';
        $carpeta = sys_get_temp_dir() . '/articulos_imagenes_zip/';
        // Los que se subieron y no se llegaron a importar.
        foreach (glob($carpeta . '*.zip') ?: [] as $viejo) {
            if (time() - (int) filemtime($viejo) > self::CADUCA) {
                @unlink($viejo);
            }
        }
        $subida = new \fs_chunked_upload($carpeta, ['zip'], self::MAX_ZIP);
        $r = $subida->handle_chunk();
        if (empty($r['complete']) || empty($r['file_path'])) {
            return $r;
        }
        $this->sesion();
        // Cada ZIP con su id: el que se importa es el que se vio, aunque se suba otro en otra pestaña.
        $id = bin2hex(random_bytes(8));
        $_SESSION[self::SESION_ZIP] = [$id => (string) $r['file_path']] + (array) ($_SESSION[self::SESION_ZIP] ?? []);

        return ['success' => true, 'complete' => true, 'id' => $id] + ArticuloImagenesImportService::resumenZip((string) $r['file_path']);
    }

    /** @return array<string, mixed> */
    private function importarZip(Request $request): array
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(600);
        $this->sesion();
        $id = $request->request->getString('zip');
        $ruta = (string) ($_SESSION[self::SESION_ZIP][$id] ?? '');
        if ($ruta === '' || !is_file($ruta)) {
            return ['success' => false, 'error' => 'No se encontró el archivo ZIP. Vuelve a subirlo.'];
        }
        $r = (new ArticuloImagenesImportService())->procesarZip($ruta, $this->omitir($request));
        if ($r['success']) {
            unset($_SESSION[self::SESION_ZIP][$id]);
        }

        return $r;
    }

    /**
     * ZIP con todas las imágenes y un manifest.json (referencia, destacada y
     * orden de cada fichero), el que lee ArticuloImagenesImportService.
     */
    private function exportar(): Response
    {
        @ini_set('memory_limit', '512M');
        @set_time_limit(600);
        $filas = $this->db->select('SELECT referencia, nombre_archivo, destacada, orden FROM tarif_articulo_imagenes ORDER BY referencia, orden, id;') ?: [];
        $carpeta = tarif_articulo_imagen::get_images_path();
        $ruta = (string) tempnam(sys_get_temp_dir(), 'articulos_imagenes_');
        $zip = new \ZipArchive();
        if ($zip->open($ruta, \ZipArchive::OVERWRITE) !== true) {
            return new Response('No se pudo crear el archivo ZIP.', 500);
        }
        $imagenes = [];
        foreach ($filas as $fila) {
            $nombre = (string) $fila['nombre_archivo'];
            if (!is_file($carpeta . $nombre)) {
                continue;
            }
            if (!$zip->addFile($carpeta . $nombre, 'images/' . $nombre)) {
                continue; // sin el fichero dentro, tampoco va al manifest: cuenta como omitida
            }
            // Las fotos ya vienen comprimidas.
            $zip->setCompressionName('images/' . $nombre, \ZipArchive::CM_STORE);
            $imagenes[] = [
                'referencia' => (string) $fila['referencia'],
                'nombre_archivo' => $nombre,
                'destacada' => in_array($fila['destacada'], ['t', '1', 1, true], true),
                'orden' => (int) $fila['orden'],
            ];
        }
        $conManifest = $zip->addFromString('manifest.json', (string) json_encode([
            'version' => '1.0',
            'exported_at' => date('Y-m-d H:i:s'),
            'total_images' => count($imagenes),
            'skipped' => count($filas) - count($imagenes),
            'images' => $imagenes,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $cerrado = $zip->close() && $conManifest;
        if ($imagenes === [] || !$cerrado) {
            @unlink($ruta);

            return new Response($imagenes === [] ? 'No hay imágenes para exportar.' : 'No se pudo crear el archivo ZIP.', $imagenes === [] ? 404 : 500);
        }

        $respuesta = new BinaryFileResponse($ruta, 200, ['Content-Type' => 'application/zip']);
        $respuesta->setContentDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'articulos_imagenes_' . date('Y-m-d_H-i-s') . '.zip');

        return $respuesta->deleteFileAfterSend();
    }

    private function omitir(Request $request): bool
    {
        return $request->request->getString('skip_existing') === '1';
    }

    private function error(string $mensaje, int $estado): JsonResponse
    {
        return new JsonResponse(['success' => false, 'error' => $mensaje], $estado);
    }

    private function sesion(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            @session_start();
        }
    }
}
