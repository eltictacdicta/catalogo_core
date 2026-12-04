# Proposal: configurador-intercambio

## Intent

Poder **cargar y descargar la estructura de un configurador** (grupos, valores,
artículos) con un fichero Excel, y que un opcional de un grupo pueda equivaler a
**varios pares característica = valor** de un sistema externo.

El primer uso es traer configuradores de SAP: la herramienta `configuradores-sap`
(fuera de este plugin, solo lectura sobre SAP) genera el fichero, el usuario lo
revisa y lo importa aquí. El formato no menciona SAP: sirve igual para copiar
configuradores entre proyectos que no usan SAP.

## Datos que lo motivan (2026-12-03, configurador `ABT` real)

- SAP: 284 características y 2.290 valores, la mayoría técnicas o de
  documentación. Importarlo entero da un configurador inmanejable → el fichero
  lleva **solo lo que el usuario elige**.
- Los 18 opcionales que se venden en los artículos `ABT` casi no tienen
  equivalente directo en SAP (2 en la lista de materiales, ninguno es un valor
  de característica).
- Un opcional equivale a **varios** pares: `380V/3ph/60Hz` es
  `E_TENSI = 380`, `E_NUM_FASES = 02`, `E_FRECU = 02`. Hoy una pertenencia
  guarda un solo par (`catalogo_opcional_grupo_rel.codigo_externo`).
- 9 de los 14 modelos de SAP existen como artículos con la misma referencia.
- En FSFramework hay 0 configuradores, 881 opcionales y 15.022 relaciones
  artículo–opcional cargadas desde Excel; los precios difieren de SAP en 113 de
  216 casos comparables.

## Decisiones del usuario (2026-12-03)

- **Primera carga crea; las siguientes solo añaden lo nuevo** y anotan las
  diferencias en un log. Nunca se pisa ni se borra nada que ya exista en
  FSFramework.
- **El import del configurador no toca precios ni traducciones.** Los precios
  siguen entrando por el Excel de opcionales y se comparan con SAP con el
  comprobador de `configuradores-sap`.
- Las asignaciones directas artículo–opcional siguen mandando (CFG-17); el
  configurador solo completa.
- Nombre genérico: equivalencias / código externo, nunca "SAP" en el plugin.

## Scope

1. **Equivalencias externas de una pertenencia** (tabla nueva
   `catalogo_opcional_grupo_equivalencias`): lista ordenada de pares
   `caracteristica = valor`. Si existen, el motor (CFG-07) las emite en lugar
   del par único. Sin equivalencias, nada cambia.
2. **Paquete de configurador** (Excel, hojas `Configuradores`, `Grupos`,
   `Valores`, `Articulos`): lectura, plan puro (simulación), aplicación y
   log de diferencias y rechazos.
3. **Exportación** del mismo formato desde la base de datos.
4. **Página `ventas_configuradores`**: exportar, simular e importar, con el log
   en pantalla y descargable.

## Fuera de alcance

- **Flujos (dependencias)**: el fichero no los lleva en este change. Las
  dependencias de SAP de `ABT` son de selección de piezas de fabricación, no de
  venta, y el import de flujos por código (FLC-08) ya existe como servicio; se
  conectará al paquete en otro change cuando haya reglas de venta que traer.
- **Crear opcionales**: un valor cuyo opcional no existe se rechaza al log; el
  opcional se da de alta con su precio por el Excel de opcionales.
- Borrar o desasignar desde el fichero.
- Sincronización automática con SAP.

## Approach

- `Services/ConfiguradorPaquete*`: lector (Excel → filas normalizadas),
  planificador **puro** (filas + estado actual → acciones + log), aplicador
  (acciones → modelos existentes) y exportador.
- El estado actual se lee con un número fijo de consultas, solo para los
  códigos del fichero.
- La simulación es el plan sin aplicar: misma salida que la importación real.
- `configuradores-sap` (Python, otro repositorio) genera el fichero; no forma
  parte de este SDD.
