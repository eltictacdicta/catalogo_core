# Design: configurador-opcionales

## AD-1 — Motor en dos piezas: loader + evaluador puro

```
ConfiguradorService::evaluar(ref, codlista, seleccion)
  ├─ ConfiguradorLoader::cargar(ref, codlista)   ← consultas en lote (fijas)
  │     articulo (codfamilia, precio base vía CatalogoPriceResolver)
  │     grupos del artículo + obligatorio           (1)
  │     miembros activos de esos grupos + codigo_externo (1, IN)
  │     sueltos + obligatorio + cantidad_max        (1)
  │     opcionales implicados                       (1, IN)
  │     precios de esos opcionales en codlista      (1, IN)
  │     FlujoResolver::get_aplicables(ref, codfamilia)  (≤5, ya en lote)
  └─ ConfiguradorEvaluador::evaluar(datos, seleccion)  ← función pura sobre arrays
```

- `evaluar()` del evaluador no toca BD ni modelos: los tests de CFG-03..CFG-07
  le pasan arrays a mano. El loader tiene su test de número de consultas con un
  `db` doble que cuenta `select()` (mismo patrón que `FlujoResolverTest`).
- Precio unitario: el loader reutiliza `catalogo_opcional::precio_para_articulo()`
  con los precios precargados, para no duplicar la regla de porcentaje (CFG-06).
  Si ese método consulta por opcional, el loader precarga con
  `catalogo_opcional_precio` en lote y calcula con la misma fórmula, y un test
  de paridad compara ambos resultados para un fijo y un porcentual.
- Namespace `FSFramework\Plugins\catalogo_core\Services`, `declare(strict_types=1)`.

## AD-2 — Evaluación (CFG-04/05)

1. Normalizar selección: agrupar por `(id_grupo, id_opcional)`, sumar, quitar `≤ 0`.
2. Estado base por nodo (grupo, aparición de opcional) desde los datos.
3. Para cada flujo en el orden de `get_aplicables()`: calcular su verdad contra
   la selección normalizada; si es cierto, aplicar acciones en orden. Para
   `mostrar/ocultar` se asigna (el último gana); `requerir`, `deshabilitar` y
   `preseleccionar` son monótonos (solo ponen a true).
4. Post-proceso: oculto ⇒ `obligatorio = false`. Un grupo oculto oculta sus
   apariciones.
5. Validación en este orden por nodo: `desconocido` → `no_disponible` →
   `cantidad_fuera_de_rango`; luego por grupo `exclusivo_multiple` y
   `obligatorio_sin_elegir`; luego, por opcional obligatorio (suelto obligatorio
   o `requerir`) sin elegir en ninguna aparición, `obligatorio_sin_elegir`. Los
   mensajes van en español en el propio motor, como los de los modelos.
6. Precio y pares (CFG-06/07): precio con dedupe por `id_opcional` (máx.
   cantidad); pares sin dedupe. Solo se valoran las entradas conocidas.
   `precio_total` = base + suma de importes ya redondeados (lo que ve el usuario).

Sin punto fijo: los ciclos ya se rechazan al guardar (FLC-07), y las
preselecciones no disparan flujos. Es una diferencia consciente con los
procedimientos de SAP, que se encadenan.

## AD-3 — Servicio de asignación (CFG-09/10)

- `ArticuloOpcionalAsignacionService` solo tiene las operaciones compuestas
  (máximo, alta rápida, propagar, quitar de una lista, copiar). Las altas,
  bajas y el `obligatorio` sueltos ya son una llamada al modelo en
  `VentasArticulo` y tarifario: envolverlas no quitaría duplicación.
- Los mensajes se copian literalmente de `tarif_catalogo_view`, para que los
  tests de contrato actuales sigan en verde.
- `propagar(ref_origen, id_opcional, list<ref>)` y `quitar_de(id_opcional,
  list<ref>)` reciben la lista de referencias: quien llama decide el alcance
  (tarifario: artículos de la familia en la tarifa actual). Así el servicio no
  depende de la tarifa.
- `copiar(ref_a, ref_b)`: lecturas en lote de A y B e inserción solo de lo que
  falta, a través de los modelos (que validan, p. ej. que un opcional agrupado
  no se asigne suelto). Sin transacción envolvente: `fs_db2::exec()` confirma
  cada escritura por su cuenta, así que no sería atómica de verdad. Al ser
  aditiva, repetirla completa lo que falló. Devuelve
  `['grupos'=>n, 'sueltos'=>n, 'flujos'=>n, 'fallos'=>n]` o error.

