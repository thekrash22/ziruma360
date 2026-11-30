# Espejo: Ziruma360 — T24: las superficies que faltan del core

Documento vivo (índice). La especificación y el log completo viven en `odd/tasks/ziruma360-core-t24-superficies.md`.

## Estado
- **Abierto el 2026-11-30** con el bloque de construcción de superficies: siete dominios del core tienen modelo y base de datos pero ninguna puerta por la que entrar.
- Rama base: `stg` (`302e63d`, con T34 ya mergeado)
- Specs: S128-S132 (reglas del programa) y S133-S135 (piece 1)
- Decisiones del usuario: **reutilizar las claves existentes** (el catálogo cerrado de 41 claves queda intacto) y **arrancar por tipologías** (el CRUD más barato, que desbloquea el selector de los apartamentos)
- Riesgo del programa: item 3 (contrato: superficies nuevas) y item 2 en las piezas con alcance por recurso

## Unidades
| ID | Specs | Alcance | Rama | Commit | Estado |
| --- | --- | --- | --- | --- | --- |
| T34 | S133, S134, S135 | Tipologías: listado, alta, edición y desactivación, con su puerta y su aislamiento | `feat/apartment-types` | `bb59dfe` + `73b6719` + `68abd50` + `30b6dc4` + `81668a4` + `9ef8b36` + `b1238d2` + `010b42e` + `29b2e72` | **Cerrada y mergeada** (PR #44, `302e63d`): tres rondas nativas con dos correcciones CRITICAL validadas por el validador dirigido, cierre APROBADO con la autoridad quemada, verificación independiente PASS con 22 mutaciones. Suite 889/3.221 sobre el `stg` mergeado |
| T35 | S136, S137, S138, S139 | Pisos: listado, alta, edición y desactivación, con el aislamiento explícito (`building_floors` no usa `BelongsToComplex`) | `feat/floor-surface` | pendiente | En curso |
| T36 | S128, S129, S130 | Apartamentos (sub-recurso de la unidad) | `feat/apartment-surface` | pendiente | Pendiente |
| T37 | S128, S129, S130 | Anexos (vínculo con vigencia) | `feat/annex-surface` | pendiente | Pendiente |
| T38 | S128, S129, S130 | Áreas comunes (sin reservas) | `feat/common-areas-surface` | pendiente | Pendiente |
| T39 | S128, S129, S130 | Parqueaderos comunitarios (sin reservas ni asignación) | `feat/parking-surface` | pendiente | Pendiente |
| T40 | S128, S129, S130 | Ocupantes (alcance por unidad, FUN-P01) | `feat/occupancy-surface` | pendiente | Pendiente |
| T41 | S128, S129, S130 | Empleados (dos alcances) | `feat/employment-surface` | pendiente | Pendiente |
| — | S132 | Uso exclusivo: **diferido** hasta D-07 | — | — | Diferido |

## Reparto de permisos (decisión del usuario)
- Tipologías → `building.view` / `building.create` / `building.edit` / `building.delete`
- Pisos → `floor.view` / `floor.create` / `floor.edit` / `floor.delete`
- Apartamentos y anexos → `unit.view` / `unit.edit` (con alcance de la unidad)
- Áreas comunes → `building.view` / `building.edit`
- Uso exclusivo → `building.edit` (UI mínima, diferido)
- Parqueaderos comunitarios → `parking.manage` (escribir) / `building.view` (leer)
- Ocupantes → `occupancy.view` / `occupancy.manage`
- Empleados → `employment.view` / `employment.manage_complex` / `employment.manage_unit`

## Piezas entregadas
- **T34 — Tipologías** (S133-S135): policy + controller + 6 rutas web (`/apartment-types`, `/create`, `POST /`, `/{uuid}/edit`, `PUT /{uuid}`, `POST /{uuid}/deactivate`) + 3 pantallas Vue (`ApartmentTypes/{Index,Create,Edit}`) + entrada de menú gateada por `building.view`. 30 pruebas nuevas en `tests/Feature/Core/ApartmentTypeSurfaceTest.php`; suite completa 881 en verde; Pint PASS. Sin commit: la rama queda con los cambios en el working tree.

## Fuera de este programa
- `stay.*` (5), `access.*` (2) y `parking.assign` (1): del módulo de rentas cortas (§9)
- Reservas de áreas comunes (§3.8) y asignación de parqueo con concurrencia (§3.10)
- El uso exclusivo, hasta la decisión jurídica D-07
- RN-P12 (política de acceso del empleado doméstico): diferida por el spec
