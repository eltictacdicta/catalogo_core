# Delta spec: configurador-opcionales (nuevo dominio)

## Purpose

Configurador de opcionales nativo de `catalogo_core`, con la forma de la
configuración de variantes de SAP (característica = grupo, valor = pertenencia
grupo↔opcional) y válido también en modo ERP independiente. Un motor puro
evalúa; la ficha del artículo lo monta y lo prueba; `tarifario` y `tpvmod` lo
consumen.

## ADDED Requirements

### Requirement: CFG-01 — Motor puro de configuración

`Services/ConfiguradorService::evaluar(string $referencia, string $codlista,
array $seleccion): array` MUST devolver el modelo de configuración del artículo
para el contexto de precio `$codlista` (código de tarifa o de lista; misma
resolución que `catalogo_opcional::precio_para_articulo()`). MUST NOT escribir,
modificar ni borrar ninguna fila. La carga de datos MUST hacerse con un número
**fijo** de consultas, independiente del número de grupos, opcionales y flujos.
La evaluación MUST ser una función sobre arrays ya cargados, testeable sin BD.

#### Scenario: Solo lectura
- **GIVEN** un artículo con grupos, opcionales y flujos
- **WHEN** se evalúa cualquier selección
- **THEN** no se ejecuta ningún INSERT, UPDATE ni DELETE
- Test: `plugins/catalogo_core/tests/ConfiguradorServiceTest.php`

#### Scenario: Consultas constantes
- **GIVEN** un artículo con 1 grupo y otro con 20 grupos y 200 opcionales
- **WHEN** se evalúan los dos
- **THEN** ambos ejecutan el mismo número de consultas
- Test: `plugins/catalogo_core/tests/ConfiguradorLoaderTest.php`

### Requirement: CFG-02 — Selección de entrada

`$seleccion` MUST ser una lista de `{id_grupo:int, id_opcional:int,
cantidad:int}`, donde `id_grupo = 0` significa opcional suelto (asignación
directa). `cantidad <= 0` MUST tratarse como no elegido. Las entradas
duplicadas para el mismo `(id_grupo, id_opcional)` MUST sumarse.

### Requirement: CFG-03 — Estado base desde las asignaciones

Sin flujos, el resultado MUST contener cada grupo asignado al artículo
(`catalogo_articulo_opcional_grupo`) con sus opcionales activos (presentación
OPG-09: el mismo opcional aparece bajo cada grupo suyo) y cada opcional suelto
activo asignado directamente. Cada grupo y cada opcional MUST llevar:
`visible = true`, `obligatorio` = el de su asignación, `deshabilitado = false`,
`preseleccionado = false`, `cantidad_min`, `cantidad_max` y `precio` unitario en
`$codlista`. Un grupo sin opcionales activos MUST omitirse. Grupos ordenados
por `orden` y después por nombre.

Rango de cantidad: un opcional suelto usa `cantidad_max` de su asignación
directa (máximo por producto); un opcional dentro de un grupo usa el
`cantidad_max` del opcional. `cantidad_min` es siempre el del opcional (OVE-01).

### Requirement: CFG-04 — Evaluación de flujos

El motor MUST aplicar los flujos de `FlujoResolver::get_aplicables(referencia,
codfamilia)` en su orden (FLC-06), en **una sola pasada**, evaluando las
condiciones contra la **selección de entrada** (las preselecciones no disparan
flujos). Una condición sobre:

- un **grupo**: su valor es el conjunto de `codigo` de los opcionales elegidos
  en ese grupo. `is`, `startswith`, `endswith` son ciertos si **algún** valor
  cumple; `isnot` si **ninguno** es igual; `isempty` / `isnotempty` según el
  conjunto esté vacío o no; los comparadores numéricos usan el número de
  valores elegidos.
- un **opcional**: su valor es la cantidad elegida en total (0 si no se eligió)
  en cualquiera de sus apariciones. `isempty` ⇔ 0. Comparadores numéricos e
  `is`/`isnot` comparan la cantidad; `startswith`/`endswith` comparan su texto.

Las condiciones de un flujo se combinan por su `grupo_and_or`: las `AND` deben
cumplirse todas y las `OR` al menos una cuando existan; un flujo sin
condiciones MUST considerarse cierto. Sujetos inexistentes MUST evaluarse como
vacíos, sin error.

Acciones de un flujo cierto, sobre el grupo o sobre **todas** las apariciones
del opcional:

| Acción | Efecto |
|---|---|
| `mostrar` / `ocultar` | `visible = true / false`; el flujo posterior gana. |
| `requerir` | `obligatorio = true`. |
| `deshabilitar` | `deshabilitado = true`. |
| `preseleccionar` | solo opcional: `preseleccionado = true` (pista para la UI, no cambia la selección). |