## AD-4 — Esquema (OPG-12/13)

- `model/table/catalogo_opcional_grupos.xml` y `catalogo_opcional_grupo_rel.xml`:
  columna `codigo_externo character varying(30)`, `NULL`, sin valor por defecto.
  La adopción perezosa del core **no** basta: `fs_checked_tables` salta la
  comparación de columnas. `CatalogLegacyTableMigration::syncCodigoExternoColumns()`
  hace `ADD COLUMN` si falta e invalida la caché (mismo patrón que
  `syncOpcionalVersatilidad`).
- **La unicidad se controla en la aplicación** con `test()`, y es la que cuenta:
  `fs_schema` no garantiza que añada restricciones a tablas que ya existen.
  También se declara `UNIQUE` en el XML para instalaciones nuevas; en PG y
  MySQL varios `NULL` no chocan entre sí.
- Normalización en un helper estático `catalogo_opcional_grupo::normalizar_codigo_externo(?string): ?string`
  reutilizado por las dos tablas.
- `catalogo_opcional_grupo_rel`: `set_codigo_externo(id_opcional, id_grupo, ?string)`
  y una lectura en lote `codigos_externos_for_grupos(list<int>)`. La escritura del
  conjunto de miembros en `VentasOpcionalGrupo` pasa a hacer *diff*
  (añade/quita) en vez de borrar y recrear, para conservar los códigos (OPG-13).

## AD-5 — Flujos (FLC-03/10)

- `catalogo_flujo::ACTIONS` añade `preseleccionar`; `test()` rechaza
  `preseleccionar` sobre un grupo. La columna `accion varchar(20)` ya cabe.
- Import/export de flujos (FLC-08) acepta la acción nueva sin más cambios:
  valida contra `ACTIONS`.
- `ventas_flujos`: controlador legacy fino en `controller/` + clase moderna en
  `Controller/VentasFlujos.php`, mismo patrón que `ventas_opcional_grupos`.
  Lista con filtro `referencia`, y edición en una sola vista con tres tablas
  htmx (condiciones, acciones, asignaciones). Los selectores de sujeto usan los
  buscadores de opcional y grupo que ya existen. Carpeta de menú `ventas`, la
  misma que opcionales.

## AD-6 — Pestaña Configurador (CFG-11)

- Se renombra la etiqueta de la pestaña (clave de traducción) y se mantienen
  `id="opcionales"`, `partial=opcionales` y los endpoints actuales.
- Endpoints nuevos en `VentasArticulo` (POST + `can_edit` + CSRF):
  `set_cantidad_max_opcional`, `crear_opcional_rapido`, `copiar_configuracion`.
  Lectura (GET, sin permiso de edición): `partial=configurador_simulador` con
  `codlista` y la selección serializada en el formulario
  (`sel[<id_grupo>_<id_opcional>]=cantidad`).
- Simulador: un `<form>` con `hx-trigger="change"` que hace `hx-get` del
  fragmento. Todo el cálculo es del servidor: no hay lógica de configuración en
  JS. Alpine solo se usa para mostrar u ocultar el panel.

## AD-7 — Consumidores

- **tarifario** (`tarif_catalogo_view`): `mutar_opcional` → servicio;
  `crear_opcional_rapido` → servicio; la rama `maximo` → servicio.
  `htmx_opcional_aplicar` y `remove_familia` siguen calculando aquí las
  referencias de la familia y se las pasan al servicio. La edición de nombre y
  precio inline se queda en tarifario: es edición del opcional en la tarifa, no
  asignación.
- **tpvmod**: `tpvmod_opcionales_for_articulo()` mapea `evaluar(ref, codlista,
  [])` a su forma actual (`grupos[].opcionales[]`, `sueltos[]`, `codfamilia`)
  más `visible`, `deshabilitado`, `preseleccionado`, `cantidad_min/max`; los
  nodos ocultos no se envían. `tpvmod_validate_obligatorios_post()` construye
  la selección a partir del POST y devuelve `errores[].mensaje`. Se reutiliza
  `tpvmod_has_catalogo_core()` para el fallback. La deduplicación del carrito
  (OPG-09) no cambia.
  - El TPV recalcula al cambiar la selección con una llamada AJAX al endpoint
    que ya usa para cargar opcionales, pasándole la selección. Si hoy esa carga
    es estática, se añade un endpoint de evaluación en tpvmod que devuelve el
    resultado en JSON.

