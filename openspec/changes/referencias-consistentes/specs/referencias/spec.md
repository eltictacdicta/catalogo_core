# Delta spec: referencias (nuevo dominio)

## ADDED Requirements

### Requirement: REF-01 — Identidad del artículo

Un artículo MUST tener `id` (entero, único, asignado automáticamente, nunca
editable ni reutilizado) y `referencia` (clave primaria, varchar(18), obligatoria,
única, editable). La `referencia` es el número de SAP y el SKU de WooCommerce.

#### Scenario: El id no cambia al corregir la referencia
- **GIVEN** el artículo `id = 7`, referencia `ABC`
- **WHEN** su referencia se cambia a `ABC-1`
- **THEN** sigue teniendo `id = 7`
- Test: `plugins/catalogo_core/tests/ArticuloReferenciaTest.php`

### Requirement: REF-02 — Renombrar sin dejar huérfanos

`articulo::set_referencia()` MUST dejar todas las relaciones apuntando a la nueva
referencia: las tablas con clave foránea por la cascada y las demás
(`catalogo_articulo_opcional_grupo`, `catalogo_articulo_configurador`,
`tarif_articulo_precios`, `articulosprov`) explícitamente. Las líneas de
documentos de venta MUST conservar la referencia histórica. MUST rechazar el
cambio si la referencia nueva ya existe, está vacía, supera 18 caracteres o si las
claves foráneas de la base de datos no están activas, sin modificar nada.

#### Scenario: Grupos y configurador siguen al artículo
- **GIVEN** un artículo con grupos de opcionales y configurador
- **WHEN** se renombra
- **THEN** conserva grupos y configurador con la nueva referencia
- Test: `plugins/catalogo_core/tests/ArticuloReferenciaTest.php` + prueba contra MariaDB

#### Scenario: Ninguna tabla nueva queda fuera
- **GIVEN** el esquema completo de los plugins activos
- **WHEN** se buscan columnas `referencia` que apunten a artículos
- **THEN** cada una tiene clave foránea con `ON UPDATE CASCADE`, o está en la lista explícita de `set_referencia()`, o en la lista de históricos (líneas de documentos)
- Test: `plugins/catalogo_core/tests/ReferenciaCoberturaTest.php`

### Requirement: REF-03 — Una sola fuente del número de SAP del artículo

La `referencia` MUST ser el único número de SAP del artículo. `tarif_articulos.ref`
MUST dejar de editarse y mostrarse como dato propio; donde se mostraba «Ref SAP»
MUST mostrarse la referencia.

### Requirement: REF-04 — Identidad del opcional

Un opcional MUST tener `id` (interno), `codigo` (interno, único, generado, **no
editable** y no visible) y `referencia` (varchar(18), única si la tiene, no
obligatoria, editable: la REF / SKU). Un opcional sin referencia la guarda como
`NULL`, nunca vacía ni rellena con el código. Las reglas MUST seguir apuntando por `codigo`, de modo que
corregir la `referencia` nunca afecte a una regla.

#### Scenario: Corregir la referencia no rompe reglas
- **GIVEN** una regla que oculta el opcional `OPC0003`, cuya referencia es `R-1`
- **WHEN** la referencia pasa a `R-2`
- **THEN** la regla sigue aplicándose al mismo opcional
- Test: `plugins/catalogo_core/tests/OpcionalReferenciaTest.php`

### Requirement: REF-05 — Importaciones por id + referencia

Las importaciones de artículos y opcionales MUST exigir las columnas `id` y
`referencia`, ambas sin valores repetidos dentro del fichero. Una fila con `id`
existente MUST actualizar ese objeto y, si su `referencia` cambia, renombrarla con
REF-02 (artículos) o actualizarla (opcionales). Una fila sin `id` MUST crear el
objeto si la referencia no existe, y rechazarse si ya existe. Una referencia que
ya usa otro objeto MUST rechazar la fila. Las filas rechazadas MUST aparecer con su
motivo sin impedir el resto. En opcionales, una fila con `id` MAY traer la
`referencia` vacía: se actualiza sin cambiarla; sin `id` ni referencia MUST rechazarse.

#### Scenario: Corregir una referencia por importación
- **GIVEN** el artículo `id = 7`, referencia `ABC`
- **WHEN** se importa una fila `id = 7`, `referencia = ABC-1`
- **THEN** el artículo pasa a `ABC-1` y conserva todas sus relaciones
- Test: `plugins/catalogo_core/tests/ArticuloExcelImportWizardTest.php`

#### Scenario: Referencia repetida en el fichero
- **GIVEN** dos filas con la misma referencia
- **WHEN** se importa
- **THEN** las dos se rechazan con «referencia repetida en el fichero»
- Test: `plugins/catalogo_core/tests/ArticuloExcelImportWizardTest.php`

### Requirement: REF-06 — Migración sin inventar datos

La migración MUST: añadir `id` y rellenarlo; crear `catalogo_opcionales.referencia`
copiando `ref_sap` y, donde no haya, dejarla sin valor. Las que una versión
anterior rellenó con el código generado (igual al `codigo` y de 12 letras
minúsculas o cifras) MUST vaciarse (decisión del usuario, 2026-12-16). La referencia de artículos
no cambia de tipo (varchar 18). Las referencias vacías o
repetidas MUST quedar en el informe de auditoría y la restricción de unicidad
correspondiente MUST activarse solo cuando no quede ninguna. MUST ser idempotente.

- Test: `plugins/catalogo_core/tests/Services/ReferenciasMigrationTest.php` + ensayo en copia de la base de ddev

### Requirement: REF-07 — Un texto no es una referencia de opcional

Un código con cifras y alguna letra minúscula («220V/1ph/60Hz») MUST NOT guardarse
como referencia de un opcional al importar (Excel, JSON, CSV, SAP); la «x» entre
cifras pasa a «X» («4600x0018» → «4600X0018»). Lo escrito a mano no se limita.
Decisión del usuario, 2026-12-16; los códigos de solo letras no se tocan.

- El código descartado SHOULD quedar en `codigo_importado` (interno, no se enseña) y
  el Excel MUST reconocer por él el opcional al reimportarlo, aunque cambie el precio.
- CSV: sin `id_opcional` la fila se rechaza; con él se avisa y conserva la que tenía.
- Al actualizar, las referencias ya guardadas que no valen MUST quitarse **una sola
  vez** por instalación. Si otro opcional tiene el mismo nombre, el código se añade
  al nombre y a sus traducciones para distinguirlos.

- Test: `plugins/catalogo_core/tests/Services/ReferenciaOpcionalTest.php`,
  `plugins/tarifario/tests/Integration/OpcionalExcelReferenciaInvalidaTest.php`
