<?php
/**
 * This file is part of catalogo_core
 * Copyright (C) 2026 Javier Trujillo <mistertekcom@gmail.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as
 * published by the Free Software Foundation, either version 3 of the
 * License, or (at your option) any later version.
 */
declare(strict_types=1);

namespace FSFramework\Plugins\catalogo_core\Services;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

require_once FS_FOLDER . '/plugins/catalogo_core/Services/CaracteristicaResolver.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/CaracteristicaValorStore.php';
require_once FS_FOLDER . '/plugins/catalogo_core/Services/ImportacionIdReferencia.php';

/**
 * Transport-only Excel import wizard for catalogo_core articles.
 *
 * `FIELD_CATALOG` stays byte-identical; `importable` feature definitions are
 * exposed additively through the instance `fieldCatalog()` / `fieldOptions()`
 * surfaces and the `suggestMapping()` extra fields (CAR-17). Feature
 * persistence goes through the value store and never alters the base row.
 */
class ArticuloExcelImportWizardService
{
    public const IGNORE_SENTINEL = '__ignorar__';

    public const GRANULARITY_THRESHOLD = 10000;

    public const GRANULARITY_LARGE_STEP = 1000;

    /** @var string[] */
    public const CACHE_KEYS_TO_INVALIDATE = ['articulo_search'];

    public const DEFAULT_CODIMPUESTO = 'IVA21';

    public const FIELD_CATALOG = [
        'id' => [
            'label' => 'Id (No editar)',
            'column' => 'id',
            'type' => 'int',
            'req_create' => false,
            'aliases' => ['id', 'id (no editar)'],
        ],
        'referencia' => [
            'label' => 'Referencia',
            'column' => 'referencia',
            'type' => 'string(18)',
            'req_create' => false,
            'aliases' => ['referencia', 'ref', 'codigo', 'código', 'codigo (no editar)'],
        ],
        'descripcion' => [
            'label' => 'Descripción',
            'column' => 'descripcion',
            'type' => 'text',
            'req_create' => true,
            'aliases' => ['descripción', 'descripcion', 'desc', 'description'],
        ],
        'pvp' => [
            'label' => 'Precio',
            'column' => 'pvp',
            'type' => 'double',
            'req_create' => false,
            'aliases' => ['precio', 'pvp', 'price'],
        ],
        'codfamilia' => [
            'label' => 'Cód. Familia',
            'column' => 'codfamilia',
            'type' => 'string(8)',
            'req_create' => false,
            'aliases' => ['cód. familia', 'cod. familia', 'cod familia', 'codfamilia', 'familia codigo'],
        ],
        'codfabricante' => [
            'label' => 'Cód. Fabricante',
            'column' => 'codfabricante',
            'type' => 'string(8)',
            'req_create' => false,
            'aliases' => ['cód. fabricante', 'cod. fabricante', 'cod fabricante', 'codfabricante', 'fabricante'],
        ],
        'codimpuesto' => [
            'label' => 'Impuesto',
            'column' => 'codimpuesto',
            'type' => 'string(10)',
            'req_create' => false,
            'aliases' => ['impuesto', 'codimpuesto', 'iva', 'tax'],
        ],
        'bloqueado' => [
            'label' => 'Bloqueado',
            'column' => 'bloqueado',
            'type' => 'bool',
            'req_create' => false,
            'aliases' => ['bloqueado', 'blocked', 'obsoleto'],
        ],
    ];

    /** @var object|null Memoized store shared by every row of one import run. */
    private $valor_store_instance;

