# Proposal: configurador-opcionales

## Intent

Tener en `catalogo_core` un **configurador de opcionales nativo**, al estilo de
la configuración de variantes de SAP: un motor que, para un artículo, una
tarifa y una selección, dice qué se puede elegir, qué es obligatorio, qué no
cuadra y cuánto cuesta; una interfaz para montarlo y probarlo en la ficha del
artículo; y que todos los consumidores (`tarifario`, `tpvmod`) usen ese mismo
motor en vez de reimplementarlo.

Revierte de forma explícita la decisión del 2026-09-13 ("el configurador es
exclusivo de tarifario"): la petición del 2026-11-28 lo hace nativo del core.

## Decisiones del usuario (2026-11-28)

- Alcance: **motor + UI** (simulador y editor de flujos). Sin configuración
  persistida por línea de documento.
- `tarifario`: la celda de opcionales de `tarif_catalogo_view` **delega** en un
  servicio de `catalogo_core` y se queda como UI fina.
- `tpvmod`: pasa a usar el motor **en este change**.

## Alineación con SAP (decisión del usuario, 2026-11-28)

- **Sin sincronización en este change.** Hoy el software funciona como BIM y
  reproduce opcionales que ya están configurados en SAP; en el futuro podría
  ser el maestro. Tampoco está decidido el canal (Excel, OData, IDoc).
- El objetivo es **reproducir las entidades de SAP de forma fácil y eficiente**,
  con un modelo que sirva igual cuando se use **solo como ERP**, sin SAP.
- Por eso el modelo toma la forma de SAP sin depender de SAP (ver la
  exploración, §6). Los campos de enlace se llaman **`codigo_externo`** (no
  `codigo_sap`): sirven para SAP o para cualquier otro sistema.
  - **grupo = característica**: `exclusivo` = monovalor. Se añade
    `codigo_externo` opcional (≈ `ATNAM`, varchar 30).
  - **valor = pertenencia grupo↔opcional** (`catalogo_opcional_grupo_rel`): se
    añade `codigo_externo` opcional (≈ `ATWRT`, varchar 30). Se mantiene el M:N
    actual: el mismo opcional en dos grupos son dos valores, como en SAP.
  - El **opcional** sigue siendo el maestro de nombre, imagen, idiomas y precio.
  - **Opcionales sueltos y cantidades** se mantienen (son útiles en modo ERP).
    Se marcan como "sin equivalente externo" para que una futura exportación avise
    en vez de perderlos.
  - El motor expresa la selección como pares **característica = valor**
    (código externo si lo hay, si no el código interno): es el mismo formato que la
    configuración de un pedido en SAP, y no cuesta nada en modo ERP.
- **Reproducir rápido**: en la pestaña Configurador, **copiar la configuración
  de otro artículo** (grupos, opcionales, obligatorios, máximos), además de la
  propagación a la familia que ya existe. Las *clases* de SAP (plantillas de
  características reutilizables) se dejan para otro change si copiar no basta.

## Scope

Change híbrido; el beneficiario es `catalogo_core` y el SDD vive aquí. Los
toques a `tarifario` y `tpvmod` van como unidades de trabajo propias en
`tasks.md`.

### catalogo_core

1. **`Services/ConfiguradorService`** (puro, no escribe):
   `modelo(referencia, codtarifa, seleccion)` →
   - grupos y opcionales asignados al artículo con su estado tras aplicar los
     flujos aplicables (`FlujoResolver`, orden FLC-06, una sola pasada):
     `visible`, `obligatorio`, `deshabilitado`, `preseleccionado`;
   - **errores de consistencia**: obligatorio sin elegir, grupo exclusivo con
     más de un valor, cantidad fuera de `cantidad_min`/máximo por producto,
     opcional oculto o deshabilitado elegido, opcional que no es del artículo;
   - **precio**: base del artículo en la tarifa + recargos fijos o `%` de cada
     opcional elegido × cantidad (`CatalogoPriceResolver`, misma semántica que
     hoy).
   Número fijo de consultas, independiente del número de opcionales.
2. **`Services/ArticuloOpcionalAsignacionService`**: añadir/quitar opcional y
   grupo, marcar obligatorio, fijar máximo por producto, crear opcional rápido,
   propagar/quitar en los artículos de una familia. Es la lógica que hoy está
   en `tarif_catalogo_view` (`mutar_opcional`, `crear_opcional_rapido`,
   `guardar_campo_opcional`), movida conservando validaciones y mensajes.
3. **La pestaña "Opcionales" de `ventas_articulo` pasa a ser "Configurador"**
   (htmx 4 + Alpine CSP, CSRF en toda mutación): su asignación actual delega en
   el servicio 2 y gana máximo, alta rápida y copiar; se añade un
   **simulador** que llama al motor y repinta estado, errores y precio en vivo
   para la tarifa elegida.
4. **Editor de flujos**: página `ventas_flujos` (lista + edición de condiciones,
   acciones y asignaciones a artículo/familia) sobre los modelos existentes;
   enlace desde la pestaña Configurador a los flujos del artículo.
5. **Acción nueva `preseleccionar`** en el vocabulario cerrado de flujos
   (procedimiento de SAP: valor por defecto). Modifica FLC-03.
6. **Modificar FLC-05**: el core expone *y evalúa* (motor puro); los
   consumidores llaman al motor.

### tarifario

- `tarif_catalogo_view::htmx_opcionales*` delega en
  `ArticuloOpcionalAsignacionService`; se borra la lógica duplicada. Misma UI,
  mismos endpoints, mismos mensajes.

### tpvmod

- `tpvmod_opcionales_for_articulo` y `tpvmod_validate_obligatorios_post` pasan
  a usar `ConfiguradorService`: el TPV aplica flujos, exclusivos, min/max y
  precio igual que el simulador. Se mantiene el fallback actual cuando
  `catalogo_core` no está activo.

## Fuera de alcance

- Cualquier sincronización con SAP (importación, exportación, API, IDoc) y la
  traducción de flujos a dependencias de SAP.
- Clases de configuración (plantillas de grupos reutilizables).
- Configuración guardada por línea de documento, BOM / super-BOM, rutas.
- Tablas de variantes (CU60) y restricciones multi-objeto generales: las
  incompatibilidades se expresan con `deshabilitar` + condición.
- Mezclar `catalogo_caracteristicas` (ficha descriptiva) con la configuración.
- Flag explícito de "artículo configurable": un artículo es configurable si
  tiene opcionales o grupos asignados.

## Approach

- **Motor puro y testeable**: el servicio recibe los datos ya cargados por un
  pequeño *loader* (consultas en lote) y la evaluación es una función sobre
  arrays, así los tests unitarios no necesitan BD.
- **Evaluación**: estado base desde las asignaciones → aplicar flujos en orden
  FLC-06 (el último gana) evaluando condiciones contra la selección →
  aplicar `preseleccionar` solo si el usuario no ha elegido nada en ese sujeto
  → validar → precio. Sin iteración hasta punto fijo: los ciclos ya se rechazan
  al guardar (FLC-07).
- **Contrato estable** del resultado (array documentado) que usan simulador,
  tarifario y tpvmod; test de contrato.
- TDD estricto (`config.yaml: strict_tdd: true`).

## Riesgos

- **Cambio de comportamiento en el TPV**: flujos activos hoy inertes empezarán
  a ocultar/exigir opcionales. Se avisa en el release; se puede desactivar
  cada flujo con `activo`.
- **Working tree sucio** en `catalogo_core` y `tarifario` (eliminación de la
  relación familia-opcional, 2026-11-28): commitear antes de aplicar.
- Regresión de precio `%`: cubrir con los tests existentes de unificación de
  precios + casos nuevos del motor.

## Ampliación (2026-11-28): configuradores reutilizables (WU-11)

### Por qué

En SAP un configurador (la *clase* de variantes) se define una vez y lo usan
muchos productos: si le añades una característica, todos la tienen. Aquí la
configuración se monta artículo a artículo, y «copiar» o «propagar» hacen copias
que no siguen al original. Hace falta el objeto **Configurador**.

### Decisiones del usuario

- Las **reglas varían por producto**: el configurador lleva las reglas de la
  gama y cada artículo puede tener las suyas, que **ganan** (orden
  configurador → artículo).
- **Nada se asigna por familia.** SAP asigna la configuración material a
  material; la herencia por familia resta versatilidad (mismo motivo por el que
  hoy se quitó la relación opcional–familia).
  - El configurador se asigna **solo a artículos**, de forma explícita.
  - Para no ir uno a uno, la página del configurador permite **asignarlo en
    bloque** (p. ej. a los artículos actuales de una familia) como **acción
    puntual**, no como herencia: los artículos que entren después no lo reciben.
  - El editor de reglas **deja de ofrecer la asignación a familias**. El motor
    sigue leyendo las que existan (hoy ninguna) para no romper nada.
- Sin «quitar herencia»: si un producto no debe ver un grupo del configurador,
  se le pone una regla propia «ocultar».

### Decisiones confirmadas

- **Un configurador por artículo**, como en SAP (un material configurable
  tiene una clase de variantes). Lo propio del producto va en sus asignaciones
  directas.
- **Rango de unidades por grupo** (p. ej. «Baldas» entre 1 y 6), simétrico a
  SAP: grupo exclusivo + rango = característica de tipo + numérica de cantidad;
  grupo no exclusivo + rango = numéricas por valor + restricción de suma. Código
  externo de la cantidad en el grupo para exportar `BALDA_CANT = 3`.
- **Una regla de herencia para mantenerlo fácil**: cada nivel guarda solo lo
  que cambia (vacío = se hereda), orden artículo → configurador → base.

### Alcance de WU-11

- Modelo: `catalogo_configuradores` (código, nombre, descripción,
  `codigo_externo` ≈ clase SAP, activo) con sus grupos (obligatorio, orden),
  sus opcionales sueltos (obligatorio, máximo) y sus reglas; asignación
  `catalogo_articulo_configurador` (una fila por artículo).
- Motor: el cargador une configurador + asignaciones directas; lo directo gana
  (obligatorio, máximo). Reglas en orden familia (heredadas) → configurador →
  artículo.
- Páginas `ventas_configuradores` / `ventas_configurador` (cabecera, grupos,
  sueltos, reglas, artículos, asignación en bloque).
- Ficha del artículo: selector de configurador; lo heredado se ve en solo
  lectura con enlace al configurador; lo propio sigue editable.
- `ventas_flujos`: el panel «Familias» se sustituye por «Configuradores».
- Copiar configuración (CFG-10) copia también el configurador si el destino no
  tiene uno.
- tarifario: la celda de opcionales muestra en solo lectura lo que viene del
  configurador (sigue editando solo lo directo). tpvmod: sin cambios (usa el
  motor).
- Corrección: `FlujoResolver` no debe convertir con `(array)` un `select()` que
  devuelve false.

### Fuera de alcance de WU-11

- Configurador en exportaciones/importaciones Excel/CSV de opcionales.
- Varios configuradores por artículo y configuradores anidados.
- Asignación automática por familia o por cualquier otro criterio.

## Próximo paso

Hecho: specs, design y tasks de WU-1..WU-10 (aplicados). WU-11 (configuradores):
specs CFG-14..CFG-26, OPG-14 y FLC-04/06/10 modificados, design AD-9..AD-14 y tasks
WU-11; aplicar tras la revisión del plan. Después, WU-10.2 (archive).
