# Proposal: opcional-componentes

## Intent

Que un opcional pueda decir **de qué piezas está hecho**: un lote (varias
piezas con su cantidad, todas a la vez) o una alternativa (una pieza u otra).
Así se pueden cruzar los lotes con las piezas sueltas y sus precios, y unificar
el mismo lote escrito de formas distintas.

## Datos que lo motivan (2026-12-04, tarifa Infrico 2026)

- 25 códigos de catálogo de la hoja Opcionales nombran varias piezas.
  Contrastados con la tarifa ZTAR de cada pieza en SAP:
  - con cantidades (`705X16=2/705X17=2`, `501X13-1 501X16-5`) son **lotes**:
    el precio es la suma de las piezas (entre −5 % y +0,6 %);
  - sin cantidades (`506X209+506X210`, `506X120/506X121`) son **alternativas**
    (cerradura derecha o izquierda): el precio es el de una pieza.
- El mismo lote de 4 ruedas existe como 3 opcionales distintos porque cada fila
  lo escribe de una forma (`705X16=2/705X17=2`, `705X16=2;705X17=2`,
  `705X16-->2/705X17--> 2`).
- No hay dónde guardar la composición: solo se lee del texto del código.

## Alcance

- Tabla `catalogo_opcional_componentes` y modelo `catalogo_opcional_componente`
  (este change).
- El importador de la tarifa (`tarifario`) la rellena: change propio en
  `plugins/tarifario/openspec/changes/importar-lotes-opcionales/`.

## Fuera de alcance

- Fusionar los opcionales duplicados que ya existen (mover relaciones y
  precios): el import deja de crear duplicados nuevos y los lista.
- Editar la composición a mano en la ficha del opcional.