    /**
     * @param array<int, array<string, mixed>>|null $importable importable feature definitions;
     *        null loads them lazily on first use.
     */
    public function __construct(private ?array $importable = null)
    {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function importable(): array
    {
        if ($this->importable === null) {
            $this->importable = $this->load_importable_definitions();
        }

        return $this->importable;
    }

    /**
     * The base field catalog plus one entry per importable feature definition.
     *
     * A definition whose `codigo` collides with a base field key is skipped: the
     * base entry stays authoritative, so no feature can shadow the base
     * matching/persistence (CAR-17).
     *
     * @param array<int, array<string, mixed>> $importable
     * @return array<string, array<string, mixed>>
     */
    public function fieldCatalog(array $importable = []): array
    {
        $catalog = self::FIELD_CATALOG;
        foreach ($importable as $definition) {
            if (self::feature_collides_with_base($definition)) {
                continue;
            }
            $codigo = (string) $definition['codigo'];
            $nombre = (string) ($definition['nombre'] ?? $codigo);
            $catalog[$codigo] = [
                'label' => $nombre,
                'column' => $codigo,
                'type' => (string) ($definition['tipo'] ?? 'string'),
                'aliases' => [mb_strtolower($nombre), $codigo],
                'feature' => true,
            ];
        }

        return $catalog;
    }

    /**
     * True when a definition must be skipped because its `codigo` is already a
     * base field key (or is empty). The base field catalog is authoritative on
     * every wizard surface: `fieldCatalog()`, `fieldOptions()`,
     * `extra_field_aliases()` and `persist_feature_values()` (CAR-17).
     *
     * @param array<string, mixed> $definition
     */
    private static function feature_collides_with_base(array $definition): bool
    {
        $codigo = (string) ($definition['codigo'] ?? '');

        return $codigo === '' || array_key_exists($codigo, self::FIELD_CATALOG);
    }

    /**
     * @param string[] $headers
     * @param array<string, array<string, mixed>> $extraFields feature fields keyed by codigo
     * @return array<int,string>
     */
    public static function suggestMapping(array $headers, array $extraFields = []): array
    {
        $result = [];
        foreach ($headers as $colIdx => $header) {
            $normalized = mb_strtolower(trim((string) $header));
            $matched = self::IGNORE_SENTINEL;

            foreach (self::FIELD_CATALOG as $fieldName => $info) {
                if (in_array($normalized, $info['aliases'], true)) {
                    $matched = $fieldName;
                    break;
                }
            }

            if ($matched === self::IGNORE_SENTINEL) {
                foreach ($extraFields as $fieldName => $info) {
                    $aliases = array_map(
                        static fn ($alias): string => mb_strtolower(trim((string) $alias)),
                        (array) ($info['aliases'] ?? [])
                    );
                    if (in_array($normalized, $aliases, true)) {
                        $matched = (string) $fieldName;
                        break;
                    }
                }
            }

            $result[$colIdx] = $matched;
        }

        return $result;
    }

    /**
     * @param array<int, object|array<string, mixed>> $idiomas active languages
     * @return array<int,array{value:string,label:string}>
     */
    public function fieldOptions(array $importable = [], array $idiomas = []): array
    {
        $options = [
            ['value' => self::IGNORE_SENTINEL, 'label' => 'Ignorar esta columna'],
        ];
        foreach (self::FIELD_CATALOG as $fieldName => $info) {
            $options[] = ['value' => $fieldName, 'label' => $info['label']];
        }
        foreach ($importable as $definition) {
            if (self::feature_collides_with_base($definition)) {
                continue;
            }
            $options[] = [
                'value' => (string) $definition['codigo'],
                'label' => (string) ($definition['nombre'] ?? $definition['codigo']),
            ];
        }
        foreach (self::languageFieldCatalog($idiomas) as $fieldName => $info) {
            $options[] = ['value' => $fieldName, 'label' => $info['label']];
        }

        return $options;
    }

    /**
     * The additive locale field catalog (D-07): one `descripcion_<codidioma>`
     * and one `descripcion_larga_<codidioma>` entry per supplied (active)
     * language. With no languages it returns an empty catalog, so the wizard
     * behaves exactly as before (legacy workbook scenario).
     *
     * @param array<int, object|array<string, mixed>> $idiomas
     * @return array<string, array<string, mixed>>
     */
    public static function languageFieldCatalog(array $idiomas): array
    {
        $catalog = [];
        foreach (self::orderedLanguages($idiomas, '') as $language) {
            $codigo = $language['codidioma'];
            $nombre = $language['nombre'];

            $catalog['descripcion_' . $codigo] = [
                'label' => 'Descripción corta (' . $nombre . ')',
                'column' => 'descripcion_' . $codigo,
                'type' => 'text',
                'req_create' => false,
                'aliases' => ['descripcion_' . $codigo],
            ];
            $catalog['descripcion_larga_' . $codigo] = [
                'label' => 'Descripción larga (' . $nombre . ')',
                'column' => 'descripcion_larga_' . $codigo,
                'type' => 'text',
                'req_create' => false,
                // Pre-rename workbooks still carry the old header.
                'aliases' => ['descripcion_larga_' . $codigo, 'descripcion_corta_' . $codigo],
            ];
        }

        return $catalog;
    }

    /**
     * Resolves the single destination language for the mapped locale columns
     * (D-07 / R5): an explicit target that names an active language wins,
     * otherwise the configured default. It never creates or mutates a language
     * row; an unknown or inactive target simply falls back.
     *
     * @param array<int, object|array<string, mixed>> $idiomas active languages
     */
    public static function resolveTargetCodidioma(string $requested, array $idiomas, string $codidiomaDefecto): string
    {
        $requested = trim($requested);
        if ($requested !== '') {
            foreach ($idiomas as $idioma) {
                $codigo = is_array($idioma)
                    ? (string) ($idioma['codidioma'] ?? '')
                    : (string) ($idioma->codidioma ?? '');
                if ($codigo === $requested) {
                    return $requested;
                }
            }
        }

        return $codidiomaDefecto;
    }

    /**
     * Resolves the locale pair to write on the target language's row (D-07).
     *
     * The suffix qualifies importability, not destination: every mapped locale
     * column whose suffix is an active language is applied to the single target
     * language. With several mapped columns the source is deterministic — the
     * column whose suffix equals the target wins, otherwise the first mapped
     * locale column in default-first-then-`codidioma` order. Unknown or
     * deactivated suffixes are ignored.
     *
     * `null` means "no locale column is mapped for the target" (no write). A
     * `null` component means "not mapped": the current value is preserved. A
     * mapped but empty component is present with an empty value and drives the
     * clearing path (`articulo_descripcion::save()`).
     *
     * @param array<string,string> $mappedRow a locale field mapped but empty is
     *        present with an empty value
     * @param array<int, object|array<string, mixed>> $idiomas active languages
     * @return array{descripcion: ?string, descripcion_larga: ?string}|null
     */
    public static function resolveLocalePair(array $mappedRow, array $idiomas, string $targetCodidioma): ?array
    {
        $descripcion = null;
        $descripcionLarga = null;

        foreach (self::orderedLanguages($idiomas, $targetCodidioma) as $language) {
            $codigo = $language['codidioma'];

            $field = 'descripcion_' . $codigo;
            if ($descripcion === null && array_key_exists($field, $mappedRow)) {
                $descripcion = (string) $mappedRow[$field];
            }

            $longField = 'descripcion_larga_' . $codigo;
            if ($descripcionLarga === null && array_key_exists($longField, $mappedRow)) {
                $descripcionLarga = (string) $mappedRow[$longField];
            }
        }

        if ($descripcion === null && $descripcionLarga === null) {
            return null;
        }

        return ['descripcion' => $descripcion, 'descripcion_larga' => $descripcionLarga];
    }

    /**
     * Normalizes and orders the languages: `$firstCodidioma` first when it is
     * present, then the remaining languages by `codidioma`.
     *
     * @param array<int, object|array<string, mixed>> $idiomas
     * @return list<array{codidioma: string, nombre: string}>
     */
    private static function orderedLanguages(array $idiomas, string $firstCodidioma): array
    {
        $byCode = [];
        foreach ($idiomas as $idioma) {
            $codigo = is_array($idioma)
                ? (string) ($idioma['codidioma'] ?? '')
                : (string) ($idioma->codidioma ?? '');
            if ($codigo === '') {
                continue;
            }
            $nombre = is_array($idioma)
                ? (string) ($idioma['nombre'] ?? $codigo)
                : (string) ($idioma->nombre ?? $codigo);
            $byCode[$codigo] = ['codidioma' => $codigo, 'nombre' => $nombre];
        }

        ksort($byCode, SORT_STRING);
        $ordered = array_values($byCode);

        if ($firstCodidioma !== '' && isset($byCode[$firstCodidioma])) {
            $ordered = array_values(array_filter(
                $ordered,
                static fn (array $language): bool => $language['codidioma'] !== $firstCodidioma
            ));
            array_unshift($ordered, $byCode[$firstCodidioma]);
        }

        return $ordered;
    }

    /**
     * Persists the mapped feature columns for a row (CAR-17). An unmapped or
     * empty feature column is a no-op; a rejected value reports an explicit
     * motivo without dropping the base persistence.
     *
     * @param array<string,string> $mappedRow
     * @return list<string> errors (empty when nothing was rejected)
     */
    public function persist_feature_values(array $mappedRow, string $referencia, string $codtarifa): array
    {
        if ($this->importable() === [] || $referencia === '' || $codtarifa === '') {
            return [];
        }

        $errors = [];
        $store = $this->valor_store();
        $importable = [];
        foreach ($this->importable() as $definition) {
            if (self::feature_collides_with_base($definition)) {
                continue;
            }
            $importable[(string) $definition['codigo']] = $definition;
        }

        foreach ($importable as $codigo => $definition) {
            if ($codigo === '' || !array_key_exists($codigo, $mappedRow)) {
                continue;
            }

            $raw = trim((string) $mappedRow[$codigo]);
            if ($raw === '') {
                continue;
            }

            if ((string) ($definition['tipo'] ?? '') === 'bool') {
                $ok = $store->assign_with_dual_write('articulo', $codtarifa, ['referencia' => $referencia], $codigo, $this->parse_bool($raw));
            } else {
                $ok = $store->assign_custom('articulo', $codtarifa, ['referencia' => $referencia], $codigo, $raw);
            }

            if (!$ok) {
                $errors[] = 'No se pudo guardar la característica ' . $codigo . ' de ' . $referencia . '.';
            }
        }

        return $errors;
    }

    private function parse_bool(string $raw): bool
    {
        $normalized = mb_strtolower($raw);

        return in_array($normalized, ['1', 'sí', 'si', 'true', 'x', 'yes'], true);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function load_importable_definitions(): array
    {
        if (!class_exists(CaracteristicaResolver::class)) {
            return [];
        }

        try {
            return (new CaracteristicaResolver())->importable_definitions();
        } catch (\Throwable $e) {
            // Cold DB / missing schema: feature columns are optional, degrade to the base catalog.
            return [];
        }
    }

    /**
     * Memoized value-store accessor: one store instance serves every row of a
     * single import run, so the per-row feature writes reuse the same store
     * instead of rebuilding it (CAR-17).
     *
     * @return object
     */
    protected function valor_store()
    {
        if ($this->valor_store_instance === null) {
            $this->valor_store_instance = $this->create_valor_store();
        }

        return $this->valor_store_instance;
    }

    /**
     * Store factory seam (unit tests inject a DB-free stub).
     *
     * @return object
     */
    protected function create_valor_store()
    {
        return new CaracteristicaValorStore();
    }

    /**
     * @return string[]
     */
    public function extractHeaders(string $filePath, string $sheetName): array
    {
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getSheetByName($sheetName);
        if (!$sheet) {
            throw new \RuntimeException("Sheet '{$sheetName}' not found in '{$filePath}'");
        }

        return $this->rowToStrings($sheet, 1);
    }

    /**
     * @param array<int, object|array<string, mixed>> $idiomas active languages;
     *        `[]` reproduces the pre-change behaviour exactly
     * @return array{headers:string[],rows:array<int,array<int,string>>,suggested_mapping:array<int,string>,field_options:array<int,array{value:string,label:string}>}
     */
    public function preview(string $filePath, string $sheetName, int $maxRows = 10, array $idiomas = []): array
    {
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getSheetByName($sheetName);
        if (!$sheet) {
            throw new \RuntimeException("Sheet '{$sheetName}' not found in '{$filePath}'");
        }

        $headers = $this->rowToStrings($sheet, 1);
        $highestRow = (int) $sheet->getHighestRow();
        $rows = [];
        $rowsToRead = min($maxRows, max(0, $highestRow - 1));
        for ($r = 2; $r <= 1 + $rowsToRead; $r++) {
            $rows[] = $this->rowToStrings($sheet, $r);
        }

        return [
            'headers' => $headers,
            'rows' => $rows,
            'suggested_mapping' => self::suggestMapping($headers, $this->extra_field_aliases($idiomas)),
            'field_options' => $this->fieldOptions($this->importable(), $idiomas),
        ];
    }

    /**
     * @param array<int, object|array<string, mixed>> $idiomas active languages
     * @return array<string, array<string, mixed>>
     */
    private function extra_field_aliases(array $idiomas = []): array
    {
        $extra = [];
        foreach ($this->importable() as $definition) {
            if (self::feature_collides_with_base($definition)) {
                continue;
            }
            $codigo = (string) $definition['codigo'];
            $nombre = (string) ($definition['nombre'] ?? $codigo);
            $extra[$codigo] = ['aliases' => [mb_strtolower($nombre), $codigo]];
        }
        foreach (self::languageFieldCatalog($idiomas) as $fieldName => $info) {
            $extra[$fieldName] = ['aliases' => $info['aliases']];
        }

        return $extra;
    }

    /**
     * @param array<int,string> $mapping
     * @param callable(array<string,string>,int,array{id: array<string, true>, referencia: array<string, true>}):void $rowHook mapped row, sheet row, repeated id/referencia (REF-05)
     * @param callable(string,string,int):void $progressCallback
     * @return array{processed:int,skipped:int,error:?string}
     */
    public function apply(
        string $filePath,
        string $sheetName,
        array $mapping,
        callable $rowHook,
        callable $progressCallback
    ): array {
        $spreadsheet = IOFactory::load($filePath);
        $sheet = $spreadsheet->getSheetByName($sheetName);
        if (!$sheet) {
            throw new \RuntimeException("Sheet '{$sheetName}' not found in '{$filePath}'");
        }

        $headers = $this->rowToStrings($sheet, 1);
        $highestRow = (int) $sheet->getHighestRow();
        $totalDataRows = max(0, $highestRow - 1);
        $useCoarseGranularity = $totalDataRows >= self::GRANULARITY_THRESHOLD;

        // REF-05: an id or a reference repeated in the file rejects every row that carries it.
        $filas = [];
        for ($r = 2; $r <= $highestRow; $r++) {
            $filas[] = $this->applyMapping($this->rowToStrings($sheet, $r), $headers, $mapping);
        }
        $repetidos = ImportacionIdReferencia::repetidos($filas);

        $processed = 0;
        $skipped = 0;

        for ($r = 2; $r <= $highestRow; $r++) {
            $rawRow = $this->rowToStrings($sheet, $r);
            $mappedRow = $this->applyMapping($rawRow, $headers, $mapping);

            if ($this->isEmptyMappedRow($mappedRow)) {
                $skipped++;
            } else {
                $rowHook($mappedRow, $r, $repetidos);
                $processed++;
            }

            $emitProgress = !$useCoarseGranularity
                || ($processed % self::GRANULARITY_LARGE_STEP === 0)
                || $r === $highestRow;
            if ($emitProgress) {
                $percent = $totalDataRows > 0
                    ? (int) min(100, round(($r - 1) / $totalDataRows * 100))
                    : 100;
                $progressCallback('apply', "Row {$r} of {$highestRow}", $percent);
            }
        }

        return [
            'processed' => $processed,
            'skipped' => $skipped,
            'error' => null,
        ];
    }

    /**
     * @param array<string,string> $row
     */
    public static function createArticuloFromRow(
        array $row,
        bool $roundPrice = false,
        string $defaultCodimpuesto = self::DEFAULT_CODIMPUESTO
    ): \FSFramework\model\articulo {
        $art = new \FSFramework\model\articulo();
        $ref = trim((string) ($row['referencia'] ?? ''));
        $art->referencia = $ref !== '' ? $ref : $art->get_new_referencia();
        $art->descripcion = trim((string) ($row['descripcion'] ?? ''));

        if (isset($row['pvp']) && $row['pvp'] !== '') {
            if ($roundPrice) {
                $art->set_pvp(ArticuloExcelRowUpdater::normalizePrice((string) $row['pvp'], true));
            } else {
                $art->pvp = ArticuloExcelRowUpdater::parsePrice((string) $row['pvp']);
                $art->factualizado = date('d-m-Y');
            }
        }

        if (!empty($row['codfamilia'])) {
            $art->codfamilia = trim((string) $row['codfamilia']);
        }
        if (!empty($row['codfabricante'])) {
            $art->codfabricante = trim((string) $row['codfabricante']);
        }
        if (!empty($row['codimpuesto'])) {
            $art->codimpuesto = trim((string) $row['codimpuesto']);
        } elseif (trim($defaultCodimpuesto) !== '') {
            $art->codimpuesto = trim($defaultCodimpuesto);
        }
        if (isset($row['bloqueado']) && $row['bloqueado'] !== '') {
            $art->bloqueado = ArticuloExcelRowUpdater::parseBool((string) $row['bloqueado']);
            if ($art->bloqueado) {
                $art->publico = false;
            }
        }

        return $art;
    }

    /**
     * @return string[]
     */
    private function rowToStrings(Worksheet $sheet, int $row): array
    {
        $highestCol = $sheet->getHighestColumn();
        $highestColIdx = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($highestCol);
        $cells = [];
        for ($c = 1; $c <= $highestColIdx; $c++) {
            $colLetter = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($c);
            $value = $sheet->getCell($colLetter . $row)->getValue();
            $cells[] = $value === null ? '' : trim((string) $value);
        }

        return $cells;
    }

    /**
     * @param string[] $rawRow
     * @param string[] $headers
     * @param array<int,string> $mapping
     * @return array<string,string>
     */
    private function applyMapping(array $rawRow, array $headers, array $mapping): array
    {
        $result = [];
        foreach ($headers as $colIdx => $header) {
            $fieldName = $mapping[$colIdx] ?? self::IGNORE_SENTINEL;
            if ($fieldName === self::IGNORE_SENTINEL) {
                continue;
            }
            $value = $rawRow[$colIdx] ?? '';
            if ($value === '') {
                continue;
            }
            $result[$fieldName] = $value;
        }

        return $result;
    }

    /**
     * @param array<string,string> $mappedRow
     */
    private function isEmptyMappedRow(array $mappedRow): bool
    {
        return count($mappedRow) === 0;
    }
}