Un grupo o un opcional **oculto** MUST no ser obligatorio en el resultado.

#### Scenario: Precondición oculta un valor
- **GIVEN** un flujo "si grupo MOTOR is DIESEL → ocultar opcional HIBRIDO"
- **WHEN** la selección contiene DIESEL en MOTOR
- **THEN** HIBRIDO sale con `visible = false`

#### Scenario: Gana el flujo de artículo
- **GIVEN** un flujo de familia que oculta X y uno de artículo que lo muestra, ambos ciertos
- **WHEN** se evalúa
- **THEN** X sale visible
- Test (ambos): `plugins/catalogo_core/tests/ConfiguradorServiceTest.php`

### Requirement: CFG-05 — Consistencia

El resultado MUST incluir `errores`: lista de `{codigo, id_grupo, id_opcional,
mensaje}` con `codigo` del conjunto cerrado:

- `obligatorio_sin_elegir`: grupo obligatorio y visible sin ningún valor
  elegido, u opcional suelto obligatorio y visible no elegido.
- `exclusivo_multiple`: más de un opcional elegido en un grupo `exclusivo`.
- `cantidad_fuera_de_rango`: cantidad elegida fuera de
  `[max(1, cantidad_min), cantidad_max]`.
- `no_disponible`: elegido algo oculto o deshabilitado.
- `desconocido`: `(id_grupo, id_opcional)` que no está asignado al artículo, o
  opcional/grupo inactivo.

`valido` MUST ser `true` si y solo si `errores` está vacío. Una selección vacía
de un artículo sin obligatorios MUST ser válida.

#### Scenario: Exclusivo con dos valores
- **GIVEN** el grupo exclusivo COLOR con ROJO y AZUL elegidos
- **THEN** hay un error `exclusivo_multiple` para COLOR y `valido = false`
- Test: `plugins/catalogo_core/tests/ConfiguradorConsistenciaTest.php`

### Requirement: CFG-06 — Precio

El resultado MUST incluir `precio_base` (precio del artículo en `$codlista`,
`CatalogoPriceResolver::effective()`, 0 si no tiene), por cada línea elegida
el importe `precio unitario × cantidad`, y `precio_total` = base + recargos.
El precio unitario de un opcional porcentual MUST calcularse sobre el precio
base con la misma semántica que `precio_para_articulo()`. Un opcional elegido
bajo varios grupos MUST cobrarse una sola vez (OPG-09), con la mayor de sus
cantidades. Los recargos negativos (descuentos) MUST respetarse. Redondeo a 2
decimales solo en los importes de salida.

#### Scenario: Porcentaje sobre la base
- **GIVEN** base 1000 y un opcional del 10 % elegido una vez
- **THEN** su importe es 100 y `precio_total` es 1100
- Test: `plugins/catalogo_core/tests/ConfiguradorPrecioTest.php`

### Requirement: CFG-07 — Pares característica = valor

El resultado MUST incluir `valores`: por cada elección
`{caracteristica, valor, cantidad, sin_equivalente_externo}`, donde
`caracteristica` es `codigo_externo` del grupo si existe, si no su `codigo`, y
`valor` es `codigo_externo` de la pertenencia (OPG-13) si existe, si no el `codigo`
del opcional. Un opcional suelto MUST salir con `caracteristica = null` y
`sin_equivalente_externo = true`; una cantidad > 1 también marca
`sin_equivalente_externo = true`. A diferencia del precio, un opcional elegido en
dos grupos MUST dar dos pares.

### Requirement: CFG-08 — Contrato estable

La forma del resultado (`grupos`, `sueltos`, `errores`, `valido`,
`precio_base`, `lineas`, `precio_total`, `valores`) MUST documentarse en el
docblock del servicio y fijarse con un test de contrato. Añadir claves es
compatible; quitar o renombrar es un cambio de spec.

- Test: `plugins/catalogo_core/tests/ConfiguradorContractTest.php`

### Requirement: CFG-09 — Servicio de asignación

