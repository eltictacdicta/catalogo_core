<?php
declare(strict_types=1);

namespace Tests\CatalogoCore;

use FSFramework\Plugins\catalogo_core\Services\OrdenOpcionalesArticulo;
use PHPUnit\Framework\TestCase;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/OrdenOpcionalesArticulo.php';

/** fs_db2 mínima sobre SQLite en memoria, para ejecutar el SQL de verdad. */
final class OrdenOpcionalesSqlite
{
    public \PDO $pdo;
    /** Texto que hace fallar la sentencia que lo contiene. */
    public string $falla = '';

    public function __construct()
    {
        $this->pdo = new \PDO('sqlite::memory:');
        foreach ([
            'catalogo_configuradores (id INTEGER PRIMARY KEY, codigo, activo)',
            'catalogo_articulo_configurador (referencia, id_configurador)',
            'catalogo_configurador_grupos (id_configurador, id_grupo, orden)',
            'catalogo_configurador_opcionales (id INTEGER PRIMARY KEY, id_configurador, id_opcional, obligatorio, orden)',
            'catalogo_opcional_grupos (id INTEGER PRIMARY KEY, codigo_externo, activo DEFAULT 1, exclusivo DEFAULT 1)',
            'catalogo_opcionales (id INTEGER PRIMARY KEY, codigo, nombre, referencia UNIQUE)',
            'catalogo_flujos (id INTEGER PRIMARY KEY, codigo UNIQUE, nombre, descripcion, activo, prioridad)',
            'catalogo_flujo_acciones (id INTEGER PRIMARY KEY, id_flujo, accion, sujeto_tipo, sujeto_codigo)',
            'catalogo_flujo_condiciones (id_flujo)',
            'catalogo_flujo_familias (id_flujo)',
            'catalogo_configurador_flujos (id_flujo)',
            'catalogo_flujo_articulos (id INTEGER PRIMARY KEY, id_flujo, referencia)',
            'catalogo_opcional_grupo_rel (id INTEGER PRIMARY KEY, id_opcional, id_grupo, codigo_externo, orden, UNIQUE (id_opcional, id_grupo))',
            'catalogo_opcional_grupo_equivalencias (id INTEGER PRIMARY KEY, id_grupo, id_opcional, caracteristica, valor, orden)',
            'catalogo_articulo_opcional (id INTEGER PRIMARY KEY, referencia, id_opcional, obligatorio, cantidad_max, orden)',
            'catalogo_articulo_opcional_grupo (referencia, id_grupo, orden)',
        ] as $tabla) {
            $this->pdo->exec('CREATE TABLE ' . $tabla);
        }
    }

    public function var2str($v): string
    {
        return $this->pdo->quote((string) $v);
    }

    public function select($sql)
    {
        return $this->pdo->query($sql)->fetchAll(\PDO::FETCH_ASSOC) ?: false;
    }

    public function exec($sql, $transaction = null)
    {
        if ($this->falla !== '' && str_contains($sql, $this->falla)) {
            return false;
        }

        return $this->pdo->exec($sql) !== false;
    }

    public function begin_transaction(): bool
    {
        return $this->pdo->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->pdo->commit();
    }

    public function rollback(): bool
    {
        return $this->pdo->rollBack();
    }

    /** @return list<string> filas "a|b" */
    public function filas(string $sql): array
    {
        return array_map(static fn (array $f): string => implode('|', array_map(static fn ($v) => $v ?? '-', $f)),
            $this->pdo->query($sql)->fetchAll(\PDO::FETCH_NUM));
    }
}

/**
 * CFG-36. K1 (artículos A y B) tiene los grupos 10 (opcionales 1 y 2) y 20 (3)
 * y el suelto 4; K2 (artículo C) comparte el grupo 10.
 */
