# configurador-opcionales Specification

## Purpose

Configurador de opcionales nativo de `catalogo_core`, con la forma de la
configuración de variantes de SAP (característica = grupo, valor = pertenencia
grupo↔opcional) y válido también en modo ERP independiente. Un motor puro
evalúa; la ficha del artículo lo monta y lo prueba; `tarifario` y `tpvmod` lo
consumen.

## Requirements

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
| `mostrar` / `ocultar` | `visible = true / false`; el flujo posterior gana. Lo que es destino de un `mostrar` de un flujo aplicable empieza oculto (precondición: solo sale si algún flujo que lo muestra es cierto). |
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

#### Scenario: Mostrar es una precondición
- **GIVEN** un flujo "si grupo AUX is CON → mostrar grupo VITRINAS"
- **WHEN** la selección no contiene CON en AUX
- **THEN** VITRINAS sale con `visible = false`; con CON, `visible = true`
- Test: `plugins/catalogo_core/tests/ConfiguradorEvaluadorTest.php`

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

## Requirements — configuradores reutilizables (WU-11)

### Requirement: CFG-14 — Entidad Configurador

Un configurador (≈ clase de variantes de SAP) MUST tener `codigo` único
(1–20), `nombre` (1–100), `descripcion` opcional, `codigo_externo` opcional
(mismas reglas que OPG-12, único entre configuradores) y `activo`. Contiene:

- grupos (`catalogo_configurador_grupos`: `id_grupo`, `obligatorio`, `orden`,
  `cantidad_min`, `cantidad_max`, único por configurador);
- opcionales sueltos (`catalogo_configurador_opcionales`: `id_opcional`,
  `obligatorio`, `cantidad_min`, `cantidad_max`, único por configurador); un
  opcional que pertenece a algún grupo MUST rechazarse como suelto (misma regla
  que OPG-08);
- reglas (`catalogo_configurador_flujos`: `id_flujo`, único por configurador).

Los rangos (`cantidad_min`, `cantidad_max`) son **nulos = se hereda** (CFG-23);
si se informan, MUST cumplir `0 ≤ min ≤ max` y `max ≥ 1`. Las tablas son nuevas
y aditivas; sin FK en BD, cascada en la aplicación.

#### Scenario: Código único y opcional agrupado rechazado
- **GIVEN** un configurador `TOALLEROS`
- **WHEN** se guarda otro con el mismo código, o se añade como suelto un opcional que pertenece a un grupo
- **THEN** se rechaza sin guardar nada
- Test: `plugins/catalogo_core/tests/CatalogoConfiguradorModelTest.php`

### Requirement: CFG-15 — Un configurador por artículo, asignado explícitamente

Un artículo MUST tener como mucho un configurador
(`catalogo_articulo_configurador`, PK `referencia`). La asignación MUST ser
explícita por artículo: ningún configurador se aplica por familia ni por otro
criterio implícito. Asignar uno nuevo a un artículo que ya tiene otro MUST
sustituirlo solo si se pide de forma individual desde la ficha del artículo.

#### Scenario: Sin herencia por familia
- **GIVEN** el configurador C asignado en bloque a los artículos de la familia F
- **WHEN** se crea después un artículo nuevo en F
- **THEN** el artículo nuevo no tiene configurador
- Test: `plugins/catalogo_core/tests/CatalogoConfiguradorAsignacionTest.php`

### Requirement: CFG-16 — Asignación en bloque como acción puntual

La página del configurador MUST permitir asignarlo a una lista de referencias
y a los artículos actuales de una familia. Los artículos que ya tienen **otro**
configurador MUST saltarse y contarse en el resultado (nunca se sustituyen en
bloque); los que ya tienen este, no cuentan como cambio. MUST permitir también
quitar el configurador de un artículo. El resultado informa de asignados,
ya asignados y saltados.

#### Scenario: No pisa otro configurador
- **GIVEN** A sin configurador, B con C1 y D con C2
- **WHEN** se asigna C1 en bloque a A, B y D
- **THEN** A queda con C1, B no cambia (ya asignado) y D sigue con C2 (saltado)
- Test: `plugins/catalogo_core/tests/CatalogoConfiguradorAsignacionTest.php`

