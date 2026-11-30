<?php

namespace App\Http\Controllers\Web;

use App\Enums\FloorType;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\BuildingFloor;
use App\Models\User;
use App\Policies\BuildingFloorPolicy;
use App\Services\ComplexContext;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * La superficie de los pisos (`building_floors`, specs S136-S139).
 *
 * Los pisos son la estructura fisica del conjunto (spec §3.3): edificio,
 * numero de piso (los negativos son sotanos), tipo, nombre y estado. La
 * puerta es la de la estructura fisica (spec S128): `floor.view` para leer,
 * `floor.create` para el alta y la generacion asistida, `floor.edit` para
 * editar y `floor.delete` para desactivar.
 *
 * Cuatro reglas gobiernan el controller:
 *
 * 1. **La puerta va antes de la validacion** (spec S129): un actor sin
 *    permiso recibe 403 aunque mande un payload invalido, y el dato
 *    rechazado queda sin cambios.
 * 2. **El aislamiento es explicito** (spec S137): `building_floors` no usa el
 *    trait `BelongsToComplex`, asi que el conjunto de un piso se resuelve
 *    leyendo su edificio. El listado muestra solo los pisos de los edificios
 *    del conjunto activo, y un piso de otro conjunto es **404** (no 403) en
 *    su edicion y su desactivacion.
 * 3. **Nada se borra** (spec S130, S138): la baja es una desactivacion
 *    (`status = inactive`). No hay superficie de borrado duro, y la FK
 *    `property_units_building_floor_fk` (`ON DELETE RESTRICT`) deja el
 *    historial de las unidades a salvo.
 * 4. **El error de la base se traduce a 422** (spec S139): la violacion del
 *    `UNIQUE(building_id, floor_number)` sale con un mensaje propio del
 *    dominio, sin exponer el error crudo de Postgres.
 */
class FloorController extends Controller
{
    /**
     * Los estados de un piso.
     *
     * El dominio guarda el estado como texto (`status`), asi que las
     * etiquetas viven aqui, al lado de la puerta que las publica.
     *
     * @var array<string, string>
     */
    private const STATUS_LABELS = [
        'active' => 'Activo',
        'inactive' => 'Inactivo',
    ];

    /**
     * Listado de los pisos del conjunto activo.
     *
     * El listado exige `floor.view` en el conjunto activo: sin el permiso la
     * respuesta es 403, nunca un listado vacio (SEG-C02).
     */
    public function index(Request $request): InertiaResponse
    {
        $this->authorizeViewAny($request);

        return $this->renderListing($request, null);
    }

    /**
     * Listado de los pisos de **un edificio** del conjunto activo.
     *
     * La puerta va antes que nada: sin `floor.view` la respuesta es 403. Un
     * edificio de otro conjunto no existe para este actor: 404.
     */
    public function indexByBuilding(Request $request, string $building): InertiaResponse
    {
        $this->authorizeViewAny($request);

        $resolved = Building::query()
            ->withoutGlobalScope('complex')
            ->where('uuid', $building)
            ->first();

        abort_if($resolved === null || (int) $resolved->residential_complex_id !== $this->complexId(), 404);

        return $this->renderListing($request, $resolved);
    }

    /**
     * Formulario de alta.
     *
     * El formulario exige `floor.create` (spec S128).
     */
    public function create(Request $request): InertiaResponse
    {
        $this->authorizeCreate($request);

        return Inertia::render('Floors/Create', [
            'buildings' => $this->buildings(),
            'floorTypes' => $this->floorTypes(),
            'statuses' => $this->statuses(),
        ]);
    }

