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

### Requirement: FLC-04 — Assignment to artículos and configuradores

A flow MUST be assignable to zero or more artículos and zero or more
configuradores (`catalogo_configurador_flujos`, configurador-opcionales
CFG-14). A flow with no assignment MUST be inert. Family assignment is
**deprecated**: existing `catalogo_flujo_familias` rows keep being applied by
the resolver, but no editor MUST offer creating new ones (the user decided that
family-based inheritance removes versatility; SAP assigns configuration per
material).

#### Scenario: Flow applies only to its assigned scope
- **GIVEN** a flow assigned to article `A` only
- **WHEN** applicable flows are requested for article `B`
- **THEN** the flow is not returned
- Test: `plugins/catalogo_core/tests/FlujoResolverTest.php`

### Requirement: FLC-06 — Deterministic order and conflict precedence

Exposed flows MUST be ordered: family-scoped (legacy) flows, then
configurador-scoped, then article-scoped; within a scope by `prioridad`
ascending, then `id` ascending. A flow assigned at several scopes takes the
most specific one (artículo > configurador > familia). When two flows act on
the same subject the later one wins, so an article flow overrides its
configurador's. Only the article's **active** configurador contributes flows.
`get_aplicables()` MUST receive the configurador id (or 0) from the caller and
MUST NOT turn a `false` result from `select()` into a row.

#### Scenario: Article scope overrides configurador scope
- **GIVEN** a configurador flow that hides X and an article flow that shows X, both true
- **WHEN** the article is evaluated
- **THEN** X is visible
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
permission. Assignments offered by the editor: artículos and configuradores
(FLC-04); legacy family assignments, if any, are listed with a remove button
only.

- Test: `plugins/catalogo_core/tests/VentasFlujosControllerTest.php`
