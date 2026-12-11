<?php

namespace FSFramework\Plugins\catalogo_core\Model;

class CatalogoApiService
{
    /**
     * DB seam: the article model behind the public listing. Overridable so the
     * no-context consumer is testable without a live database (same seam pattern
     * the plugin's controllers use for `idioma_model()`).
     *
     * @return Articulo
     */
    protected function articulo_model()
    {
        return new Articulo();
    }

    /**
     * Returns public articles only.
     *
     * Supported filters (all optional):
     * - query: string
     * - codfamilia: string
     * - codfabricante: string
     * - con_stock: bool
     * - bloqueados: bool
     * - offset: int
     * - limit: int
     *
     * @param array<string, mixed> $filters
     * @param string|null $codcliente
     *
     * @return array<int, array<string, mixed>>
     */
    public function getArticulos(array $filters = [], ?string $codcliente = null): array
    {
        $offset = isset($filters['offset']) ? (int) $filters['offset'] : 0;
        $limit = isset($filters['limit']) ? (int) $filters['limit'] : FS_ITEM_LIMIT;

        $query = (string) ($filters['query'] ?? '');
        $codfamilia = (string) ($filters['codfamilia'] ?? '');
        $conStock = (bool) ($filters['con_stock'] ?? false);
        $codfabricante = (string) ($filters['codfabricante'] ?? '');
        $bloqueados = (bool) ($filters['bloqueados'] ?? false);

        // Nota: el modelo `articulo::search` no filtra por `publico`, por eso filtramos después.
        $artModel = $this->articulo_model();
        $articulos = $artModel->search($query, $offset, $codfamilia, $conStock, $codfabricante, $bloqueados);
        if ($limit > 0) {
            $articulos = array_slice($articulos, 0, $limit);
        }

        $result = [];
        foreach ($articulos as $a) {
            if (empty($a->publico)) {
                continue;
            }

            $result[] = [
                'referencia' => $a->referencia,
                // No-context consumer (GDI-10 / D-10): the public API has no
                // language parameter, so it resolves the configured default
                // through the article read chain (requested -> configured
                // default -> `articulos.descripcion` -> '').
                'descripcion' => $a->get_descripcion_idioma(),
                'codfamilia' => $a->codfamilia,
                'codfabricante' => $a->codfabricante,
                'pvp' => (float) ($a->pvp ?? 0),
                'stockfis' => (float) ($a->stockfis ?? 0),
                'stockmin' => (float) ($a->stockmin ?? 0),
                'stockmax' => (float) ($a->stockmax ?? 0),
            ];
        }

        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getFamilias(): array
    {
        $famModel = new Familia();
        $familias = $famModel->all();

        $result = [];
        foreach ($familias as $f) {
            $result[] = [
                'codfamilia' => $f->codfamilia,
                'descripcion' => $f->descripcion,
                'madre' => $f->madre,
                'nivel' => $f->nivel,
            ];
        }

        return $result;
    }

    /**
     * Returns raw stock lines for an article.
     *
     * @param string $referencia
     * @param string|null $codalmacen
     *
     * @return array<int, array<string, mixed>>
     */
    public function getStock(string $referencia, ?string $codalmacen = null): array
    {
        $artModel = new Articulo();
        $articulo = $artModel->get($referencia);
        if (!$articulo) {
            return [];
        }

        $stockLines = $articulo->get_stock();
        if (empty($codalmacen)) {
            return array_values(array_map([$this, 'normalizeStockLine'], $stockLines));
        }

        // We try to filter by common field names, but fallback to returning all if structure is unknown.
        $filtered = [];
        foreach ($stockLines as $line) {
            $lineCod = null;
            if (isset($line->codalmacen)) {
                $lineCod = (string) $line->codalmacen;
            } else if (isset($line->almacen) && isset($line->almacen->codalmacen)) {
                $lineCod = (string) $line->almacen->codalmacen;
            }

            if (!empty($lineCod) && $lineCod === (string) $codalmacen) {
                $filtered[] = $line;
            }
        }

        if (empty($filtered)) {
            $filtered = $stockLines; // do not break clients if the field name differs
        }

        return array_values(array_map([$this, 'normalizeStockLine'], $filtered));
    }

    /**
     * @return array<string, mixed>
     */
    public function getPrecio(string $referencia, ?string $codcliente = null): array
    {
        $artModel = new Articulo();
        $articulo = $artModel->get($referencia);
        if (!$articulo) {
            return [];
        }

        // Precio de la lista por defecto (lista, tarifa con su código o pvp),
        // el mismo que usa el configurador; no el pvp a secas, que suele ser 0.
        $precioBase = self::precioListaPorDefecto($referencia) ?? (float) ($articulo->pvp ?? 0);
        $coddivisaCliente = null;

        if (!empty($codcliente)) {
            if (!class_exists('cliente')) {
                require_once FS_FOLDER . '/plugins/clientes_core/model/cliente.php';
            }

            $cli = new \cliente();
            $cliente = $cli->get($codcliente);
            if ($cliente) {
                $coddivisaCliente = $cliente->coddivisa;
            }
        }

        // For now we return base PVP converted from EUR -> client currency when possible.
        if (!empty($coddivisaCliente)) {
            if (!class_exists('fs_divisa_tools')) {
                require_once FS_FOLDER . '/plugins/catalogo_core/extras/fs_divisa_tools.php';
            }

            $divTools = new \fs_divisa_tools();
            $precioBase = (float) $divTools->euro_convert($precioBase, $coddivisaCliente);
        }

        return [
            'referencia' => $referencia,
            'precio' => $precioBase,
            'coddivisa' => $coddivisaCliente,
        ];
    }

    private static function precioListaPorDefecto(string $referencia): ?float
    {
        require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_lista_precio.php';
        require_once FS_FOLDER . '/plugins/catalogo_core/Services/CatalogoPriceResolver.php';
        $default = (new \FSFramework\model\catalogo_lista_precio())->get_default();
        if ($default === false) {
            return null;
        }

        return (new \FSFramework\Plugins\catalogo_core\Services\CatalogoPriceResolver())->effective($referencia, (string) $default->codlista);
    }

    /**
     * @param mixed $line
     *
     * @return array<string, mixed>
     */
    private function normalizeStockLine($line): array
    {
        $codalmacen = null;
        if (isset($line->codalmacen)) {
            $codalmacen = $line->codalmacen;
        } else if (isset($line->almacen) && isset($line->almacen->codalmacen)) {
            $codalmacen = $line->almacen->codalmacen;
        }

        $stock = null;
        if (isset($line->stock)) {
            $stock = $line->stock;
        } else if (isset($line->stockfis)) {
            $stock = $line->stockfis;
        } else if (isset($line->cantidad)) {
            $stock = $line->cantidad;
        }

        return [
            'codalmacen' => $codalmacen,
            'stock' => $stock,
            'raw' => $line,
        ];
    }
}

