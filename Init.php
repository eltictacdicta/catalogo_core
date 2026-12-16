<?php
/**
 * Plugin initialization for catalogo_core.
 */
declare(strict_types=1);

namespace FSFramework\Plugins\catalogo_core;

use FSFramework\Event\FSEventDispatcher;
use FSFramework\Event\TwigInitEvent;
use FSFramework\Event\TwigLoaderEvent;
use FSFramework\Plugins\catalogo_core\Services\BootCheckGuard;
use FSFramework\Plugins\catalogo_core\Services\CatalogLegacyTableMigration;
use FSFramework\Plugins\catalogo_core\Services\CaracteristicaBackfillMigration;
use FSFramework\Plugins\catalogo_core\Services\GrupoMiembroOrdenMigration;
use FSFramework\Plugins\catalogo_core\Services\CaracteristicaColumnDropMigration;
use FSFramework\Plugins\catalogo_core\Services\CaracteristicaRegistry;
use FSFramework\Plugins\catalogo_core\Services\CatalogoOptions;
use FSFramework\Plugins\catalogo_core\Services\FamiliaEstructuraMigration;
use FSFramework\Plugins\catalogo_core\Services\IdiomaCodeMigration;
use FSFramework\Plugins\catalogo_core\Services\PriceUpdateTargetRegistry;
use FSFramework\Plugins\catalogo_core\Services\TarifOpcionalExtMigration;
use FSFramework\View\ViewHookRegistry;
use Twig\Loader\FilesystemLoader;

final class Init
{
    private const WIZARD_TMP_TTL = 86400;

    /**
     * Frozen opcional view hooks injected into catalogo_core's own
     * ventas_opcional page (OUM-10, AD-8). Mapping is 1:1 hook → template for
     * grep auditability.
     */
    private const OPCIONAL_HOOK_TEMPLATES = [
        'ventas_opcional_tabs_after' => '@catalogo_core/Hooks/ventas_opcional_tabs_after.html.twig',
        'ventas_opcional_tab_pane_after' => '@catalogo_core/Hooks/ventas_opcional_tab_pane_after.html.twig',
    ];

    /**
     * Guards the TwigInitEvent hook registration so repeated Twig builds
     * (env cache cleared) never duplicate the registered hooks.
     */
    private static bool $hooksRegistered = false;

    /**
     * Guards the TwigLoaderEvent/TwigInitEvent listener registration so
     * repeated boots never duplicate the listeners.
     */
    private static bool $viewExtensionsRegistered = false;

    /**
     * Guards the base price update target registration so repeated boots
     * never re-run it (the registry also ignores duplicates).
     */
    private static bool $priceTargetsRegistered = false;

    /** @var list<string> Modelos PSR-4 con install() que deben sembrarse al activar. */
    private const DEFAULT_SEED_MODELS = [
        'impuesto',
        'familia',
        'fabricante',
        'catalogo_idioma',
        'catalogo_lista_precio',
    ];

