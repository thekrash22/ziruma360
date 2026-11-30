# Espejo: Ziruma360 — Decisiones de auditoria del core (D-10 y D-11)

Documento vivo (indice). La especificacion y el log completo viven en `odd/tasks/ziruma360-core-audit-decisiones.md`.

## Estado
- **Abierto el 2026-11-30** con las dos decisiones que el usuario tomo sobre el programa de deudas: **D-10** (si, auditar el cambio de estado de un modulo del conjunto) y **D-11** (si, reducir el snapshot del CSV descargable a un resumen).
- Rama base: `stg` (`c9d405a`)
- Specs: S117-S123
- Depende de: el programa de deudas (T25-T30), mergeado en `stg` (PR #32 a #37)

## Unidades
| ID | Specs | Alcance | Rama | Commit | Estado |
| --- | --- | --- | --- | --- | --- |
| T31 | S117, S118, S119, S120 | El estado y los ajustes de un modulo del conjunto dejan traza; la siembra no; ningun camino puede esquivarla | `feat/audit-module-state` | sin commit (working tree) | En curso |
| T32 | S121, S122, S123 | El CSV descargable publica un resumen (nombres de atributos) en vez de los valores del snapshot | `feat/audit-export-summary` | pendiente | Pendiente |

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
