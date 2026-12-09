# Delta for configurador-opcionales

## ADDED Requirements

### Requirement: CFG-33 — Orden mixto de grupos y sueltos

Los sueltos de un configurador MUST tener un `orden` opcional que comparte
escala con `catalogo_configurador_grupos.orden`. El resultado del evaluador
MUST incluir `elementos`: los grupos y sueltos por ese orden (a igual orden, el
grupo primero); lo que no tiene orden va después, primero los grupos y luego
los sueltos, como antes. Los sueltos seguidos MUST compartir un bloque. Un
suelto directo del artículo que también está en el configurador MUST conservar
el orden del configurador. `grupos` y `sueltos` MUST mantenerse para los
consumidores existentes. El simulador MUST pintar según `elementos`.

#### Scenario: «Potencia» al final
- **GIVEN** un grupo con orden 20, sueltos con orden 10, 30 y 40 y «Potencia» con orden 90
- **WHEN** se evalúa
- **THEN** `elementos` es: suelto 10, grupo 20, sueltos 30+40, «Potencia», y después lo que no tiene orden

- Test: `plugins/catalogo_core/tests/ConfiguradorEvaluadorTest.php`, `plugins/catalogo_core/tests/ConfiguradorLoaderTest.php`
