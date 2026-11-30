# Handoff — referencias consistentes + sincronización con WooCommerce

Fecha: 2026-11-29 (actualizado). Documento para retomar el trabajo en otra sesión o máquina.

## 1. Estado general

| Trabajo | Dónde | Estado |
|---|---|---|
| Configurador de opcionales (WU-1..11) | `catalogo_core`, `tarifario`, `tpvmod` | Hecho, subido y archivado (2026-11-30, `changes/archive/2026-11-30-configurador-opcionales`). |
| Referencias consistentes | `catalogo_core/openspec/changes/referencias-consistentes/` | WU-0..WU-6 hechos. La migración de Ref SAP es automática al actualizar tarifario a 3.13.0; falta revisar lo omitido tras desplegar en staging (3.4) y archivar. |
| Plugin `export_import_opciones` (panel-ab) | `plugins/export_import_opciones/` | Formato, planificador, aplicador y exportador sobre puertos (65 tests). Faltan WU-8 (adaptadores reales de catalogo_core), WU-6 (página) y 7.2. Repo privado `eltictacdicta/export_import_opciones`. |
| Plugin `artesanos-epo-sync` (WordPress) | `artesanos/wp-content/plugins/artesanos-epo-sync/` | Exportar, importar con simulación, copia y deshacer, CLI y página (80 tests). Falta 0.2 (SKU de SAP en WooCommerce). Repo privado `eltictacdicta/artesanos-epo-sync`. |

Copias de la base de ddev: `antes-referencias-40` (antes de WU-1) y `antes-referencia-opcionales` (antes de WU-4): `ddev snapshot restore <nombre>`.

## 2. Decisiones del usuario (no reabrir)

1. **SKU de WooCommerce = número de SAP = `referencia`** de artículos y opcionales.
2. Artículos: `referencia` sigue siendo **clave primaria**, obligatoria, única y
   **editable** (renombrado en cascada). Se añade **`articulos.id`** interno
   (automático, único, nunca editable): clave de las importaciones.
3. Opcionales: `codigo` pasa a **interno, no editable y oculto** (lo usan las
   reglas); **`referencia`** visible (hoy `tarif_opcional_ext.ref_sap`),
   obligatoria, única, editable, **varchar 18**.
4. Referencia **18 caracteres** (no 40: revertido por el usuario).
5. Líneas de documentos (presupuestos, pedidos, albaranes, facturas) conservan la
   referencia con la que se vendieron (sin FK).
6. Opcionales sin REF al migrar → su `codigo` actual como REF inicial
   (en ddev: Roble, Blanco, OPC0003).
7. Importaciones: `id` + `referencia` obligatorios y sin repetir en el fichero;
   emparejar por `id`; si cambia la referencia, renombrado seguro; conflictos
   rechazados con motivo.
8. Importación/exportación con la tienda: plugin aparte **`export_import_opciones`**
   (guiones bajos: el nombre va en el namespace PHP), `require = "catalogo_core"`,
   sin tocar catalogo_core. No se sustituye TM EPO: complemento en WordPress
   **`artesanos-epo-sync`** que lee/escribe `tm_meta`.
9. Configurador: un configurador por artículo; nada se asigna por familia (solo
   acción puntual en bloque); reglas configurador → artículo (gana el artículo);
   rangos con herencia artículo → configurador → base (vacío = hereda).

## 3. referencias-consistentes — lo hecho y lo que queda

### Hecho
- **WU-0** (commit `a8dd01c7`): `Services/ReferenciasAuditoria.php` +
  `tools/auditar_referencias.php` (solo lectura; `--json`). Resultado ddev: 326
  artículos OK; `tarif_articulos` no existe en esta base; 3 opcionales sin REF;
  FKs activas (15 tablas); sin FK: `articulosprov`, `catalogo_articulo_configurador`,
  `catalogo_articulo_opcional_grupo`, `tarif_articulo_precios` + 4 `lineas*cli`.
  Límite ya ajustado a 18.
- **WU-1** (hecho; suite de catalogo_core verde, 1931 tests):
  - `Services/ReferenciasMigration.php`: añade `articulos.id` (MySQL:
    `ADD id INT NOT NULL AUTO_INCREMENT, ADD UNIQUE KEY articulos_id_unique (id)`
    en una sola sentencia; PG: SERIAL + UNIQUE). Idempotente. Llamada desde
    `Init::migrateLegacyTables()` tras `CatalogLegacyTableMigration`.
  - `model/table/articulos.xml`: columna `id` serial + `UNIQUE (id)`.
  - `model/core/articulo.php`: propiedad `$id`, las 6 lecturas piden `,id`; el
    INSERT/UPDATE no lo toca.
  - `tests/Services/ReferenciasMigrationTest.php` (4 tests OK).
  - Verificado en ddev: 326 ids únicos 1..326; un artículo nuevo recibe id y lo
    conserva al renombrar.
