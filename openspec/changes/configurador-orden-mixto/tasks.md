# Tasks: configurador-orden-mixto

- [x] 1 Tests del motor y del cargador (CFG-33).
- [x] 2 Columna `orden` en `catalogo_configurador_opcionales` (versión 1.32.0 para la migración).
- [x] 3 `ConfiguradorLoader` y `ConfiguradorEvaluador` (`elementos`).
- [x] 4 `set_opcional(..., $orden)` y el campo «Orden» en la página del configurador.
- [x] 5 Simulador de la ficha del artículo pinta según `elementos`.
- [ ] 6 `tpvmod` y paquete Excel (pendiente).
- [x] 7 Desglose del configurador en la ficha (CFG-34); `loadConfigurador()` tras cargar los grupos directos.
- [x] 8 Incidente 2026-12-09: eliminada la migración OPG-08 (ver delta). Datos restaurados en ddev
      desde las reglas `CLS…` del clasificador y los precios por artículo (876 filas, exacto);
      copia previa en `backups/2026-12-09-antes-de-restaurar-tensiones.sql`.
- [x] 9 Lista única con controles en la fila y buscador en los selectores de añadir (CFG-35).
