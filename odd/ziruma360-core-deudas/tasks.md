# Espejo: Ziruma360 — Programa de deudas del core

Documento vivo (índice). La especificación y el log completo viven en `odd/tasks/ziruma360-core-deudas.md`.

## Estado
- Programa abierto (T25-T30), derivado de las deudas de T22a, T22c, T22d y T23
- Rama base: `stg` (`a70636d`)
- Specs: S105-S116

## Unidades
| ID | Specs | Alcance | Rama | Commit | Estado |
| --- | --- | --- | --- | --- | --- |
| T25 | S105, S106 | Integridad de la traza al borrar un usuario + aislamiento explicito de las tres tablas sin global scope | `fix/audit-debt-integrity` | `bb15289` | Lista: ronda nativa APROBADA x2, verificacion independiente PASS, PR #32 abierto |
| T26 | S107, S108 | Coste de la escritura de la auditoria (optimizacion sincrona) + backfill portable | `fix/audit-debt-cost` | `246c1c2` | Ronda nativa APROBADA; revision adversarial independiente en curso; PR #33 abierto |
| T27 | S109 | Exportacion de la traza + filtro por actor (API y web) | `feat/audit-export` | - | Worker en curso |
| T28 | S110 | Modulos habilitables en el detalle del conjunto + menu sin "Proximamente" | `feat/complex-modules` | - | Pendiente |
| T29 | S111, S112, S116 | Salida saneada del comando + promocion explicita + cierre de la deuda de `/docs` | `fix/bootstrap-command` | - | Pendiente |
| T30 | S113, S114, S115 | Invitacion concurrente 422 + rol desactivado no asignable + duplicado por SQLSTATE | `fix/membership-roles-debts` | - | Pendiente |

## Decisiones del usuario
- Alcance: deudas de T22d, T23, T22a y T22c (accionables); fuera las diferidas por el spec y las heredadas de T9-T16
- Global scope: filtrado explicito, sin tocar `BelongsToComplex` en `building_floors`, `membership_roles` y `role_permissions`
- Coste de la auditoria: optimizacion sincrona (sin cola)
- Pantallas de conjuntos: habilitar modulos en el detalle y limpiar el menu (sin pantallas nuevas)

## Fuera de este programa
- 22 claves de `ComplexPermission` sin puerta operable: es trabajo de construccion (T24); las `stay.*` son del modulo de rentas cortas (§9)
- RN-P01 y SEG-P01: diferidas por el spec
- Deudas heredadas de T9-T16