final class OrdenOpcionalesArticuloTest extends TestCase
{
    private OrdenOpcionalesSqlite $db;
    private OrdenOpcionalesArticulo $srv;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite');
        }
        $this->db = new OrdenOpcionalesSqlite();
        $this->srv = new OrdenOpcionalesArticulo($this->db);
        foreach ([
            "catalogo_configuradores VALUES (1, 'K1', 1), (2, 'K2', 1)",
            "catalogo_articulo_configurador VALUES ('A', 1), ('B', 1), ('C', 2)",
            'catalogo_configurador_grupos VALUES (1, 10, 10), (1, 20, 20), (2, 10, 10)',
            'catalogo_configurador_opcionales VALUES (1, 1, 4, 0, 30)',
            "catalogo_opcional_grupos VALUES (10, 'COLOR', 1, 1), (20, 'PUERTA', 1, 1)",
            "catalogo_opcional_grupo_rel VALUES (1, 1, 10, 'ROJO', 10), (2, 2, 10, NULL, 20), (3, 3, 20, NULL, 10)",
            "catalogo_opcionales VALUES (1, 'O1', 'Op 1', 'R1'), (2, 'O2', 'Op 2', 'R2'), (3, 'O3', 'Op 3', 'R3'), (4, 'O4', 'Op 4', 'R4')",
        ] as $sql) {
            $this->db->pdo->exec('INSERT INTO ' . $sql);
        }
    }

    /** @return array<string, mixed> */
    private static function o(int $id): array
    {
        return ['id' => $id, 'codigo' => 'O' . $id, 'nombre' => 'Op ' . $id, 'visible' => $id !== 2];
    }

    /** @return array<string, mixed> */
    private static function evaluado(): array
    {
        return ['elementos' => [
            ['tipo' => 'grupo', 'grupo' => ['id' => 10, 'codigo' => 'G10', 'nombre' => 'Color &quot;x&quot;', 'exclusivo' => true, 'opcionales' => [self::o(1), self::o(2)]]],
            ['tipo' => 'grupo', 'grupo' => ['id' => 20, 'codigo' => 'G20', 'nombre' => 'Puerta', 'opcionales' => [self::o(3)]]],
            ['tipo' => 'sueltos', 'opcionales' => [self::o(4)]],
        ]];
    }

    /** @return array{error: string, confirmar: list<string>, cambios: bool} */
    private function guardar(string $json, bool $confirmado = false): array
    {
        return $this->srv->guardar('A', self::evaluado(), $json, $confirmado);
    }

    public function test_the_list_keeps_paint_order_hidden_options_and_decodes_names(): void
    {
        $b = OrdenOpcionalesArticulo::bloques(self::evaluado());
        $this->assertSame([10, 20, null], array_map(static fn ($x) => $x['grupo']['id'] ?? null, $b));
        $this->assertSame('Color "x"', $b[0]['grupo']['nombre']);
        $this->assertFalse($b[0]['opcionales'][1]['visible']);
        $this->assertSame([], OrdenOpcionalesArticulo::bloques(null));
        $this->assertSame(['configuradores' => 2, 'articulos' => 3], $this->srv->usos([10])[10]);
    }

    public function test_order_only_changes_need_no_confirmation(): void
    {
        $r = $this->guardar('[{"g":0,"o":[[4,0]]},{"g":10,"o":[[2,10],[1,10]]},{"g":20,"o":[[3,20]]}]');
        $this->assertSame(['error' => '', 'confirmar' => [], 'cambios' => true], ['error' => $r['error'], 'confirmar' => $r['confirmar'], 'cambios' => $r['cambios']]);
        $this->assertSame(['10|20', '20|30'], $this->db->filas('SELECT id_grupo, orden FROM catalogo_configurador_grupos WHERE id_configurador = 1 ORDER BY 1'));
        $this->assertSame(['10|10'], $this->db->filas('SELECT id_grupo, orden FROM catalogo_configurador_grupos WHERE id_configurador = 2'));
        $this->assertSame(['4|10'], $this->db->filas('SELECT id_opcional, orden FROM catalogo_configurador_opcionales'));
        $this->assertSame(['1|20', '2|10'], $this->db->filas('SELECT id_opcional, orden FROM catalogo_opcional_grupo_rel WHERE id_grupo = 10 ORDER BY 1'));
        $this->assertFalse($this->guardar('[{"g":10,"o":[[1,10],[2,10]]},{"g":20,"o":[[3,20]]},{"g":0,"o":[[4,0]]}]')['cambios'], 'same as shown: nothing to do');
    }

    public function test_moving_between_groups_warns_first_and_keeps_the_external_code(): void
    {
        $json = '[{"g":10,"o":[[2,10]]},{"g":20,"o":[[3,20],[1,10]]},{"g":0,"o":[[4,0]]}]';
        $r = $this->guardar($json);
        $this->assertSame(['«Op 1» dejará de salir en el producto C (configurador K2).'], $r['confirmar']);
        $this->assertFalse($r['cambios']);
        $this->assertSame(['1|10'], $this->db->filas('SELECT id_opcional, id_grupo FROM catalogo_opcional_grupo_rel WHERE id_opcional = 1'));

        $this->assertTrue($this->guardar($json, true)['cambios']);
        $this->assertSame(['3|20|-|10', '1|20|-|20'],
            $this->db->filas('SELECT id_opcional, id_grupo, codigo_externo, orden FROM catalogo_opcional_grupo_rel WHERE id_grupo = 20 ORDER BY orden'));
        $this->assertSame(['20|1|COLOR|ROJO'], $this->db->filas('SELECT id_grupo, id_opcional, caracteristica, valor FROM catalogo_opcional_grupo_equivalencias'));

        // De vuelta a su grupo, el código vuelve a ser el de antes.
        $e = self::evaluado();
        $e['elementos'][0]['grupo']['opcionales'] = [self::o(2)];
        $e['elementos'][1]['grupo']['opcionales'] = [self::o(3), self::o(1)];
        $this->assertTrue($this->srv->guardar('A', $e, '[{"g":10,"o":[[1,20],[2,10]]},{"g":20,"o":[[3,20]]},{"g":0,"o":[[4,0]]}]', true)['cambios']);
        $this->assertSame(['1|10|ROJO|10'], $this->db->filas('SELECT id_opcional, id_grupo, codigo_externo, orden FROM catalogo_opcional_grupo_rel WHERE id_opcional = 1'));
        $this->assertSame([], $this->db->filas('SELECT * FROM catalogo_opcional_grupo_equivalencias'));
    }

    public function test_a_loose_option_enters_a_group_and_stops_being_loose(): void
    {
        $r = $this->guardar('[{"g":10,"o":[[1,10],[4,0],[2,10]]},{"g":20,"o":[[3,20]]}]', true);
        $this->assertTrue($r['cambios']);
        $this->assertSame([], $this->db->filas('SELECT * FROM catalogo_configurador_opcionales'));
        $this->assertSame(['1|10', '4|20', '2|30'], $this->db->filas('SELECT id_opcional, orden FROM catalogo_opcional_grupo_rel WHERE id_grupo = 10 ORDER BY orden'));
        $this->db->pdo->exec('DELETE FROM catalogo_opcional_grupo_rel WHERE id_opcional = 4');
        $this->db->pdo->exec('INSERT INTO catalogo_configurador_opcionales VALUES (1, 1, 4, 0, 30)');
        $this->assertSame(['«Op 4» saldrá también en el producto C (configurador K2).'],
            $this->guardar('[{"g":10,"o":[[1,10],[4,0],[2,10]]},{"g":20,"o":[[3,20]]}]')['confirmar']);
    }

    public function test_leaving_a_group_keeps_it_loose_in_the_whole_configurator(): void
    {
        $json = '[{"g":0,"o":[[1,10]]},{"g":10,"o":[[2,10]]},{"g":20,"o":[[3,20]]},{"g":0,"o":[[4,0]]}]';
        $this->assertSame(['«Op 1» dejará de salir en el producto C (configurador K2).', '«Op 1» perderá su código externo (ROJO), que es del grupo.'],
            $this->guardar($json)['confirmar']);
        $this->assertTrue($this->guardar($json, true)['cambios']);
        $this->assertSame(['1|1|10', '1|4|40'], $this->db->filas('SELECT id_configurador, id_opcional, orden FROM catalogo_configurador_opcionales ORDER BY orden'));
        $this->assertSame([], $this->db->filas('SELECT * FROM catalogo_opcional_grupo_rel WHERE id_opcional = 1'));
        $this->assertSame([], $this->db->filas('SELECT * FROM catalogo_articulo_opcional'), 'nothing is assigned to the article itself');
    }

    public function test_without_configurator_the_order_is_stored_in_the_article(): void
    {
        $this->db->pdo->exec("INSERT INTO catalogo_articulo_opcional (referencia, id_opcional) VALUES ('Z', 7), ('Z', 8), ('Y', 7)");
        $this->db->pdo->exec("INSERT INTO catalogo_articulo_opcional_grupo VALUES ('Z', 20, NULL)");
        $e = ['elementos' => [
            ['tipo' => 'grupo', 'grupo' => ['id' => 20, 'opcionales' => [self::o(3)]]],
            ['tipo' => 'sueltos', 'opcionales' => [self::o(7), self::o(8)]],
        ]];
        $this->assertTrue($this->srv->guardar('Z', $e, '[{"g":0,"o":[[8,0]]},{"g":20,"o":[[3,20]]},{"g":0,"o":[[7,0]]}]', false)['cambios']);
        $this->assertSame(['Y|7|-', 'Z|7|30', 'Z|8|10'], $this->db->filas('SELECT referencia, id_opcional, orden FROM catalogo_articulo_opcional ORDER BY 1, 2'));
        $this->assertSame(['20|20'], $this->db->filas('SELECT id_grupo, orden FROM catalogo_articulo_opcional_grupo'));

        // Sacarlo de un grupo que es solo del artículo lo deja suelto en él.
        $r = $this->srv->guardar('Z', $e, '[{"g":20,"o":[]},{"g":0,"o":[[3,20]]},{"g":0,"o":[[7,0]]},{"g":0,"o":[[8,0]]}]', true);
        $this->assertTrue($r['cambios']);
        $this->assertSame(['3|20', '7|30', '8|40'], $this->db->filas("SELECT id_opcional, orden FROM catalogo_articulo_opcional WHERE referencia = 'Z' ORDER BY 1"));
    }

    public function test_stale_or_malformed_lists_are_rejected(): void
    {
        foreach (['', '{}', '[{"g":0,"o":[]}]', '[{"g":"10","o":[]}]', '[{"g":10,"o":[["1 OR 1",10]]}]',
            '[{"g":10,"o":[[2,10]]},{"g":-1,"o":[[1,10]]},{"g":20,"o":[[3,20]]},{"g":0,"o":[[4,0]]}]'] as $json) {
            $this->assertNotSame('', $this->guardar($json, true)['error'], $json);
        }
        // Falta el 4; grupo que no es del artículo; origen falso; opcional repetido.
        foreach (['[{"g":10,"o":[[1,10],[2,10]]},{"g":20,"o":[[3,20]]}]',
            '[{"g":10,"o":[[1,10],[2,10]]},{"g":30,"o":[[3,20]]},{"g":0,"o":[[4,0]]}]',
            '[{"g":10,"o":[[1,10],[2,10]]},{"g":20,"o":[[3,10]]},{"g":0,"o":[[4,0]]}]',
            '[{"g":10,"o":[[1,10],[2,10],[1,10]]},{"g":20,"o":[[3,20]]},{"g":0,"o":[[4,0]]}]'] as $json) {
            $this->assertStringContainsString('han cambiado', $this->guardar($json, true)['error']);
        }
    }

    public function test_a_membership_moved_meanwhile_is_not_reported_as_saved(): void
    {
        // Otro lo sacó del grupo después de leer la lista.
        $this->db->pdo->exec('DELETE FROM catalogo_opcional_grupo_rel WHERE id_opcional = 1');
        $r = $this->guardar('[{"g":10,"o":[[2,10]]},{"g":20,"o":[[3,20],[1,10]]},{"g":0,"o":[[4,0]]}]', true);
        $this->assertStringContainsString('han cambiado', $r['error']);
        $this->assertFalse($r['cambios']);
        $this->assertSame(['3|10'], $this->db->filas('SELECT id_opcional, orden FROM catalogo_opcional_grupo_rel WHERE id_grupo = 20'));
    }

    public function test_an_own_code_hidden_by_equivalences_is_warned_about(): void
    {
        $this->db->pdo->exec("INSERT INTO catalogo_opcional_grupo_equivalencias VALUES (1, 10, 1, 'OTRA', 'X', 1)");
        $avisos = $this->guardar('[{"g":10,"o":[[2,10]]},{"g":20,"o":[[3,20],[1,10]]},{"g":0,"o":[[4,0]]}]')['confirmar'];
        $this->assertContains('«Op 1» perderá su código externo (ROJO), que es del grupo.', $avisos);
    }

    public function test_an_inactive_group_does_not_keep_the_option_in_other_articles(): void
    {
        $this->db->pdo->exec("INSERT INTO catalogo_opcional_grupos VALUES (30, 'VIEJO', 0, 1)");
        $this->db->pdo->exec('INSERT INTO catalogo_configurador_grupos VALUES (2, 30, 90)');
        $this->db->pdo->exec('INSERT INTO catalogo_opcional_grupo_rel VALUES (90, 1, 30, NULL, 10)');
        $json = '[{"g":10,"o":[[2,10]]},{"g":20,"o":[[3,20],[1,10]]},{"g":0,"o":[[4,0]]}]';
        $this->assertSame(['«Op 1» dejará de salir en el producto C (configurador K2).'], $this->guardar($json)['confirmar']);
    }

    private const IGUAL = '[{"g":10,"o":[[1,10],[2,10]]},{"g":20,"o":[[3,20]]},{"g":0,"o":[[4,0]]}]';

    /** Guarda sin tocar el orden; el evaluador de prueba lee las reglas escritas (la 2 la oculta otra regla). */
    private function ajustar(string $ajustes, bool $confirmado = false, bool $grupoOculto = false): array
    {
        $evaluar = function () use ($grupoOculto): array {
            $reglas = $this->db->filas("SELECT f.codigo FROM catalogo_flujos f INNER JOIN catalogo_flujo_articulos a ON a.id_flujo = f.id WHERE a.referencia = 'A'");
            $e = self::evaluado();
            foreach ($e['elementos'] as &$b) {
                $lista = &$b[$b['tipo'] === 'grupo' ? 'grupo' : 'opcionales'];
                $ops = &$lista;
                if ($b['tipo'] === 'grupo') {
                    $ops = &$lista['opcionales'];
                }
                foreach ($ops as &$o) {
                    $o['visible'] = !$grupoOculto && !in_array('OCU_' . $o['id'], $reglas, true) && ($o['id'] !== 2 || in_array('MOS_2', $reglas, true));
                }
                unset($o, $ops, $lista);
            }

            return $e;
        };

        return $this->srv->guardar('A', self::evaluado(), self::IGUAL, $confirmado, $ajustes, $evaluar);
    }

    public function test_hiding_and_showing_only_touch_this_article(): void
    {
        $r = $this->ajustar('{"visibles":{"1":false,"2":true,"3":true}}');
        $this->assertSame(['', true, false], [$r['error'], $r['cambios'], $r['compartido']]);
        $this->assertSame(['MOS_2|mostrar|O2|A', 'OCU_1|ocultar|O1|A'], $this->db->filas('SELECT f.codigo, c.accion, c.sujeto_codigo, a.referencia'
            . ' FROM catalogo_flujos f INNER JOIN catalogo_flujo_acciones c ON c.id_flujo = f.id INNER JOIN catalogo_flujo_articulos a ON a.id_flujo = f.id ORDER BY 1'));
        $this->assertSame(['1', '2', '3'], $this->db->filas('SELECT id_opcional FROM catalogo_opcional_grupo_rel ORDER BY 1'), 'assignments stay');
        $this->assertFalse($this->ajustar('{"visibles":{"1":true}}')['cambios'], 'same as shown: nothing to do');
    }

    public function test_an_option_that_cannot_be_shown_saves_nothing(): void
    {
        $r = $this->ajustar('{"visibles":{"2":true},"exclusivos":{"20":true}}', true, true);
        $this->assertStringContainsString('«Op 2» no se puede mostrar', $r['error']);
        $this->assertSame([], $this->db->filas('SELECT * FROM catalogo_flujos'));
        $this->assertFalse($this->db->pdo->inTransaction());
    }

    public function test_choose_one_is_changed_in_the_group_and_warns_about_other_articles(): void
    {
        $this->assertSame(['«Color "x"» pasará a «varios» también en 2 productos (configurador K1, K2).'], $this->ajustar('{"exclusivos":{"10":false}}')['confirmar']);
        $this->assertSame(['10|1', '20|1'], $this->db->filas('SELECT id, exclusivo FROM catalogo_opcional_grupos'));
        $r = $this->ajustar('{"exclusivos":{"10":false}}', true);
        $this->assertSame([true, true], [$r['cambios'], $r['compartido']]);
        $this->assertSame(['10|0', '20|1'], $this->db->filas('SELECT id, exclusivo FROM catalogo_opcional_grupos'));
    }

    public function test_a_reference_is_changed_without_touching_the_internal_code(): void
    {
        $this->assertFalse($this->ajustar('{"referencias":{"1":"R1"}}')['cambios'], 'the same reference is no change');
        $r = $this->ajustar('{"referencias":{"1":" R-1&gt; "}}');
        $this->assertSame([true, true], [$r['cambios'], $r['compartido']], 'other products show it too');
        $this->assertSame(['O1|R-1>'], $this->db->filas('SELECT codigo, referencia FROM catalogo_opcionales WHERE id = 1'));
        $this->assertSame([1 => 'R-1>', 4 => 'R4'], $this->srv->referencias([1, 4]));
        $this->assertSame('', $this->ajustar('{"referencias":{"1":"","3":" "}}')['error'], 'a reference can be removed from several');
        $this->assertSame(['1|-', '3|-'], $this->db->filas('SELECT id, referencia FROM catalogo_opcionales WHERE referencia IS NULL'));
    }

    public function test_a_reference_changed_on_its_own_is_committed(): void
    {
        $this->srv->cambiar_referencia(1, '');
        $this->assertFalse($this->db->pdo->inTransaction());
        $this->assertSame(['1|-'], $this->db->filas('SELECT id, referencia FROM catalogo_opcionales WHERE referencia IS NULL'));
        try {
            $this->srv->cambiar_referencia(1, 'R2');
            $this->fail('R2 is taken');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('ya es de «Op 2»', $e->getMessage());
        }
        $this->assertFalse($this->db->pdo->inTransaction());
    }

    public function test_an_invalid_or_taken_reference_saves_nothing(): void
    {
        foreach (['R2' => 'ya es de «Op 2»', str_repeat('x', 19) => 'no es válida'] as $mala => $motivo) {
            $r = $this->ajustar((string) json_encode(['referencias' => ['3' => 'NUEVA', '1' => (string) $mala]]));
            $this->assertStringContainsString($motivo, $r['error']);
            $this->assertSame(['R1', 'R2', 'R3', 'R4'], $this->db->filas('SELECT referencia FROM catalogo_opcionales ORDER BY id'));
        }
        $this->assertNotSame('', $this->ajustar('{"referencias":{"9":"X"}}')['error'], 'not in this article');
    }

    public function test_settings_for_what_the_article_no_longer_has_are_rejected(): void
    {
        foreach (['{"visibles":{"9":false}}', '{"exclusivos":{"99":true}}', '{"visibles":{"1":"no"}}', '[1', '3'] as $mal) {
            $this->assertNotSame('', $this->ajustar($mal)['error'], $mal);
        }
    }

    public function test_empty_groups_are_listed_for_editing_and_receive_options(): void
    {
        foreach (['codigo', 'nombre'] as $c) {
            $this->db->pdo->exec('ALTER TABLE catalogo_opcional_grupos ADD COLUMN ' . $c);
        }
        $this->db->pdo->exec("INSERT INTO catalogo_opcional_grupos (id, activo, exclusivo, codigo, nombre) VALUES (40, 1, 0, 'G40', 'Vacío'), (50, 0, 1, 'G50', 'Inactivo')");
        $this->db->pdo->exec('INSERT INTO catalogo_configurador_grupos VALUES (1, 40, 15), (1, 50, 16)');
        $e = self::evaluado();
        $e['elementos'][0]['grupo']['orden'] = 10;
        $e['elementos'][1]['grupo']['orden'] = 20;
        $con = $this->srv->con_grupos_vacios('A', $e);
        $bloques = OrdenOpcionalesArticulo::bloques($con);
        $this->assertSame([10, 40, 20, null], array_map(static fn (array $b): ?int => $b['grupo']['id'] ?? null, $bloques));
        $this->assertFalse($bloques[1]['grupo']['exclusivo']);
        $this->assertNull($this->srv->con_grupos_vacios('A', null));

        $json = '[{"g":10,"o":[[1,10],[2,10]]},{"g":40,"o":[[4,0]]},{"g":20,"o":[[3,20]]}]';
        $this->assertSame('', $this->srv->guardar('A', $con, $json, true)['error']);
        $this->assertSame(['4|40'], $this->db->filas('SELECT id_opcional, id_grupo FROM catalogo_opcional_grupo_rel WHERE id_grupo = 40'));
        $this->assertSame([], $this->db->filas('SELECT id FROM catalogo_configurador_opcionales'));
    }

    public function test_only_empty_unused_groups_can_be_deleted(): void
    {
        $this->db->pdo->exec('ALTER TABLE catalogo_opcional_grupos ADD COLUMN codigo');
        $this->db->pdo->exec('ALTER TABLE catalogo_flujo_condiciones ADD COLUMN sujeto_tipo');
        $this->db->pdo->exec('ALTER TABLE catalogo_flujo_condiciones ADD COLUMN sujeto_codigo');
        $this->db->pdo->exec("INSERT INTO catalogo_opcional_grupos (id, codigo, codigo_externo) VALUES (40, 'G40', NULL), (41, 'G41', 'X'), (42, 'G42', NULL)");
        $this->db->pdo->exec("INSERT INTO catalogo_flujo_condiciones (id_flujo, sujeto_tipo, sujeto_codigo) VALUES (1, 'grupo', 'G42')");
        $this->assertSame('', $this->srv->motivo_no_borrar_grupo(40));
        $this->assertStringContainsString('tiene opcionales', $this->srv->motivo_no_borrar_grupo(10));
        $this->assertStringContainsString('código externo', $this->srv->motivo_no_borrar_grupo(41));
        $this->assertStringContainsString('reglas', $this->srv->motivo_no_borrar_grupo(42));
        $this->assertStringContainsString('ya no existe', $this->srv->motivo_no_borrar_grupo(99));
    }

    private function con_rangos(): void
    {
        foreach (['catalogo_opcional_grupos', 'catalogo_opcionales', 'catalogo_configurador_grupos', 'catalogo_configurador_opcionales',
            'catalogo_articulo_opcional_grupo', 'catalogo_articulo_opcional'] as $t) {
            foreach (['cantidad_min', 'cantidad_max', 'obligatorio'] as $c) {
                if ($this->db->filas("SELECT 1 FROM pragma_table_info('{$t}') WHERE name = '{$c}'") === []) {
                    $this->db->pdo->exec("ALTER TABLE {$t} ADD COLUMN {$c}");
                }
            }
        }
        $this->db->pdo->exec('UPDATE catalogo_opcionales SET cantidad_min = 1, cantidad_max = 1');
        $this->db->pdo->exec('UPDATE catalogo_opcional_grupos SET cantidad_max = 6 WHERE id = 10');
    }

    public function test_units_and_required_of_the_configurator_warn_about_its_other_articles(): void
    {
        $this->con_rangos();
        $ajuste = '{"rangos":{"g10":{"min":2,"max":null,"obligatorio":true},"s4":{"min":null,"max":3,"obligatorio":false}}}';
        $this->assertSame([
            '«Color "x"» cambiará sus unidades o si es obligatorio también en el producto B (configurador K1).',
            '«Op 4» cambiará sus unidades o si es obligatorio también en el producto B (configurador K1).',
        ], $this->ajustar($ajuste)['confirmar']);
        $r = $this->ajustar($ajuste, true);
        $this->assertSame(['', true, true], [$r['error'], $r['cambios'], $r['compartido']]);
        $this->assertSame(['1|10|2|-|1', '1|20|-|-|-', '2|10|-|-|-'],
            $this->db->filas('SELECT id_configurador, id_grupo, cantidad_min, cantidad_max, obligatorio FROM catalogo_configurador_grupos ORDER BY 1, 2'));
        $this->assertSame(['4|-|3|0'], $this->db->filas('SELECT id_opcional, cantidad_min, cantidad_max, obligatorio FROM catalogo_configurador_opcionales'));

        $rangos = $this->srv->rangos('A', OrdenOpcionalesArticulo::bloques(self::evaluado()));
        $this->assertSame(['nivel' => 'configurador', 'min' => 2, 'max' => null, 'obligatorio' => true, 'hereda_min' => null, 'hereda_max' => 6], $rangos['g10']);
        $this->assertSame('', $rangos['s1']['nivel'], 'a group member is not loose');
    }

    public function test_units_of_a_direct_assignment_stay_in_the_article(): void
    {
        $this->con_rangos();
        $this->db->pdo->exec("INSERT INTO catalogo_articulo_opcional (referencia, id_opcional, obligatorio, cantidad_max) VALUES ('A', 4, 0, 2), ('B', 4, 0, 2)");
        $r = $this->ajustar('{"rangos":{"s4":{"min":1,"max":null,"obligatorio":true}}}');
        $this->assertSame(['', [], true, false], [$r['error'], $r['confirmar'], $r['cambios'], $r['compartido']]);
        $this->assertSame(['A|1|1|1', 'B|-|2|0'], $this->db->filas('SELECT referencia, cantidad_min, cantidad_max, obligatorio FROM catalogo_articulo_opcional ORDER BY 1'));
        $this->assertSame(['-|-|0'], $this->db->filas('SELECT cantidad_min, cantidad_max, obligatorio FROM catalogo_configurador_opcionales'));
    }

    public function test_units_of_an_option_inside_a_group_are_its_own(): void
    {
        $this->con_rangos();
        $ajuste = '{"rangos":{"o1":{"min":null,"max":4,"obligatorio":false}}}';
        $this->assertSame(['«Op 1» cambiará sus unidades también en 2 productos (configurador K1, K2).'], $this->ajustar($ajuste)['confirmar']);
        $r = $this->ajustar($ajuste, true);
        $this->assertSame(['', true, true], [$r['error'], $r['cambios'], $r['compartido']]);
        $this->assertSame(['1|1|4', '2|1|1'], $this->db->filas('SELECT id, cantidad_min, cantidad_max FROM catalogo_opcionales WHERE id < 3'));
        $this->assertSame(['-|6', '-|-'], $this->db->filas('SELECT cantidad_min, cantidad_max FROM catalogo_opcional_grupos'), 'the group is not touched');
        $this->assertStringContainsString('(5) no puede ser mayor que su máximo (4)', $this->ajustar('{"rangos":{"o1":{"min":5,"max":null,"obligatorio":false}}}', true)['error']);
    }

    public function test_invalid_units_save_nothing(): void
    {
        $this->con_rangos();
        foreach ([
            '"g10":{"min":7,"max":null,"obligatorio":false}' => 'no puede ser mayor que su máximo (6)',
            '"g20":{"min":2,"max":null,"obligatorio":false}' => 'no puede ser mayor que su máximo (1)',
            '"s4":{"min":0,"max":null,"obligatorio":false}' => 'al menos 1, o vacío',
            '"s4":{"min":null,"max":0,"obligatorio":false}' => 'al menos 1',
            '"s4":{"min":"1","max":2,"obligatorio":false}' => 'han cambiado',
            '"s9":{"min":1,"max":2,"obligatorio":false}' => 'han cambiado',
            '"s1":{"min":1,"max":2,"obligatorio":false}' => 'han cambiado',
            '"o4":{"min":1,"max":2,"obligatorio":false}' => 'han cambiado', // está suelto, no en un grupo
        ] as $mal => $motivo) {
            $r = $this->ajustar('{"exclusivos":{"10":false},"rangos":{' . $mal . '}}', true);
            $this->assertStringContainsString($motivo, $r['error'], $mal);
            $this->assertSame(['1', '1'], $this->db->filas('SELECT exclusivo FROM catalogo_opcional_grupos'), $mal);
        }
    }

    public function test_an_inherited_minimum_above_the_new_maximum_is_rejected(): void
    {
        $this->con_rangos();
        $this->db->pdo->exec('UPDATE catalogo_opcional_grupos SET cantidad_min = 5 WHERE id = 10');
        $this->assertStringContainsString('(5, heredado) no puede ser mayor que su máximo (2)',
            $this->ajustar('{"rangos":{"g10":{"min":null,"max":2,"obligatorio":false}}}', true)['error']);
        $this->assertSame('', $this->ajustar('{"rangos":{"g10":{"min":null,"max":5,"obligatorio":false}}}', true)['error']);
    }

    public function test_an_option_entering_a_group_gets_its_own_units_at_the_same_time(): void
    {
        $this->con_rangos();
        $json = '[{"g":10,"o":[[1,10],[2,10],[4,0]]},{"g":20,"o":[[3,20]]}]';
        $this->assertSame('', $this->srv->guardar('A', self::evaluado(), $json, true, '{"rangos":{"o4":{"min":1,"max":3,"obligatorio":false}}}')['error']);
        $this->assertSame(['1|3'], $this->db->filas('SELECT cantidad_min, cantidad_max FROM catalogo_opcionales WHERE id = 4'));
    }

    public function test_an_option_leaving_its_group_gets_the_units_set_at_the_same_time(): void
    {
        $this->con_rangos();
        $json = '[{"g":10,"o":[[2,10]]},{"g":0,"o":[[1,10]]},{"g":20,"o":[[3,20]]},{"g":0,"o":[[4,0]]}]';
        $ajuste = '{"rangos":{"s1":{"min":2,"max":4,"obligatorio":true}}}';
        $r = $this->srv->guardar('A', self::evaluado(), $json, false, $ajuste);
        $this->assertContains('«Op 1» cambiará sus unidades o si es obligatorio también en el producto B (configurador K1).', $r['confirmar']);
        $this->assertSame('', $this->srv->guardar('A', self::evaluado(), $json, true, $ajuste)['error']);
        $this->assertSame(['1|2|4|1', '4|-|-|0'], $this->db->filas('SELECT id_opcional, cantidad_min, cantidad_max, obligatorio FROM catalogo_configurador_opcionales ORDER BY 1'));
    }

    public function test_a_failed_write_changes_nothing(): void
    {
        $this->db->falla = 'catalogo_configurador_grupos SET';
        $antes = $this->db->filas('SELECT * FROM catalogo_opcional_grupo_rel');
        $r = $this->guardar('[{"g":0,"o":[[4,0]]},{"g":20,"o":[[3,20],[1,10]]},{"g":10,"o":[[2,10]]}]', true);
        $this->assertStringContainsString('No se ha cambiado nada', $r['error']);
        $this->assertFalse($r['cambios']);
        $this->assertSame($antes, $this->db->filas('SELECT * FROM catalogo_opcional_grupo_rel'));
    }

    public function test_boot_checks_adopt_new_columns_at_once(): void
    {
        $init = (string) file_get_contents(FS_FOLDER . '/plugins/catalogo_core/Init.php');
        $inicio = strpos($init, 'private static function runBootChecks()');
        $this->assertNotFalse($inicio);
        $chequeos = substr($init, $inicio);
        // Sin olvidar las tablas ya revisadas, la columna tardaría hasta 90 minutos en crearse.
        $olvida = strpos($chequeos, '\\fs_model::forgetCheckedTables(');
        $this->assertNotFalse($olvida);
        $this->assertLessThan(strpos($chequeos, 'self::migrateLegacyTables()'), $olvida);
    }
}
