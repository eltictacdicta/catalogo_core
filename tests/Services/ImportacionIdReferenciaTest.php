<?php
declare(strict_types=1);

namespace Tests\CatalogoCore\Services;

use FSFramework\Plugins\catalogo_core\Services\ImportacionIdReferencia as R;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/ImportacionIdReferencia.php';

/** referencias-consistentes REF-05. */
final class ImportacionIdReferenciaTest extends TestCase
{
    private const SIN = ['id' => [], 'referencia' => []];

    public function test_a_row_with_id_updates_and_renames_when_the_reference_changes(): void
    {
        // Spec: id = 7, ABC -> ABC-1.
        $this->assertSame(['accion' => R::ACTUALIZAR, 'motivo' => '', 'renombrar' => true], R::decidir('7', 'ABC-1', 'ABC', null, self::SIN));
        $this->assertFalse(R::decidir('7', 'ABC', 'ABC', '7', self::SIN)['renombrar']);
    }

    public function test_a_row_without_id_creates_only_a_new_reference(): void
    {
        $this->assertSame(R::CREAR, R::decidir('', 'NUEVA', null, null, self::SIN)['accion']);
        $this->assertSame('la referencia ya existe: indica su id para actualizarla', R::decidir('', 'ABC', null, '7', self::SIN)['motivo']);
        $this->assertSame(R::RECHAZAR, R::decidir('', 'NUEVA', null, null, self::SIN, true)['accion']);
    }

    public function test_rejections(): void
    {
        $this->assertSame('el id no existe', R::decidir('99', 'X', null, null, self::SIN)['motivo']);
        $this->assertSame('id no válido', R::decidir('7a', 'X', null, null, self::SIN)['motivo']);
        $this->assertSame('la referencia ya la usa otro', R::decidir('7', 'OTRA', 'ABC', '8', self::SIN)['motivo']);
        $this->assertSame('referencia obligatoria', R::decidir('7', ' ', 'ABC', null, self::SIN)['motivo']);
    }

    public function test_an_optional_with_id_may_come_without_reference(): void
    {
        $this->assertSame(['accion' => R::ACTUALIZAR, 'motivo' => '', 'renombrar' => false], R::decidir('7', '', 'ABC', null, self::SIN, conReferencia: false));
        $this->assertSame('sin id ni referencia', R::decidir('', '', null, null, self::SIN, conReferencia: false)['motivo']);
    }

    public function test_repeated_values_reject_every_row_that_carries_them(): void
    {
        // Spec: two rows with the same reference are both rejected.
        $rep = R::repetidos([
            ['id' => '1', 'referencia' => 'abc'],
            ['id' => '2', 'referencia' => 'ABC'],
            ['id' => '2', 'referencia' => 'Z'],
            ['id' => '', 'referencia' => 'Y'],
            ['id' => '', 'referencia' => 'W'],
        ]);

        $this->assertSame('referencia repetida en el fichero', R::decidir('1', 'abc', 'abc', '1', $rep)['motivo']);
        $this->assertSame('id repetido en el fichero', R::decidir('2', 'Z', 'Z', '2', $rep)['motivo']);
        $this->assertSame(R::CREAR, R::decidir('', 'Y', null, null, $rep)['accion'], 'empty ids are not repeats');
    }

    public function test_ids_are_compared_by_value(): void
    {
        $rep = R::repetidos([['id' => '1', 'referencia' => 'A'], ['id' => '01', 'referencia' => 'B']]);
        $this->assertSame('id repetido en el fichero', R::decidir('01', 'B', 'X', null, $rep)['motivo']);
        $this->assertSame(R::ACTUALIZAR, R::decidir('01', 'OLD', 'OLD', '1', self::SIN)['accion'], 'its own reference');
    }
}
