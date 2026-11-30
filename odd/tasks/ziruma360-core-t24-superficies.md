# Ziruma360 — T24: las superficies que faltan del core

Construye las superficies HTTP de los dominios del core que hoy tienen modelo y base de datos
pero no tienen puerta por la que entrar. El trabajo se parte en **pieces**, una por unidad de
entrega, porque cada dominio completo son de 6 a 9 archivos nuevos.

## Specs

### Reglas del programa

- **S128.** "Las claves de permisos que el spec §1.3 no nombra: tipologias, anexos, areas comunes y parqueaderos no tienen fila propia, asi que hay que decidir si se amplian el catalogo o se reutilizan claves existentes." Decision del usuario: **reutilizar las claves existentes**, el catalogo cerrado de 41 claves queda intacto (D-06, S86). El reparto queda fijo: **tipologias** → `building.view` para leer y `building.create`/`building.edit`/`building.delete` para escribir (la fila "Gestionar torres, pisos, tipologias" las nombra); **pisos** → `floor.*`; **apartamentos** → `unit.view`/`unit.edit` con el alcance de la unidad; **anexos** → `unit.view`/`unit.edit` con el alcance de la unidad (RN-S05: vincular no concede titularidad ni permisos); **areas comunes** → `building.view` para leer y `building.edit` para escribir (son estructura fisica del conjunto); **uso exclusivo** → `building.edit` con UI minima; **parqueaderos comunitarios** → `parking.manage` para escribir (ya existe) y `building.view` para leer (no hay clave de lectura propia); **ocupantes** → `occupancy.view`/`occupancy.manage`; **empleados** → `employment.view`/`employment.manage_complex`/`employment.manage_unit`. Ninguna clave nueva.
- **S129.** "La puerta se exige en el servidor y antes de validar (la leccion de T33: una validacion que responde primero le gana al permiso)." Toda superficie nueva exige su puerta **antes** de validar y responde **403** sin permiso (nunca una vista vacia ni una escritura), y el aislamiento por conjunto activo no se mueve: un recurso de otro conjunto es 404 y la puerta no concede nada sin conjunto resuelto.
- **S130.** "Lo que tiene historial no se borra: se desactiva." Los dominios con historial (tipologias con apartamentos, areas comunes, parqueos) se **desactivan** (`status`), no se borran (RN-S02, RN-S04 y la FK `ON DELETE RESTRICT` de `property_units`). Una superficie de borrado solo existe donde el spec la pide y no hay historial que perder.
- **S131.** "Cada piece es una unidad de entrega." Un dominio por unidad, con su rama, su PR contra `stg` y su revision: TDD con RED y GREEN observables, suite completa sobre PostgreSQL sin reduccion de cobertura, Pint PASS, y ronda nativa del work unit (mas verificacion independiente cuando la pieza sea de riesgo alto).
- **S132.** "El core construye lo que el spec le pide y nada mas." No se construyen reservas de areas comunes (§3.8), ni asignacion de parqueo con concurrencia (§3.10), ni estancias, visitantes por estancia, vehiculos ni panel de porteria (§9): las claves `stay.*`, `access.*` y `parking.assign` son del modulo de rentas cortas y quedan sin puerta. El uso exclusivo espera la decision juridica **D-07**.

### Piece 1 — Tipologias (`apartment_types`)

- **S133.** "El spec §3.4 define las tipologias (`code`, `name`, `area_m2`, `coefficient`, `features` JSONB, `status`, `UNIQUE(residential_complex_id, code)`) y RN-S03 dice que son valores de referencia: no sustituyen el area ni el coeficiente oficial de la unidad. Hoy solo existen en el modelo y en la base: no hay ninguna ruta ni pantalla." Las tipologias tienen **superficie**: listado, alta, edicion y desactivacion, con la puerta de S128 (`building.view` para leer; `building.create` para el alta; `building.edit` para editar; `building.delete` para desactivar). El listado muestra los datos de referencia (codigo, nombre, area, coeficiente y caracteristicas) y el estado.
- **S134.** "Una tipologia es de su conjunto." El aislamiento es explicito: el listado solo muestra las tipologias del conjunto activo, y una tipologia de otro conjunto es **404** en su detalle, su edicion y su desactivacion (no 403: el recurso no existe para este conjunto).
- **S135.** "Una tipologia con apartamentos no se borra." Con apartamentos o unidades que la referencian, la tipologia se **desactiva** y el historial queda; el estado de la lista y de la ficha lo reflejan. La validacion de la base (`UNIQUE` por conjunto, area y coeficiente no negativos) se traduce a **422** con un mensaje propio, sin exponer el error crudo de la base.

## Tasks

