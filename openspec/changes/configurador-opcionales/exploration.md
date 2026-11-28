# Exploration: configurador-opcionales

Fecha: 2026-11-28 · Ownership: plugin-local (`catalogo_core`), con toques
consumidores en `tarifario` y `tpvmod` listados aparte.

## 1. Qué es un configurador en SAP (Variant Configuration, LO-VC / AVC)

| Pieza SAP | Qué hace |
|---|---|
| Material configurable (KMAT) | El artículo "padre" que se vende configurado; no tiene stock como tal. |
| Característica + valores (CT04) | Cada eje de la configuración (color, motor…) y sus valores permitidos; mono o multivalor; obligatoria o no. |
| Clase (tipo 300) | Agrupa las características que aplican a un material configurable. |
| Perfil de configuración (CU41) | Activa la configuración en el material y fija cuándo y cómo se configura (pedido, oferta…). |
| Dependencias de objeto (CU01) | Lógica entre valores: **precondiciones** (mostrar/ocultar un valor), **condiciones de selección** (hacer obligatorio), **procedimientos** (fijar o inferir un valor por defecto), **restricciones** (combinaciones prohibidas/compatibles entre varios objetos). |
| Tablas de variantes (CU60) | Combinaciones válidas en tabla, consultables desde las dependencias. |
| Precios de variante (VA00) | Recargos o descuentos según los valores elegidos (`$self.variant_condition`). |
| Editor de configuración | Interfaz en el pedido de venta: el usuario elige y el motor recalcula al momento lo visible, lo obligatorio, lo incompatible y el precio; **comprobación de consistencia** antes de guardar. |
| Configuración guardada | Los valores elegidos se guardan con la posición del documento y pasan a la lista de materiales (BOM) y la ruta de fabricación (super-BOM). |

## 2. Qué tiene ya `catalogo_core` (mapeo con SAP)

| SAP | `catalogo_core` hoy | Estado |
|---|---|---|
| Material configurable | Cualquier `articulo` con opcionales o grupos asignados | Implícito; no hay ningún flag. |
| Característica (eje) | `catalogo_opcional_grupos` (`exclusivo` = monovalor) | ✅ |
| Valores | `catalogo_opcionales` (+ M:N `catalogo_opcional_grupo_rel`, idiomas, imagen) | ✅ |
| Obligatoria | `catalogo_articulo_opcional(.obligatorio, cantidad_max)`, `catalogo_articulo_opcional_grupo(.obligatorio)` | ✅ |
| Cantidades | `cantidad_min/cantidad_max` del opcional + máximo por producto | ✅ |
| Dependencias | `catalogo_flujos` + condiciones (10 operadores cerrados, AND/OR) + acciones (`mostrar/ocultar/requerir/deshabilitar`), asignables a artículo/familia, detección de ciclos, import/export | ✅ modelo · ❌ **no hay editor de reglas** · ❌ **nadie las evalúa** |
| Procedimientos (valor por defecto) | — | ❌ (falta la acción `preseleccionar`) |
| Restricciones / incompatibilidades | Solo indirectas (`deshabilitar` con condición) | Parcial |
| Precio de variante | `catalogo_opcional_precios` por lista/tarifa, fijo o `%` | ✅ |
| Características descriptivas | `catalogo_caracteristicas` (ficha de producto por tarifa) | ✅ pero es *clasificación*, no configuración: no se mezcla. |
| Editor de configuración + consistencia | — | ❌ **es lo que falta** |
| Configuración guardada en documento | `tpvmod` guarda líneas de opcional bajo la línea padre | Lo hace el consumidor, no el core. |

## 3. Qué hay en `tarifario` y qué está duplicado

- `tarif_configurador_opcionales` **ya no existe** (borrado en el working tree de
  hoy; se fusionó en `tarif_catalogo_view` como celda htmx). Lo que queda es una
  **celda de asignación** (`htmx_opcionales*`, ~350 líneas en
  `controller/tarif_catalogo_view.php:1180-1530`): añadir/quitar opcionales a un
  artículo, crear uno rápido, editar nombre/precio/máximo inline y propagar o
  quitar un opcional en toda la familia.
  - Esa lógica es de dominio (asignación artículo↔opcional) y **no depende de la
    tarifa** salvo el precio mostrado y la lista de artículos de la familia.
