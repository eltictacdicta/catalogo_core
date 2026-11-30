# Verify report: referencias-consistentes

Fecha: 2026-11-30 · Estado: **sin CRITICAL** · Pendiente: 3.4 (revisar lo omitido por la migración automática tras desplegar tarifario 3.13.0 en staging) antes de archivar.

## Suites

| Suite | Resultado |
|---|---|
| catalogo_core (`-c plugins/catalogo_core/phpunit.xml`) | 1951 tests OK (2 warnings y 1 skipped previos) |
| tarifario (`-c plugins/tarifario/phpunit.xml`) | 382 OK (2 skipped previos) |
| tpvmod | 200 OK |
| clientes_facturacion | 32 OK (15 skipped previos) |
| export_import_opciones | 65 OK |
| Raíz `--testsuite Plugins` | 3585 tests OK (27 skipped) |
| `composer phpstan:plugins` | OK (el gate no analiza catalogo_core ni tarifario) |
| PHPStan ad hoc sobre los 30 ficheros PHP tocados | 193 avisos en esos ficheros; 9 en líneas cambiadas: 3 corregidos (tipo del rowHook, claves int del CSV, alias `ref_sap`), 6 siguen el patrón legado del entorno (`\articulo` sin namespace, `new static()`) |

## Cobertura por requisito

| Req | Evidencia |
|---|---|
| REF-01 `articulos.id` | `ReferenciasMigrationTest` (sentencias, idempotencia, PG); el modelo lo lee en las 7 lecturas, nunca lo escribe |
| REF-02 renombrado seguro | `ReferenciaRenombradoTest`, `ReferenciaRenombradoMariaDbTest` (MariaDB real: cascada + tablas manuales + rollback), `ReferenciaCoberturaTest` (toda columna `referencia` cubierta); base de ddev: 15 FK hacia `articulos`, todas `ON UPDATE CASCADE` |
| REF-03 Ref SAP = referencia | `TarifaExcelRowImporterMatchTest` (id → referencia → ref antigua; ambiguo y sin tabla), `RefSapMigracionTest` (plan: larga, repetida, ocupada, mayúsculas), `TarifOpcionalCsvServicesTest`, `ExcelImportWizardFieldCatalogTest` («Id (No editar)», nunca «Codigo (No editar)») |
| REF-04 identidad del opcional | `OpcionalReferenciaTest` (corregir la REF conserva el código; unicidad; 18; REF automática sin colisiones), `ReferenciasMigrationTest::referenciasIniciales`; migración aplicada en ddev (NOT NULL + UNIQUE) |
| REF-05 importaciones por id + referencia | `ImportacionIdReferenciaTest` (escenarios de la spec: id 7 ABC → ABC-1; referencia repetida rechaza las dos filas; ids por valor), `OpcionalCsvImportServiceTest` (v2: v1 rechazado, corrección de REF por id, sin id + REF existente rechazada, coherencia id/REF entre filas, alta sin precio deshecha) + prueba con el gateway real contra ddev |
| REF-06 migración sin inventar | REF de opcionales desde `ref_sap` o el código existente; la migración de Ref SAP solo renombra lo que cuadra y deja lo demás a mano |

## Revisión externa

CodeRabbit en cada commit antes de subir: 11 hallazgos, todos corregidos (restricción única reintentable, colisiones de REF automática, recuento de renombrados, ids «01»/«1», alta de CSV sin precio, escape del apóstrofo, caché de la celda, recuento de precios por artículo).

## Desviaciones respecto a la spec

- REF-05 en el Excel de tarifario («CATÁLOGO GENERAL», que viene de SAP sin id): una fila sin id se empareja por Ref SAP en vez de rechazarse.
- La columna del id se llama «Id (No editar)», no «Codigo (No editar)»: los ficheros antiguos llevan la referencia en esa columna y una numérica se tomaría por un id.
- `OpcionalExcelImportWizardService` / `OpcionalExcelExportService` (OVE-05/06) no se han adaptado: ninguna pantalla los usa (decisión del usuario).

## Pendiente antes de archivar

- 3.4: la migración de Ref SAP corre sola al actualizar tarifario a 3.13.0 (`Init::upgrade()`, una vez, marca en fs_var solo sin fallos). Tras desplegar en staging (copia de la base antes), revisar `tmp/<FS_TMP_NAME>ref_sap_migracion.txt` y resolver a mano lo omitido. `tools/migrar_ref_sap.php` sigue sirviendo para ver el plan antes.
- Asistentes Excel en el navegador sin probar (cubiertos por tests unitarios y de integración).
