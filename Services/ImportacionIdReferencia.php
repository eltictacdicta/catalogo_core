<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 FSFramework Team
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */
declare(strict_types=1);

namespace FSFramework\Plugins\catalogo_core\Services;

/**
 * Reglas de REF-05 para importar artículos u opcionales por `id` + `referencia`,
 * sin base de datos: quien llama aporta lo que ya sabe de cada fila.
 *
 *  - id y referencia no se repiten en el fichero (las filas repetidas se rechazan todas);
 *  - con id: se actualiza ese objeto y, si cambia la referencia, se renombra;
 *  - sin id: se crea si la referencia no existe y se rechaza si ya existe;
 *  - una referencia que ya usa otro objeto rechaza la fila.
 */
final class ImportacionIdReferencia
{
    public const CREAR = 'crear';
    public const ACTUALIZAR = 'actualizar';
    public const RECHAZAR = 'rechazar';

    /**
     * Valores repetidos en el fichero (sin distinguir mayúsculas en la referencia).
     *
     * @param iterable<array<string, mixed>> $filas filas ya mapeadas (claves id, referencia)
     * @return array{id: array<string, true>, referencia: array<string, true>}
     */
    public static function repetidos(iterable $filas): array
    {
        $vistos = ['id' => [], 'referencia' => []];
        foreach ($filas as $f) {
            foreach (['id' => self::id((string) ($f['id'] ?? '')), 'referencia' => mb_strtolower(trim((string) ($f['referencia'] ?? '')))] as $campo => $valor) {
                if ($valor !== '') {
                    $vistos[$campo][$valor] = ($vistos[$campo][$valor] ?? 0) + 1;
                }
            }
        }

        return [
            'id' => array_map(static fn () => true, array_filter($vistos['id'], static fn ($n) => $n > 1)),
            'referencia' => array_map(static fn () => true, array_filter($vistos['referencia'], static fn ($n) => $n > 1)),
        ];
    }

    /** One spelling per id: "01" and "1" are the same row of the database. Non-digits stay as given. */
    public static function id(string $id): string
    {
        $id = trim($id);

        return ctype_digit($id) ? (ltrim($id, '0') ?: '0') : $id;
    }

    /**
     * @param ?string $referenciaDelId referencia actual del objeto con ese id (null: no existe)
     * @param ?string $idDeLaReferencia id del objeto que ya usa la referencia (null: libre)
     * @param array{id: array<string, true>, referencia: array<string, true>} $repetidos
     * @param bool $conReferencia false (opcionales): con id, la referencia puede venir vacía y no se cambia
     * @return array{accion: string, motivo: string, renombrar: bool}
     */
    public static function decidir(string $id, string $referencia, ?string $referenciaDelId, ?string $idDeLaReferencia, array $repetidos, bool $soloActualizar = false, bool $conReferencia = true): array
    {
        $id = self::id($id);
        $idDeLaReferencia = $idDeLaReferencia === null ? null : self::id($idDeLaReferencia);
        $referencia = trim($referencia);
        $rechazo = static fn (string $motivo): array => ['accion' => self::RECHAZAR, 'motivo' => $motivo, 'renombrar' => false];

        if ($id !== '' && isset($repetidos['id'][$id])) {
            return $rechazo('id repetido en el fichero');
        }
        if ($referencia !== '' && isset($repetidos['referencia'][mb_strtolower($referencia)])) {
            return $rechazo('referencia repetida en el fichero');
        }
        if ($referencia === '' && ($conReferencia || $id === '')) {
            return $rechazo($conReferencia ? 'referencia obligatoria' : 'sin id ni referencia');
        }

        if ($id === '') {
            if ($idDeLaReferencia !== null) {
                return $rechazo('la referencia ya existe: indica su id para actualizarla');
            }

            return $soloActualizar
                ? $rechazo('sin id (modo solo actualizar)')
                : ['accion' => self::CREAR, 'motivo' => '', 'renombrar' => false];
        }

        if (!ctype_digit($id)) {
            return $rechazo('id no válido');
        }
        if ($referenciaDelId === null) {
            return $rechazo('el id no existe');
        }
        if ($idDeLaReferencia !== null && $idDeLaReferencia !== $id) {
            return $rechazo('la referencia ya la usa otro');
        }

        return ['accion' => self::ACTUALIZAR, 'motivo' => '', 'renombrar' => $referencia !== '' && $referenciaDelId !== $referencia];
    }
}
