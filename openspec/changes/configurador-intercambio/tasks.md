# Tasks: configurador-intercambio

TDD estricto: cada tarea empieza por su test en rojo.

## WU-1 — Equivalencias (CFG-27)

- [x] 1.1 Tabla `catalogo_opcional_grupo_equivalencias` (XML + modelo
      `catalogo_opcional_grupo_equivalencia`), alta en `Init::ensureCatalogTables`.
- [x] 1.2 `parsear()` / `formatear()` del texto `CAR=VAL; CAR2=VAL2` con
      validación; `set_para()` reemplaza las de una pertenencia; lectura en lote
      por grupos.
- [x] 1.3 Cascada: `catalogo_opcional_grupo_rel::remove`,
      `delete_all_from_opcional` y `delete_all_from_grupo` borran equivalencias.
- [x] 1.4 `ConfiguradorLoader`: una consulta fija; cada valor lleva
      `equivalencias`.
- [x] 1.5 `ConfiguradorEvaluador::precioYValores`: emite las equivalencias.

## WU-2 — Lector del paquete (CFG-28)

- [x] 2.1 `ConfiguradorPaqueteReader::desdeFilas(hoja => filas)` normaliza
      cabeceras y valores; `desdeFichero()` usa PhpSpreadsheet (solo datos).

## WU-3 — Planificador puro (CFG-29)

- [x] 3.1 `ConfiguradorPaqueteEstado`: estado actual con consultas fijas para
      los códigos del paquete.
- [x] 3.2 `ConfiguradorPaquetePlanner::planificar(paquete, estado)` →
      acciones + log (diferencias, rechazados, solo_en_fsframework).
- [x] 3.3 (añadida al probar con datos reales) No meter en un grupo un opcional
      suelto con artículos asignados: `opcional_suelto_en_articulos`.
      **Retirada** por el change `opcional-agrupado-y-suelto` (OPG-11).

## WU-4 — Aplicar y simular (CFG-30)

- [x] 4.1 `ConfiguradorPaqueteImporter`: simular = planificar; importar =
      planificar + aplicar con los modelos existentes; resumen y CSV del log.

## WU-5 — Exportar (CFG-31)

- [x] 5.1 `ConfiguradorPaqueteExporter`: filas del paquete desde la BD y libro
      Excel; ida y vuelta sin cambios.

## WU-6 — Página (CFG-32)

- [x] 6.1 `VentasConfiguradores`: exportar, simular, importar; vista con el
      resultado y descarga del log.

## WU-7 — Generador en configuradores-sap (fuera del plugin)

- [x] 7.1 Exportar un configurador de SAP al formato CFG-28 eligiendo
      características (por defecto `C_`, `E_`, `F_` sin `_DEF`).
- [x] 7.2 Modelos de SAP → hoja `Articulos`.

## WU-8 — Opcionales de cada artículo en el export (CFG-31, 2026-12-04)

Al probar con MP, el paquete de SAP salió con 72 grupos y 0 opcionales: SAP no
sabe qué opcional de FSFramework corresponde a cada valor. El generador necesita
saber qué opcionales tiene cada artículo, y ningún export lo daba.

- [x] 8.1 Test: el export trae la hoja `Opcionales de articulos`, solo de
      artículos del configurador; la ida y vuelta sigue sin cambios.
- [x] 8.2 `ConfiguradorPaqueteExporter::hojas()` la rellena con una consulta fija.
- [x] 8.3 configuradores-sap: «Completar paquete» lee el export y sugiere el
      valor SAP de cada opcional (lista de materiales y textos de valor).
- [x] 8.4 Prueba con MP (export real + SAP en vivo + `simular`): 6 grupos,
      7 opcionales añadidos (cerradura, ruedas, 4 kits con `C_COMB_BAND=S`,
      parrilla de trabajo), 2 para revisar (parrilla en 3 posiciones, cajones),
      2 sueltos (guías por cantidad, repuesto 501X08). Sin escrituras.

## Verificación (2026-12-03)

- [x] Suite del plugin y de `tarifario`, `phpstan:plugins`, 71 tests de
      `configuradores-sap`.
- [x] Prueba en ddev con el paquete real de `ABT` generado desde SAP y revisado
      a mano (3 grupos, 12 valores, 14 artículos): simular = importar; creó 4,
      añadió 13 y rechazó 16 (4 sin referencia, 7 opcionales sueltos en
      artículos, 5 modelos de SAP sin artículo). Reimportar: 17 sin cambios.
      Exportar e importar lo exportado: 17 sin cambios, 0 diferencias.
- [x] La plantilla Twig compila y escapa el log.
- Nota: `fs_db2::exec()` confirma cada sentencia, así que una transacción
  externa no deshace un import. Los datos de la prueba se borraron a mano y
  la base de datos quedó como estaba (0 configuradores, grupos y pertenencias).

## Pendiente (otro change)

- Flujos en el paquete (FLC-08 ya tiene el servicio): hoja `Bloqueos` para
  ocultar en cada artículo los opcionales de otros modelos (kits de MP).
- Editar equivalencias a mano en la página del grupo (hoy solo por paquete).