    /**
     * Alta de un piso.
     *
     * La puerta va **antes** de la validacion (spec S129) y el error de la
     * base (el `UNIQUE(building_id, floor_number)`) se traduce a 422 con un
     * mensaje propio (spec S139).
     */
    public function store(Request $request): SymfonyResponse
    {
        $this->authorizeCreate($request);

        // La puerta de **desactivar** va tambien antes de la validacion
        // (spec S129): crear un piso desactivado exige `floor.delete`, y un
        // actor sin ese permiso recibe 403 aunque el payload sea invalido.
        if ($request->input('status') === 'inactive') {
            abort_unless(
                $this->policy()->deactivate($request->user(), $this->complexId()),
                403,
                'No tienes permiso para crear pisos desactivados.'
            );
        }

        // El edificio se resuelve en el conjunto activo: el aislamiento es
        // explicito (spec S137) y un edificio ajeno no existe aqui.
        $building = null;

        if (is_numeric($request->input('building_id'))) {
            $building = $this->resolveBuilding($request->input('building_id'));
        }

        $validated = $this->validatePayload($request, true);

        try {
            // La escritura va en una transaccion: si la base rechaza el
            // `UNIQUE(building_id, floor_number)`, la transaccion se
            // revierte sola y la conexion queda utilizable para responder.
            DB::transaction(function () use ($validated, $building): void {
                BuildingFloor::create([
                    'building_id' => $building?->id ?? (int) $validated['building_id'],
                    'floor_number' => $validated['floor_number'],
                    'floor_type' => $validated['floor_type'],
                    'name' => $validated['name'] ?? null,
                    'status' => $validated['status'] ?? 'active',
                ]);
            });
        } catch (QueryException $exception) {
            return $this->databaseErrorResponse($request, $exception);
        }

        return redirect()->route('floors.index')
            ->with('success', 'Piso creado exitosamente.');
    }

    /**
     * Formulario de edicion.
     *
     * El formulario exige `floor.edit` (spec S128).
     */
    public function edit(Request $request, BuildingFloor $floor): InertiaResponse
    {
        $floor = $this->resolveFloor($floor);

        $this->authorizeUpdate($request, $floor);

        return Inertia::render('Floors/Edit', [
            'floor' => $this->floorPayload($floor),
            'floorTypes' => $this->floorTypes(),
            'statuses' => $this->statuses(),
            'canDeactivate' => $this->policy()->deactivate($request->user(), $this->complexId()),
        ]);
    }

    /**
     * Edicion de un piso.
     *
     * La puerta va **antes** de la validacion (spec S129): sin el permiso
     * el piso queda como estaba.
     *
     * Cambiar el **estado** es una desactivacion (o una reactivacion) y por
     * eso exige su propia puerta, `floor.delete`: de lo contrario la puerta
     * de desactivar se esquivaria escribiendo `status` en la edicion.
     */
    public function update(Request $request, BuildingFloor $floor): SymfonyResponse
    {
        $user = $request->user();

        $floor = $this->resolveFloor($floor);

        $this->authorizeUpdate($request, $floor);

        // La puerta de **desactivar** va tambien antes de la validacion
        // (spec S129): cambiar el estado exige `floor.delete`, y un actor
        // sin ese permiso recibe 403 aunque el payload sea invalido.
        $this->authorizeStatusChange($user, $floor, $request->input('status'));

        $validated = $this->validatePayload($request, false);

        try {
            // La escritura y la comprobacion de puerta van en la misma
            // transaccion, con la fila bloqueada: si el estado o los
            // permisos cambian entre el chequeo y la escritura, la
            // comparacion se hace contra el estado **vigente** y el permiso
            // se resuelve en el mismo instante de la escritura.
            DB::transaction(function () use ($user, $floor, $validated): void {
                $current = BuildingFloor::query()
                    ->whereKey($floor->getKey())
                    ->lockForUpdate()
                    ->firstOrFail();

                abort_unless(
                    $this->policy()->update($user, $current),
                    403,
                    'No tienes permiso para editar este piso.'
                );

                $this->authorizeStatusChange($user, $current, $validated['status'] ?? null);

                $current->update([
                    'floor_number' => $validated['floor_number'],
                    'floor_type' => $validated['floor_type'],
                    'name' => $validated['name'] ?? null,
                    'status' => $validated['status'] ?? $current->status,
                ]);
            });
        } catch (QueryException $exception) {
            return $this->databaseErrorResponse($request, $exception);
        }

        return redirect()->route('floors.index')
            ->with('success', 'Piso actualizado exitosamente.');
    }

    /**
     * Desactivacion de un piso.
     *
     * La baja es una **desactivacion** (`status = inactive`) y nunca un
     * borrado (spec S130, S138): lo que tiene historial no se borra, y la FK
     * `property_units_building_floor_fk` es `ON DELETE RESTRICT`. La puerta
     * es `floor.delete` (spec S128).
     */
    public function deactivate(Request $request, BuildingFloor $floor): RedirectResponse
    {
        $user = $request->user();

        $floor = $this->resolveFloor($floor);

        $this->authorizeDisable($request, $floor);

        DB::transaction(function () use ($user, $floor): void {
            $current = BuildingFloor::query()
                ->whereKey($floor->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $this->policy()->disable($user, $current),
                403,
                'No tienes permiso para desactivar este piso.'
            );

            $current->update(['status' => 'inactive']);
        });

        return redirect()->route('floors.index')
            ->with('success', 'Piso desactivado exitosamente.');
    }

