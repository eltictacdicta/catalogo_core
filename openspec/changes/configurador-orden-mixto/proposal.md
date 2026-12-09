# Proposal: configurador-orden-mixto

## Intent

Un orden propio en el configurador que mezcle grupos y opcionales sueltos.
Hasta ahora solo los grupos tenían `orden` y los sueltos salían siempre detrás.
Lo pide el clasificador de `tarifario` (`clasificador-configuradores`): el
grupo «Potencia» tiene que quedar al final, detrás de los sueltos.

## Scope

- Columna `orden` (nula) en `catalogo_configurador_opcionales`.
- `ConfiguradorLoader` pasa el orden de grupos y sueltos.
- `ConfiguradorEvaluador` añade `elementos`: el orden de pintado.
- Simulador de la ficha del artículo y página del configurador (editar el orden).

## Fuera de alcance

- Modal del TPV (`tpvmod`): sigue con grupos y después sueltos.
- Paquete Excel del configurador: no exporta ni importa el orden de los sueltos.
