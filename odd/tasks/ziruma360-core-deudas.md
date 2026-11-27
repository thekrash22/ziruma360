# Ziruma360 — Programa de deudas del core

Cierra las deudas que las unidades T22a, T22c, T22d y T23 dejaron registradas, sin ampliar el alcance del core. Cada deuda es una regla observable con su prueba; las decisiones del usuario que fijan el alcance y el modo de cada arreglo quedan en el Log.

## Specs

- **S105.** "Deuda que deja T22d: al borrar un **usuario** la cascada de la base borra sus membresías (y sus asignaciones) sin evento de modelo, asi que sus trazas se pierden en silencio." El borrado de un usuario debe retirar sus membresías **a través del modelo**, para que la traza registre el `deleted` de cada membresía y de cada asignación de rol, igual que ya ocurre con el borrado de una membresía suelta.
- **S106.** "Deuda que deja T22d: `building_floors`, `membership_roles` y `role_permissions` siguen sin el global scope de `BelongsToComplex` (el encargo no pide cambiar el comportamiento de las consultas existentes)." Decisión del usuario: "Filtrado explícito, sin tocar el scope". Ninguna superficie consulta esas tres tablas sin filtrar por `residential_complex_id`, y el documento fija que el aislamiento de esas tablas es explícito, no global.
- **S107.** "Deuda que deja T22d: la suite pasó de 46 s a 81 s (cada escritura auditada inserta una fila en `audit_logs`...)". Decisión del usuario: "Optimizar en síncrono". La traza se sigue escribiendo dentro de la misma operación que la cambió (síncrona, sin cola), pero cada traza cuesta menos consultas, y el coste queda medido antes y después.
- **S108.** "Deuda que deja T22d: `z360:audit-backfill` usa SQL específico de PostgreSQL." El comando no depende de PostgreSQL: funciona sobre cualquier motor que soporte la base.
- **S109.** "Deuda que deja T22d: la pantalla no exporta la traza a un archivo y no ofrece un filtro por actor (la API tampoco lo ofrece)." La superficie de lectura ofrece filtro por actor y exporta la traza filtrada a un archivo, con la misma puerta `complex.view_audit` y el mismo aislamiento por conjunto que el listado.
- **S110.** "Deuda que deja T23: las pantallas de conjuntos no tienen todavia la de **politicas** ni la de **modulos** (el detalle muestra los modulos ya sembrados, pero no se pueden habilitar); el detalle muestra solo los modulos **habilitados**; y el panel lateral sigue anunciando 'Proximamente' en areas que no existen." Decisión del usuario: "Habilitar módulos y limpiar el menú". En el detalle del conjunto se habilitan y deshabilitan módulos, el detalle muestra todos los módulos con su estado, y el panel lateral no anuncia áreas que no existen.
- **S111.** "Deuda que deja T23: el comando imprime el detalle crudo de la excepcion ante un fallo de base." Ante un fallo de base, `z360:create-complex` informa el fallo sin volcar el detalle crudo de la excepción.
- **S112.** "Deuda que deja T23: el comando puede promover a plataforma una cuenta existente que solo se nombra por correo (hallazgo `R1-bootstrap-privilege-escalation`, refutado pero registrado)." Promover a plataforma una cuenta que solo se nombra por correo exige una confirmación explícita del operador.
- **S113.** "Deuda que deja T22a: el caso concurrente de la invitacion responde 500 en vez de 422." Dos invitaciones concurrentes a la misma persona dejan una respuesta 422 con el mensaje de membresía duplicada, no un 500.
- **S114.** "Deuda que deja T22c: un rol desactivado puede seguir asignado a una membresia (no concede nada, pero no hay puerta que lo impida)." Asignar o reponer roles en una membresía no admite un rol desactivado.
- **S115.** "Deuda que deja T22c: `isDuplicatedMembership` detecta el duplicado por SQLSTATE `23505/23000` **y** por el nombre de la tabla, de modo que un `UNIQUE` futuro se traduciria al mismo mensaje." La detección de duplicado se apoya en el SQLSTATE, no en el nombre de la tabla.
- **S116.** "el `/docs` con el spec del core sigue sin versionar (el enmiendo de §6 es local)." El spec del core queda versionado en el repositorio con su enmiendo de §6, o la deuda se cierra como vencida con la evidencia de que ya está versionado.

