# Proposal: opcional-agrupado-y-suelto

## Intent

Un opcional puede estar a la vez en un grupo (configurador) y asignado suelto a
artículos. Hoy OPG-08 lo impide: el primer grupo **borra** sus asignaciones
sueltas y después rechaza asignarlo suelto. Eso hace imposible montar un
configurador con opcionales reales: la Cerradura `506X209+506X210` está suelta en
106 artículos y meterla en el grupo `C_CERRAD` de `MP` la quitaría de todos.

## Decisión del usuario (2026-12-03)

Un opcional agrupado se oculta como suelto **solo** en los artículos que ya lo
reciben por ese grupo (por su configurador o por un grupo asignado al artículo).
En el resto sigue suelto.

## Scope

- OPG-08 se sustituye por OPG-11.
- Agrupar no borra asignaciones; asignar suelto un opcional agrupado se permite
  (página del opcional, ficha del artículo, CSV).
- Las lecturas de sueltos de un artículo excluyen solo lo que le llega por grupo
  (modelo, cargador del configurador). Los exports CSV de asignaciones exportan
  todas las asignaciones directas.
- Configurador: un suelto del configurador se rechaza solo si está en un grupo
  de ese mismo configurador.
- Paquete (CFG-29): desaparece el rechazo `opcional_suelto_en_articulos`.

## Fuera de alcance

- `tpvmod` (reutilizar por nombre sigue sin reutilizar agrupados: crea uno nuevo, sin riesgo).
- La migración antigua `CatalogLegacyTableMigration` (ya aplicada, con marca).
