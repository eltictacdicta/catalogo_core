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


---

# WU-11 — Configuradores reutilizables y rangos de cantidad (2026-11-28)

Estado: **sin CRITICAL**.

## Suites

| Suite | Resultado |
|---|---|
| catalogo_core | 1904 tests OK (2 warnings previos, `articulo.php:713`) |
| tarifario | 374 OK |
| tpvmod | 200 OK |
| Raíz `--testsuite Plugins` | 3465 tests OK, sin fallos |
| `composer phpstan:plugins` | OK |

## Cobertura

| Req | Evidencia |
|---|---|
| CFG-14 | `CatalogoConfiguradorModelTest` + prueba contra MariaDB (alta, rangos, duplicados, borrado sin restos) |
| CFG-15/16/20 | `CatalogoConfiguradorAsignacionTest`, `ArticuloOpcionalAsignacionServiceTest` |
| CFG-17, FLC-06 | `ConfiguradorLoaderTest`, `FlujoResolverTest` + prueba contra MariaDB |
| CFG-18 | `VentasConfiguradoresControllerTest` + navegador |
| CFG-19 | `VentasArticuloConfiguradorTabTest` + navegador |
| CFG-21 | `CatalogoConfiguradorCascadeTest` + prueba contra MariaDB |
| CFG-22 | `CatalogoOpcionalesCeldaTest` (tarifario) |
| CFG-23..26, OPG-14 | `ConfiguradorEvaluadorTest`, `ConfiguradorLoaderTest`, `CatalogoCodigoExternoTest`, `CatalogLegacyTableMigrationTest`, `TpvmodConfiguradorTest` + navegador |
| FLC-04/10 | `VentasFlujosControllerTest` |

## Pruebas en el navegador (ddev)

- Configurador creado, grupo añadido y asignación en bloque: «1 asignado(s), 1 referencia(s) no encontrada(s)».
- Ficha del 0021: selector, aviso «Del configurador» y simulador con los dos grupos.
- Simulador con rango 1–6 y código de cantidad: «Roble × 3», válido, pares `BALDA_TIPO = Roble` y `BALDA_CANT = 3`.
- TPV (sin guardar el documento): el modal muestra «1–6 uds.» y el campo de unidades; Roble × 3 crea una línea de 3; con el producto a 2, la línea pasa a 6.
- Datos de prueba borrados y GRP0002 restaurado.

## Fallos encontrados y corregidos durante WU-11

1. El cargador leía `o.*` después de `r.id_grupo`, y la columna congelada `catalogo_opcionales.id_grupo` pisaba la pertenencia: un opcional en varios grupos solo aparecía en su grupo antiguo (también afectaba al TPV desde WU-9).
2. `FlujoResolver` convertía con `(array)` un `select()` que devuelve false.
3. `ventas_opcional_grupo` daba error interno por un `use` olvidado (nuevo test `ControllerModelImportsTest`).
4. El enlace del modelo apuntaba a una página inexistente (`ventas_configurador`).

## Desviaciones respecto al design

- Una sola página `ventas_configuradores` (lista + `?id=`), como `ventas_flujos`.
- Las tablas hijas del configurador se aseguran al instanciar el modelo: `Init::ensureCatalogTables()` solo corre en `upgrade()`.

## Pendiente / riesgos

- **Caché del JS del TPV**: `tpvmod.js` se versiona con la fecha (`?v=28-11-2026`); un navegador que ya lo cargó hoy sigue con el antiguo hasta mañana. En un despliegue de otro día no afecta.
- No se ha guardado un documento real en el TPV con unidades > 1 (para no crear documentos en la BD).