## Tasks

| ID | Specs | Route | Commit |
| --- | --- | --- | --- |
| T25 | S105, S106 | Inline (rama `fix/audit-debt-integrity`, desde `stg`) | `pendiente` |
| T26 | S107, S108 | Inline (rama `fix/audit-debt-cost`, encadenada sobre T25) | `pendiente` |
| T27 | S109 | Inline (rama `feat/audit-export`, encadenada sobre T26) | `pendiente` |
| T28 | S110 | Inline (rama `feat/complex-modules`, encadenada sobre T27) | `pendiente` |
| T29 | S111, S112, S116 | Inline (rama `fix/bootstrap-command`, encadenada sobre T28) | `pendiente` |
| T30 | S113, S114, S115 | Inline (rama `fix/membership-roles-debts`, encadenada sobre T29) | `pendiente` |

## Log

**L1.** Petición del usuario, verbatim: "vamos con las deudas, para ir dejando todo al 100". Contexto: el core tiene T1-T23 y T22d cerradas y mergeadas en `stg` (`a70636d`); lo que resta son las deudas que esas unidades dejaron registradas.

**L2.** Alcance, decisiones del usuario (verbatim): (1) Alcance — "Deudas de T22d, T23, T22a y T22c (recomendado)": las deudas accionables de las cuatro unidades que se acaban de cerrar; quedan fuera las diferidas por el spec (RN-P01, SEG-P01) y las heredadas de T9-T16. (2) Global scope — "Filtrado explícito, sin tocar el scope (recomendado)": `building_floors`, `membership_roles` y `role_permissions` no reciben `BelongsToComplex`; el aislamiento de esas tres tablas es explícito en cada consulta y queda fijado en el documento. (3) Costo de la auditoría — "Optimizar en síncrono (recomendado)": la traza se sigue escribiendo en la misma operación que la cambió, sin cola; el trabajo es reducir el coste por traza y medirlo. (4) Pantallas de conjuntos — "Habilitar módulos y limpiar el menú (recomendado)": en el detalle del conjunto se habilitan y deshabilitan módulos y el panel lateral deja de anunciar "Próximamente"; no se construyen pantallas nuevas.

**L3.** Inventario de deudas al abrir el programa (13 accionables + 1 por verificar), con su origen: T22d — cascada de borrado de usuario sin traza (S105), tres tablas sin global scope (S106), coste de escritura de la auditoría (S107), backfill con SQL de PostgreSQL (S108), sin export ni filtro por actor (S109). T23 — sin pantalla de módulos habilitables (S110), detalle que solo muestra los módulos habilitados (S110), panel lateral con "Próximamente" (S110), comando que imprime el detalle crudo de la excepción (S111), comando que puede promover a plataforma una cuenta identificada solo por correo (S112). T22a — invitación concurrente que responde 500 (S113). T22c — rol desactivado asignable (S114), detección de duplicado por nombre de tabla (S115). Transversal — `/docs` sin versionar (S116). Hallazgo del escaneo del catálogo: de las 41 claves de `ComplexPermission`, 19 tienen puerta operable y **22 siguen sin uso en código** (`building.*` 4, `floor.*` 4, `employment.*` 3, `occupancy.*` 2, `parking.*` 2, `access.*` 2, `stay.*` 5); esas 22 no son deuda de este programa: son trabajo de construcción (T24), y las cinco `stay.*` pertenecen al módulo de rentas cortas (§9), fuera del core.