- `tpvmod/lib/tpvmod_opcionales.php` reconstruye por su cuenta el árbol
  grupos/opcionales/obligatorio/exclusivo y valida los obligatorios
  (`tpvmod_validate_obligatorios_post`). Es un **motor de configuración a medias
  fuera del core**, y no evalúa flujos.
- El spec `flujos-condicionales` FLC-05 dice textualmente que el core **no**
  evalúa: lo hacen los consumidores. En la práctica ningún consumidor lo hace,
  así que hoy los flujos no tienen efecto.

## 4. Conflicto con decisiones anteriores

- 2026-09-13: el usuario decidió que el configurador de opcionales era
  **exclusivo de tarifario** y se devolvió desde catalogo_core
  (engram #756/#788). Esta petición lo **revierte de forma explícita**: el
  configurador pasa a ser nativo de `catalogo_core`.
- FLC-05 se tiene que **modificar**: el core pasa a evaluar (motor puro, sin
  escribir nada); los consumidores llaman al motor en vez de reimplementarlo.

## 5. Opciones

**A. Mover solo la celda de asignación** a catalogo_core (servicio +
pestaña en `ventas_articulo`). Barato, pero no es un configurador: sigue sin
motor, sin reglas efectivas ni consistencia.

**B. Motor de configuración nativo (recomendada).**
1. `Services/ConfiguradorService` (puro, sin escrituras): dada
   `(referencia, codtarifa|codlista, selección)` devuelve el **modelo de
   configuración** (grupos y opcionales con su estado
   visible/obligatorio/deshabilitado/preseleccionado tras aplicar los flujos en
   el orden FLC-06), los **errores de consistencia** (obligatorios sin elegir,
   exclusivo con >1, cantidades fuera de min/max, opcional deshabilitado
   elegido) y el **precio** (base + recargos fijos y `%`). Reutiliza
   `FlujoResolver`, `CatalogoPriceResolver` y los modelos existentes.
2. **Pestaña "Configurador" en `ventas_articulo`**: asignación de grupos y
   opcionales (la lógica que hoy vive en la celda de tarifario, movida a un
   servicio del core) + **simulador** (htmx: eliges y ves estado, errores y
   precio en vivo) — el "editor de configuración" de SAP.
3. **Editor de flujos** (página `ventas_flujos` / pestaña): hoy no existe UI.
4. Acción nueva `preseleccionar` (procedimiento SAP de valor por defecto).
   Vocabulario cerrado: cambio de spec explícito.
5. Consumidores: `tarifario` mantiene su celda pero delega en el servicio del
   core; `tpvmod` sustituye su árbol y su validación por el motor.

**C. B + configuración persistida** (tabla de configuración por línea de
documento, BOM/super-BOM). Fuera de alcance: no hay fabricación ni BOM en el
proyecto; `tpvmod` ya guarda las líneas de opcional. Se puede abrir después.

## 6. Alineación con SAP para sincronizar (añadido 2026-11-28)

Requisito nuevo del usuario: en algunos proyectos hay que **sincronizar valores
con SAP**. Entonces el modelo no solo tiene que parecerse a SAP: cada objeto
tiene que tener una clave SAP estable y una correspondencia 1:1.

### Modelo de datos de SAP VC (LO-VC clásico; AVC en S/4 usa los mismos objetos)

| Objeto SAP | Tabla | Clave | Notas |
|---|---|---|---|
| Característica | CABN (+ CABNT textos) | `ATNAM` (30) | Tipo CHAR/NUM; mono o multivalor; "entrada obligatoria"; valores permitidos. |
| Valor de característica | CAWN (+ CAWNT) | `ATNAM` + `ATWRT` (30) | **Un valor pertenece a una sola característica.** |
| Clase (tipo 300) | KLAH / KSML | nombre de clase | Lista de características que aplican. |
| Material configurable | MARA (KMAT) + KSSK | `MATNR` | Asignado a una clase. |
| Perfil de configuración | CUCO | material + perfil | Dónde se asignan dependencias globales. |
| Dependencias | CUKB / CUKN | nombre | Lenguaje propio: precondición, condición de selección, procedimiento, restricción. |
| Tablas de variantes | CUVTAB | nombre | Combinaciones válidas. |
| Precio de variante | condición VA00/VA01 + clave de variante (`VARCOND`) | clave | Importe fijo (VA00) o % (VA01) por lista de precios / área de ventas. |
| Configuración en el pedido | VBAP-CUOBJ → valores | `ATNAM` = `ATWRT` | En IDoc ORDERS05: segmentos E1CUCFG / E1CUVAL. |

Distribución de los datos maestros por IDoc: CHRMAS (características), CLSMAS
(clases), CLFMAS (clasificación), KNOMAS (dependencias), CNPMAS (perfil),
VTAMAS (tablas de variantes), COND_A (precios).

### Correspondencia con nuestro modelo y dónde no encaja

| Nuestro | SAP | Encaje |
|---|---|---|
| `catalogo_opcional_grupos` | Característica (`ATNAM`) | ✅ `exclusivo` = monovalor, `!exclusivo` = multivalor. **Falta la clave SAP** (no hay `ref_sap` en el grupo). |
| `catalogo_opcionales` | Valor (`ATWRT`) | ⚠️ **M:N grupo↔opcional (OPG-03) no existe en SAP**: allí el mismo valor en dos características son dos valores distintos. La clave del valor tiene que ser por pertenencia (grupo, opcional), no por opcional. |
| Opcional suelto (sin grupo) | — | ❌ En SAP todo valor cuelga de una característica. Habría que mapearlo a una característica propia (sí/no) o prohibirlo en artículos sincronizados. |
| `cantidad_min/max` y máximo por producto | — | ❌ SAP no tiene cantidad por valor; sería una característica numérica aparte. |
| Asignación a artículo (+ obligatorio) | Clase del KMAT + "entrada obligatoria" / condición de selección | ✅ por artículo. |
| Precio por tarifa fijo / % | VA00 / VA01 por lista | ✅ si cada valor tiene su clave de variante. |
| `catalogo_flujos` | Dependencias | ⚠️ Nuestro vocabulario cerrado es un subconjunto. Precondición ≈ `mostrar/ocultar`, condición de selección ≈ `requerir`, procedimiento ≈ `preseleccionar`, restricción ≈ `deshabilitar`. No se traducen bien en ambos sentidos al lenguaje de SAP. |
| Idiomas | CABNT / CAWNT | ✅ |
| `tarif_opcional_ext.ref_sap` | `ATWRT` | ⚠️ Vive en una tabla "ext" de tarifario, es por opcional (no por pertenencia) y es texto libre. |

### Consecuencias para el diseño

1. Los grupos pasan a ser la **característica de configuración**, con un código
   SAP (`ATNAM`).
2. El **valor configurable es la pertenencia** grupo↔opcional y lleva su propia
   clave SAP (`ATWRT`). El opcional se queda como "maestro" de nombre, imagen y
   precio por defecto. Así se conserva la M:N actual y se exporta 1:1.
3. Los opcionales sueltos y las cantidades se marcan como **"no sincronizable"**
   (o se modelan como característica sí/no / numérica), con aviso en la
   exportación. No se pierden en silencio.
4. Las **dependencias no se sincronizan en este change** (o solo se exporta su
   descripción). El configurador del core las evalúa en local.
5. El motor y las líneas de documento hablan en pares `ATNAM`=`ATWRT`. Es el
   mismo formato que la configuración de un pedido en SAP, así que exportar un
   pedido configurado es directo.

## 7. Riesgos

- `tpvmod` cambia de comportamiento al empezar a aplicar los flujos: un flujo
  hoy inerte pasará a ocultar o exigir cosas en el TPV. Mitigación: bandera
  `activo` de cada flujo ya existe; migración no toca flujos; avisar en el
  release.
- Working tree con cambios sin commitear en `catalogo_core` y `tarifario`
  (eliminación de la relación familia-opcional de hoy). Hay que cerrarlos y
  commitearlos antes de aplicar este change.
- Porcentajes: el precio `%` se calcula sobre el precio base del artículo en la
  tarifa; mantener la semántica de `OpcionalPriceUnificationTest`.
- Rendimiento: el motor debe cargar todo con un número fijo de consultas
  (mismo criterio que FLC-05).