### Requirement: CFG-17 — El motor une configurador y asignaciones directas

`ConfiguradorLoader` MUST cargar, además de lo directo, los grupos, sueltos y
reglas del configurador **activo** del artículo, con un número fijo de
consultas (CFG-01 sigue valiendo). Unión:

- Grupos: los del configurador (en su `orden`) seguidos de los directos que no
  estén ya; si un grupo está en ambos, `obligatorio` es el **directo**.
- Sueltos: igual; si está en ambos, `obligatorio` es el **directo**.
- Rangos de cantidad (grupo y suelto): se resuelven campo a campo con CFG-23.
- Un configurador inactivo MUST ignorarse por completo.

Cada grupo y suelto del resultado MUST llevar `origen` ∈ {`configurador`,
`articulo`} (`articulo` cuando hay asignación directa). Añadir esta clave es
compatible con el contrato CFG-08.

#### Scenario: Lo directo gana
- **GIVEN** el configurador con el grupo G no obligatorio y el artículo con G asignado directamente como obligatorio
- **WHEN** se evalúa sin selección
- **THEN** G aparece una vez, `obligatorio = true`, `origen = articulo`, y hay error `obligatorio_sin_elegir`
- Test: `plugins/catalogo_core/tests/ConfiguradorLoaderTest.php`

### Requirement: CFG-18 — Página del configurador

`catalogo_core` MUST ofrecer `ventas_configuradores` (en el menú Catálogo:
lista y, con `?id=`, edición): cabecera; grupos (añadir, quitar,
obligatorio, orden); sueltos (añadir, quitar, obligatorio, máximo); reglas
(asignar una existente por código, quitar, crear una nueva ya asignada, enlace
a `ventas_flujos`); artículos (lista, añadir por referencia, quitar) y
asignación en bloque (CFG-16). Toda mutación MUST exigir POST y token CSRF;
borrar el configurador MUST exigir permiso de borrado y MUST quitarlo de todos
sus artículos.

- Test: `plugins/catalogo_core/tests/VentasConfiguradorControllerTest.php`

### Requirement: CFG-19 — Ficha del artículo

La pestaña Configurador (CFG-11) MUST mostrar un selector del configurador del
artículo (asignar, cambiar, quitar; POST + permiso de edición + CSRF). Lo que
viene del configurador MUST verse en **solo lectura** con enlace a
`ventas_configuradores`; lo directo sigue editable como hasta ahora. El simulador
MUST reflejar la unión (CFG-17).

- Test: `plugins/catalogo_core/tests/VentasArticuloConfiguradorTabTest.php`

### Requirement: CFG-20 — Copiar incluye el configurador

`copiar()` (CFG-10) MUST copiar también la asignación de configurador de A a B
cuando B no tiene ninguno, y contarla en el resultado (`configurador: 0|1`).
Si B ya tiene uno, MUST conservarlo.

- Test: `plugins/catalogo_core/tests/ArticuloOpcionalAsignacionServiceTest.php`

### Requirement: CFG-21 — Cascadas

Borrar un grupo, un opcional, una regla o un artículo MUST quitar sus filas de
las tablas del configurador y de `catalogo_articulo_configurador`. Borrar un
configurador MUST borrar sus filas y sus asignaciones a artículos, pero NO sus
grupos, opcionales ni reglas (son compartidos).

- Test: `plugins/catalogo_core/tests/CatalogoConfiguradorCascadeTest.php`

### Requirement: CFG-22 — tarifario muestra lo heredado

La celda de opcionales de `tarif_catalogo_view` MUST mostrar en solo lectura el
nombre del configurador del artículo y cuántos grupos y opcionales aporta, con
enlace a la ficha. Sigue editando solo lo directo.

- Test: `plugins/tarifario/tests/Controller/CatalogoOpcionalesCeldaTest.php`

### Requirement: CFG-23 — Rango de cantidad con herencia única

