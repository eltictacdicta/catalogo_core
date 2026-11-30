```yaml
schema: gentle-ai.archive-result/v1
change: configurador-opcionales
sdd_home: plugins/catalogo_core/openspec/
ownership: plugin-local
archived_at: 2026-11-30
archive_path: plugins/catalogo_core/openspec/changes/archive/2026-11-30-configurador-opcionales/
verify_verdict: pass
critical_findings: 0
archive_status: complete
specs_merged: 3   # configurador-opcionales (nueva, CFG-01..26), flujos-condicionales (4 MODIFIED, +FLC-10), opcionales-management (+OPG-12..14)
deferred: []
```

## Archive Report

**Change**: `configurador-opcionales`
**Archive status**: **COMPLETE** — 0 CRITICAL.

### Resumen

Motor de configuración de opcionales en catalogo_core (reglas, exclusivos, obligatorios,
precio, pares característica = valor), configuradores reutilizables con rangos de unidades
y asignación explícita por artículo; tarifario y tpvmod delegan en el motor.

### Specs sincronizadas

- `openspec/specs/configurador-opcionales/spec.md` — nueva (CFG-01..CFG-26).
- `openspec/specs/flujos-condicionales/spec.md` — FLC-03, FLC-04, FLC-05 y FLC-06 sustituidos por el delta; añadido FLC-10.
- `openspec/specs/opcionales-management/spec.md` — añadidos OPG-12, OPG-13 y OPG-14.

### Cierre

- El smoke manual pendiente del TPV se hizo el 2026-11-30 en ddev (copia de la base antes y
  restaurada después): con el grupo obligatorio «Colores» sin elegir, el TPV no deja guardar;
  con «Blanco» elegido, el presupuesto lleva la línea del artículo y la del opcional (9,69 € = 25 %).
- Tareas: todas cerradas.