`Services/ArticuloOpcionalAsignacionService` MUST reunir las operaciones
compuestas de asignación que hoy solo existen en `tarif_catalogo_view`, con sus
mismas validaciones y mensajes: fijar el máximo por producto (entero ≥ 1),
crear un opcional rápido (nombre obligatorio, código nuevo, precio opcional en
un `$codlista`), propagar un opcional asignado a un artículo a una lista de
referencias sin tocar las que ya lo tienen (no se reescribe su `obligatorio`)
y quitarlo de una lista de referencias. Las altas, bajas y cambios de
`obligatorio` sueltos siguen siendo una llamada directa al modelo
(`catalogo_articulo_opcional` / `catalogo_articulo_opcional_grupo`) desde cada
controlador: no hay lógica que compartir. Cada operación MUST devolver `''` si
se aplicó o el mensaje de error, y las operaciones sobre listas informan del
número de fallos. El servicio MUST NOT comprobar permisos ni CSRF: eso es del
controlador que lo llama.

- Test: `plugins/catalogo_core/tests/ArticuloOpcionalAsignacionServiceTest.php`

### Requirement: CFG-10 — Copiar configuración de otro artículo

El servicio de asignación MUST poder copiar del artículo A al B: grupos (con
`obligatorio`), opcionales sueltos (con `obligatorio` y máximo por producto) y
las asignaciones de flujos a artículo. MUST añadir solo lo que B no tiene, sin
modificar lo existente, y devolver cuántos elementos de cada tipo se copiaron y
cuántos fallaron. No es atómica (cada escritura de modelo confirma su propia
transacción), pero sí idempotente: repetirla completa lo que faltó.
Copiar un artículo sobre sí mismo o desde uno inexistente MUST devolver error
sin escribir nada.

#### Scenario: Copia sin pisar
- **GIVEN** A con grupos G1 (obligatorio) y G2, y B que ya tiene G2 (no obligatorio)
- **WHEN** se copia A → B
- **THEN** B gana G1 obligatorio y G2 sigue no obligatorio
- Test: `plugins/catalogo_core/tests/ArticuloOpcionalAsignacionServiceTest.php`

### Requirement: CFG-11 — Pestaña Configurador en la ficha del artículo

La pestaña existente "Opcionales" de `ventas_articulo`
(`View/partials/articulos/tab_opcionales.html.twig`) MUST pasar a llamarse
"Configurador" (mismo `id="opcionales"`, mismos endpoints y mensajes actuales,
htmx 4 con nombres de evento con dos puntos, Alpine CSP) y contener:

1. **Asignación**: lo que ya tiene (grupos y sueltos, añadir/quitar,
   obligatorio) más máximo por producto, crear opcional rápido y copiar desde
   otro artículo (buscador), estos tres vía CFG-09/CFG-10.
2. **Simulador**: selector de tarifa/lista; por cada grupo controles según
   `exclusivo` (radio o checkbox) y cantidad cuando `cantidad_max > 1`; al
   cambiar, repinta estado (ocultos fuera, deshabilitados inactivos,
   obligatorios marcados), errores, desglose de precio y pares
   característica = valor. Al abrirlo, la selección inicial son los
   preseleccionados.
3. Enlace a los flujos del artículo en `ventas_flujos`.

Toda mutación MUST exigir POST, permiso de edición del artículo y token CSRF
válido; ante un fallo MUST re-renderizar el fragmento con el error en lugar de
romperlo. El simulador es de lectura y MUST NOT exigir permiso de edición. No
MUST crearse página, menú ni pestaña nuevos.

- Test: `plugins/catalogo_core/tests/VentasArticuloConfiguradorTabTest.php`

### Requirement: CFG-12 — tarifario delega

`tarif_catalogo_view` MUST conservar sus acciones `htmx_opcional*`, su plantilla
y sus mensajes, pero MUST ejecutar las mutaciones a través de
`ArticuloOpcionalAsignacionService`; la lógica duplicada (`mutar_opcional`,
`crear_opcional_rapido`, la rama `maximo` de `guardar_campo_opcional`) MUST
eliminarse de tarifario. Permisos y CSRF siguen en el controlador.

- Test: `plugins/tarifario/tests/Controller/CatalogoOpcionalesCeldaTest.php`

### Requirement: CFG-13 — tpvmod usa el motor

Con `catalogo_core` activo, `tpvmod_opcionales_for_articulo()` MUST construir
su carga desde `ConfiguradorService::evaluar()` (selección vacía), conservando
la forma de su array actual y añadiendo los flags de estado; y
`tpvmod_validate_obligatorios_post()` MUST validar con `evaluar()` sobre la
selección enviada, devolviendo los mensajes de `errores`. El TPV MUST ocultar,
deshabilitar y exigir según el resultado. Sin `catalogo_core`, el comportamiento
actual (carga vacía) MUST mantenerse. Se mantiene la deduplicación por id
(OPG-09).

- Test: `plugins/tpvmod/tests/TpvmodOpcionalesTest.php`, `plugins/tpvmod/tests/TpvmodConfiguradorTest.php`