    public function init(): void
    {
        $this->registerPermissionListener();
        // Housekeeping on ~1% of the requests: the files live a day, so the
        // sweep does not need to glob tmp/ on every request.
        if (self::sweepLottery()) {
            $this->cleanupOrphanWizardFiles();
        }
        // Esquema, migraciones y backfill: idempotentes pero caros (~450
        // consultas). Se ejecutan una vez por versión/cambio de código y, como
        // red de seguridad, una vez por hora; no en cada petición.
        require_once __DIR__ . '/Services/BootCheckGuard.php';
        BootCheckGuard::run('catalogo_core', self::bootFingerprint(), static function (): void {
            self::runBootChecks();
        });
        self::migrateFamiliaEstructura();
        try {
            if (!self::$priceTargetsRegistered) {
                PriceUpdateTargetRegistry::registerDefaults();
                self::$priceTargetsRegistered = true;
            }
        } catch (\Throwable $e) {
            error_log('[catalogo_core] price update targets registration failed: ' . $e->getMessage());
        }
        try {
            self::registerViewExtensions();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] view extensions registration failed: ' . $e->getMessage());
        }
    }

    /**
     * Huella de los chequeos de arranque: versión del plugin y fecha del
     * código que los define. Cambiarla los vuelve a ejecutar.
     */
    public static function bootFingerprint(): string
    {
        return BootCheckGuard::fingerprint(__DIR__, [
            __DIR__ . '/Init.php',
            __DIR__ . '/Services/*Migration.php',
            __DIR__ . '/Services/CaracteristicaRegistry.php',
            __DIR__ . '/model/table/*.xml',
        ]);
    }

    /** Chequeos idempotentes de esquema y datos (los que antes corrían en cada petición). */
    private static function runBootChecks(): void
    {
        // Las tablas ya revisadas se recuerdan 90 minutos: sin olvidarlas, una
        // columna nueva del XML no se crearía al actualizar, y el código que ya
        // la lee fallaría hasta que caducara ese recuerdo.
        require_once FS_FOLDER . '/base/fs_model.php';
        \fs_model::forgetCheckedTables(array_map(
            static fn (string $xml): string => basename($xml, '.xml'),
            glob(__DIR__ . '/model/table/*.xml') ?: []
        ));
        self::migrateLegacyTables();
        self::migrateOpcionalExtension();
        self::ensureArticuloOpcionalGrupoTable();
        self::ensureOpcionalGrupoRelTable();
        self::ensureOpcionalGrupoIdiomaTable();
        try {
            // Posición de los miembros de grupo: numera los que no la tienen.
            require_once FS_FOLDER . '/plugins/catalogo_core/Services/GrupoMiembroOrdenMigration.php';
            $db = self::plugin_db();
            if ($db instanceof \fs_db2) {
                GrupoMiembroOrdenMigration::migrateIfNeeded($db);
            }
        } catch (\Throwable $e) {
            error_log('[catalogo_core] grupo miembro orden migration failed: ' . $e->getMessage());
        }
        try {
            self::ensureFamiliasTarifaTables();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] familias tarifa tables ensure failed: ' . $e->getMessage());
        }
        try {
            self::ensureOpcionalesTarifaTables();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] opcionales tarifa tables ensure failed: ' . $e->getMessage());
        }
        try {
            self::ensureArticuloTarifaTables();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] articulo tarifa tables ensure failed: ' . $e->getMessage());
        }
        try {
            self::ensureArticuloDetalleTables();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] articulo detalle tables ensure failed: ' . $e->getMessage());
        }
        try {
            self::ensureCaracteristicasTables();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] caracteristicas tables ensure failed: ' . $e->getMessage());
        }
        try {
            CaracteristicaRegistry::registerDefaults();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] caracteristicas defaults registration failed: ' . $e->getMessage());
        }
        try {
            require_once FS_FOLDER . '/plugins/catalogo_core/Services/CaracteristicaBackfillMigration.php';
            $db = self::plugin_db();
            if ($db instanceof \fs_db2) {
                CaracteristicaBackfillMigration::migrateIfNeeded($db);
            }
        } catch (\Throwable $e) {
            error_log('[catalogo_core] caracteristicas backfill failed: ' . $e->getMessage());
        }
    }

    /**
     * Multitarifa (D4): the first-party GroupPermissionListener is registered
     * UNCONDITIONALLY. The listener short-circuits on the role-groups master
     * setting (CatalogoOptions::groupsEnabled(), default off), so the feature
     * is provably inert when off — no conditional re-registration needed.
     */
    private function registerPermissionListener(): void
    {
        try {
            \FSFramework\Event\FSEventDispatcher::getInstance()->addListener(
                \FSFramework\Plugins\catalogo_core\Event\ArticlePermissionFilterEvent::NAME,
                new \FSFramework\Plugins\catalogo_core\Services\GroupPermissionListener()
            );
        } catch (\Throwable $e) {
            error_log('[catalogo_core] GroupPermissionListener registration failed: ' . $e->getMessage());
        }
    }

    /**
     * Siembra datos maestros del catálogo al activar el plugin.
     *
     * Los modelos legacy sin namespace (almacén, divisa, país…) los cubre
     * fs_model::seed_if_empty() en PluginSchemaSynchronizer. Los modelos
     * bajo FSFramework\model\* no pasan por ese refresco y se siembran aquí.
     */
    public static function upgrade(): void
    {
        try {
            self::migrateLegacyTables();
            self::migrateOpcionalExtension();
            self::ensureCatalogTables();
            self::ensureFamiliasTarifaTables();
            self::ensureOpcionalesTarifaTables();
            self::ensureArticuloTarifaTables();
            self::ensureArticuloDetalleTables();
            self::ensureCaracteristicasTables();
            CaracteristicaRegistry::registerDefaults();
            try {
                require_once FS_FOLDER . '/plugins/catalogo_core/Services/CaracteristicaBackfillMigration.php';
                $db = self::plugin_db();
                if ($db instanceof \fs_db2) {
                    CaracteristicaBackfillMigration::migrateIfNeeded($db);
                }
            } catch (\Throwable $e) {
                error_log('[catalogo_core] caracteristicas backfill failed: ' . $e->getMessage());
            }
            self::migrateFamiliaEstructura();
            try {
                // CAR-15 clause 1 (D12 opcional flags): parity-gated, no soak,
                // idempotent, refuses under the explicit legacy opt-out. It runs
                // only here — the version-change path — never in init().
                require_once FS_FOLDER . '/plugins/catalogo_core/Services/CaracteristicaColumnDropMigration.php';
                $db = self::plugin_db();
                if ($db instanceof \fs_db2) {
                    CaracteristicaColumnDropMigration::migrateIfNeeded($db);
                }
            } catch (\Throwable $e) {
                error_log('[catalogo_core] caracteristica column drop (clause 1) failed: ' . $e->getMessage());
            }
            foreach (self::DEFAULT_SEED_MODELS as $modelName) {
                self::seedNamespacedModel($modelName);
            }
        } catch (\Throwable $e) {
            error_log('[catalogo_core] Default seed failed: ' . $e->getMessage());
        }
        try {
            self::retireVentasFamiliasPage();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] ventas_familias page retirement failed: ' . $e->getMessage());
        }
        try {
            self::retireTarifOpcionalesPage();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] tarif_opcionales page retirement failed: ' . $e->getMessage());
        }
        try {
            self::retireTarifOpcionalPreciosPage();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] tarif_opcional_precios page retirement failed: ' . $e->getMessage());
        }
        try {
            self::retireTarifArticuloEditPage();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] tarif_articulo_edit page retirement failed: ' . $e->getMessage());
        }
        try {
            self::retireTarifArticuloPreciosPage();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] tarif_articulo_precios page retirement failed: ' . $e->getMessage());
        }
        try {
            self::retireTarifArticulosPage();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] tarif_articulos page retirement failed: ' . $e->getMessage());
        }
        try {
            self::registerViewExtensions();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] view extensions registration failed: ' . $e->getMessage());
        }
    }

    /**
     * TwigLoaderEvent self-registers the @catalogo_core namespace over this
     * plugin's View dir so the injected tabs are self-contained and testable
     * without $GLOBALS['plugins']; TwigInitEvent registers the opcional hook
     * pair (it needs the registry during the Twig build). Idempotent behind the
     * static guard.
     */
    private static function registerViewExtensions(): void
    {
        if (self::$viewExtensionsRegistered) {
            return;
        }
        self::$viewExtensionsRegistered = true;

        $dispatcher = FSEventDispatcher::getInstance();

        $dispatcher->addListener(TwigLoaderEvent::NAME, static function (TwigLoaderEvent $event): void {
            $loader = $event->getLoader();
            if ($loader instanceof FilesystemLoader) {
                $loader->addPath(__DIR__ . '/View', 'catalogo_core');
            }
        });

        $dispatcher->addListener(TwigInitEvent::NAME, static function (TwigInitEvent $event): void {
            self::registerHooks();
        });
    }

    /**
     * Registers the frozen opcional view hooks, guarded by the static flag so
     * repeated Twig builds never duplicate them (AD-5). The article pair is no
     * longer registered: the Tarifas surface lives in the host's unified
     * `#datos` pane (D4) and the two frozen article markers stay inert.
     */
    private static function registerHooks(): void
    {
        if (self::$hooksRegistered) {
            return;
        }

        foreach (self::OPCIONAL_HOOK_TEMPLATES as $hook => $template) {
            ViewHookRegistry::register($hook, $template);
        }

        self::$hooksRegistered = true;
    }

    /**
     * Asegura las cuatro tablas del paquete familias-tarifa absorbido desde
     * tarifario cuando el plugin tarifario NO está activo (instalación
     * standalone). Idempotente: require_once + fs_model solo crea la tabla
     * si falta. Orden FK-seguro, espejo de tarifario_init.php.
     */
    public static function ensureFamiliasTarifaTables(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';
        foreach ([                       // FK-safe order, mirrors tarifario_init.php:57-59, :93-95, :103-105, :118-120
            'tarif_tarifa',              // tarif_tarifas — no plugin FK deps
            'tarif_familia_ext',         // extends core familias
            'tarif_tarifa_etiqueta_familia',
            'tarif_tarifa_familia',      // FK → tarif_tarifas; install() also re-creates tarif_tarifas (model:128, defense in depth)
        ] as $modelName) {
            $file = FS_FOLDER . '/plugins/catalogo_core/model/' . $modelName . '.php';
            if (is_file($file)) {
                require_once $file;
            }
            $fqcn = 'FSFramework\\model\\' . $modelName;
            if (class_exists($fqcn, false) && is_subclass_of($fqcn, \fs_model::class)) {
                new $fqcn();
            }
        }
    }

    /**
     * Asegura las cinco tablas tarif_* opcionales absorbidas desde tarifario
     * cuando el plugin tarifario NO está activo (instalación standalone).
     * Idempotente: require_once + fs_model solo crea la tabla si falta.
     * Orden FK-seguro, espejo del antiguo tarifario_init.php.
     */
    public static function ensureOpcionalesTarifaTables(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';

        // Destinos FK canónicos + clases que consumen los install() movidos.
        // catalogo_lista_precio MUST go first: catalogo_opcional::install()
        // instantiates it, so its class/table must already exist.
        self::touchNamespacedModel('catalogo_lista_precio');
        self::touchNamespacedModel('catalogo_opcional');
        self::touchNamespacedModel('catalogo_articulo_opcional');
        self::touchNamespacedModel('catalogo_articulo_opcional_precio');

        // tarif_tarifas debe existir antes de las tablas con FK.
        self::ensureFamiliasTarifaTables();

        // tarif_opcional (subclase de catalogo_opcional) lo consumen los install()
        // de las tablas movidas; se precarga desde el árbol de catalogo_core.
        $opcionalFile = FS_FOLDER . '/plugins/catalogo_core/model/tarif_opcional.php';
        if (is_file($opcionalFile)) {
            require_once $opcionalFile;
        }

        foreach ([                       // FK-safe order (spec: Standalone FK-safe table bootstrap)
            'tarif_opcional_ext',        // FK → catalogo_opcionales
            'tarif_opcional_precio_historial',
            'tarif_tarifa_articulo_opcional',  // FK → tarif_tarifas, articulos, catalogo_opcionales
        ] as $modelName) {
            $file = FS_FOLDER . '/plugins/catalogo_core/model/' . $modelName . '.php';
            if (is_file($file)) {
                require_once $file;
            }
            $fqcn = 'FSFramework\\model\\' . $modelName;
            if (class_exists($fqcn, false) && is_subclass_of($fqcn, \fs_model::class)) {
                new $fqcn();
            }
        }

        // Per-(tarifa, opcional) master: FK → tarif_tarifas + catalogo_opcionales,
        // both ensured above. Dedicated step after the moved-table loop (design
        // AD6) so the pinned 5-table FK_SAFE_SEQUENCE literal stays frozen.
        // fs_model ensures the table only when missing, so re-running is a no-op.
        $masterFile = FS_FOLDER . '/plugins/catalogo_core/model/tarif_tarifa_opcional.php';
        if (is_file($masterFile)) {
            require_once $masterFile;
        }
        $masterFqcn = 'FSFramework\\model\\tarif_tarifa_opcional';
        if (class_exists($masterFqcn, false) && is_subclass_of($masterFqcn, \fs_model::class)) {
            new $masterFqcn();
        }
    }

    /**
     * Asegura la tabla tarif_articulo_precios (precio/estado por tarifa de un
     * artículo) absorbida desde tarifario cuando el plugin tarifario NO está
     * activo (instalación standalone). Idempotente: require_once + fs_model
     * solo crea la tabla si falta. tarif_tarifas se asegura primero porque
     * tarif_articulo_precio::install() la consume (AD-8).
     */
    public static function ensureArticuloTarifaTables(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';

        // tarif_tarifas debe existir antes de la tabla de precios (install()).
        self::ensureFamiliasTarifaTables();

        $file = FS_FOLDER . '/plugins/catalogo_core/model/tarif_articulo_precio.php';
        if (is_file($file)) {
            require_once $file;
        }

        $fqcn = 'FSFramework\\model\\tarif_articulo_precio';
        if (class_exists($fqcn, false) && is_subclass_of($fqcn, \fs_model::class)) {
            new $fqcn();
        }
    }

    /**
     * Asegura las tres tablas del detalle canónico de artículo absorbidas
     * desde tarifario por WU-2 (tarif_tarifa_articulo, su etiqueta y las
     * imágenes) cuando el plugin tarifario NO está activo (instalación
     * standalone). Idempotente: require_once + fs_model solo crea la tabla si
     * falta. Orden FK-seguro: tarif_tarifas primero, luego
     * tarif_tarifa_articulo → tarif_tarifa_articulo_etiqueta →
     * tarif_articulo_imagen (AD-W2-8). No modifica el cuerpo congelado de
     * ensureArticuloTarifaTables() (WU-1).
     */
    public static function ensureArticuloDetalleTables(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';

        // tarif_tarifas debe existir antes de las tablas con FK (install()).
        self::ensureFamiliasTarifaTables();

        $models = [
            FS_FOLDER . '/plugins/catalogo_core/model/tarif_tarifa_articulo.php',
            FS_FOLDER . '/plugins/catalogo_core/model/tarif_tarifa_articulo_etiqueta.php',
            FS_FOLDER . '/plugins/catalogo_core/model/tarif_articulo_imagen.php',
        ];

        foreach ($models as $file) {
            if (is_file($file)) {
                require_once $file;
            }

            $fqcn = 'FSFramework\\model\\' . basename($file, '.php');
            if (class_exists($fqcn, false) && is_subclass_of($fqcn, \fs_model::class)) {
                new $fqcn();
            }
        }
    }

    /**
     * Asegura las cinco tablas de características de producto (CAR-05)
     * cuando el plugin tarifario NO está activo o en una instalación fría.
     *
     * Idempotente: `fs_model` solo crea la tabla cuando falta. Orden FK-seguro
     * (design §9.1): definiciones → catálogo de valores → destinos FK
     * (articulos, familias, tarif_tarifas) → las tres tablas de ámbito.
     * No usa `seed_if_empty`: los defaults los registra `CaracteristicaRegistry`.
     */
    public static function ensureCaracteristicasTables(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';

        self::touchNamespacedModel('catalogo_caracteristica');
        self::touchNamespacedModel('catalogo_caracteristica_valor');
        self::touchNamespacedModel('articulo');
        self::touchNamespacedModel('familia');

        // tarif_tarifas debe existir antes de las tablas de ámbito con FK.
        self::ensureFamiliasTarifaTables();

        self::touchNamespacedModel('catalogo_caracteristica_global');
        self::touchNamespacedModel('catalogo_caracteristica_familia');
        self::touchNamespacedModel('catalogo_caracteristica_articulo');
    }

    /**
     * Retira la página plana ventas_familias (Amendment 1). Necesario porque
     * fs_user::get_menu() no filtra páginas muertas — una fila huérfana
     * renderizaría un item de menú roto. Idempotente: fs_page::get() devuelve
     * FALSE si la fila no existe; delete() ejecuta el DELETE y limpia la
     * caché m_fs_page_all.
     */
    private static function retireVentasFamiliasPage(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';
        if (!class_exists('fs_page', false)) {
            require_once FS_FOLDER . '/model/fs_page.php';
        }

        $page = new \fs_page();
        $existing = $page->get('ventas_familias');
        if ($existing !== false) {
            $existing->delete();
        }
    }

    /**
     * Retira la página plana tarif_opcionales, eliminada por la unificación
     * de opcionales en ventas_opcionales (OUM-09, AD-9). Sin alias de
     * redirección: fs_user::get_menu() no filtra páginas muertas, así que una
     * fila huérfana renderizaría un item de menú roto. Idempotente:
     * fs_page::get() devuelve FALSE si la fila no existe; delete() ejecuta el
     * DELETE y limpia la caché m_fs_page_all.
     */
    private static function retireTarifOpcionalesPage(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';
        if (!class_exists('fs_page', false)) {
            require_once FS_FOLDER . '/model/fs_page.php';
        }

        $page = new \fs_page();
        $existing = $page->get('tarif_opcionales');
        if ($existing !== false) {
            $existing->delete();
        }
    }

    /**
     * Retira la página tarif_opcional_precios, absorbida por
     * tarif_opcional_edit y eliminada sin alias (OUM-11, AD-11). Sin alias de
     * redirección: fs_user::get_menu() no filtra páginas muertas, así que una
     * fila huérfana renderizaría un item de menú roto. Idempotente:
     * fs_page::get() devuelve FALSE si la fila no existe; delete() ejecuta el
     * DELETE y limpia la caché m_fs_page_all.
     */
    private static function retireTarifOpcionalPreciosPage(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';
        if (!class_exists('fs_page', false)) {
            require_once FS_FOLDER . '/model/fs_page.php';
        }

        $page = new \fs_page();
        $existing = $page->get('tarif_opcional_precios');
        if ($existing !== false) {
            $existing->delete();
        }
    }

    /**
     * Retira la página tarif_articulo_edit, absorbida por el detalle canónico
     * ventas_articulo y eliminada sin alias (ART-06, AD-W2-5/W2-6). Sin alias
     * de redirección: fs_user::get_menu() no filtra páginas muertas, así que
     * una fila huérfana renderizaría un item de menú roto. Idempotente:
     * fs_page::get() devuelve FALSE si la fila no existe; delete() ejecuta el
     * DELETE y limpia la caché m_fs_page_all.
     */
    private static function retireTarifArticuloEditPage(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';
        if (!class_exists('fs_page', false)) {
            require_once FS_FOLDER . '/model/fs_page.php';
        }

        $page = new \fs_page();
        $existing = $page->get('tarif_articulo_edit');
        if ($existing !== false) {
            $existing->delete();
        }
    }

    /**
     * Retira la página tarif_articulo_precios, absorbida por el detalle
     * canónico ventas_articulo y eliminada sin alias (ART-06, AD-W2-5/W2-6).
     * Sin alias de redirección: fs_user::get_menu() no filtra páginas muertas,
     * así que una fila huérfana renderizaría un item de menú roto. Idempotente:
     * fs_page::get() devuelve FALSE si la fila no existe; delete() ejecuta el
     * DELETE y limpia la caché m_fs_page_all.
     */
    private static function retireTarifArticuloPreciosPage(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';
        if (!class_exists('fs_page', false)) {
            require_once FS_FOLDER . '/model/fs_page.php';
        }

        $page = new \fs_page();
        $existing = $page->get('tarif_articulo_precios');
        if ($existing !== false) {
            $existing->delete();
        }
    }

    /**
     * Retira la página tarif_articulos, absorbida por el listado canónico
     * ventas_articulos y eliminada sin alias (ALC-06, AD-W3-7). Sin alias de
     * redirección: fs_user::get_menu() no filtra páginas muertas, así que una
     * fila huérfana renderizaría un item de menú roto. Idempotente:
     * fs_page::get() devuelve FALSE si la fila no existe; delete() ejecuta el
     * DELETE y limpia la caché m_fs_page_all.
     */
    private static function retireTarifArticulosPage(): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';
        if (!class_exists('fs_page', false)) {
            require_once FS_FOLDER . '/model/fs_page.php';
        }

        $page = new \fs_page();
        $existing = $page->get('tarif_articulos');
        if ($existing !== false) {
            $existing->delete();
        }
    }

    private static function migrateLegacyTables(): void
    {
        try {
            $db = self::plugin_db();
            if ($db instanceof \fs_db2) {
                CatalogLegacyTableMigration::migrateIfNeeded($db);
                require_once FS_FOLDER . '/plugins/catalogo_core/Services/ReferenciasMigration.php';
                \FSFramework\Plugins\catalogo_core\Services\ReferenciasMigration::migrateIfNeeded($db);
            }
            if ($db instanceof \fs_db2) {
                // After the legacy rename, so codes copied from tarif_idiomas are covered too.
                require_once FS_FOLDER . '/plugins/catalogo_core/model/core/catalogo_idioma.php';
                require_once FS_FOLDER . '/plugins/catalogo_core/Services/IdiomaCodeMigration.php';
                IdiomaCodeMigration::migrateIfNeeded($db);
                require_once FS_FOLDER . '/plugins/catalogo_core/Services/DescripcionLargaMigration.php';
                \FSFramework\Plugins\catalogo_core\Services\DescripcionLargaMigration::migrateIfNeeded($db);
            }
        } catch (\Throwable $e) {
            error_log('[catalogo_core] Legacy table migration failed: ' . $e->getMessage());
        }
    }

    /**
     * Familias-jerarquia (D3 lifecycle hook): copies the legacy per-tariff
     * family structure into the canonical per-price-list tables.
     *
     * Guarded by `CatalogoOptions::familyStructureEnabled()` (default off):
     * enabling the capability is the operator's explicit go-live moment, so
     * before it the migration executes zero statements and copies zero rows.
     * Idempotent and non-destructive, so it is safe to run on every boot.
     */
    private static function migrateFamiliaEstructura(): void
    {
        try {
            if (!(new CatalogoOptions())->familyStructureEnabled()) {
                return;
            }

            $db = self::plugin_db();
            if (!$db instanceof \fs_db2) {
                return;
            }

            require_once FS_FOLDER . '/plugins/catalogo_core/Services/FamiliaEstructuraMigration.php';
            FamiliaEstructuraMigration::migrateIfNeeded($db);
        } catch (\Throwable $e) {
            error_log('[catalogo_core] familia-estructura migration failed: ' . $e->getMessage());
        }
    }

    /**
     * DB seam for the boot migrations. Returns null when the DB class cannot
     * be loaded or constructed so a cold/failed boot never fatals.
     *
     * It opens a REAL `\fs_db2` instead of resolving the container's `db`
     * service: that service is registered lazy, its Symfony proxy constructor
     * never runs, and the ghost it returns is unusable unless another `fs_db2`
     * already ran in the process. Relying on the container would therefore
     * couple the boot migrations to the entry point's boot order — in
     * `api.php` the plugin boot runs before the entry point builds its own
     * `fs_db2`, so the migrations would silently skip.
     */
    /**
     * Comprobaciones de datos para «Revisar y corregir» de system_updater (sin cambios).
     *
     * @return list<string>
     */
    public static function revisar(): array
    {
        require_once __DIR__ . '/Services/IntegridadRevision.php';
        $db = self::plugin_db();

        return $db instanceof \fs_db2 ? Services\IntegridadRevision::avisos($db) : ['No hay conexión con la base de datos.'];
    }

    private static function plugin_db(): ?\fs_db2
    {
        try {
            self::require_db_class();

            return new \fs_db2();
        } catch (\Throwable $e) {
            error_log('[catalogo_core] DB unavailable for a boot migration: ' . $e->getMessage());

            return null;
        }
    }

    /**
     * Defensive load of the canonical DB classes, mirroring the guarded
     * `require_once` already used for `fs_page` in this file. `fs_db2.php`
     * requires its engines through FS_FOLDER-relative paths, and the engine
     * constructor instantiates `fs_core_log` — the same pair every entry point
     * (`index.php`, `api.php`, `cron.php`) loads before booting the Kernel.
     * `require_once` keeps the load idempotent.
     */
    private static function require_db_class(): void
    {
        if (class_exists('\fs_db2', false)) {
            return;
        }

        require_once FS_FOLDER . '/base/fs_core_log.php';
        require_once FS_FOLDER . '/base/fs_db2.php';
    }

    /**
     * Migra ref_sap hacia tarif_opcional_ext. Absorbido desde
     * tarifario/Init.php::migrateOpcionalExtension() junto con el modelo.
     *
     * `en_catalogo`/`en_tarifa` are no longer copied: the opcional-owned
     * visibility flags were removed by D12 (`caracteristicas-producto` CAR-12 /
     * CAR-15 clause 1) and are derived from the parent product.
     */
    private static function migrateOpcionalExtension(): void
    {
        try {
            $db = self::plugin_db();
            if ($db instanceof \fs_db2) {
                TarifOpcionalExtMigration::migrateIfNeeded($db);
                // Después de la copia a tarif_opcional_ext: de ahí sale la referencia inicial.
                require_once FS_FOLDER . '/plugins/catalogo_core/Services/ReferenciasMigration.php';
                \FSFramework\Plugins\catalogo_core\Services\ReferenciasMigration::migrarOpcionalesIfNeeded($db);
                \FSFramework\Plugins\catalogo_core\Services\ReferenciasMigration::quitarReferenciasDeRelleno($db);
                // Las referencias guardadas escapadas («&gt;») vuelven a su texto real.
                \FSFramework\Plugins\catalogo_core\Services\ReferenciasMigration::desescaparReferenciasOpcionales($db);
                \FSFramework\Plugins\catalogo_core\Services\ReferenciasMigration::limpiarReferenciasConMinusculas($db);
            }
        } catch (\Throwable $e) {
            error_log('[catalogo_core] Opcional extension migration failed: ' . $e->getMessage());
        }
    }

    private static function ensureArticuloOpcionalGrupoTable(): void
    {
        try {
            self::touchNamespacedModel('catalogo_articulo_opcional_grupo');
        } catch (\Throwable $e) {
            error_log('[catalogo_core] articulo_opcional_grupo table ensure failed: ' . $e->getMessage());
        }
    }

    /**
     * Ensures the M:N opcional↔group membership bridge exists at boot, so any
     * consumer that depends on catalogo_core (e.g. tarifario) never boots
     * without it (OPG-03, AD-15). Idempotent: fs_model only creates the table
     * when it is missing.
     */
    private static function ensureOpcionalGrupoRelTable(): void
    {
        try {
            self::touchNamespacedModel('catalogo_opcional_grupo_rel');
        } catch (\Throwable $e) {
            error_log('[catalogo_core] opcional_grupo_rel table ensure failed: ' . $e->getMessage());
        }
    }

    /**
     * Ensures the per-language group name table exists at boot (its FK targets
     * `catalogo_opcional_grupos`, created by the helpers above). Idempotent:
     * fs_model only creates the table when it is missing.
     */
    private static function ensureOpcionalGrupoIdiomaTable(): void
    {
        try {
            self::touchNamespacedModel('catalogo_opcional_grupo');
            self::touchNamespacedModel('catalogo_opcional_grupo_idioma');
        } catch (\Throwable $e) {
            error_log('[catalogo_core] opcional_grupo_idioma table ensure failed: ' . $e->getMessage());
        }
    }

    private static function ensureCatalogTables(): void
    {
        foreach ([
            'catalogo_idioma',
            'articulo_descripcion',
            'familia_descripcion',
            'catalogo_lista_precio',
            // Multitarifa (D5): FK definition tables before their dependents.
            'catalogo_articulo_precio',
            // Familias-jerarquia (D4): structure tables depend on
            // catalogo_listas_precio (installed above) and familias.
            'catalogo_familia_estructura',
            'catalogo_articulo_familia_estructura',
            'catalogo_grupo',
            'catalogo_grupo_roles',
            'catalogo_grupo_usuarios',
            'catalogo_grupo_tarifas',
            'catalogo_grupo_articulos',
            'catalogo_opcional',
            'catalogo_opcional_idioma',
            'catalogo_articulo_opcional',
            'catalogo_opcional_precio',
            'catalogo_opcional_grupo',
            'catalogo_opcional_grupo_idioma',
            'catalogo_articulo_opcional_grupo',
            'catalogo_opcional_grupo_rel',
            'catalogo_opcional_grupo_equivalencia',
            'catalogo_opcional_componente',
            'catalogo_flujo',
            'catalogo_flujo_condicion',
            'catalogo_flujo_accion',
            'catalogo_flujo_articulo',
            'catalogo_flujo_familia',
            'catalogo_configurador',
            'catalogo_configurador_grupo',
            'catalogo_configurador_opcional',
            'catalogo_configurador_flujo',
            'catalogo_articulo_configurador',
        ] as $modelName) {
            self::touchNamespacedModel($modelName);
        }
    }

    private static function touchNamespacedModel(string $modelName): void
    {
        require_once FS_FOLDER . '/base/fs_model.php';

        $fqcn = 'FSFramework\\model\\' . $modelName;

        if (!class_exists($fqcn, false)) {
            $file = FS_FOLDER . '/plugins/catalogo_core/model/core/' . $modelName . '.php';
            if (!is_file($file)) {
                return;
            }

            require_once $file;
        }

        if (class_exists($fqcn, false) && is_subclass_of($fqcn, \fs_model::class)) {
            new $fqcn();
        }
    }

    private static function seedNamespacedModel(string $modelName): void
    {
        $fqcn = 'FSFramework\\model\\' . $modelName;

        if (!class_exists($fqcn, false)) {
            $file = FS_FOLDER . '/plugins/catalogo_core/model/core/' . $modelName . '.php';
            if (!is_file($file)) {
                return;
            }

            require_once $file;
        }

        if (!class_exists($fqcn, false) || !is_subclass_of($fqcn, \fs_model::class)) {
            return;
        }

        $model = new $fqcn();
        $model->seed_if_empty();
    }

    /** Whether this request also sweeps temporary files (core lottery when available). */
    public static function sweepLottery(): bool
    {
        return class_exists(\FSFramework\Core\Boot\BootStamp::class)
            ? \FSFramework\Core\Boot\BootStamp::lottery(1, 100)
            : random_int(1, 100) === 1;
    }

    private function cleanupOrphanWizardFiles(): void
    {
        $tmpDir = rtrim(FS_FOLDER, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'tmp';
        if (!is_dir($tmpDir)) {
            return;
        }

        $now = time();
        foreach (glob($tmpDir . '/catalogo_excel_wizard_*.xlsx') ?: [] as $path) {
            if (is_file($path) && ($now - filemtime($path)) > self::WIZARD_TMP_TTL) {
                @unlink($path);
            }
        }
    }
}
