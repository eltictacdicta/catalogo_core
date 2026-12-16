# Delta for configurador-opcionales

## ADDED Requirements

### Requirement: CFG-33 — Orden mixto de grupos y sueltos

Los sueltos de un configurador MUST tener un `orden` opcional que comparte
escala con `catalogo_configurador_grupos.orden`. El resultado del evaluador
MUST incluir `elementos`: los grupos y sueltos por ese orden (a igual orden, el
grupo primero); lo que no tiene orden va después, primero los grupos y luego
los sueltos, como antes. Los sueltos seguidos MUST compartir un bloque. Un
suelto directo del artículo que también está en el configurador MUST conservar
el orden del configurador. `grupos` y `sueltos` MUST mantenerse para los
consumidores existentes. El simulador MUST pintar según `elementos`.

#### Scenario: «Potencia» al final
- **GIVEN** un grupo con orden 20, sueltos con orden 10, 30 y 40 y «Potencia» con orden 90
- **WHEN** se evalúa
- **THEN** `elementos` es: suelto 10, grupo 20, sueltos 30+40, «Potencia», y después lo que no tiene orden

- Test: `plugins/catalogo_core/tests/ConfiguradorEvaluadorTest.php`, `plugins/catalogo_core/tests/ConfiguradorLoaderTest.php`

### Requirement: CFG-34 — Desglose del configurador en la ficha

La pestaña de opcionales del artículo MUST mostrar, si tiene configurador, el
desglose de lo que ve el artículo: grupos y sueltos en el orden de CFG-33 y los
opcionales visibles de cada grupo. Lo que una regla oculta en el artículo
(grupo u opcional) MUST NOT listarse ni contarse. El llamador MAY pintar los
sueltos del artículo con su propia plantilla editable (`editables`), en su sitio. El parcial `partials/articulos/configurador_desglose.html.twig`
MUST poder reutilizarse sin precios (`con_precios: false`).

- Test: `plugins/catalogo_core/tests/ConfiguradorDesgloseViewTest.php`

### Requirement: CFG-35 — Lista única de opciones en la ficha

La pestaña de opcionales MUST mostrar una sola lista (la de CFG-34, también sin
configurador): cada grupo u opcional aparece una vez. Lo asignado al artículo
MUST llevar sus controles (unidades, mínimo/máximo, obligatorio, composición,
quitar) en esa misma fila; lo que solo aporta el configurador MUST indicarlo y
enlazar al configurador. Lo asignado que el desglose no muestra (grupo sin
opcionales activos, opcional inactivo) MUST seguir apareciendo con sus controles.
La lista MUST tener una sola columna de precio: lo que cuesta en este artículo
con la lista por defecto (si va por porcentaje, sobre el PVP del artículo, con
el porcentaje debajo).
Los selectores de «Añadir grupo» y «Añadir opcional suelto» MUST poder filtrarse
por código o nombre, sin jQuery.

- Test: `plugins/catalogo_core/tests/OpcionalesListaViewTest.php`, `plugins/catalogo_core/tests/VentasArticuloConfiguradorTabTest.php`

### Requirement: CFG-36 — Ordenar y cambiar de grupo desde un artículo

`OrdenOpcionalesArticulo` MUST guardar, todo o nada, el orden de grupos y sueltos
que ve un artículo y los cambios de un opcional de grupo. El orden de lo que es
del configurador se guarda en él; el de los miembros, en el grupo; el de lo que
solo tiene el artículo, en `orden` de `catalogo_articulo_opcional` y
`catalogo_articulo_opcional_grupo` (vacío = al final, como antes).

- Si otros artículos ganan o pierden el opcional, o se pierde un código externo,
  MUST devolver los avisos sin escribir nada hasta que se confirme.
- Al sacarlo de un grupo del configurador MUST quedar suelto en el configurador.
- Entre grupos, el código externo MUST conservarse como equivalencia (CFG-27) y
  restaurarse si vuelve a su grupo.
- Una lista que no coincide con lo que hay ahora MUST rechazarse.
- En el mismo guardado MAY ocultar o mostrar opcionales solo en ese artículo, con
  las reglas `OCU_`/`MOS_` y sin quitar asignaciones; si otra regla lo impide, no
  se guarda nada.
- También MAY pasar un grupo de «elige uno» a «varios» o al revés. Es del grupo:
  si otros artículos lo usan MUST avisar antes.
- También MAY cambiar la `referencia` de un opcional (REF-04: única, hasta 18
  caracteres; vacía la quita); si no es válida o es de otro, MUST NOT guardarse nada.
- También MAY cambiar el mínimo, el máximo (CFG-23) y `obligatorio` de un grupo o
  un suelto. Se guardan en la asignación directa del artículo si la tiene; si no,
  en la de su configurador, avisando antes si tiene otros artículos. Un mínimo
  mayor que el máximo resuelto MUST rechazarse. Las unidades de un opcional dentro
  de un grupo son las suyas (`catalogo_opcionales`): MUST avisarse de los demás
  artículos que lo tienen.

- Test: `plugins/catalogo_core/tests/OrdenOpcionalesArticuloTest.php`

## REMOVED Requirements

### Requirement: OPG-08 — migración de sueltos agrupados

`CatalogLegacyTableMigration::migrateGroupedOptionalAssignments()` se elimina:
convertía cada suelto de un opcional agrupado en el grupo asignado al artículo
y borraba el suelto. Contradice OPG-11 y, al correr en el chequeo de arranque
tras la versión 1.32.0, borró 876 asignaciones reales y asignó 17.688 grupos
«Potencia» de otros configuradores (2026-12-09). Ninguna migración MUST
convertir ni borrar asignaciones sueltas por pertenecer a un grupo.

- Test: `plugins/catalogo_core/tests/Services/CatalogLegacyTableMigrationTest.php`, `plugins/catalogo_core/tests/Integration/CatalogoOpcionalGroupMigrationTest.php`