## AD-8 — Orden de entrega (multi-repo)

1. Commitear antes los cambios pendientes de hoy (catalogo_core y tarifario).
2. catalogo_core: esquema → motor → servicio → flujos → pestaña → `ventas_flujos`.
   Se publica como versión menor; es compatible porque solo añade.
3. tarifario: delega (requiere esa versión de catalogo_core en `require`/`min_version`).
4. tpvmod: motor; aviso en la release de que los flujos activos empiezan a tener efecto.

## Preguntas abiertas (se resuelven en apply, con test)

- Q1: ¿`catalogo_opcional::precio_para_articulo()` consulta por opcional? Esto
  decide si AD-1 usa el método tal cual o la fórmula precargada con test de paridad.
- Q2: ¿El TPV recalcula ya en el cliente al elegir, o solo valida en el POST?
  Esto decide si hace falta el endpoint de evaluación de AD-7.

---

# WU-11 — Configuradores reutilizables

## AD-9 — Modelo

```
catalogo_configuradores            id, codigo(20) UQ, nombre(100), descripcion text,
                                   codigo_externo(30) NULL UQ, activo bool
catalogo_configurador_grupos       id, id_configurador, id_grupo, obligatorio, orden,
                                   cantidad_min NULL, cantidad_max NULL                UQ(id_configurador,id_grupo)
catalogo_configurador_opcionales   id, id_configurador, id_opcional, obligatorio,
                                   cantidad_min NULL, cantidad_max NULL                UQ(id_configurador,id_opcional)
catalogo_configurador_flujos       id, id_configurador, id_flujo                       UQ(id_configurador,id_flujo)
catalogo_articulo_configurador     referencia PK, id_configurador
```

- Tablas **nuevas**: `fs_model::check_table()` las crea desde el XML al
  instanciar el modelo (el problema de `fs_checked_tables` solo afecta a
  columnas nuevas en tablas existentes). Se añaden a
  `Init::ensureCatalogTables()` como el resto.
- Un modelo por tabla en `model/core/` (`catalogo_configurador`,
  `catalogo_configurador_grupo`, `catalogo_configurador_opcional`,
  `catalogo_configurador_flujo`, `catalogo_articulo_configurador`), con el
  mismo estilo que `catalogo_articulo_opcional_grupo` (add/remove/exists/
  lecturas en lote). `catalogo_configurador` reutiliza
  `catalogo_opcional_grupo::normalizar_codigo_externo()` / `validar_codigo_externo()`.
- Un suelto agrupado se rechaza con la misma comprobación que
  `catalogo_articulo_opcional::validate_opcional_for_articulo()`.

## AD-10 — Motor

- `ConfiguradorLoader::cargar()` lee primero `catalogo_articulo_configurador`
  junto a `codfamilia` (misma consulta: `LEFT JOIN` sobre `articulos`) y, si el
  configurador está activo, 3 consultas más (grupos, sueltos, ids de reglas).
  Siguen siendo fijas.
- Unión en el loader (el evaluador no cambia salvo la clave `origen`, que pasa
  de los datos al nodo):
  1. grupos del configurador por `orden`, luego los directos que falten
     (por `orden`, `nombre` como hoy); `obligatorio` y `origen` del directo si
     existe;
  2. sueltos igual, con `cantidad_max` del directo si existe.
- `FlujoResolver::get_aplicables(string $referencia, string $codfamilia, int $idConfigurador = 0)`:
  añade `SCOPE_CONFIGURADOR` (rango 1; artículo pasa a 2). Un flujo en varios
  ámbitos toma el más específico. Parámetro con valor por defecto: los
  llamantes actuales no cambian.
- Se sustituye cada `(array) $this->db()->select(...)` del resolver por una
  función `rows()` que devuelve `[]` ante `false` (mismo arreglo que en el loader).

## AD-11 — Servicio de configuradores

`Services/ConfiguradorAsignacionService`:
- `asignar(int $id, list<string> $refs): array{asignados, ya, saltados}` —
  nunca pisa otro configurador (CFG-16).