    // ==================== Helpers ====================

    /**
     * El listado de pisos.
     *
     * El aislamiento es **explicito** (spec S137): la tabla de pisos no
     * lleva el ambito global de `BelongsToComplex`, asi que los pisos se
     * filtran por los edificios del conjunto activo, leidos de la tabla de
     * edificios.
     */
    protected function renderListing(Request $request, ?Building $building): InertiaResponse
    {
        $complexId = $this->complexId();

        // Los filtros se aplican con una comparacion explicita (`!== null`),
        // no con la verdadiness de `when()`: el texto "0" es **falsy** en
        // PHP, y un nombre puede ser "0".
        $search = $this->filterText($request->query('search'));
        $status = $this->filterText($request->query('status'));
        $floorType = $this->filterText($request->query('floor_type'));
        // El listado por edificio impone su filtro: el listing de un
        // edificio es el de ese edificio, no el del conjunto.
        $buildingUuid = $building?->uuid ?? $this->filterText($request->query('building'));

        $floors = BuildingFloor::query()
            ->whereHas('building', function ($query) use ($complexId) {
                $query->withoutGlobalScope('complex')
                    ->where('residential_complex_id', $complexId);
            })
            ->when($search !== null, function ($query) use ($search) {
                $query->where('name', 'like', "%{$search}%");
            })
            ->when($status !== null, function ($query) use ($status) {
                $query->where('status', $status);
            })
            ->when($floorType !== null, function ($query) use ($floorType) {
                $query->where('floor_type', $floorType);
            })
            ->when($buildingUuid !== null, function ($query) use ($buildingUuid) {
                $query->whereHas('building', function ($query) use ($buildingUuid) {
                    $query->withoutGlobalScope('complex')
                        ->where('uuid', $buildingUuid);
                });
            })
            ->with(['building' => function ($query) {
                $query->withoutGlobalScope('complex');
            }])
            ->orderBy('floor_number')
            ->orderBy('id')
            ->paginate(12)
            ->withQueryString();

        $floors->getCollection()->transform(function (BuildingFloor $floor) {
            return $this->floorPayload($floor);
        });

        $filters = $request->only(['search', 'status', 'floor_type', 'building']);

        if ($building !== null) {
            $filters['building'] = $building->uuid;
        }

        return Inertia::render('Floors/Index', [
            'floors' => $floors,
            'filters' => $filters,
            'statuses' => $this->statuses(),
            'floorTypes' => $this->floorTypes(),
            'buildings' => $this->buildings(),
            // El listado por edificio deja el filtro puesto.
            'selectedBuilding' => $building?->uuid,
            // La pantalla muestra lo que el actor puede hacer, pero la puerta
            // la vuelve a exigir el servidor: el menu no es la seguridad, es
            // la cortesia.
            'canCreate' => $this->policy()->create($request->user(), $complexId),
            'canEdit' => $this->policy()->edit($request->user(), $complexId),
            'canDelete' => $this->policy()->deactivate($request->user(), $complexId),
        ]);
    }

    /**
     * Los datos de un piso, como los publica la pantalla.
     *
     * @return array<string, mixed>
     */
    protected function floorPayload(BuildingFloor $floor): array
    {
        $building = $floor->building;

        return [
            'id' => $floor->id,
            'uuid' => $floor->uuid,
            'building' => $building?->name,
            'building_uuid' => $building?->uuid,
            'floor_number' => $floor->floor_number,
            'floor_type' => $floor->floor_type?->value,
            'floor_type_label' => $floor->floor_type?->label(),
            'name' => $floor->name,
            'status' => $floor->status,
            'status_label' => $this->statusLabel($floor->status),
            'created_at' => $floor->created_at?->toISOString(),
        ];
    }

    /**
     * La politica de los pisos.
     */
    protected function policy(): BuildingFloorPolicy
    {
        return app(BuildingFloorPolicy::class);
    }

    /**
     * El conjunto activo.
     *
     * Es el mismo contexto que manda en el ambito global de
     * `BelongsToComplex`: la puerta y los datos que se ven hablan del mismo
     * conjunto.
     */
    protected function complexId(): ?int
    {
        $complexId = ComplexContext::getCurrentComplexId();

        return $complexId === null ? null : (int) $complexId;
    }

