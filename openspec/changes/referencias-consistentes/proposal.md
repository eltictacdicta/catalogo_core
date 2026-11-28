# Proposal: referencias-consistentes

## Intent

La **referencia** de artículos y opcionales es el número de SAP y será el **SKU de
WooCommerce**. Tiene que ser obligatoria, única y editable (para corregirla) sin
que ninguna relación quede apuntando a la antigua. Las importaciones emparejan por
un **id interno no editable** y pueden corregir la referencia.

Hace falta antes de `export_import_opciones` (que empareja con WooCommerce por SKU)
y de cualquier sincronización.

## Decisiones del usuario (2026-11-28)

1. Artículos: la `referencia` sigue siendo la **clave primaria** (editable, en
   cascada) y se añade un **`id` interno** (automático, único, no editable) como
   clave de importación.
2. Opcionales: `codigo` pasa a ser **interno y no editable** (lo usan las reglas);
   la **`referencia`** (hoy `ref_sap`) es la visible: obligatoria, única, editable.
3. Las líneas de documentos (presupuestos, pedidos, albaranes, facturas)
   **conservan la referencia con la que se vendieron** (no hay producción; se toma
   la opción recomendada).
4. ~~La referencia pasa a 40 caracteres~~ **Revisado (2026-11-28): se queda en
   18** (las referencias actuales no lo necesitan). La referencia de los opcionales
   también es de 18, para que un SKU valga igual para artículo u opcional.

## Problemas que corrige (revisión 2026-11-28)

- 8 tablas guardan la referencia del artículo **sin clave foránea**; al renombrar
  quedan huérfanas: `catalogo_articulo_opcional_grupo`,
  `catalogo_articulo_configurador`, `tarif_articulo_precios`, `articulosprov`
  (y las líneas de documentos, que se dejan así a propósito).
- La cascada depende de que la instalación tenga las claves foráneas activas
  (`FS_FOREIGN_KEYS`).
- Dos fuentes de verdad para el número de SAP del artículo: la clave
  `articulos.referencia` y `tarif_articulos.ref` («Ref SAP», texto libre).
- Opcionales: `codigo` editable y usado por las reglas (cambiarlo las rompe sin
  aviso); `ref_sap` en una tabla de extensión, ni única ni obligatoria.
- Las importaciones no tienen una clave estable que permita corregir una
  referencia.

## Scope

1. **Auditoría previa (solo lectura)**: informe de referencias de artículo y de
   opcional que no cuadran (Ref SAP distinta de la referencia, vacías, repetidas,
   de más de 18 en el caso de las REF de opcionales). Se revisa antes de migrar.
2. **Artículos**: columna `id` (entero, único, automático, rellenado para los
   existentes). La `referencia` no cambia de tipo (varchar 18).
3. **Renombrado seguro** (`articulo::set_referencia`): actualiza también las
   tablas sin clave foránea, se niega si las claves foráneas no están activas y un
   test de esquema falla si aparece una tabla con `referencia` no cubierta.
4. **Ref SAP única**: la referencia es el número de SAP; `tarif_articulos.ref` deja
   de editarse y se migra según el informe (lo que no cuadre se resuelve a mano).
5. **Opcionales**: `catalogo_opcionales.referencia` (varchar 18, obligatoria,
   única, editable) desde `tarif_opcional_ext.ref_sap`; `codigo` no editable y
   fuera de la interfaz.
6. **Importaciones** (Excel de artículos, CSV y Excel de opcionales, Excel de
   tarifario): `id` y `referencia` obligatorios y sin repetir en el fichero; se
   empareja por `id` y, si cambia la referencia, se renombra con el mecanismo
   seguro; filas con conflicto rechazadas con su motivo.

## Fuera de alcance

- Clave foránea para las líneas de documentos (conservan la referencia histórica).
- Sincronización con WooCommerce (la hará `export_import_opciones`).

## Riesgos

- Cambiar el tipo de una clave primaria con 15 claves foráneas: hay que quitar y
  volver a crear las claves foráneas en orden. Se hace con una migración propia,
  probada antes en una copia de la base de ddev.
- Datos actuales que no cumplan «obligatoria y única»: la migración no los inventa;
  se quedan en el informe y la restricción se activa cuando estén resueltos.