- **WU-2** (hecho, 2026-11-28): `Services/ReferenciaRenombrado.php` (transacción:
  unicidad, 1..18, FKs `ON UPDATE CASCADE` activas, UPDATE manual de
  `TABLAS_MANUALES`, rollback si algo falla) y `articulo::set_referencia()` delega
  en él. Los demás plugins declaran sus tablas sin FK con
  `ReferenciaRenombrado::registrarTablaManual()` (tarifario lo hace en
  `Init::registerReferenciaTables()`: catalogo_core no puede nombrarlas, lo vigilan
  `CaracteristicaBoundariesTest` y `CatalogoCoreHookMarkersTest`). Tests:
  `ReferenciaRenombradoTest`, `ReferenciaCoberturaTest` (recorre los XML),
  `ReferenciaRenombradoMariaDbTest` (contra la MariaDB de ddev, limpia sus filas
  `ZZREF-*`; se omite sin BD) y `tarifario/tests/ReferenciaTablesRegistrationTest`.

### Queda
(WU-2 ya hecho, ver arriba.)
- **WU-3 — Ref SAP única (REF-03)** (hecho en código; falta 3.3, migrar staging):
  la Ref SAP es la `referencia`. `tarif_articulos.ref` ya no se edita ni se escribe
  (celda del listado de solo lectura con la referencia; la importación JSON lo ignora);
  solo se lee como respaldo para artículos sin migrar (importador Excel, CSV de
  opcionales, índice de modelos del importador de opcionales). Importador Excel del
  catálogo: empareja por «Id (No editar)» (`articulos.id`), si no por referencia, si no
  por la `ref` antigua, y renombra con el renombrado seguro cuando la referencia no es la
  Ref SAP (importar también migra). Altas: referencia = Ref SAP (máx. 18). Exportaciones
  Excel: «Id (No editar)» + «Ref SAP:» = referencia. **No** se usa «Codigo (No editar)»
  como id: los ficheros antiguos llevan ahí la referencia y una numérica renombraría otro
  artículo. Migración masiva: `tarifario/tools/migrar_ref_sap.php` (simula; `--apply`
  renombra; omite larga/repetida/ocupada). En ddev no hay `tarif_articulos`.
- **WU-4 — Opcionales (REF-04)** (hecho): `catalogo_opcionales.referencia`
  varchar(18), NOT NULL, UNIQUE, añadida y rellenada por
  `ReferenciasMigration::migrarOpcionalesIfNeeded()` (desde `ref_sap`; si falta, es
  demasiado larga o está repetida, el `codigo`; último recurso `OPC<id>`). Se llama
  en `Init::migrateOpcionalExtension()` tras `TarifOpcionalExtMigration`. El modelo
  exige la referencia (vacía → la del código, para las altas automáticas), la
  genera el `codigo` si llega vacío, y `tarif_opcional::$ref_sap`/`codigo2` son
  alias mágicos de `referencia`: `tarif_opcional_ext` ya no se lee ni se escribe
  (queda como origen de la migración y para `ReferenciasAuditoria`, que audita el
  estado anterior). Fichas y listado muestran REF; el código ya no se edita.
- **Precio del opcional por artículo** (hecho, 2026-11-29; decisión del usuario: la misma
  Ref ERP con distinto precio es UN opcional): tabla `catalogo_articulo_opcional_precios`
  (referencia, id_opcional, codlista, precio; FK en cascada a artículo, opcional y lista).
  Gana al precio de la lista en `ConfiguradorLoader` (configurador, simulador, TPV) y en
  `tarif_catalogo_view` (celda, vista previa; editar la celda cambia el precio propio si lo
  hay). Solo lo rellena `OpcionalExcelRowImporter`: identidad por REF sin espacios, la
  primera fila fija el precio de la tarifa y las demás con otro importe fijo lo guardan por
  artículo. Pendiente: las exportaciones por opcional (JSON del catálogo, CSV de opcionales)
  siguen dando el precio general; no hay pantalla para editarlo.
