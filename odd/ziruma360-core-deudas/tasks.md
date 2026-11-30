# Espejo: Ziruma360 — Programa de deudas del core

Documento vivo (índice). La especificación y el log completo viven en `odd/tasks/ziruma360-core-deudas.md`.

## Estado
- **Programa cerrado (T25-T30)**: las 13 deudas accionables y la deuda vencida de `/docs` quedaron resueltas. Los seis PRs (#32 a #37) fueron **mergeados en `stg`** el 2026-11-30 (merge final `c9d405a`); las ramas de trabajo ya no existen ni en el remoto ni en local.
- Rama base del programa: `stg` (`a70636d`) → cabeza tras el merge: `stg` (`c9d405a`)
- Specs: S105-S116
- Suite completa al cierre: **809 tests / 2860 assertions, OK**; Pint PASS (267 archivos). **Revalidada sobre el `stg` mergeado**: 809 tests / 2860 assertions, OK (106,89 s), PostgreSQL real.
- Decisiones tomadas por el usuario (2026-11-30, registro L16 del doc del programa) y **ejecutadas** (L17 y L18): **D-10** — el cambio de estado de un modulo del conjunto **debe auditarse** (hoy no se audita) y **D-11** — el CSV descargable **reduce los snapshots a un resumen**, para no publicar datos personales en claro. Se ejecutaron en su propio programa, `odd/tasks/ziruma360-core-audit-decisiones.md` (T31 y T32), mergeados en `stg` con los PR #39 y #40 (merge final `7d01ecb`).

## Unidades
| ID | Specs | Alcance | Rama | Commit | PR | Merge en `stg` | Estado |
| --- | --- | --- | --- | --- | --- | --- | --- |
| T25 | S105, S106 | Integridad de la traza al borrar un usuario + aislamiento explicito de las tres tablas sin global scope | `fix/audit-debt-integrity` | `09a0a7f` | #32 | `7c69cab` | Cerrada: 3 rondas nativas (una con correccion), verificacion independiente PASS, PR #32 mergeado |
| T26 | S107, S108 | Coste de la escritura de la auditoria (optimizacion sincrona) + backfill portable | `fix/audit-debt-cost` | `b8ceb52` | #33 | `95a3a89` | Cerrada: ronda nativa APROBADA, revision adversarial APROBADA, PR #33 mergeado |
| T27 | S109 | Exportacion de la traza + filtro por actor (API y web) | `feat/audit-export` | `5623152` | #34 | `87ac6da` | Cerrada: 2 rondas nativas (una con correccion), revision adversarial atendida, PR #34 mergeado |
| T28 | S110 | Modulos habilitables en el detalle del conjunto + menu sin "Proximamente" | `feat/complex-modules` | `76bcf82` | #35 | `00d0772` | Cerrada: 2 rondas nativas (una con correccion), revision adversarial atendida, PR #35 mergeado |
| T29 | S111, S112, S116 | Salida saneada del comando + promocion explicita + cierre de la deuda de `/docs` | `fix/bootstrap-command` | `14428c5` | #36 | `7bb12bc` | Cerrada: ronda nativa APROBADA, PR #36 mergeado |
| T30 | S113, S114, S115 | Invitacion concurrente 422 + rol desactivado no asignable + duplicado por SQLSTATE | `fix/membership-roles-debts` | `a171651` | #37 | `c9d405a` | Cerrada: ronda nativa APROBADA con correccion, PR #37 mergeado |

## Decisiones del usuario
- Alcance: deudas de T22d, T23, T22a y T22c (accionables); fuera las diferidas por el spec y las heredadas de T9-T16
- Global scope: filtrado explicito, sin tocar `BelongsToComplex` en `building_floors`, `membership_roles` y `role_permissions`
- Coste de la auditoria: optimizacion sincrona (sin cola)
- Pantallas de conjuntos: habilitar modulos en el detalle y limpiar el menu (sin pantallas nuevas)

## Fuera de este programa
- 22 claves de `ComplexPermission` sin puerta operable: es trabajo de construccion (T24); las `stay.*` son del modulo de rentas cortas (§9)
- RN-P01 y SEG-P01: diferidas por el spec
- Deudas heredadas de T9-T16
