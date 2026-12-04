# Tasks: opcional-agrupado-y-suelto

- [x] 1 Test de OPG-11 en rojo.
- [x] 2 `catalogo_opcional`: agrupar no borra asignaciones directas.
- [x] 3 Asignar suelto un agrupado: modelo, página del opcional, CSV.
- [x] 4 Lecturas de sueltos por artículo con `sql_no_cubierto_por_grupo()`; cargador del configurador; exports CSV sin anti-join.
- [x] 5 Configurador: suelto rechazado solo si está en un grupo propio. Ficha del artículo: disponibles incluye agrupados.
- [x] 6 Paquete: quitar `opcional_suelto_en_articulos` (spec CFG-29 del change configurador-intercambio).
- [x] 7 Suites de `catalogo_core`, `tarifario`, `tpvmod`; PHPStan; prueba con `MP`.

## Verificación (2026-12-03)

- `catalogo_core` 2021, `tarifario` 458, `tpvmod` 200 tests; `phpstan:plugins` sin errores.
- La consulta de OPG-11 se prueba con SQLite en memoria y se ejecuta en MySQL
  (solo lectura): `MP1740` mantiene sus 5 opcionales sueltos.
- Simulación del paquete comercial de `MP` (4 grupos, 4 valores, 6 artículos):
  0 rechazos. Sin importar: lo importa el usuario.