- **WU-5 — Importaciones (REF-05)**: Excel de artículos
  (`ArticuloExcelImportWizardService`), CSV opcionales (`OpcionalCsvFormat`
  columnas `sku_producto,codigo_opcional,...` → añadir `id` y `referencia`), Excel
  de opcionales, Excel de tarifario. Reglas: `id`+`referencia` obligatorios y sin
  repetir; por `id` actualiza y renombra; sin `id` crea si la referencia no existe;
  referencia ya usada por otro → rechazo. Exportaciones con ambas columnas.
- **WU-6 — Cierre**: suites catalogo_core, tarifario, tpvmod, clientes_facturacion
  y raíz `--testsuite Plugins`; `composer phpstan:plugins`; verify-report; archivar
  `configurador-opcionales` y este change; push (con OK del usuario).

## 4. Sincronización con WooCommerce (TM EPO)

### Datos de TM EPO (v7.6.2, comercial, no modificar)
- `tm_meta['tmfbuilder']` (array PHP serializado) en el producto y en formularios
  globales (post type `tm_global_cp`); `tm_meta_cpf['global_forms']` en el producto
  lista los globales; asignación global por `tm_meta_apply_mode`,
  `tm_meta_product_ids`, categorías.
- Formato por columnas: `element_type[]` (orden), `sections[]` (nº de elementos por
  sección), `<tipo>_<campo>[k]` (k = índice entre los de ese tipo), opciones en
  listas paralelas `multiple_<tipo>_options_title|value|price|price_type|enabled`.
  Ids: `<tipo>_uniqid`, `sections_uniqid`.
- Reglas: `<tipo>_logicrules` = `{"toggle":"show|hide","rules":[[{"section":<uniqid>,
  "element":<posición en la sección>,"operator":..., "value":<texto urlencoded>}]]}`
  (OR entre grupos externos, AND dentro). Mismos operadores que catalogo_core.
- Elemento `product`: `product_productids` (ids WC), `product_quantity_min/max`,
  `product_priced_individually`, `product_default_value`.
- Ejemplo: Berna suspendido (WP 14467) + global 14384 «Colores rústicos». Ningún
  producto tiene SKU todavía → hay que rellenarlos con la referencia.
- El CSV nativo de TM EPO sale con avisos PHP de `otter-blocks` antes de la
  cabecera: no usarlo.

### Formato de intercambio `opciones-intercambio` v1 (dueño: export_import_opciones)
Ver `plugins/export_import_opciones/openspec/changes/importar-exportar-tm-epo/specs/intercambio-opciones/spec.md`
(XIO-01..07). **Ajustes pendientes tras las decisiones de §2**:
- Productos: emparejar por **`sku` = `referencia`**; sin SKU → rechazo (se quita
  la tabla de emparejado a mano de XIO-04 y del design AD-2/AD-5).
- Opcionales: llevar su **`referencia`** (SKU/REF) además del código; un opcional
  que es producto (`producto`) apunta por SKU.
- Reimportaciones propias de panel-ab: por `id` (tabla de correspondencias
  `origen_id ↔ id local` sigue valiendo para objetos de TM EPO sin SKU: grupos,
  configuradores, reglas).

### Plan
1. Terminar `referencias-consistentes` (§3).
2. `export_import_opciones`: WU-0..7 de su `tasks.md` (formato → importador con
   simulación e idempotencia → exportador con ida y vuelta → página AdminOnly).
3. `artesanos-epo-sync`: exportar primero, importar después (ver su propuesta).
4. Change aparte en catalogo_core «opcional enlazado a artículo» (para los
   elementos `product`, ≈ componente de BOM en SAP). Mientras, se importan como
   opcional normal con aviso.
5. Fase 2: API en vez de ficheros.

## 5. Avisos técnicos aprendidos
- `fs_db2::select()` devuelve **false** sin filas: nunca `(array)`.
- `fs_checked_tables` impide que columnas nuevas de tablas existentes lleguen
  desde el XML: añadirlas con `CatalogLegacyTableMigration::addColumnIfMissing`.
- `Init::ensureCatalogTables()` solo corre en `upgrade()`.
- `SELECT r.x, o.*`: `o.*` puede pisar columnas homónimas; usar alias.
- `tpvmod.js` se versiona con la fecha: cambios del mismo día quedan en caché.
- Controladores namespaced: `use` para cada modelo instanciado
  (`ControllerModelImportsTest`).
- catalogo_core nunca debe mencionar «tarifario» (`CatalogoCoreHookMarkersTest`).
- Contexto local: `panel-ab/CLAUDE.local.md` y `.claude/settings.local.json`
  (acceso a los plugins de artesanos), ambos excluidos de git en
  `.git/info/exclude`.