    /**
     * El piso, resuelto en el conjunto activo.
     *
     * El aislamiento de los pisos es explicito (spec S137), asi que se
     * comprueba aqui y no en la puerta:
     *
     * - sin conjunto resuelto no hay conjunto con el que comparar: la
     *   puerta se cierra (403);
     * - un piso de otro conjunto **no existe** para este actor: 404, no 403.
     */
    protected function resolveFloor(BuildingFloor $floor): BuildingFloor
    {
        $complexId = $this->complexId();

        abort_if(
            $complexId === null,
            403,
            'No tienes permiso para operar los pisos de este conjunto.'
        );

        // El conjunto del piso se resuelve leyendo su edificio.
        $floorComplexId = $floor->resolveComplexId();

        abort_if($floorComplexId === null || $floorComplexId !== $complexId, 404);

        return $floor;
    }

    /**
     * El edificio del piso, resuelto en el conjunto activo.
     *
     * Un edificio de otro conjunto no existe para este actor: 404.
     */
    protected function resolveBuilding(mixed $buildingId): Building
    {
        $building = Building::query()
            ->withoutGlobalScope('complex')
            ->whereKey((int) $buildingId)
            ->first();

        abort_if($building === null || (int) $building->residential_complex_id !== $this->complexId(), 404);

        return $building;
    }

    /**
     * Los edificios del conjunto activo.
     *
     * @return Collection<int, array{id: int, uuid: string, name: string}>
     */
    protected function buildings(): Collection
    {
        $complexId = $this->complexId();

        if ($complexId === null) {
            return collect();
        }

        return Building::query()
            ->withoutGlobalScope('complex')
            ->where('residential_complex_id', $complexId)
            ->orderBy('name')
            ->get()
            ->map(fn (Building $building): array => [
                'id' => $building->id,
                'uuid' => $building->uuid,
                'name' => $building->name,
            ])
            ->values();
    }

    /**
     * El listado exige `floor.view` en el conjunto activo.
     */
    protected function authorizeViewAny(Request $request): void
    {
        abort_unless(
            $this->policy()->viewAny($request->user(), $this->complexId()),
            403,
            'No tienes permiso para consultar los pisos del conjunto.'
        );
    }

    /**
     * El alta exige `floor.create` en el conjunto activo.
     */
    protected function authorizeCreate(Request $request): void
    {
        abort_unless(
            $this->policy()->create($request->user(), $this->complexId()),
            403,
            'No tienes permiso para crear pisos en este conjunto.'
        );
    }

    /**
     * La edicion exige `floor.edit` sobre el piso.
     */
    protected function authorizeUpdate(Request $request, BuildingFloor $floor): void
    {
        abort_unless(
            $this->policy()->update($request->user(), $floor),
            403,
            'No tienes permiso para editar este piso.'
        );
    }

    /**
     * La desactivacion exige `floor.delete` sobre el piso.
     */
    protected function authorizeDisable(Request $request, BuildingFloor $floor): void
    {
        abort_unless(
            $this->policy()->disable($request->user(), $floor),
            403,
            'No tienes permiso para desactivar este piso.'
        );
    }

    /**
     * La puerta de desactivar, antes de validar (spec S129).
     *
     * Sin ella, `floor.edit` alcanza para desactivar el piso escribiendo
     * `status` en la edicion, y la puerta de desactivar no seria una puerta:
     * el permiso decide, y el permiso de desactivar es el de desactivar.
     *
     * El estado que llega en el payload se compara con el vigente: si no
     * cambia, la edicion no es una desactivacion y no pide la puerta. La
     * comprobacion fina (contra la fila bloqueada) se hace en la transaccion:
     * esta es la que responde 403 **antes** de la validacion.
     */
    protected function authorizeStatusChange(User $user, BuildingFloor $floor, mixed $status): void
    {
        if (! is_string($status) || $status === $floor->status) {
            return;
        }

        abort_unless(
            $this->policy()->disable($user, $floor),
            403,
            'No tienes permiso para cambiar el estado de este piso.'
        );
    }

    /**
     * La validacion **inline** del payload (sin FormRequest).
     *
     * - `building_id`: obligatorio en el alta. La pertenencia al conjunto
     *   activo la exige el aislamiento explicito (spec S137), no la base.
     * - `floor_number`: obligatorio, entero. Los negativos son los sotanos.
     * - `floor_type`: obligatorio, uno de los tipos del dominio.
     * - `name`: opcional.
     * - `status`: el estado es una desactivacion y tiene su propia puerta,
     *   asi que solo se acepta si quien edita puede desactivar.
     *
     * @return array<string, mixed>
     */
    protected function validatePayload(Request $request, bool $withBuilding): array
    {
        $rules = [
            'floor_number' => 'required|integer|min:-100|max:100',
            'floor_type' => 'required|string|in:residential,basement,parking,terrace,commercial,other',
            'name' => 'nullable|string|max:255',
            'status' => 'nullable|string|in:active,inactive',
        ];

        if ($withBuilding) {
            $rules = ['building_id' => 'required|integer|exists:buildings,id'] + $rules;
        }

        return $request->validate($rules);
    }

