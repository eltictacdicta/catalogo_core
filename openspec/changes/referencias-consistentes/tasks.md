# Tasks: referencias-consistentes

TDD estricto. Cambio de clave primaria: antes de tocar la base de ddev se hace
copia (`ddev snapshot`) y se ensaya allí.

## WU-0 — Auditoría (solo lectura)
- [x] 0.1 Servicio + comando de informe: artículos con «Ref SAP» distinta de la referencia, vacías o repetidas; referencias > 18; opcionales sin REF o con REF repetida; tablas con `referencia` sin clave foránea.
- [x] 0.2 Informe revisado (ddev): 3 opcionales sin REF → se les pone su código actual. Sin tarif_articulos en esta base. Referencia de artículos se queda en 18.

## WU-1 — Esquema y migración (REF-01, REF-06)
- [x] 1.1 `ddev snapshot` de la base (`antes-referencias-40`).
- [x] 1.2 Tests de la migración: `articulos.id` añadido, rellenado y único; idempotente.
- [x] 1.3 Migración (`Services/ReferenciasMigration.php`) + `articulos.xml` con `id`; modelo `articulo` lee `id` (nunca lo escribe).
- [x] 1.4 Ensayo en ddev.

## WU-2 — Renombrado seguro (REF-02)
- [x] 2.1 `ReferenciaCoberturaTest`: recorre el esquema y exige cobertura de cada columna `referencia`.
- [x] 2.2 `set_referencia()`: comprobación de unicidad y longitud, rechazo sin claves foráneas activas, actualización explicita de las tablas sin clave foránea; prueba contra MariaDB con grupos, configurador y precios.

## WU-3 — Ref SAP única (REF-03)
- [x] 3.1 Migrar `tarif_articulos.ref` según lo decidido en WU-0; dejar de editarla (tarifario: columna «Ref SAP» = referencia).
- [x] 3.2 Excel de tarifario: «Codigo (No editar)» → `id`; «Ref SAP» → `referencia`.
  (La columna se llama «Id (No editar)»: los ficheros antiguos llevan la referencia en «Codigo (No editar)».)
- [x] 3.3 Migración automática: `tarifario` `Init::upgrade()` → `RefSapMigracion::ejecutarUnaVez()` (fs_var `tarifario_ref_sap_migrada`; solo se marca sin fallos). Corre al instalar/actualizar tarifario 3.13.0.
- [ ] 3.4 Tras desplegar tarifario 3.13.0 en staging (copia de la base antes): revisar `tmp/<FS_TMP_NAME>ref_sap_migracion.txt` y resolver a mano los omitidos.

## WU-4 — Opcionales (REF-04)
- [x] 4.1 `catalogo_opcionales.referencia` (18, obligatoria, única) desde `ref_sap`; `codigo` no editable ni visible en las fichas y listados.
- [x] 4.2 Tests: corregir la referencia no rompe reglas; unicidad.

## WU-5 — Importaciones (REF-05)
- [x] 5.1 Excel de artículos, CSV y Excel de opcionales: columnas `id` + `referencia`, emparejado por id, renombrado seguro, rechazos con motivo.
  - [x] Excel de artículos (`ImportacionIdReferencia` + `process_excel_wizard_dispatch.php`; exportación con «Id (No editar)»).
  - [x] CSV de opcionales: formato `opcionales_import_v2` (`id_opcional` + `referencia_opcional`); v1 se rechaza; fuera la adopción por "(CÓDIGO)", que cambiaba el código.
  - [x] Excel de opcionales: la única exportación en uso (listado de opcionales) lleva «Id (No editar)» + «Ref SAP:» = referencia.
    `OpcionalExcelImportWizardService` y `OpcionalExcelExportService` (spec OVE-05/06) no los usa ninguna pantalla (solo sus tests): sin adaptar; candidatos a borrar.
    El importador Excel de `tarif_catalogo_view` es `tarifario/process_excel_wizard.php` (TarifaExcelRowImporter / OpcionalExcelRowImporter), ya adaptado.
- [x] 5.2 Exportaciones con `id` y `referencia`.

## WU-6 — Cierre
- [x] 6.1 Suites de catalogo_core, tarifario, tpvmod, clientes_facturacion y raíz; phpstan; verify-report.
- [x] 6.2 Ajustar el SDD de `export_import_opciones`: emparejar con WooCommerce por SKU = referencia y por `id` en las reimportaciones propias.

## WU-7 — Nombre genérico y referencia sin escapar (2026-12-03)
Decisión del usuario: la referencia no tiene por qué venir de SAP en todos los proyectos; se
llama **referencia** (código, formularios, JSON, cabeceras y textos), no `ref_sap`.
- [x] 7.1 Test + fix: `catalogo_opcional::test()` guardaba la referencia con `no_html()`
  («501X16-->8» → «501X16--&gt;8», y `&amp;gt;` en cada nuevo guardado; el escape contaba en
  el límite de 18). Ahora se guarda tal cual, como la del artículo, y lo que llega escapado se
  decodifica (`ReferenciasMigration::referenciaSinEscapar`, única regla).
- [x] 7.2 `ReferenciasMigration::desescaparReferenciasOpcionales()` (chequeos de arranque):
  decodifica las ya guardadas si caben en 18 y no chocan con otra. ddev: 6 corregidas.
- [x] 7.3 Fuera los alias mágicos `ref_sap`/`codigo2` de `tarif_opcional`; formularios
  (`name="referencia"`), export Excel de opcionales y del tarifario con cabecera «Referencia»,
  JSON del catálogo con clave `referencia` (la importación acepta aún `ref_sap`/`codigo2`),
  importador Excel acepta «Referencia» y las cabeceras antiguas «Ref SAP…», motivos de
  descarte `referencia_*`.
- Se mantienen a propósito: la columna histórica `tarif_opcional_ext.ref_sap` (origen de la
  migración REF-04), `RefSapMigracion` y su flag `tarifario_ref_sap_migrada` (renombrarlo
  repetiría la migración) y la columna «En SAP» de `tarif_articulos` (es un dato).
- Pendiente conocido: el buscador de opcionales compara con la consulta pasada por
  `no_html()`, así que una referencia con `& < > " '` no se encuentra escribiéndola tal cual.
