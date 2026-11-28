# Tasks: configurador-opcionales

TDD estricto: en cada tarea, primero el test en rojo, luego el código.
Suites: `ddev exec php vendor/bin/phpunit -c plugins/<plugin>/phpunit.xml`;
al final de cada WU, la suite raíz `--testsuite Plugins` (los 10 fallos
conocidos preexistentes no cuentan) y `ddev exec composer phpstan:plugins`.

## WU-0 — Preparación
- [x] 0.1 Commitear (o descartar) los cambios pendientes en `catalogo_core` y `tarifario` (eliminación de la relación familia-opcional, 2026-11-28). Lo decide el usuario.
- [x] 0.2 ~~Rama propia~~: se trabaja en la rama principal de cada repo, como el resto de cambios del plugin.

## WU-1 — Esquema SAP (OPG-12/13) · catalogo_core
- [x] 1.1 Test: normalización y validación de `codigo_externo` (vacío→NULL, trim, sin espacios ni caracteres de control, ≤30, sin cambiar mayúsculas).
- [x] 1.2 `codigo_externo` en `catalogo_opcional_grupos.xml` + modelo `catalogo_opcional_grupo` (unicidad en `test()`).
- [x] 1.3 `codigo_externo` en `catalogo_opcional_grupo_rel.xml` + `set_codigo_externo()` + `codigos_externos_for_grupos()` (unicidad por grupo).
- [x] 1.4 `VentasOpcionalGrupo`: guardar el conjunto de miembros por diff conservando los códigos; campos de edición en `ventas_opcional_grupo.html.twig` (grupo y cada miembro). Test OPG-13 "re-guardar conserva".
- [x] 1.5 Traducciones `catalogo-...` es/en.
- [x] 1.6 `CatalogLegacyTableMigration::syncCodigoExternoColumns()`: la columna no llega sola a instalaciones existentes (caché `fs_checked_tables`); verificado en MariaDB de ddev.

## WU-2 — Flujos: `preseleccionar` (FLC-03) · catalogo_core
- [x] 2.1 Test: `preseleccionar` aceptado sobre opcional y rechazado sobre grupo.
- [x] 2.2 `catalogo_flujo::ACTIONS` + validación; comprobar que import/export lo acepta (`FlujoExcelImportTest`).

## WU-3 — Motor (CFG-01..08) · catalogo_core
- [x] 3.1 Resolver Q1: `precio_para_articulo()` sí consulta por opcional → el cargador precarga `catalogo_opcional_precios` y aplica la misma fórmula (`ConfiguradorLoader::precio_unitario`). Paridad con tpvmod sobre la BD de ddev: 0 diferencias (solo 1 artículo configurado).
- [x] 3.2 Tests del evaluador puro con arrays: estado base, orden/ganador de flujos, condiciones sobre grupo y opcional, oculto⇒no obligatorio, preseleccionado.
- [x] 3.3 `Services/ConfiguradorEvaluador.php`.
- [x] 3.4 Tests de consistencia (los 5 códigos) y de precio (fijo, %, negativo, dedupe OPG-09, redondeo).
- [x] 3.5 Tests de pares (códigos externos, fallback a interno, suelto y cantidad>1 `sin_equivalente_externo`, dos pares para dos grupos).
- [x] 3.6 `Services/ConfiguradorLoader.php` + test de consultas constantes (1 vs 20 grupos) y de paridad de precio si aplica.
- [x] 3.7 `Services/ConfiguradorService.php` (fachada) + test de contrato (en `ConfiguradorEvaluadorTest`) + test de solo lectura (en `ConfiguradorLoaderTest`).

## WU-4 — Servicio de asignación (CFG-09/10) · catalogo_core
- [x] 4.1 Tests: máximo (≥1), alta rápida, propagar sin reescribir `obligatorio`, quitar de una lista, mensajes literales actuales.
- [x] 4.2 `Services/ArticuloOpcionalAsignacionService.php`.
- [x] 4.3 Tests y código de `copiar()` (sin pisar, idempotente, A=B y A inexistente → error sin escribir).

## WU-5 — Pestaña Configurador (CFG-11) · catalogo_core
- [x] 5.1 ~~Delegar add/remove/toggle~~: ya son una llamada al modelo; se dejan (ver CFG-09). Los tests actuales siguen en verde.
- [x] 5.2 Endpoints `set_cantidad_max_opcional`, `crear_opcional_rapido`, `copiar_configuracion` (POST + permiso + CSRF) con tests de rechazo sin token o sin permiso.
- [x] 5.3 `partial=configurador_simulador` (GET, de lectura) + plantilla del simulador; test de render con errores y precio.
- [x] 5.4 Renombrar la pestaña a "Configurador" (traducción), enlace a `ventas_flujos?referencia=`.
- [x] 5.5 Smoke en el navegador (ddev, artículo 0021): pestaña, simulador (error de obligatorio → válido al elegir, precio), copiar con referencia inexistente. Con WU-6: regla «preseleccionar Roble» creada desde el artículo → el simulador abre con Roble, válido, total 48,44, `Colores = Roble`.
- [x] 5.6 Corregido al hacer el smoke: la columna `catalogo_articulo_opcional.cantidad_max` (v1.24.0) no existía en instalaciones previas → añadida a la migración; y la pestaña se ocultaba tras cualquier acción htmx (fragmento sin `active`) → `opcionales_pane_activo`.

