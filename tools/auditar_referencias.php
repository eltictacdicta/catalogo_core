<?php
/**
 * This file is part of the catalogo_core plugin
 * Copyright (C) 2026 FSFramework Team
 */
declare(strict_types=1);

/**
 * Auditoría de referencias (referencias-consistentes WU-0). Solo lectura.
 *
 * Uso:
 *   ddev exec php plugins/catalogo_core/tools/auditar_referencias.php
 *   ddev exec php plugins/catalogo_core/tools/auditar_referencias.php --json
 *
 * Código de salida: 0 sin conflictos, 1 con conflictos que resolver antes de migrar.
 */

define('FS_FOLDER', dirname(__DIR__, 3));
chdir(FS_FOLDER);

require_once FS_FOLDER . '/config.php';
require_once FS_FOLDER . '/vendor/autoload.php';
require_once FS_FOLDER . '/base/fs_secret_migrator.php';
fs_secret_migrator::ensure();
require_once FS_FOLDER . '/base/config2.php';
require_once FS_FOLDER . '/base/fs_core_log.php';
require_once FS_FOLDER . '/base/fs_db2.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ReferenciasAuditoria.php';

$db = new fs_db2();
if (!$db->connect()) {
    fwrite(STDERR, "No se pudo conectar a la base de datos.\n");
    exit(1);
}

$r = (new \FSFramework\Plugins\catalogo_core\Services\ReferenciasAuditoria($db))->informe();

if (in_array('--json', $argv ?? [], true)) {
    echo json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
} else {
    $lista = static function (string $titulo, array $filas): void {
        echo '  ', $titulo, ': ', count($filas), "\n";
        foreach (array_slice($filas, 0, 20) as $f) {
            echo '    - ', implode(' | ', array_map('strval', $f)), "\n";
        }
    };
    echo "ARTÍCULOS: {$r['articulos']['total']}\n";
    $lista('referencias de más de 18', array_map(fn ($x) => [$x], $r['articulos']['mas_de_18']));
    echo "\nREF SAP (tarif_articulos.ref):\n";
    if (!$r['ref_sap']['tabla_existe']) {
        echo "  la tabla no existe en esta instalación\n";
    } else {
        echo "  con Ref SAP: {$r['ref_sap']['con_ref']}\n";
        $lista('Ref SAP distinta de la referencia', $r['ref_sap']['distinta']);
        $lista('Ref SAP repetidas', $r['ref_sap']['repetidas']);
        $lista('Ref SAP que ya es la referencia de otro artículo', $r['ref_sap']['chocan']);
        $lista('Ref SAP de más de 18', $r['ref_sap']['mas_de_18']);
    }
    echo "\nOPCIONALES: {$r['opcionales']['total']}\n";
    if (!$r['opcionales']['tabla_existe']) {
        echo "  tarif_opcional_ext no existe: ningún opcional tiene REF\n";
    } else {
        $lista('sin REF', $r['opcionales']['sin_ref']);
        $lista('REF repetidas', $r['opcionales']['repetidas']);
        $lista('REF de más de 18', $r['opcionales']['mas_de_18']);
    }
    echo "\nESQUEMA:\n  claves foráneas activas: ", $r['esquema']['fk_activas'] ? 'sí' : 'NO', "\n";
    echo '  tablas con FK a articulos: ', count($r['esquema']['con_fk']), "\n";
    echo '  tablas con referencia SIN FK: ', implode(', ', $r['esquema']['sin_fk']), "\n";
}

$conflictos = count($r['articulos']['mas_de_18'])
    + count($r['ref_sap']['distinta'] ?? []) + count($r['ref_sap']['repetidas'] ?? []) + count($r['ref_sap']['chocan'] ?? [])
    + count($r['opcionales']['sin_ref'] ?? []) + count($r['opcionales']['repetidas'] ?? []);
exit($conflictos > 0 ? 1 : 0);
