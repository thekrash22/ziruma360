# Espejo: Ziruma360 — Decisiones de auditoria del core (D-10 y D-11)

Documento vivo (indice). La especificacion y el log completo viven en `odd/tasks/ziruma360-core-audit-decisiones.md`.

## Estado
- **Cerrado el 2026-11-30** con las dos decisiones que el usuario tomo sobre el programa de deudas: **D-10** (si, auditar el cambio de estado de un modulo del conjunto) y **D-11** (si, reducir el snapshot del CSV descargable a un resumen). Los tres PR (#38 docs, #39 T31, #40 T32) fueron **mergeados en `stg`** (merge final `7d01ecb`) y las ramas ya no existen.
- Rama base: `stg` (`c9d405a`) → cabeza tras el merge: `stg` (`7d01ecb`)
- Specs: S117-S123
- Commits: T31 `18ebb94` (rama `feat/audit-module-state`), T32 `a174b7e` (rama `feat/audit-export-summary`, encadenada sobre T31), `a85a511` (registro de entrega)
- Suite completa al cierre: **819 tests / 2915 assertions, OK**; Pint PASS (268 archivos). **Revalidada sobre el `stg` mergeado**: 819 / 2.915, OK (119,97 s), PostgreSQL real
- Assess nativo de las dos unidades: riesgo medium, `reviewDue: false` (`under_budget`) -> sin ronda nativa en ninguna de las dos
- Depende de: el programa de deudas (T25-T30), mergeado en `stg` (PR #32 a #37)

## Unidades
| ID | Specs | Alcance | Rama | Commit | Estado |
| --- | --- | --- | --- | --- | --- |
| T31 | S117, S118, S119, S120 | El estado y los ajustes de un modulo del conjunto dejan traza; la siembra no; ningun camino puede esquivarla | `feat/audit-module-state` | `18ebb94` | Cerrada: RED/GREEN en las cuatro specs, suite 815/2.899, Pint PASS; assess nativo medium / `reviewDue: false` (`under_budget`), sin ronda nativa |
| T32 | S121, S122, S123 | El CSV descargable publica un resumen (nombres de atributos) en vez de los valores del snapshot | `feat/audit-export-summary` | `a174b7e` | Cerrada: RED/GREEN en las tres specs, suite 819/2.915, Pint PASS; assess nativo medium / `reviewDue: false` (`under_budget`), sin ronda nativa |

## Decisiones del usuario
- D-10: "Sí, auditarlo" — el cambio de estado de un modulo del conjunto debe auditarse
- D-11: "Sí, reducir a un resumen" — el CSV descargable reduce los snapshots a un resumen
- Alcance: solo las dos decisiones; no abre el trabajo de construccion T24 ni las deudas heredadas de T9-T16

## Fuera de este programa
- T24 (22 claves de `ComplexPermission` sin puerta operable): trabajo de construccion
- RN-P01 y SEG-P01: diferidas por el spec
- Deudas heredadas de T9-T16, y el permiso de ver el documento en claro (heredado de T17)

## Notas de T31
- El dominio auditado se define solo por el uso del trait `Auditable` (`app/Models/ResidentialComplexModule.php`); el conjunto de la traza sale de `residential_complex_id`.
- La siembra de los modulos por defecto (`app/Observers/ResidentialComplexObserver.php`) crea las filas con `withoutEvents`: la inicializacion del conjunto no deja traza.
- `ResidentialComplex::disableModule()` escribe por el modelo (fila por fila) en vez de hacer un update masivo sobre la relacion: ningun camino esquiva la traza.
- La etiqueta del modulo en la superficie de lectura es "Modulo del conjunto"; la lista de dominios auditados pasa de siete a ocho (S97 del feature doc del core).

## Notas de T32
- El archivo descargable tiene **una sola columna de snapshot**, `changes`: las dos columnas `before_data` y `after_data` desaparecen (`AuditTrail::EXPORT_COLUMNS`).
- El contenido de la celda es el resumen con los **nombres** de los atributos del cambio (por ejemplo `["enabled","settings"]`); ningun valor de atributo aparece en el archivo.
- El resumen depende de la accion: `created` y `updated` leen `after_data` (atributos del registro y atributos que cambiaron) y `deleted` lee `before_data`, con fallback al otro lado si el lado de la accion es nulo.
- Los nombres van ordenados (el `jsonb` no conserva el orden de las claves) y la celda se neutraliza contra la inyeccion de formulas como toda celda del archivo.
- La superficie JSON (`AuditLogResource`) y la pantalla `/auditoria` **no se tocan**: siguen mostrando el diff completo, con la misma puerta `complex.view_audit` y el mismo aislamiento por conjunto.