| ID | Specs | Alcance | Ruta | Commit |
| --- | --- | --- | --- | --- |
| T34 | S133, S134, S135 | Tipologias: listado, alta, edicion y desactivacion, con su puerta y su aislamiento | `feat/apartment-types` (desde `stg`) | pendiente |
| T35 | S128, S129, S130 | Pisos: listado, alta, edicion y desactivacion (`floor.*`) | `feat/floor-surface` | pendiente |
| T36 | S128, S129, S130 | Apartments: sub-recurso de la unidad (alta, edicion, desactivacion) | `feat/apartment-surface` | pendiente |
| T37 | S128, S129, S130 | Anexos: vincular y desvincular con vigencia, en la ficha de la unidad | `feat/annex-surface` | pendiente |
| T38 | S128, S129, S130 | Areas comunes: listado, alta, edicion y desactivacion (sin reservas) | `feat/common-areas-surface` | pendiente |
| T39 | S128, S129, S130 | Parqueaderos comunitarios: instalaciones y espacios (sin reservas ni asignacion) | `feat/parking-surface` | pendiente |
| T40 | S128, S129, S130 | Ocupantes: alta, edicion y cierre, con alcance por unidad (FUN-P01) | `feat/occupancy-surface` | pendiente |
| T41 | S128, S129, S130 | Empleados: alta, edicion y cierre, con los dos alcances (`manage_complex` y `manage_unit`) | `feat/employment-surface` | pendiente |
| — | S132 | Uso exclusivo: **diferido** hasta la decision juridica D-07 | — | — |

## Log

**L1.** Petición del usuario, verbatim: "ok vamos por el t24".

**L2.** Alcance. T24 es el trabajo de construccion que las 22 claves sin puerta del catalogo dejó pendiente (programa de deudas, L3). Con T33 cerrado, quedan **16 claves sin superficie operable**: `floor.edit` y `floor.delete`, `occupancy.view` y `occupancy.manage`, `employment.view`, `employment.manage_complex` y `employment.manage_unit`, `parking.manage`, y las 9 del modulo de rentas cortas (`stay.*` 5, `access.*` 2, `parking.assign` 1), que **no** son de este programa (S132). Ademas hay seis dominios con modelo y base de datos pero **sin ninguna superficie**: tipologias, apartamentos, anexos, areas comunes, uso exclusivo y parqueaderos comunitarios.

**L3.** Decisiones del usuario (verbatim): (1) "Reutilizar las claves existentes" — el catalogo cerrado de 41 claves queda intacto y el reparto por dominio es el de S128; (2) "Tipologías (P1): lo más barato" — el primer piece es el de tipologias, que es el CRUD mas barato (modelo y base de datos ya existen) y desbloquea el selector de tipologia de los apartamentos (T36).

**L4.** Mapa del codigo (exploracion con `gentle-ai-explore`, task `mx3n8zmq-8-6euc`): (a) El patron de superficie que hay que replicar es el de edificios (T33) o el de unidades: **1 policy + 1 controller (300-500 lineas) + 0-2 FormRequest + 7-8 rutas web + 3-4 paginas Vue (200-350 lineas cada) + 1-2 archivos de test (300-700 lineas)** por dominio. Los edificios validan **inline** (sin FormRequest): es el patron mas barato. (b) La puerta se exige con `abort_unless(...)` antes de validar, y el estado se cambia con `status` en vez de borrar (`BuildingController`). (c) `building_floors` **no** usa el trait `BelongsToComplex`: resuelve su conjunto leyendo `buildings`, asi que su superficie tiene que repetir el aislamiento explicito (patron ya presente en `StorePropertyUnitRequest` y `PropertyUnitController`). (d) Las tipologias (`app/Models/ApartmentType.php:16`) tienen modelo con `Auditable` y `BelongsToComplex`, casts (`area_m2` decimal:2, `coefficient` decimal:6, `features` array), `UNIQUE(residential_complex_id, code)` (`database/migrations/2026_10_21_002931_create_apartment_types_table.php:28`), seis pruebas de modelo/BD en `tests/Feature/PhysicalStructureTest.php:207-276` y **ninguna** ruta ni pantalla. (e) El catalogo (`app/Enums/ComplexPermission.php:12-66`) tiene 41 claves en siete grupos; las claves de T24 ya sembradas por rol estan en `database/seeders/SystemRoleSeeder.php`. (f) El diseno de las pantallas nuevas sigue `design/system.md` y el patron de `resources/js/Pages/Buildings/` y `resources/js/Pages/Units/`. (g) Decisiones de producto que **bloquean** pieces: **D-07** (diseno juridico del uso exclusivo → T-uso exclusivo diferido) y, dentro del alcance de T24, RN-P12 (politica de acceso del empleado domestico, diferida por el spec).
