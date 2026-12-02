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
| T35 | S136, S137, S138, S139 | Pisos: listado, alta, edición y desactivación, con el aislamiento explícito (`building_floors` no usa `BelongsToComplex`) | `feat/floor-surface` | pendiente (sin commit) | **Entregada** (sin commit: los cambios quedan en el working tree). 36 pruebas nuevas en `tests/Feature/Core/FloorSurfaceTest.php`; suite completa 925 en verde; Pint PASS |
| T36 | S140, S141, S142, S143 | Apartamentos (sub-recurso de la unidad) | `feat/apartment-surface` | `1112774` + `478dc2a` (corrección) | **Cerrada**: ronda nativa APROBADA (con una corrección CRITICAL de 52 líneas validada por el validador dirigido) y **verificación independiente PASS** en las cuatro specs (22 mutaciones, 18 rompen; las 4 restantes son mutaciones redundantes). Suite 956/3.582, Pint PASS. PR #47 |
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
- **T35 — Pisos** (S136-S139): policy (`app/Policies/FloorPolicy.php`) + controller (`app/Http/Controllers/Web/FloorController.php`) + 7 rutas web (`GET /floors`, `GET /floors/create`, `POST /floors`, `GET /floors/{uuid}/edit`, `PUT /floors/{uuid}`, `POST /floors/{uuid}/deactivate`, `GET /buildings/{uuid}/floors`) + 3 pantallas Vue (`Floors/{Index,Create,Edit}`) + entrada de menú gateada por `floor.view`. El aislamiento es explícito (el conjunto del piso se resuelve leyendo su edificio), la baja es una desactivación (no hay borrado duro) y la puerta va antes de validar. 36 pruebas nuevas en `tests/Feature/Core/FloorSurfaceTest.php`; suite completa 925 en verde; Pint PASS. La generación asistida que ya existía conserva su puerta (`floor.create`) y su semántica. Sin commit: la rama queda con los cambios en el working tree.
- **T36 — Apartamentos** (S140-S143): sub-recurso de la unidad, sin pantalla propia: la **ficha de la unidad publica el sub-recurso en su primera respuesta** (`PropertyUnitController::show` anade `apartment`, `apartmentTypes`, `operationalStatuses` y `canEditApartment`; no hay ruta de lectura propia, un `GET /units/{unit}/apartment` es 405) y el controller (`app/Http/Controllers/Web/ApartmentController.php`) queda con la **escritura**: 3 rutas web (`POST/PUT /units/{unit}/apartment`, `POST /units/{unit}/apartment/deactivate`) + el componente `resources/js/Components/ApartmentCard.vue` anclado en la ficha de la unidad (`resources/js/Pages/Units/Show.vue`). La puerta es la de las unidades (`PropertyUnitPolicy`: `unit.view` para leer la ficha, `unit.edit` para escribir, con el alcance de la unidad), la puerta va antes de validar, una unidad de otro conjunto es 404, la baja es una desactivación (`operational_status = inactive`, sin borrado duro), `short_term_rental_enabled` se muestra pero no se edita y los dos errores de la base (trigger TEC-S01 y `UNIQUE(property_unit_id)`) se traducen a 422 con mensaje propio. 27 pruebas nuevas en `tests/Feature/Core/ApartmentSurfaceTest.php`; suite completa 954 en verde; Pint PASS. Sin commit: la rama queda con los cambios en el working tree.

## Fuera de este programa
- `stay.*` (5), `access.*` (2) y `parking.assign` (1): del módulo de rentas cortas (§9)
- Reservas de áreas comunes (§3.8) y asignación de parqueo con concurrencia (§3.10)
- El uso exclusivo, hasta la decisión jurídica D-07
- RN-P12 (política de acceso del empleado doméstico): diferida por el spec
