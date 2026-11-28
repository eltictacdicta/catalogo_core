# Delta spec: opcionales-management

## ADDED Requirements

### Requirement: OPG-12 — SAP characteristic code on the group

`catalogo_opcional_grupos` MUST gain a nullable `codigo_sap character
varying(30)` (≈ SAP `ATNAM`). It is optional: an empty value MUST be stored as
`NULL`, and the system MUST work identically without it (standalone ERP mode).
When set it MUST be unique among groups, trimmed and upper-cased, and limited
to `[A-Z0-9_]` (SAP characteristic-name charset); an invalid or duplicate value
MUST be rejected by `test()` without persisting. The group editor
(`ventas_opcional_grupo`) MUST let the user edit it. The column is additive: the
schema update MUST NOT touch existing rows.

#### Scenario: Optional and unique
- **GIVEN** group G1 without `codigo_sap` and G2 with `COLOR_EXT`
- **WHEN** G1 is saved with `codigo_sap = 'color_ext '`
- **THEN** it is normalized to `COLOR_EXT`, rejected as duplicate and nothing is persisted
- Test: `plugins/catalogo_core/tests/CatalogoOpcionalGrupoTest.php`

### Requirement: OPG-13 — SAP value code on the membership

`catalogo_opcional_grupo_rel` MUST gain a nullable `codigo_sap character
varying(30)` (≈ SAP `ATWRT`): the configurable **value** is the membership
`(grupo, opcional)`, so the same opcional can carry a different SAP value code
in each group, as in SAP. Same normalization as OPG-12 (trim, upper-case,
`[A-Z0-9_]`, empty → `NULL`), unique **within the group** (`(id_grupo,
codigo_sap)`). Membership set writes (OPG-05) MUST preserve the `codigo_sap` of
memberships that are kept. The group editor MUST let the user edit the value
code of each member. Additive column; existing rows untouched.

#### Scenario: Same opcional, two SAP values
- **GIVEN** opcional X in groups G1 and G2
- **WHEN** its membership in G1 gets `codigo_sap = 'RED'` and in G2 `'R01'`
- **THEN** both are stored and each group resolves its own code

#### Scenario: Re-saving the group keeps codes
- **GIVEN** group G1 with members X (`RED`) and Y
- **WHEN** the membership set is saved as {X, Z}
- **THEN** X keeps `RED`, Y is removed and Z has no code
- Test (both): `plugins/catalogo_core/tests/CatalogoOpcionalGrupoRelModelTest.php`