    /**
     * El error de la base traducido a 422 con un mensaje propio.
     *
     * El error crudo de Postgres (SQLSTATE, nombre del indice, ...) no sale
     * de aqui: el actor ve un mensaje del dominio.
     */
    protected function databaseErrorResponse(Request $request, QueryException $exception): SymfonyResponse
    {
        report($exception);

        $message = match ((string) $exception->getCode()) {
            '23505' => 'El número de piso ya existe en este edificio.',
            '22003' => 'El número de piso está fuera del rango permitido.',
            default => 'No se pudo guardar el piso: los datos no son válidos.',
        };

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'errors' => ['floor_number' => [$message]],
            ], 422);
        }

        return response($this->errorPage($message), 422);
    }

    /**
     * A donde vuelve el boton "Volver" de la pagina de error.
     *
     * La pagina anterior la decide el cliente (la cabecera `Referer`), asi
     * que **no se refleja tal cual**: un enlace a un host ajeno (o a un
     * esquema que no sea http) en una pagina de la aplicacion es un
     * redirect abierto. Solo se vuelve si es del mismo origen; si no, al
     * listado.
     */
    protected function safeBackUrl(): string
    {
        $fallback = route('floors.index');
        $previous = url()->previous();

        if (! is_string($previous) || $previous === '') {
            return $fallback;
        }

        $base = rtrim(url('/'), '/');

        return str_starts_with($previous, $base.'/') || $previous === $base
            ? $previous
            : $fallback;
    }

    /**
     * Un filtro del listado, limpio.
     *
     * Un parametro de consulta puede llegar como lista (una URL mal formada
     * o manipulada): un filtro se aplica como texto, y lo que no es texto no
     * es un filtro. Ademas el texto tiene un tope: no es una consulta de
     * busqueda que deba llevar el limite de la base.
     */
    protected function filterText(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, 100);
    }

    /**
     * La pagina de error de la puerta (422).
     *
     * El mensaje es del dominio y la pagina ofrece el camino de vuelta: el
     * actor no ve ni el error crudo de la base ni una pantalla en blanco.
     */
    protected function errorPage(string $message): string
    {
        $back = htmlspecialchars($this->safeBackUrl(), ENT_QUOTES, 'UTF-8');
        $safe = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');

        return <<<HTML
        <!doctype html>
        <html lang="es">
        <head>
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>No se pudo guardar el piso</title>
        </head>
        <body style="font-family: system-ui, sans-serif; margin: 0; padding: 2rem; background: #f9fafb; color: #1d2939;">
            <main style="max-width: 32rem; margin: 0 auto; background: #ffffff; border: 1px solid #e4e7ec; border-radius: 0.75rem; padding: 1.5rem;">
                <h1 style="margin: 0 0 0.5rem; font-size: 1.25rem;">No se pudo guardar el piso</h1>
                <p style="margin: 0 0 1.5rem; color: #475467;">{$safe}</p>
                <a href="{$back}" style="display: inline-block; background: #465fff; color: #ffffff; border-radius: 0.5rem; padding: 0.625rem 1.25rem; font-size: 0.875rem; text-decoration: none;">Volver</a>
            </main>
        </body>
        </html>
        HTML;
    }

    /**
     * Los estados publicados por la pantalla.
     *
     * @return array<int, array{value: string, label: string}>
     */
    protected function statuses(): array
    {
        $statuses = [];

        foreach (self::STATUS_LABELS as $value => $label) {
            $statuses[] = ['value' => $value, 'label' => $label];
        }

        return $statuses;
    }

    /**
     * Los tipos de piso publicados por la pantalla.
     *
     * @return array<int, array{value: string, label: string}>
     */
    protected function floorTypes(): array
    {
        $types = [];

        foreach (FloorType::cases() as $case) {
            $types[] = ['value' => $case->value, 'label' => $case->label()];
        }

        return $types;
    }

    /**
     * La etiqueta de un estado.
     */
    protected function statusLabel(?string $status): string
    {
        return self::STATUS_LABELS[(string) $status] ?? (string) $status;
    }
}
