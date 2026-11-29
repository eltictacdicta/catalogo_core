<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Services\ReferenciaRenombrado;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/ReferenciaRenombrado.php';

/**
 * referencias-consistentes REF-02: ninguna tabla nueva con una columna `referencia`
 * puede quedar fuera del renombrado. Recorre el esquema declarado (XML) de todos
 * los plugins presentes; no necesita base de datos.
 */
final class ReferenciaCoberturaTest extends TestCase
{
    public function test_every_reference_column_is_covered(): void
    {
        $sinCubrir = [];
        $vistas = 0;

        foreach ($this->tablasConReferencia() as $tabla => $xml) {
            ++$vistas;
            if ($tabla === 'articulos' || $tabla === 'catalogo_opcionales') {
                continue; // la propia clave primaria; la REF del opcional no apunta a un artículo (REF-04)
            }
            if ($this->tieneFkEnCascada($xml)) {
                continue;
            }
            if (in_array($tabla, ReferenciaRenombrado::TABLAS_MANUALES, true)
                || in_array($tabla, ReferenciaRenombrado::TABLAS_HISTORICAS, true)
                || $this->laRegistraSuPlugin($tabla)) {
                continue;
            }
            $sinCubrir[] = $tabla;
        }

        $this->assertGreaterThan(10, $vistas, 'el recorrido del esquema no encontró las tablas esperadas');
        $this->assertSame(
            [],
            $sinCubrir,
            'Columna `referencia` sin clave foránea ON UPDATE CASCADE ni entrada en ReferenciaRenombrado::TABLAS_MANUALES / TABLAS_HISTORICAS.'
        );
    }

    public function test_the_explicit_lists_do_not_overlap_and_the_own_tables_exist(): void
    {
        $existentes = array_keys($this->tablasConReferencia());

        // Las tablas de otros plugins de la lista son opcionales: solo se exigen las propias.
        foreach (['catalogo_articulo_opcional_grupo', 'catalogo_articulo_configurador', 'tarif_articulo_precios', 'articulosprov'] as $tabla) {
            $this->assertContains($tabla, $existentes, "{$tabla} no declara una columna referencia");
            $this->assertContains($tabla, ReferenciaRenombrado::TABLAS_MANUALES);
        }
        $this->assertSame([], array_intersect(ReferenciaRenombrado::TABLAS_MANUALES, ReferenciaRenombrado::TABLAS_HISTORICAS));
    }

    public function test_a_manual_table_is_not_also_covered_by_a_cascade(): void
    {
        $tablas = $this->tablasConReferencia();
        foreach (ReferenciaRenombrado::TABLAS_MANUALES as $tabla) {
            $this->assertFalse($this->tieneFkEnCascada($tablas[$tabla] ?? ''), "{$tabla} ya cascada: sobra en TABLAS_MANUALES");
        }
    }

    /** @return array<string, string> tabla => contenido del XML */
    private function tablasConReferencia(): array
    {
        $res = [];
        foreach (glob(FS_FOLDER . '/plugins/*/model/table/*.xml') ?: [] as $fichero) {
            $xml = (string) file_get_contents($fichero);
            if (preg_match('#<columna>\s*<nombre>referencia</nombre>#', $xml) === 1) {
                $res[basename($fichero, '.xml')] = $xml;
                $this->duenos[basename($fichero, '.xml')] = dirname($fichero, 3);
            }
        }

        return $res;
    }

    /** @var array<string, string> tabla => carpeta del plugin dueño */
    private array $duenos = [];

    /** El plugin dueño la declara en su Init.php con registrarTablaManual() (otros plugins). */
    private function laRegistraSuPlugin(string $tabla): bool
    {
        $init = ($this->duenos[$tabla] ?? '') . '/Init.php';
        if (!is_file($init)) {
            return false;
        }
        $codigo = (string) file_get_contents($init);

        return str_contains($codigo, 'registrarTablaManual') && str_contains($codigo, "'" . $tabla . "'");
    }

    private function tieneFkEnCascada(string $xml): bool
    {
        return preg_match('#FOREIGN KEY \(referencia\)\s+REFERENCES articulos \(referencia\)[^<]*ON UPDATE CASCADE#', $xml) === 1;
    }
}
