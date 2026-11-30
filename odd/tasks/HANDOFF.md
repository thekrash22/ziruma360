# Handoff — core Ziruma360 (continuidad entre sesiones)

Documento de traspaso. Se escribe para que una sesion nueva pueda arrancar con el estado
completo sin depender de la conversacion anterior.

## 1. Donde esta el estado

- Rama de integracion: **`stg`** (commit `5b043a9`; merges de los PR #24-#31, de los seis PR
  del programa de deudas #32 a #37, de los tres PR de las decisiones de auditoria #38 a #40 y
  del PR #42 de las puertas de la estructura fisica).
  `main` esta **261 commits atras** de `stg`: el promote `stg` -> `main` es una decision del
  usuario, pendiente.
- Rama de trabajo: **ninguna**. Las seis ramas del programa de deudas (`fix/audit-debt-integrity`,
  `fix/audit-debt-cost`, `feat/audit-export`, `feat/complex-modules`, `fix/bootstrap-command`,
  `fix/membership-roles-debts`), las tres de las decisiones de auditoria
  (`docs/debt-program-merge-record`, `feat/audit-module-state`, `feat/audit-export-summary`) y la
  de las puertas (`feat/building-permissions`) fueron mergeadas, borradas del remoto por el
  usuario y borradas en local.
- Arbol limpio. Sin commits sin pushear.
- Suite completa en verde contra PostgreSQL real: **851 pruebas / 3.071 assertions**
  (`docker compose exec -T app php artisan test`). Pint limpio sobre 270 archivos.
- **Feature doc (el contrato de todos los work units)**: `odd/tasks/ziruma360-core-admin.md`
  (specs S1-S104, Log L1-L91, tabla de Tasks y de pendientes). Espejo en
  `odd/ziruma360-core-admin/tasks.md`.
- **Programa de deudas (T25-T30)**: su propio documento, `odd/tasks/ziruma360-core-deudas.md`
  (specs S105-S116, Log L1-L15), con espejo en `odd/ziruma360-core-deudas/tasks.md`.
- **El spec del core ya esta versionado**: `docs/Ziruma360_Core_Administracion_Conjunto.md`
  (antes vivia en `/docs`, fuera del repo). Ojo: el `.gitignore` ignora `/docs/*` y re-incluye
  solo ese archivo; si se agrega otro documento a `docs/`, hay que incluirlo explicitamente.
- El entorno **si** tiene `gh` con sesion activa (`gh pr list`, `gh pr view` funcionan): los PR
  se pueden inspeccionar desde la linea de comandos. Los PR se siguen creando a mano desde
  `https://github.com/thekrash22/ziruma360/pull/new/<rama>`.

## 2. Lo que se cerro (todo con verificacion independiente y ronda nativa aprobada)

| Work unit | Que resuelve | Ronda nativa | Verificacion |
|---|---|---|---|
| T20 | El estado del conjunto es de plataforma: transiciones validas, precondiciones de activacion (ACE-C03), alta siempre en `draft`, la reactivacion no arrastra otros atributos | `review-b53a16e08ca9e10d` | PASS 6/6 |
| T21 | Matriz §1.3 verificable: las seis celdas sin respaldo, la plataforma sin permisos de mas y un contrato fila×columna por rol | `review-a6279ba9f46fdb9e` | PASS 8/8 |
| T22a | Superficie de membresias del conjunto: seis endpoints en `/api/v1/core/members` (listar, invitar, aceptar, suspender, revocar, roles) | `review-be2fd9644104f15d` | PASS 9/9 |
| T22b | Vigencia real del permiso (`PermissionService` delega en `ScopedPermission`) y atomicidad de la invitacion | `review-41e69d28d3e3d17f` | PASS 9/9 |
| T22c | Roles propios del conjunto (RN-C03): `GET/POST/PUT /api/v1/core/roles`, con la `key` inmutable, el `name` unico por conjunto, los permisos del catalogo cerrado y la baja por desactivacion | `review-52865f31707e648b` | PASS 10/10 |
| T23 | Capa del tenant root: `/api/v1/complexes` (la ruta vieja desaparece sin alias), tres pantallas web de conjuntos, el conjunto activo siempre en la cabecera, el bootstrap por consola y el dashboard con datos reales | `review-28b92ea23e099ffc` + `review-d298105e26709f1d` | PASS 10/10 |
| T22d | Auditoria (§1.6): `Auditable` en los siete dominios, la superficie de lectura con `complex.view_audit` (API + `/auditoria`) y el filtro por rango de fechas | `review-79eeb5ac81525a95` + `review-ba5104eadda8d972` + `review-e31b00b58d271296` | PASS 9/10 (el punto fallido se corrigio) |
| T25 | Deuda de T22d: el borrado de un usuario deja traza de sus membresias y asignaciones de rol; aislamiento explicito de `building_floors`, `membership_roles` y `role_permissions` | `review-cc38c73351c6ef5b` + `review-1182de50eb478eae` + `review-dcc092b557c1abe0` | PASS en S105 y S106 |
| T26 | Deuda de T22d: el coste de la escritura de la auditoria baja (sincrono, medido) y el backfill deja de depender de PostgreSQL | ronda nativa APROBADA | revision adversarial APROBADA |
| T27 | Deuda de T22d: la traza se exporta a un archivo y se filtra por actor (API y web) | 2 rondas nativas | revision adversarial atendida |
| T28 | Deuda de T23: los modulos se habilitan desde el detalle del conjunto y el menu deja de anunciar areas inexistentes | 2 rondas nativas | revision adversarial atendida |
| T29 | Deuda de T23: la salida del comando de bootstrap es saneada y la promocion de una cuenta existente exige confirmacion explicita; `/docs` cerrado como vencido | ronda nativa APROBADA | — |
| T30 | Deuda de T22a: la invitacion concurrente responde 422. Deuda de T22c: un rol desactivado no es asignable y el duplicado se detecta por SQLSTATE | ronda nativa APROBADA con correccion | — |

Ademas: el feature doc quedo **reparado** (mi resolucion del merge habia perdido los
encabezados de seccion) y el **spec del core quedo versionado**. T22c sumo la superficie de
roles del conjunto (`RolePolicy`, `RoleResource`, las dos requests y la migracion
`is_active`), con la baja por desactivacion: `ScopedPermission` y `MembershipResource`
filtran el rol inactivo, de modo que deja de conceder permisos de inmediato.

## 3. Proxima unidad: T24 (trabajo de construccion) y las decisiones abiertas

**No hay work unit a medio hacer.** El programa de deudas (T25-T30) quedo cerrado y mergeado
en `stg` (PR #32 a #37). La unica unidad grande que queda del core es **T24**: construir las
superficies de los dominios que todavia no existen. Son las **22 claves de `ComplexPermission`
sin puerta operable** (`building.*` 4, `floor.*` 4, `employment.*` 3, `occupancy.*` 2,
`parking.*` 2, `access.*` 2, `stay.*` 5; las `stay.*` son del modulo de rentas cortas, §9).
T24 es trabajo de construccion, no una deuda del programa de deudas: define su propio alcance
y sus specs (`S117` en adelante) en el feature doc.

**Y sigue abierta una decision de producto (heredada de T17):** que roles de la matriz reciben
el permiso de ver el documento de una persona en claro, y si la ficha completa debe poder
pedirlo por una peticion expresa. Ningun rol sembrado puede hoy gestionar personas sin ver
el documento.

**Programa de las decisiones de auditoria (cerrado, 2026-11-30).** Las dos decisiones anotadas
se ejecutaron en su propio programa, `odd/tasks/ziruma360-core-audit-decisiones.md` (specs
S117-S123): **T31** (D-10, el modulo del conjunto pasa a ser un dominio auditado, la siembra no
escribe traza y ningun camino de escritura puede esquivarla) y **T32** (D-11, el CSV publica un
resumen con los nombres de los atributos y ningun valor). Commits `18ebb94`, `a174b7e` y
`a85a511`; los tres PR fueron **mergeados en `stg`** el 2026-11-30 (#38 `38804e3`, #39 `8c3ca34`, #40 `7d01ecb`) y las ramas ya no existen.
**Y una decision de entrega**: `stg` esta **244 commits adelante de `main`** (`main` sigue en
`2864c2c`, PR #3). El promote de `stg` a `main` lo hace el usuario.

**Deudas que ya no aplican** (cerradas por el programa de deudas, PR #32 a #37): el rol
desactivado asignable a una membresia (T30), la deteccion del duplicado por el nombre de la
tabla (T30), la invitacion concurrente que respondia 500 (T30), la promocion a plataforma sin
confirmacion explicita (T29), el detalle crudo de la excepcion en la salida del comando (T29),
las pantallas de modulos y el "Proximamente" del menu (T28), el export y el filtro por actor
(T27), el coste de la escritura de la auditoria y el backfill dependiente de PostgreSQL (T26),
el borrado de usuario sin traza y el aislamiento de las tres tablas sin global scope (T25) y
`/docs` sin versionar (T29, cerrada como vencida).

**Como arrancar el sistema** (para validar la vista con datos reales, no de fabrica):

```sh
docker compose exec -T app php artisan z360:create-complex \
  --name="Altos del Parque" --code="altos-del-parque" \
  --admin-email="admin@altosdelparque.test" --admin-name="Ana Administracion" \
  --admin-password="z360-admin-local-2026"
```

Crea el conjunto en `draft`, el administrador, la membresia activa y el rol `platform_admin`.
Es idempotente por `code`: si el conjunto ya existe, no crea nada y devuelve codigo 1.

## 4. Playbook operativo (lo que costo aprender)

1. **Ritmo de entrega**: rama `feat/<nombre>` desde `stg`, PR manual con base `stg`. Si la
   unidad depende de otra que todavia no esta mergeada, la rama va **encadenada** sobre esa y el
   PR tambien encadenado. Nunca acumular sobre `main`.
2. **Guard de RDD**: bloquea el `git push` si el rango commiteado no esta assessed. El assess
   va con `baseRef` (**sha de 40 caracteres**) + `committedOnly: true`. Ademas **bloquea los
   comandos compuestos**: commit y push van en llamadas separadas.
3. **La ronda nativa no corre sobre el diff acumulado del core** (`lens_context_budget_exceeded`):
   cada ronda se acota a su work unit con su `baseRef`. Si el delta es solo documental, el
   proveedor lo clasifica `passive` / `acknowledged_predecessor_passive_delta` y no procede ronda.
4. **Para la captura**, el `baseRef` tiene que ser el **base tree que emite el propio STATUS**
   (no el sha del commit base): con el sha da `selector-mismatch`. El START, en cambio, acepta el
   sha del commit base, y un sha abreviado da `base-ref-unresolvable`.
5. **Conflicto de merge en el feature doc**: resolver **por seccion**, no por hunk de conflicto, y
   **verificar la estructura** (los encabezados `## ...` y los separadores `---`) contra la version
   buena. Un hunk a mano puede perder los encabezados, y el doc es el contrato que leen los workers.
   Verificar ademas que no falte ninguna entrada (specs, logs, filas) frente a las dos fuentes.
6. **En el doc, nunca escapes de backtick**: escribir codigos de backtick escapados dentro de
   un heredoc deja el backslash literal y rompe el markdown. Se detecta contando la
   secuencia backslash+backtick (ver el punto 13).
7. **Handoff del worker**: que apunte al documento y no repita el contrato. Un handoff largo hizo
   que un worker agotara su cuota de tokens y muriera **dejando las pruebas escritas pero sin
   implementar**: es un fallo recuperable, se relanza con el handoff mas corto.
8. **Verificacion independiente** (`gentle-ai-verify`): 9-10 puntos, con **mutation testing** sobre
   una copia bajo `/tmp` (nunca en el repo) y **diferencial** contra el commit base cuando el
   cambio altera comportamiento observable. Su hallazgo tipico —"algo funciona pero no esta
   protegido por ninguna prueba"— se cierra con una prueba propia (pasó en T22a y T22b).
9. **Comandos**: suite `docker compose exec -T app php artisan test` (PostgreSQL `z360_test`; la
   base de desarrollo se deja migrada y sin datos), focal con `--filter`, Pint con
   `docker compose exec -T app ./vendor/bin/pint`.
10. **Permisos con alcance**: `ScopedPermission` es la **unica** fuente de verdad (membresia
    activa + rol del conjunto o del catalogo + asignacion vigente + permiso en el catalogo).
    `PermissionService` y las policies delegan. No reimplementar esa consulta en ningun sitio.
11. **La ronda nativa hay que acotarla**: el `START` por defecto apunta a `main` y el
    candidato sale como el diff acumulado del core (`lens_context_budget_exceeded`). El `START`
    acepta el sha de 40 del commit base con `committedOnly: true` (para una unidad, el de
    `stg`) y ahi el candidato es solo la unidad.
12. **Un lente por ronda en este host**: el `START` se rechaza con `lenses-invalid` si se piden
    dos o mas; con uno solo (`risk`) pasa. Los cuatro lentes del store del perfil no llegan al
    proveedor: el store del prefijo es el que manda.
13. **Contar los escapes de backtick**: el `grep -c` de bash no distingue el backslash literal y
    cuenta lineas con backtick. Para contar de verdad:
    `python3 -c "print(open(f).read().count(chr(92)+chr(96)))"`.
14. **El commit documental de cierre no necesita otra ronda**: el guard de RDD vuelve a avisar
    que hay un candidato sin revisar (es el mismo codigo con el delta del cierre), pero el
    proveedor lo clasifica `acknowledged_predecessor_passive_delta` y **detiene** la ronda: el
    predecesor ya aprobado con la autoridad quemada mas un delta solo documental no se revisa.
    Es el cierre esperado, no un pendiente.

## 5. Deudas abiertas

- **T24 (construccion)**: las 22 claves de `ComplexPermission` sin puerta operable
  (`building.*`, `floor.*`, `employment.*`, `occupancy.*`, `parking.*`, `access.*`, y las
  `stay.*` que son del modulo de rentas cortas, §9). Es la unidad grande pendiente del core.
- **D-10**: **decidido y ejecutado el 2026-11-30**: el cambio de estado de un modulo del conjunto
  **se audita** (PR #39, rama `feat/audit-module-state`).
- **D-11**: **decidido y ejecutado el 2026-11-30**: el CSV descargable **reduce los snapshots a un
  resumen** con los nombres de los atributos, sin publicar valores (PR #40, rama
  `feat/audit-export-summary`).
- **Decision de producto heredada de T17**: que roles de la matriz reciben el permiso de ver
  el documento de una persona en claro, y si la ficha completa debe poder pedirlo por peticion
  expresa. Ningun rol sembrado puede hoy gestionar personas sin ver el documento.
- **Deudas heredadas de T9-T16**, registradas en `odd/ziruma360-core-admin/tasks.md`: los siete
  hallazgos informativos de T16 (ninguno bloqueante), las deudas de T17 (`/api/v1/buildings`
  sin `auth`, `ComplexContext` como estatico, `down()` inerte), las diferidas de T12, T13, T14
  y T15 (RN-P01, RN-P12, el vocabulario cerrado de `scope` y `schedule`, entre otras).
- **RN-P01 y SEG-P01**: diferidas por el spec.
- **Trabajo posterior anotado en el programa de deudas, no bloqueante**: `R2-service-http-abort`
  (el servicio de dominio lanza el `abort(422)` de HTTP), `JD-A-005` (la web responde 302 y
  respeta un `Referer` externo ante un actor no numerico) y la forma del mensaje de S114
  (`errors.roles.N` en vez de `message` de primer nivel).
- Los lentes de revision nativa **no tienen modelo por defecto**: hay que asignarlo en la
  configuracion del host. El store del perfil (`~/.pi/gentle-ai/models.json`) y
  `subagents.json` ya quedaron con las cuatro entradas, pero el store del prefijo
  (`install/config/models.json`, que es el que consulta el proveedor) solo tiene el de
  `review-risk`: con dos o mas lentes el `START` se rechaza con `lenses-invalid`. Es configuracion
  del host, fuera de este repositorio.
- El `/docs` ya no esta ignorado, pero solo esta incluido el spec (ver la nota de la seccion 1).
