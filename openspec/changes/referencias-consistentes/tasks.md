# Tasks: referencias-consistentes

TDD estricto. Cambio de clave primaria: antes de tocar la base de ddev se hace
copia (`ddev snapshot`) y se ensaya allí.

## WU-0 — Auditoría (solo lectura)
- [x] 0.1 Servicio + comando de informe: artículos con «Ref SAP» distinta de la referencia, vacías o repetidas; referencias > 40; opcionales sin REF o con REF repetida; tablas con `referencia` sin clave foránea.
- [ ] 0.2 Revisar el informe con el usuario y decidir cada conflicto antes de migrar.

## WU-1 — Esquema y migración (REF-01, REF-06)
- [ ] 1.1 `ddev snapshot` de la base.
- [ ] 1.2 Tests de la migración: `id` rellenado y único, `referencia` a 40 en todas las tablas, claves foráneas recreadas con `ON UPDATE CASCADE`, idempotente.
- [ ] 1.3 Migración (`Services/ReferenciasMigration.php`) + XML de catalogo_core, tarifario y clientes_facturacion a varchar(40); validaciones de longitud en los modelos (18 → 40).
- [ ] 1.4 Ensayo en ddev y comprobación de claves foráneas en `information_schema`.

## WU-2 — Renombrado seguro (REF-02)
- [ ] 2.1 `ReferenciaCoberturaTest`: recorre el esquema y exige cobertura de cada columna `referencia`.
- [ ] 2.2 `set_referencia()`: comprobación de unicidad y longitud, rechazo sin claves foráneas activas, actualización explicita de las tablas sin clave foránea; prueba contra MariaDB con grupos, configurador y precios.

## WU-3 — Ref SAP única (REF-03)
- [ ] 3.1 Migrar `tarif_articulos.ref` según lo decidido en WU-0; dejar de editarla (tarifario: columna «Ref SAP» = referencia).
- [ ] 3.2 Excel de tarifario: «Codigo (No editar)» → `id`; «Ref SAP» → `referencia`.

## WU-4 — Opcionales (REF-04)
- [ ] 4.1 `catalogo_opcionales.referencia` (40, obligatoria, única) desde `ref_sap`; `codigo` no editable ni visible en las fichas y listados.
- [ ] 4.2 Tests: corregir la referencia no rompe reglas; unicidad.

## WU-5 — Importaciones (REF-05)
- [ ] 5.1 Excel de artículos, CSV y Excel de opcionales: columnas `id` + `referencia`, emparejado por id, renombrado seguro, rechazos con motivo.
- [ ] 5.2 Exportaciones con `id` y `referencia`.

## WU-6 — Cierre
- [ ] 6.1 Suites de catalogo_core, tarifario, tpvmod, clientes_facturacion y raíz; phpstan; verify-report.
- [ ] 6.2 Ajustar el SDD de `export_import_opciones`: emparejar con WooCommerce por SKU = referencia y por `id` en las reimportaciones propias.
