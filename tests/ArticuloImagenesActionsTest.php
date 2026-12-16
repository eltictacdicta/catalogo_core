<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Services\ArticuloImagenesActions;
use FSFramework\Plugins\catalogo_core\Services\ArticuloImagenesImportService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/** ALC-09: importar y exportar las imágenes de los artículos desde su listado. */
final class ArticuloImagenesActionsTest extends TestCase
{
    private string $cwd = '';
    private string $tmp = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        require_once FS_FOLDER . '/base/fs_model.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/Services/ArticuloImagenesActions.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->cwd = (string) getcwd();
        $this->tmp = sys_get_temp_dir() . '/articulos_imagenes_test_' . bin2hex(random_bytes(4));
        mkdir($this->tmp);
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        exec('rm -rf ' . escapeshellarg($this->tmp));
        parent::tearDown();
    }

    /** @param list<array<string, mixed>> $filas */
    private function acciones(bool $importar, bool $exportar, array $filas = []): ArticuloImagenesActions
    {
        $db = new class($filas) {
            /** @param list<array<string, mixed>> $filas */
            public function __construct(private array $filas)
            {
            }

            public function select(string $sql): array|false
            {
                return $this->filas ?: false;
            }
        };

        return new ArticuloImagenesActions($db, $importar, $exportar, static fn (string $t): bool => $t === 'bueno');
    }

    /** @return iterable<string, array{string}> */
    public static function importaciones(): iterable
    {
        foreach (array_diff(ArticuloImagenesActions::ACCIONES, ['imagenes_zip_exportar']) as $accion) {
            yield $accion => [$accion];
        }
    }

    #[DataProvider('importaciones')]
    public function test_importing_needs_an_administrator_a_post_and_the_token(string $accion): void
    {
        $post = Request::create('/', 'POST', ['_csrf_token' => 'bueno']);
        $this->assertSame(403, $this->acciones(false, true)->atender($accion, $post)->getStatusCode(), 'sin ser administrador');

        $admin = $this->acciones(true, true);
        $this->assertSame(403, $admin->atender($accion, Request::create('/', 'POST', ['_csrf_token' => 'malo']))->getStatusCode(), 'token');
        $this->assertSame(403, $admin->atender($accion, Request::create('/', 'POST'))->getStatusCode(), 'sin token');
        if ($accion !== 'imagenes_zip_trozo') { // su GET solo pregunta qué trozos hay
            $this->assertSame(403, $admin->atender($accion, Request::create('/', 'GET', ['_csrf_token' => 'bueno']))->getStatusCode(), 'GET');
        }
    }

    public function test_exporting_follows_the_export_permission(): void
    {
        $get = Request::create('/');
        $this->assertSame(403, $this->acciones(true, false)->atender('imagenes_zip_exportar', $get)->getStatusCode());
        $this->assertSame(404, $this->acciones(false, true)->atender('imagenes_zip_exportar', $get)->getStatusCode(), 'sin imágenes');
    }

    public function test_the_exported_zip_is_the_one_the_import_reads(): void
    {
        chdir($this->tmp);
        $carpeta = \FSFramework\model\tarif_articulo_imagen::get_images_path();
        mkdir($carpeta, 0755, true);
        file_put_contents($carpeta . 'a.jpg', 'contenido');

        $respuesta = $this->acciones(false, true, [
            ['referencia' => 'A/1', 'nombre_archivo' => 'a.jpg', 'destacada' => '1', 'orden' => '3'],
            ['referencia' => 'B2', 'nombre_archivo' => 'falta.jpg', 'destacada' => '0', 'orden' => '0'],
        ])->atender('imagenes_zip_exportar', Request::create('/'));

        $this->assertSame(200, $respuesta->getStatusCode());
        $ruta = $respuesta->getFile()->getPathname();
        $this->assertSame(['total_images' => 1, 'has_manifest' => true], ArticuloImagenesImportService::resumenZip($ruta));
        $zip = new \ZipArchive();
        $zip->open($ruta);
        $manifest = json_decode((string) $zip->getFromName('manifest.json'), true);
        $this->assertSame('contenido', $zip->getFromName('images/a.jpg'));
        $zip->close();
        unlink($ruta);
        $this->assertSame(1, $manifest['skipped']);
        $this->assertSame([['referencia' => 'A/1', 'nombre_archivo' => 'a.jpg', 'destacada' => true, 'orden' => 3]], $manifest['images']);
    }

    public function test_the_zip_summary_counts_only_images(): void
    {
        $ruta = $this->tmp . '/imagenes.zip';
        $zip = new \ZipArchive();
        $zip->open($ruta, \ZipArchive::CREATE);
        foreach (['A1.jpg', 'fotos/B2.PNG', '.oculta.jpg', 'notas.txt'] as $nombre) {
            $zip->addFromString($nombre, 'x');
        }
        $zip->close();

        $this->assertSame(['total_images' => 2, 'has_manifest' => false], ArticuloImagenesImportService::resumenZip($ruta));
        $this->assertSame(['total_images' => 0, 'has_manifest' => false], ArticuloImagenesImportService::resumenZip($this->tmp . '/no-existe.zip'));
    }

    public function test_the_summary_announces_only_a_manifest_the_import_will_use(): void
    {
        foreach (['copia/manifest.json' => true, 'manifest.json' => true] as $nombre => $esperado) {
            foreach (['{"images":[{"nombre_archivo":"A1.jpg","referencia":"X"}]}' => $esperado, 'roto' => false] as $contenido => $tiene) {
                $ruta = $this->tmp . '/m.zip';
                $zip = new \ZipArchive();
                $zip->open($ruta, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
                $zip->addFromString('copia/A1.jpg', 'x');
                $zip->addFromString($nombre, (string) $contenido);
                $zip->close();
                $this->assertSame(['total_images' => 1, 'has_manifest' => $tiene], ArticuloImagenesImportService::resumenZip($ruta), $nombre . ' ' . $contenido);
            }
        }
    }

    public function test_the_list_offers_each_part_to_who_can_use_it(): void
    {
        $vista = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/View/ventas_articulos.html.twig');
        $boton = (int) strpos($vista, 'data-articulos-imagenes');
        $this->assertGreaterThan(0, $boton);
        $this->assertGreaterThan(strrpos(substr($vista, 0, $boton), '{% endif %}') ?: -1, (int) strrpos(substr($vista, 0, $boton), '{% if fsc.can_import_export %}'));

        $modal = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/View/partials/articulos/modal_imagenes.html.twig');
        $this->assertLessThan(strpos($modal, 'type="file"'), strpos($modal, '{% if fsc.can_import_images %}'));
        $this->assertStringContainsString('$this->can_import_images = (bool) $this->user->admin;', (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/Controller/VentasArticulos.php'));
    }
}
