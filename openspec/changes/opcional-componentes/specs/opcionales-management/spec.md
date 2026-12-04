# Delta for opcionales-management

## ADDED Requirements

### Requirement: OCO-01 — Composición de un opcional

Un opcional MAY tener una **composición**: un `tipo` (`lote` o `alternativa`)
y una lista ordenada de componentes `referencia` + `cantidad` (entero ≥ 1).
`lote` significa todas las piezas a la vez; `alternativa`, una de ellas (la
cantidad es la de esa pieza). Una referencia MUST NOT repetirse en la misma
composición. Guardar la composición MUST reemplazar la anterior; una lista
vacía la quita.

La **clave** de una composición MUST ser independiente del orden y de cómo se
escribió: `tipo` + componentes ordenados por referencia en mayúsculas con su
cantidad (`lote:705X16*2,705X17*2`). Dos opcionales con la misma clave son el
mismo lote.

#### Scenario: Guardar y leer un lote
- **GIVEN** el opcional 7 sin composición
- **WHEN** se guarda `lote` con `705X16 × 2` y `705X17 × 2`
- **THEN** se lee la misma lista en el mismo orden y su clave es `lote:705X16*2,705X17*2`
- Test: `plugins/catalogo_core/tests/OpcionalComponentesTest.php`

#### Scenario: Composición no válida
- **GIVEN** un tipo desconocido, una cantidad 0 o una referencia repetida
- **WHEN** se guarda
- **THEN** se rechaza y no se escribe nada
- Test: `plugins/catalogo_core/tests/OpcionalComponentesTest.php`

#### Scenario: Buscar por clave
- **GIVEN** el opcional 7 con `lote` 705X17 × 2 + 705X16 × 2
- **WHEN** se buscan opcionales con la clave de `lote` 705X16 × 2 + 705X17 × 2
- **THEN** se obtiene el 7 (el orden no cuenta) y no los que tienen otras cantidades
- Test: `plugins/catalogo_core/tests/OpcionalComponentesTest.php`

### Requirement: OCO-02 — Cascada

Borrar un opcional MUST borrar su composición, y «Eliminar todos» MUST vaciar
la tabla en la misma transacción (`catalogo_opcional::DEPENDENT_TABLES`).

- Test: `plugins/catalogo_core/tests/OpcionalComponentesTest.php`, `plugins/catalogo_core/tests/VentasOpcionalesDeleteAllTest.php`

### Requirement: OCO-03 — Ver la composición en el artículo

La tabla de opcionales sueltos de la ficha del artículo MUST mostrar bajo el
nombre la composición de cada opcional que la tenga: «Lote» con
`cantidad × pieza` unidas por «+», o «Una de» con las piezas unidas por «/».
Las composiciones se leen con una sola consulta para todos los opcionales del
artículo (`para_opcionales()`).

- Test: `plugins/catalogo_core/tests/OpcionalComponentesTest.php`

## Fase 1 de «lotes como grupos» (decisión del usuario, 2026-12-04)

Un lote se comporta como un grupo «todo o nada» con su PROPIO precio (el de la
tarifa); la suma de las piezas solo sirve para comparar. Una alternativa es un
grupo exclusivo. El lote sigue siendo un opcional (lleva el precio por lista y
por artículo que ya existe) y su composición son sus miembros.

### Requirement: OCO-04 — Elegir un lote elige sus piezas

El configurador MUST exponer en cada nodo `composicion` (lote, alternativa o
nulo) y `componentes`. Al elegir un lote, su línea MUST llevar las piezas ×
la cantidad elegida, y el importe MUST ser el del lote.

- Test: `tests/ConfiguradorEvaluadorTest.php`, `tests/ConfiguradorLoaderTest.php`

### Requirement: OCO-05 — Editar las piezas

En la ficha del artículo se MUST poder escribir las piezas de un opcional
(«705X16=2, 705X17=2») y su tipo; el texto vacío quita la composición; una
alternativa necesita dos piezas.

### Requirement: OCO-06 — Desglosar un lote

Desglosar MUST sustituir el lote, solo en ese artículo, por sus piezas como
opcionales sueltos con su cantidad como máximo, cada una a su propio precio.
Las piezas que no existen se crean (referencia = pieza) sin precio, y se avisa.
El opcional del lote no se borra.

### Requirement: OCO-07 — Alternativa a grupo exclusivo

Convertir MUST sustituir la alternativa, solo en ese artículo, por un grupo
exclusivo `ALT<id>` (uno por alternativa, reutilizado por los demás artículos)
con una pieza por valor; las piezas nuevas toman el precio de la alternativa y
el grupo hereda el «obligatorio» del artículo.

- Test: `tests/Integration/OpcionalComposicionServiceTest.php`

## Fases 2 y 3 (2026-12-04)

### Requirement: OCO-08 — La importación de la tarifa crea los grupos

Al importar la hoja Opcionales (tarifario), un lote MUST dejar creadas sus
piezas como opcionales sin precio y sin asignar, y una alternativa MUST quedar
en cada artículo de la fila como el grupo exclusivo `ALT<id>` (OCO-07),
respetando el «obligatorio» si el artículo ya tenía el grupo. «Eliminar todos»
borra también los grupos `ALT%`.

- Test: `plugins/tarifario/tests/Integration/OpcionalExcelLoteTest.php`

### Requirement: OCO-09 — Precio de las piezas desde SAP (movido a tarifario)

Retirado de catalogo_core el 2026-12-04: lo que es de SAP vive en tarifario
(SAP-01..04 en `plugins/tarifario/openspec/changes/intercambio-sap/`).
catalogo_core solo guarda las composiciones; el paquete del configurador ya no
lleva «Composiciones» ni lee «Piezas».

### Requirement: OCO-10 — Precios de piezas sin configurador (movido a tarifario)

Retirado igual que OCO-09: Configuradores ya no tiene «Exportar composiciones».
Las composiciones salen en «Exportar para SAP» de la tarifa.

