# Tasks: opcional-componentes

TDD estricto: cada tarea empieza por su test en rojo.

- [x] 1.1 Tabla `catalogo_opcional_componentes` (XML) y modelo
      `catalogo_opcional_componente`, alta en `Init::ensureCatalogTables`.
- [x] 1.2 `validar()`, `clave()`, `set_para()`, `de_opcional()`,
      `opcionales_con_clave()` (OCO-01).
- [x] 1.3 Cascada: `catalogo_opcional::delete()` y `DEPENDENT_TABLES` (OCO-02).
- [x] 1.4 Verificación: suite del plugin y `phpstan:plugins`.
- [x] 1.5 (tras la primera reimportación real, 2026-12-04) La ficha del artículo
      muestra la composición bajo el nombre (OCO-03): el import guardó 18 lotes
      y 2 alternativas, pero no se veían en ninguna pantalla.

## Fase 1 — lotes como grupos (2026-12-04)

- [x] 2.1 Motor y cargador: composición en cada nodo y piezas en la línea del lote (OCO-04).
- [x] 2.2 `OpcionalComposicionService`: editar, desglosar, convertir (OCO-05..07).
- [x] 2.3 Ficha del artículo: acciones en la tabla de sueltos; simulador muestra las piezas.
- [ ] 2.4 Prueba del usuario en la aplicación.

## Fase 2 — la tarifa crea grupos y piezas (2026-12-04)

- [x] 3.1 `asegurar_piezas()` y conversión de alternativas desde `OpcionalExcelRowImporter` (OCO-08).
- [x] 3.2 Reimportar respeta el «obligatorio» del grupo ya asignado.
- [x] 3.3 «Eliminar todos» (tarifario) borra los grupos `ALT%` y sus asignaciones.
- [x] 3.4 Resumen del asistente: piezas creadas y alternativas convertidas.

## Fase 3 — precios de SAP (2026-12-04)

- [x] 4.1 Exportar hoja «Composiciones» (SQL comprobado en MariaDB) (OCO-09).
- [x] 4.2 Lector, estado, planificador y escritor de la hoja «Piezas».
- [x] 4.3 GUI: `fetch_piece_info` (MAKT + ZTAR) y hojas «Piezas» y «Lotes»;
      probado contra SAP real (11 piezas) y simulado contra ddev.
- [x] 4.5 Exportar composiciones sin configurador y modo «solo piezas» del GUI (OCO-10).
- [x] 4.6 Movido a tarifario (2026-12-04): fuera de catalogo_core el botón, la hoja
      «Composiciones» del paquete y la hoja «Piezas» del import. Ver
      `plugins/tarifario/openspec/changes/intercambio-sap/`.
- [-] 4.4 Prueba del usuario: pasa a tarifario (intercambio-sap, 3.x).