Toda cantidad tiene un rango `[min, max]` que se resuelve **campo a campo**: el
primer valor informado en el orden **artículo → configurador → base**, donde
base es el grupo (OPG-14) para el total de un grupo y el opcional (OVE-01) para
un suelto. Un valor nulo significa «se hereda». La excepción es el
`cantidad_max` directo de un suelto (`catalogo_articulo_opcional`), que ya
existe como `NOT NULL` (máximo por producto, v1.24.0) y por tanto siempre se
aplica. Un rango que, ya resuelto, quede con `min > max` MUST tomar `min = max`
y no romper la evaluación.

#### Scenario: Estrechar en el artículo
- **GIVEN** el grupo Baldas con unidades 1–6, su configurador sin rango y el artículo con máximo 4
- **WHEN** se resuelve el rango del grupo para ese artículo
- **THEN** es 1–4
- Test: `plugins/catalogo_core/tests/ConfiguradorLoaderTest.php`

### Requirement: CFG-24 — Unidades de un grupo

El total de un grupo es la **suma de las cantidades** elegidas en él. Si el
grupo tiene rango (resuelto con CFG-23) y es visible, el motor MUST añadir el
error `cantidad_grupo_fuera_de_rango` cuando hay algo elegido y el total queda
fuera de `[max(1, min), max]`; si `min ≥ 1` y no hay nada elegido, el error es
`obligatorio_sin_elegir` (el grupo pasa a obligatorio). Cubre los dos patrones
de SAP:

- grupo **exclusivo** con rango = característica de tipo + característica
  numérica de cantidad («3 baldas tipo A»); la cantidad del valor elegido puede
  llegar hasta el máximo del grupo aunque el opcional diga menos;
- grupo **no exclusivo** con rango = una numérica por valor + restricción
  sobre la suma («2 × A + 1 × B, entre 1 y 4»).

Cada grupo del resultado MUST exponer `cantidad_min`, `cantidad_max` (nulos si
no tiene rango) y `cantidad_total`. Añadir el código de error y las claves es
compatible con CFG-08.

#### Scenario: Baldas mezcladas fuera de rango
- **GIVEN** el grupo Baldas no exclusivo con unidades 1–4
- **WHEN** se eligen 3 de A y 2 de B
- **THEN** hay un error `cantidad_grupo_fuera_de_rango` para Baldas
- Test: `plugins/catalogo_core/tests/ConfiguradorEvaluadorTest.php`

### Requirement: CFG-25 — La cantidad como par característica = valor

Si un grupo **exclusivo** tiene `codigo_externo_cantidad` (OPG-14), los pares
(CFG-07) MUST incluir, además de `tipo = valor`, el par
`codigo_externo_cantidad = total` con `sin_equivalente_externo = false`, y el
par del valor deja de marcarse sin equivalente por su cantidad. Sin ese código,
o en grupos no exclusivos, el comportamiento es el actual (cantidad > 1 ⇒
`sin_equivalente_externo = true`).

#### Scenario: Tres baldas tipo A
- **GIVEN** Baldas exclusivo, `codigo_externo = BALDA_TIPO`, `codigo_externo_cantidad = BALDA_CANT`, y A con código externo `A`
- **WHEN** se eligen 3 de A
- **THEN** los pares son `BALDA_TIPO = A` y `BALDA_CANT = 3`, ambos con equivalente
- Test: `plugins/catalogo_core/tests/ConfiguradorEvaluadorTest.php`

### Requirement: CFG-26 — Rangos en la interfaz

La pestaña Configurador, la página del configurador y el editor del grupo MUST
permitir informar o vaciar los rangos de su nivel (vacío = se hereda) y mostrar
el valor efectivo. El simulador y el modal del TPV MUST pedir la cantidad
cuando el máximo resuelto sea mayor que 1 (por opcional o por grupo) y mostrar
el rango del grupo.

- Test: `plugins/catalogo_core/tests/VentasArticuloConfiguradorTabTest.php`, `plugins/tpvmod/tests/TpvmodConfiguradorTest.php`
