# Verify report: configurador-opcionales

Fecha: 2026-11-28 · Estado: **sin CRITICAL** · Pendiente: 1 smoke manual (TPV, ver abajo).

## Suites

| Suite | Resultado |
|---|---|
| catalogo_core (`-c plugins/catalogo_core/phpunit.xml`) | 1863 tests; 1 fallo corregido en `83dfb6c9` (comentario con «tarifario» en `ConfiguradorService`, guardia S3); los 2 warnings son previos |
| tarifario | 373 OK (2 skipped previos) |
| tpvmod | 197 OK |
| Raíz `--testsuite Plugins` | 3420 tests, solo el fallo S3 ya corregido (antes del cambio había 10 fallos conocidos) |
| `composer phpstan:plugins` | OK, sin errores (el gate cubre 18 ficheros; no incluye catalogo_core entero) |

## Cobertura por requisito

| Req | Evidencia |
|---|---|
| CFG-01 solo lectura, consultas fijas | `ConfiguradorLoaderTest` (1 vs 20 grupos/200 opcionales, sin escrituras, `select()` → false) |
| CFG-02/03/04/05/06/07/08 | `ConfiguradorEvaluadorTest` (21 tests: base, reglas, AND/OR, operadores, 5 errores, precio, pares, contrato) |
| CFG-09/10 | `ArticuloOpcionalAsignacionServiceTest` (9 tests) |
| CFG-11 | `VentasArticuloConfiguradorTabTest` + smoke en navegador |
| CFG-12 | `CatalogoOpcionalesCeldaTest`, `CatalogoOpcionalesCsvTest` (delegación) + suite tarifario |
| CFG-13 | `TpvmodConfiguradorTest` + smoke del endpoint |
| FLC-03 | `CatalogoFlujoModelTest::test_preseleccionar_only_targets_an_opcional`; `CatalogoFlujoCycleTest::test_preseleccionar_never_closes_a_cycle` |
| FLC-05 | el motor evalúa; auditoría grep: no hay evaluación de reglas fuera de `ConfiguradorEvaluador` |
| FLC-10 | `VentasFlujosControllerTest` + smoke en navegador |
| OPG-12/13 | `CatalogoCodigoExternoTest` (11 tests) + `CatalogLegacyTableMigrationTest` (columnas en instalaciones existentes) |

## Smoke en navegador (ddev, artículo 0021)

- Pestaña Configurador: carga sin errores; simulador «obligatorio sin elegir» → válido al elegir; precio base + línea + total.
- Copiar con referencia inexistente: la pestaña sigue visible tras la respuesta htmx.
- `ventas_flujos`: alta de regla desde el artículo (queda asignada), acción `preseleccionar Roble` → el simulador abre con Roble, válido, `Colores = Roble`.
- Endpoint TPV `opcionales_articulo=0021`: sin selección devuelve el error de obligatorio y `preseleccionado`; con `sel[1_1]=1`, válido.
- La regla de prueba se borró al terminar.

## Auditoría (grep)

- Lógica de asignación duplicada en `tarif_catalogo_view`: ninguna (los `new tarif_opcional()` restantes son de import/export).
- `|raw` en las vistas nuevas o modificadas: 0.
- Cada `<form method="post">` de `ventas_flujos` lleva `csrf_field()` (test).

## Fallos previos encontrados y corregidos

1. `catalogo_articulo_opcional.cantidad_max` (v1.24.0) no existía en instalaciones previas: la caché `fs_checked_tables` impedía adoptar la columna del XML. Afectaba también al máximo por producto de tarifario. → `CatalogLegacyTableMigration`.
2. La pestaña Opcionales de la ficha se ocultaba tras cualquier acción htmx (fragmento sin `active`). → `opcionales_pane_activo`.

## Desviaciones respecto al design

- CFG-09: el servicio solo tiene las operaciones compuestas; altas/bajas sueltas siguen siendo llamadas al modelo.
- CFG-10: `copiar` no es atómica (cada `exec` confirma su transacción) pero sí idempotente.
- FLC-10: formularios POST simples en vez de htmx.
- Mensajes del motor en español en el propio servicio, sin claves de traducción.

## Pendiente antes de archivar

- **Smoke manual del modal de opcionales del TPV** (añadir el artículo, abrir opcionales, elegir; comprobar «sugerido», deshabilitados y la validación al guardar). No se ha hecho para no crear documentos de venta en la BD.
- Datos de prueba reales: la BD de ddev solo tiene 1 artículo configurado.
