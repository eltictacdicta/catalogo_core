# Delta for opcionales-management

## REMOVED Requirements

### Requirement: OPG-08 — Grouped implies no direct article relations

Sustituida por OPG-11.

## ADDED Requirements

### Requirement: OPG-11 — Agrupado y suelto conviven

Un opcional MAY estar en grupos y tener a la vez asignaciones directas a
artículos. Añadirlo a un grupo MUST NOT borrar sus asignaciones directas, y una
asignación directa de un opcional agrupado MUST aceptarse.

Las lecturas de opcionales sueltos de un artículo MUST excluir solo los
opcionales que pertenecen a un grupo que ese artículo recibe: un grupo de su
configurador o un grupo asignado al artículo. Así un opcional no sale dos veces
(OPG-09) y en el resto de artículos sigue saliendo suelto.

#### Scenario: Agrupar no toca otros artículos
- **GIVEN** la Cerradura suelta en `MP1740` y en `ABT101L`, y `MP1740` con el configurador `MP`
- **WHEN** la Cerradura entra en el grupo `C_CERRAD` de `MP`
- **THEN** sus dos asignaciones directas siguen guardadas
- **AND** `MP1740` no la lista como suelta (la recibe por el grupo) y `ABT101L` sí
- Test: `plugins/catalogo_core/tests/OpcionalAgrupadoYSueltoTest.php`

#### Scenario: Asignar suelto un opcional agrupado
- **GIVEN** un opcional en un grupo
- **WHEN** se asigna directamente a un artículo
- **THEN** la asignación se guarda
- Test: `plugins/catalogo_core/tests/OpcionalAgrupadoYSueltoTest.php`
