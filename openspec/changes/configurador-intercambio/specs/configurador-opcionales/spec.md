# Delta for configurador-opcionales

## ADDED Requirements

### Requirement: CFG-27 — Equivalencias externas de un valor

Una pertenencia grupo↔opcional MAY tener una lista ordenada de
**equivalencias** `caracteristica = valor`. Cada código MUST cumplir las reglas
de `codigo_externo` (1–30, sin espacios ni caracteres de control) y una misma
característica MUST NOT repetirse en la misma pertenencia. El texto se escribe
y se lee como `CAR=VAL; CAR2=VAL2`.

Si un opcional elegido en un grupo tiene equivalencias, los pares del motor
(CFG-07) MUST ser esas equivalencias, en su orden, en lugar del par
`grupo = valor`; cada una lleva la cantidad elegida y
`sin_equivalente_externo` con la misma regla que el par único. El par de
cantidad de CFG-25 no cambia. Sin equivalencias, el resultado es el actual.

Quitar la pertenencia (o borrar su grupo u opcional) MUST borrar sus
equivalencias. El cargador MUST leerlas con una consulta fija (CFG-01).

#### Scenario: Un opcional son tres pares
- **GIVEN** el grupo Tensión con `380V/3ph/60Hz` y equivalencias `E_TENSI=380; E_NUM_FASES=02; E_FRECU=02`
- **WHEN** se elige ese opcional
- **THEN** los pares son `E_TENSI = 380`, `E_NUM_FASES = 02` y `E_FRECU = 02`, todos con equivalente
- Test: `plugins/catalogo_core/tests/ConfiguradorEvaluadorTest.php`

#### Scenario: Texto mal formado
- **GIVEN** el texto `E_TENSI=380; E_TENSI=400` o `E_TENSI 380`
- **WHEN** se interpreta
- **THEN** se rechaza con el motivo y no se guarda nada
- Test: `plugins/catalogo_core/tests/OpcionalGrupoEquivalenciasTest.php`

### Requirement: CFG-28 — Paquete de configurador

Un paquete MUST ser un libro Excel con estas hojas (cabeceras sin distinguir
mayúsculas, tildes ni espacios; columnas desconocidas se ignoran):

- `Configuradores`: Código, Nombre, Descripción, Código externo.
- `Grupos`: Configurador, Grupo, Nombre, Exclusivo, Obligatorio, Orden,
  Mínimo, Máximo, Código externo, Código externo cantidad.
- `Valores`: Grupo, Referencia opcional, Código externo, Equivalencias.
- `Articulos`: Configurador, Referencia.

Configuradores y grupos se identifican por `Código`; si viene vacío, por
`Código externo`. Opcionales y artículos se identifican por su referencia.
Booleanos: `Sí/Si/S/X/1/true` es verdadero, vacío es falso. Una hoja ausente
equivale a vacía; un libro sin la hoja `Configuradores` MUST rechazarse.

#### Scenario: Cabeceras flexibles
- **GIVEN** una hoja `Valores` con cabeceras `GRUPO`, `referencia opcional`, `Equivalencias` y una columna `Texto SAP`
- **WHEN** se lee
- **THEN** se obtienen las tres columnas conocidas y `Texto SAP` se ignora
- Test: `plugins/catalogo_core/tests/ConfiguradorPaqueteReaderTest.php`

### Requirement: CFG-29 — Importar solo añade

El import MUST seguir esta política, fila a fila:

| Elemento | No existe | Existe |
|---|---|---|
| Configurador | se crea | diferencias de nombre, descripción o código externo → log |
| Grupo | se crea con nombre, exclusivo, rango y códigos externos | diferencias → log |
| Grupo en configurador | se añade con obligatorio, orden y rango | diferencias → log |
| Valor (pertenencia) | se añade con código externo y equivalencias | un campo vacío en FSFramework se rellena; uno distinto → log |
| Artículo en configurador | se asigna si el artículo no tiene configurador | con otro configurador → log, no se cambia |

- Un opcional o artículo que no existe MUST ir a rechazados; el opcional nunca
  se crea desde el paquete.
- Una fila que referencia un configurador o grupo ausente del fichero y de la
  base de datos MUST ir a rechazados.