## WU-6 — Editor de flujos (FLC-10) · catalogo_core
- [x] 6.1 Tests del controlador: lista, filtro `referencia`, crear/editar con errores de validación y de ciclo, borrar con permiso, CSRF.
- [x] 6.2 `controller/ventas_flujos.php` + `Controller/VentasFlujos.php` + vistas htmx (condiciones, acciones, asignaciones).
- [x] 6.3 Smoke manual (crear regla desde artículo, añadir acción, asignación automática). `preseleccionar` no cuenta como arista de ciclo (no dispara reglas).

## WU-7 — Release catalogo_core
- [x] 7.1 Suites completas + phpstan; versiones catalogo_core 1.26.0, tarifario 3.12.0, tpvmod 2.4.0 (sin push).

## WU-8 — tarifario delega (CFG-12)
- [x] 8.1 `CatalogoOpcionalesCeldaTest` en verde antes del cambio (red de seguridad).
- [x] 8.2 `mutar_opcional`, `crear_opcional_rapido` y la rama `maximo` delegan en el servicio; borrar el código duplicado.
- [x] 8.3 Suite tarifario 373 OK. `require` del ini no admite versión: la dependencia de catalogo_core v1.26.0 queda en el commit y la release.

## WU-9 — tpvmod usa el motor (CFG-13)
- [x] 9.1 Q2: el TPV cargaba los opcionales una vez (cacheados) y solo validaba obligatorios. Ahora el endpoint `opcionales_articulo` acepta `sel[g_o]` y el modal lo vuelve a pedir tras cada elección; no hace falta endpoint nuevo.
- [x] 9.2 Tests: misma forma del payload con los flags nuevos, ocultos fuera, validación con los mensajes del motor, fallback sin catalogo_core, dedupe intacto.
- [x] 9.3 `tpvmod_opcionales_for_articulo` / `tpvmod_validate_obligatorios_post` sobre el motor; endpoint de evaluación si Q2 lo pide; JS del TPV aplicando visible/deshabilitado.
- [~] 9.4 Smoke del endpoint del TPV con una regla activa (preseleccionado, obligatorio, válido con selección). Pendiente: probar el modal del TPV a mano. Nota de release incluida en el commit de tpvmod.

## WU-11 — Configuradores reutilizables (CFG-14..22, FLC-04/06/10) · catalogo_core (+ tarifario)

Orden: 11.1 → 11.2 → 11.3 → (11.4, 11.5, 11.6) → 11.7 → 11.8 → 11.10 → 11.9.

- [x] 11.1 Modelo (AD-9): tests de `catalogo_configurador` (código único, `codigo_externo`, suelto agrupado rechazado) y de las cuatro tablas de relación; XML + modelos; alta en `Init::ensureCatalogTables()`; comprobar en ddev que se crean.
- [x] 11.2 Cascadas (CFG-21, AD-13): tests de borrado de grupo, opcional, regla, artículo y configurador; ganchos en los `delete()`.
- [x] 11.3 Motor (CFG-17, FLC-06, AD-10): tests de `FlujoResolver` (ámbito configurador, precedencia, `select()` → false) y del loader (unión, lo directo gana, configurador inactivo, `origen`, consultas fijas); implementación.
- [x] 11.4 Servicio (CFG-15/16/20, AD-11): tests de asignar en bloque (asignados/ya/saltados), por familia sin herencia, fijar/quitar, `copiar()` con configurador; implementación.
- [x] 11.5 Página `ventas_configuradores` (lista + edición con `?id=`, una sola página como `ventas_flujos`) (CFG-18): tests de contrato (token antes de mutar, permiso de borrado, CSRF en cada form, sin `|raw`); controladores, vistas, traducciones; `ControllerModelImportsTest` en verde.
- [x] 11.6 Editor de reglas (FLC-04/10): panel Configuradores en vez de Familias; filas de familia heredadas solo con «quitar»; «Nueva regla» con `configurador=`; tests.
- [x] 11.7 Ficha del artículo (CFG-19): selector de configurador (hx-post `set_configurador`, guard común), tabla de solo lectura de lo heredado, simulador con la unión; tests + smoke en navegador.
- [x] 11.8 tarifario (CFG-22): línea de solo lectura en la celda con lectura en lote; tests; suite tarifario.
- [ ] 11.10 Rangos de cantidad (CFG-23..26, OPG-14, AD-14): columnas + migración + validación en modelos; `resolver_rango()`; evaluador (total del grupo, error nuevo, máximo por valor en grupo exclusivo); par de cantidad; interfaz (grupo, configurador, pestaña, simulador); tpvmod (cantidad propia en el modal, línea = cantidad × padre, validación de rangos). Tests en cada paso.
- [ ] 11.9 Cierre: suites catalogo_core, tarifario, tpvmod y raíz Plugins; phpstan; smoke completo en ddev (crear configurador, asignar en bloque a una familia, regla del configurador anulada por una del artículo, simulador y endpoint del TPV); actualizar `verify-report.md`. Versiones: catalogo_core y tarifario siguen sin publicar (1.26.0 / 3.12.0), no se vuelven a subir salvo que se publique antes.

## WU-10 — Verify y archive
- [x] 10.1 `verify-report.md` (auditoría con grep: no queda lógica de asignación duplicada en tarifario/VentasArticulo, ni evaluación de flujos fuera del motor).
- [ ] 10.2 (tras WU-11) Archive según `fsframework-plugin-sdd` (sync de los specs delta en `openspec/specs/`, nuevo dominio `configurador-opcionales`).