- `asignar_familia(int $id, string $codfamilia)` — resuelve las referencias
  actuales de la familia (una consulta) y llama a `asignar()`.
- `fijar(string $ref, ?int $id): string` — asignación individual desde la ficha
  (sí sustituye; `null` quita).
- `quitar(int $id, string $ref): string`.
Mismas costuras de test que `ArticuloOpcionalAsignacionService`.

`ArticuloOpcionalAsignacionService::copiar()` añade el configurador si el
destino no tiene (CFG-20); el array de cuenta gana la clave `configurador`.

## AD-12 — UI

- `ventas_configuradores` (menú Catálogo, `showonmenu`) y `ventas_configurador`
  (sin menú): mismo patrón que `ventas_flujos` (formularios POST + CSRF, sin
  htmx). Datalist de grupos, opcionales y reglas por código; asignación en
  bloque por referencias (una por línea) o por familia (select de familias).
- Ficha del artículo: en la pestaña, bloque «Configurador» arriba con un
  select + botón (hx-post `set_configurador`, mismo guard `referenciaEditable`).
  Grupos y sueltos con `origen = configurador` se pintan en una tabla aparte de
  solo lectura con enlace al configurador; las tablas editables actuales no
  cambian.
- `ventas_flujos`: panel «Familias» → «Configuradores» (añadir por código,
  quitar). Las filas de familia que existan se listan con botón de quitar.
  «Nueva regla» acepta `configurador=<id>` igual que `referencia`.
- tarifario: la celda pinta una línea de solo lectura «Configurador X: n grupos,
  m opcionales» con enlace a la ficha. Datos: una lectura en lote por página
  de celdas (mapa referencia → configurador con recuentos), no una por fila.

## AD-13 — Cascadas

- `catalogo_opcional_grupo::delete()`, `catalogo_opcional::delete()`,
  `catalogo_flujo::delete()` y `articulo::delete()` llaman a un
  `delete_all_from_*` de las tablas nuevas, con el mismo patrón y guardas
  `class_exists` que ya usan para las tablas de flujos.
- `catalogo_configurador::delete()` borra sus tres tablas hijas y sus filas en
  `catalogo_articulo_configurador`, nunca grupos, opcionales ni reglas.

## Riesgos de WU-11

- Mezcla de orígenes en la pestaña: si el usuario no ve qué viene del
  configurador, querrá editarlo en el artículo. Mitigación: tabla aparte y
  enlace.
- Rendimiento de la celda de tarifario: lectura en lote obligatoria (AD-12).
- `codigo_externo` del configurador ≈ clase SAP: misma validación que en
  grupos, sin sincronización.

## AD-14 — Rangos de cantidad (CFG-23..26, OPG-14)

- **Una sola regla, fácil de mantener**: cada nivel guarda solo lo que cambia;
  nulo = se hereda; se resuelve campo a campo artículo → configurador → base.
  Helper puro `ConfiguradorLoader::resolver_rango(array ...$niveles): array{0:?int,1:?int}`
  reutilizado para grupos y sueltos.
- Columnas nuevas en tablas existentes (`catalogo_opcional_grupos`,
  `catalogo_articulo_opcional_grupo`, `catalogo_articulo_opcional`) vía
  `CatalogLegacyTableMigration` + invalidación de `fs_checked_tables`, como
  `codigo_externo`.
- Evaluador: suma de cantidades por grupo; con rango, la cantidad máxima de cada
  valor del grupo pasa a ser `max(cantidad_max del opcional, max del grupo)`
  para un grupo exclusivo (las 3 baldas van en un solo valor). Error nuevo
  `cantidad_grupo_fuera_de_rango`; `min ≥ 1` hace el grupo obligatorio.
- Pares: grupo exclusivo con `codigo_externo_cantidad` ⇒ par extra
  `BALDA_CANT = total`.
- tpvmod: el modal pide cantidad cuando el máximo resuelto > 1. Hoy la línea de
  opcional sigue la cantidad de la línea padre; con cantidad propia, la línea de
  opcional guarda `cantidad_opcional × cantidad_padre`, y la validación al
  guardar pasa a comprobar también rangos (se quita la exclusión de
  `cantidad_fuera_de_rango` de CFG-13 para estos casos). **Punto de mayor
  riesgo de WU-11**: se prueba a mano en el TPV antes de cerrar.