- Un opcional asignado suelto a artículos MAY añadirse a un grupo: esos
  artículos lo siguen viendo suelto salvo que reciban el grupo (OPG-11).
- Lo que está en FSFramework y no en el fichero (grupos del configurador,
  valores de un grupo del fichero, artículos del configurador) MUST anotarse
  como `solo_en_fsframework`; nunca se borra.
- El import MUST NOT escribir precios, traducciones ni opcionales.
- Reimportar el mismo fichero MUST NOT crear nada (idempotente).

#### Scenario: Segunda carga no pisa
- **GIVEN** un grupo `TENSION` ya importado y luego renombrado a mano
- **WHEN** se importa de nuevo el fichero con el nombre original
- **THEN** el nombre de FSFramework se mantiene y el log anota la diferencia
- Test: `plugins/catalogo_core/tests/ConfiguradorPaquetePlannerTest.php`

#### Scenario: Opcional suelto en otros artículos
- **GIVEN** `380V/3ph/60Hz`, en ningún grupo y asignado suelto a 395 artículos
- **WHEN** una fila de `Valores` lo mete en el grupo `TENSION`
- **THEN** se añade al grupo y sus 395 asignaciones sueltas se conservan
- Test: `plugins/catalogo_core/tests/ConfiguradorPaquetePlannerTest.php`

#### Scenario: Opcional inexistente
- **GIVEN** una fila de `Valores` con una referencia que no existe
- **WHEN** se importa
- **THEN** la fila va a rechazados con motivo `opcional_inexistente` y no se crea ningún opcional
- Test: `plugins/catalogo_core/tests/ConfiguradorPaquetePlannerTest.php`

### Requirement: CFG-30 — Simulación y log

Simular MUST producir exactamente el mismo resultado que importar sin escribir
nada. El resultado MUST contar creados, añadidos, sin cambios, diferencias,
rechazados y solo en FSFramework, y listar cada entrada del log con hoja,
fila, elemento, tipo, valor en FSFramework, valor en el fichero y motivo. El
log MUST poder descargarse como CSV.

#### Scenario: Simular no escribe
- **GIVEN** un paquete con un configurador nuevo
- **WHEN** se simula
- **THEN** el resultado anuncia la creación y no hay ninguna escritura en base de datos
- Test: `plugins/catalogo_core/tests/ConfiguradorPaqueteImporterTest.php`

### Requirement: CFG-31 — Exportar

Exportar un configurador MUST generar un paquete CFG-28 con su cabecera, sus
grupos con su configuración en el configurador, los valores de esos grupos con
código externo y equivalencias, y sus artículos. Importar lo exportado en la
misma base de datos MUST dar solo "sin cambios".

El paquete exportado MUST incluir además la hoja informativa
`Opcionales de articulos` (Artículo, Referencia opcional, Nombre opcional) con
los opcionales asignados a cada artículo del configurador, leídos con una
consulta fija. El lector MUST ignorarla, de modo que no cambia la ida y vuelta.
Sirve a herramientas externas que completan el paquete (p. ej. desde SAP).

#### Scenario: Opcionales de cada artículo
- **GIVEN** un configurador con el artículo `ABT101L` que tiene asignados `501X08` y `380V`
- **WHEN** se exporta
- **THEN** la hoja `Opcionales de articulos` tiene una fila por pareja artículo–opcional, solo de artículos de ese configurador
- Test: `plugins/catalogo_core/tests/ConfiguradorPaqueteExporterTest.php`

#### Scenario: Ida y vuelta
- **GIVEN** un configurador con un grupo, dos valores con equivalencias y un artículo
- **WHEN** se exporta y se planifica el import del resultado contra la misma base de datos
- **THEN** no hay creaciones, diferencias ni rechazos
- Test: `plugins/catalogo_core/tests/ConfiguradorPaqueteExporterTest.php`

### Requirement: CFG-32 — Página

`ventas_configuradores` MUST ofrecer exportar el configurador abierto y, en la
lista, subir un paquete para simular o importar (CSRF, solo `.xlsx`, tamaño
limitado), con el mismo acceso que el resto de ediciones de la página. El
resultado se muestra en la página con los contadores, el log y su descarga.

- Test: `plugins/catalogo_core/tests/VentasConfiguradoresControllerTest.php`
