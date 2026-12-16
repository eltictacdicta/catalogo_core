<?php
/**
 * This file is part of FSFramework originally based on Facturascript 2017
 * Copyright (C) 2026 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */
declare(strict_types=1);

namespace FSFramework\Plugins\catalogo_core\Services;

/**
 * Quita una familia de una tarifa sin perder lo que contiene: sus artículos
 * pasan a otra familia (opcionalmente ocultos, para revisarlos), sus
 * subfamilias suben un nivel ocupando su sitio y los capítulos se renumeran.
 * Todo en una transacción: o se hace entero, o no se toca nada.
 */
class BorradoFamiliaTarifa
{
    /**
     * @param object $db      fs_db2
     * @param object $familias modelo tarif_tarifa_familia
     * @param object $valores CaracteristicaValorStore
     */
    public function __construct(
        private readonly object $db,
        private readonly object $familias,
        private readonly object $valores
    ) {
    }

    /**
     * Estructura que queda al quitar `$codfamilia`.
     *
     * @param array<int, object> $filas familias de la tarifa, por capítulo
     * @return array{ok: bool, error: ?string, chapters: array<string, string>}
     */
    public static function planSin(array $filas, string $codfamilia): array
    {
        $madres = [];
        foreach ($filas as $fila) {
            $madres[(string) $fila->codfamilia] = $fila->madre === null ? null : (string) $fila->madre;
        }
        $abuela = $madres[$codfamilia] ?? null;
        unset($madres[$codfamilia]);
        foreach ($madres as $cod => $madre) {
            if ($madre === $codfamilia) {
                $madres[$cod] = $abuela;
            }
        }
        if ($madres === []) {
            return ['ok' => true, 'error' => null, 'chapters' => []];
        }

        return TarifaFamiliaReorder::plan(array_map('strval', array_keys($madres)), $madres);
    }

    /** @return list<string> referencias de la familia en la tarifa, en su orden */
    public function referencias(string $codtarifa, string $codfamilia): array
    {
        $filas = $this->db->select('SELECT referencia FROM tarif_tarifa_articulo WHERE codtarifa = '
            . $this->db->var2str($codtarifa) . ' AND codfamilia = ' . $this->db->var2str($codfamilia)
            . ' ORDER BY orden ASC, referencia ASC;');
        if ($filas === false) {
            throw new \RuntimeException('No se han podido leer los artículos de la familia.');
        }

        return array_map(static fn (array $fila): string => (string) $fila['referencia'], $filas);
    }

    /**
     * @param object $familia fila tarif_tarifa_familia que se quita
     * @param string $destino familia de la misma tarifa que recibe los artículos ('' si no tiene)
     */
    public function ejecutar(object $familia, string $destino, bool $ocultar): bool
    {
        $codtarifa = (string) $familia->codtarifa;
        $codfamilia = (string) $familia->codfamilia;
        $plan = self::planSin($this->familias->all_by_capitulo($codtarifa), $codfamilia);
        if (!$plan['ok']) {
            return false;
        }

        $previo = $this->db->get_auto_transactions();
        $this->db->set_auto_transactions(false);
        $hecho = false;
        try {
            $hecho = $this->db->begin_transaction()
                && $this->mover_articulos($codtarifa, $codfamilia, $destino, $ocultar)
                && $this->db->exec('UPDATE tarif_tarifa_familia SET madre = ' . $this->db->var2str($familia->madre)
                    . ' WHERE codtarifa = ' . $this->db->var2str($codtarifa)
                    . ' AND madre = ' . $this->db->var2str($codfamilia) . ';')
                && $familia->delete()
                && $this->familias->apply_chapter_map($codtarifa, $plan['chapters'])
                && $this->db->commit();
        } catch (\RuntimeException) {
            // fs_db2 ya ha anotado el error; abajo se deshace la transacción.
            $hecho = false;
        } finally {
            if (!$hecho) {
                $this->db->rollback();
            }
            $this->db->set_auto_transactions($previo);
        }

        return $hecho;
    }

    private function mover_articulos(string $codtarifa, string $codfamilia, string $destino, bool $ocultar): bool
    {
        $referencias = $this->referencias($codtarifa, $codfamilia);
        if ($referencias === []) {
            return true;
        }
        if ($destino === '' || $destino === $codfamilia || !$this->familias->get($codtarifa, $destino)) {
            return false;
        }

        $tarifa = $this->db->var2str($codtarifa);
        $de = $this->db->var2str($codfamilia);
        $a = $this->db->var2str($destino);

        if ($ocultar) {
            foreach ($referencias as $referencia) {
                foreach (['en_catalogo', 'en_tarifa'] as $codigo) {
                    if (!$this->valores->assign_with_dual_write(
                        CaracteristicaResolver::SCOPE_ARTICULO,
                        $codtarifa,
                        ['referencia' => $referencia],
                        $codigo,
                        false
                    )) {
                        return false;
                    }
                }
            }
        }

        // Al final de los de la familia de destino, en el mismo orden. Si allí
        // nadie tiene orden manual (todo a 0) se queda así.
        $max = $this->db->select("SELECT MAX(orden) AS m FROM tarif_tarifa_articulo WHERE codtarifa = $tarifa AND codfamilia = $a;");
        if (!$max) {
            return false;
        }
        $orden = (int) $max[0]['m'];

        // La ficha del artículo sigue a la tarifa, salvo que otra tarifa aún use la familia.
        $otras = $this->db->select("SELECT 1 FROM tarif_tarifa_familia WHERE codfamilia = $de AND codtarifa <> $tarifa LIMIT 1;");
        if ($otras === false) {
            return false;
        }
        if (!$otras && !$this->db->exec("UPDATE articulos SET codfamilia = $a WHERE codfamilia = $de"
            . " AND referencia IN (SELECT referencia FROM tarif_tarifa_articulo WHERE codtarifa = $tarifa AND codfamilia = $de);")) {
            return false;
        }

        if ($orden > 0) {
            foreach ($referencias as $referencia) {
                $orden++;
                if (!$this->db->exec("UPDATE tarif_tarifa_articulo SET orden = $orden WHERE codtarifa = $tarifa"
                    . ' AND referencia = ' . $this->db->var2str($referencia) . ';')) {
                    return false;
                }
            }
        }

        return (bool) $this->db->exec("UPDATE tarif_tarifa_articulo SET codfamilia = $a"
            . " WHERE codtarifa = $tarifa AND codfamilia = $de;");
    }
}
