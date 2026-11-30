# Delta spec: opcionales-management

## ADDED Requirements

### Requirement: OPG-12 — External code on the group (characteristic)

`catalogo_opcional_grupos` MUST gain a nullable `codigo_externo character
varying(30)`: the group's code in an external system (e.g. SAP characteristic
`ATNAM`, or any other ERP). The name is deliberately system-neutral. It is
optional: an empty value MUST be stored as `NULL`, and the system MUST work
identically without it (standalone ERP mode). When set it MUST be trimmed,
MUST NOT contain whitespace or control characters, MUST be ≤ 30 characters and
unique among groups; case is preserved (external systems differ). An invalid
or duplicate value MUST be rejected by `test()` without persisting. The group editor
(`ventas_opcional_grupo`) MUST let the user edit it. The column is additive: the
schema update MUST NOT touch existing rows.

#### Scenario: Optional and unique
- **GIVEN** group G1 without `codigo_externo` and G2 with `COLOR_EXT`
- **WHEN** G1 is saved with `codigo_externo = ' COLOR_EXT '`
- **THEN** it is trimmed to `COLOR_EXT`, rejected as duplicate and nothing is persisted
- **AND** saving G1 with `'COLOR EXT'` is rejected (whitespace)
- Test: `plugins/catalogo_core/tests/CatalogoOpcionalGrupoTest.php`

### Requirement: OPG-13 — External code on the membership (value)

`catalogo_opcional_grupo_rel` MUST gain a nullable `codigo_externo character
varying(30)` (e.g. SAP value `ATWRT`): the configurable **value** is the membership
`(grupo, opcional)`, so the same opcional can carry a different SAP value code
in each group, as in SAP. Same normalization as OPG-12 (trim, no whitespace
or control characters, ≤ 30, empty → `NULL`), unique **within the group** (`(id_grupo,
codigo_externo)`). Membership set writes (OPG-05) MUST preserve the `codigo_externo` of
memberships that are kept. The group editor MUST let the user edit the value
code of each member. Additive column; existing rows untouched.

#### Scenario: Same opcional, two SAP values
- **GIVEN** opcional X in groups G1 and G2
- **WHEN** its membership in G1 gets `codigo_externo = 'RED'` and in G2 `'R01'`
- **THEN** both are stored and each group resolves its own code

#### Scenario: Re-saving the group keeps codes
- **GIVEN** group G1 with members X (`RED`) and Y
- **WHEN** the membership set is saved as {X, Z}
- **THEN** X keeps `RED`, Y is removed and Z has no code
- Test (both): `plugins/catalogo_core/tests/CatalogoOpcionalGrupoRelModelTest.php`

### Requirement: OPG-14 — Unit range and quantity code on the group

`catalogo_opcional_grupos` MUST gain nullable `cantidad_min integer`,
`cantidad_max integer` (the base unit range of the group, configurador-opcionales
CFG-23/24; null = no range) and nullable `codigo_externo_cantidad character
varying(30)` (≈ SAP numeric characteristic `ATNAM`, same normalization as
OPG-12, unique among groups together with `codigo_externo`). When set, the
range MUST satisfy `0 ≤ min ≤ max` and `max ≥ 1`. The article assignments MUST
gain the same override columns, nullable: `catalogo_articulo_opcional_grupo`
(`cantidad_min`, `cantidad_max`) and `catalogo_articulo_opcional`
(`cantidad_min`; its existing `cantidad_max` keeps its meaning). All additive,
added through `CatalogLegacyTableMigration` (the `fs_checked_tables` cache does
not adopt new columns of existing tables).

#### Scenario: Invalid range rejected
- **GIVEN** a group saved with `cantidad_min = 5` and `cantidad_max = 2`
- **WHEN** `test()` runs
- **THEN** it fails and nothing is persisted
- Test: `plugins/catalogo_core/tests/CatalogoCodigoExternoTest.php`
