# Delta spec: flujos-condicionales

## MODIFIED Requirements

### Requirement: FLC-03 — Actions use a closed vocabulary

A flow's actions MUST use `accion` from the closed set {`mostrar`, `ocultar`,
`requerir`, `deshabilitar`, `preseleccionar`} and MUST reference their target by
`codigo` with `sujeto_tipo` ∈ {`opcional`, `grupo`}. `preseleccionar` MUST only
target an `opcional` (SAP procedure: default value); a `preseleccionar` on a
`grupo` MUST be rejected at save. An unknown action MUST be rejected at save.

#### Scenario: Unknown action is rejected
- **GIVEN** a flow action whose `accion` is not in the closed set
- **WHEN** the flow is saved
- **THEN** validation fails and nothing is persisted
- Test: `plugins/catalogo_core/tests/CatalogoFlujoModelTest.php`

#### Scenario: preseleccionar on a grupo is rejected
- **GIVEN** an action `preseleccionar` with `sujeto_tipo = grupo`
- **WHEN** the flow is saved
- **THEN** validation fails and nothing is persisted
- Test: `plugins/catalogo_core/tests/CatalogoFlujoModelTest.php`

### Requirement: FLC-05 — Core exposes and evaluates applicable flows; consumers call the engine

The core MUST expose, for a `(referencia, codfamilia)` pair, the active flows
that apply, each with its conditions and actions in a stable, documented shape
(`FlujoResolver::get_aplicables()`, unchanged and read-only). The core MUST also
**evaluate** them through `ConfiguradorService` (configurador-opcionales
CFG-04), still without writing any row. Consumers (`tpvmod`, `tarifario`, the
article simulator) MUST call the engine instead of re-implementing evaluation.
Exposing or evaluating applicable flows MUST NOT issue a query per opcional.

#### Scenario: Exposure is read-only
- **GIVEN** an article with applicable flows
- **WHEN** the resolver returns them or the engine evaluates them
- **THEN** no row is written, altered or deleted
- Test: `plugins/catalogo_core/tests/FlujoResolverTest.php`, `plugins/catalogo_core/tests/ConfiguradorServiceTest.php`

#### Scenario: Inactive flows are never exposed
- **GIVEN** a flow with `activo = false` assigned to an article
- **WHEN** applicable flows are requested
- **THEN** it is not returned
- Test: `plugins/catalogo_core/tests/FlujoResolverTest.php`

## ADDED Requirements

### Requirement: FLC-10 — Flow editor page

`catalogo_core` MUST provide `ventas_flujos` (list + edit, htmx 4 / Alpine CSP)
to create, edit, activate/deactivate and delete flows: `codigo`, `nombre`,
`descripcion`, `prioridad`, conditions (subject picked by código among existing
opcionales/grupos, operator and value from the closed sets), actions, and
article/family assignments. It MUST accept a `referencia` filter so the article
Configurador tab can link to "this article's flows". Saving MUST go through the
existing model validation (closed vocabularies FLC-02/03, cycle detection
FLC-07) and show its errors without persisting. Every mutation MUST require
POST, edit permission and a valid CSRF token; delete MUST require delete
permission.

- Test: `plugins/catalogo_core/tests/VentasFlujosControllerTest.php`
