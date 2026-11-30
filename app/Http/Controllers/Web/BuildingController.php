<?php

namespace App\Http\Controllers\Web;

use App\Enums\BuildingStatus;
use App\Enums\BuildingType;
use App\Http\Controllers\Controller;
use App\Models\Building;
use App\Models\BuildingFloor;
use App\Models\User;
use App\Policies\BuildingPolicy;
use App\Services\ComplexContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class BuildingController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * La estructura fisica tiene puerta (specs S124-S127): el listado exige
     * `building.view` en el conjunto activo. Sin el permiso la respuesta es
     * 403, nunca un listado vacio (SEG-C02).
     */
    public function index(Request $request): Response
    {
        $this->authorizeViewAny($request);

        $buildings = Building::with(['floors'])
            ->when($request->search, function ($query, $search) {
                $query->where('name', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            })
            ->when($request->building_type, function ($query, $type) {
                $query->where('building_type', $type);
            })
            ->when($request->status, function ($query, $status) {
                $query->where('status', $status);
            })
            ->orderBy('name')
            ->paginate(12)
            ->withQueryString();

        // El conteo de pisos es informacion de los pisos: sin `floor.view`
        // el listado no lo publica (el permiso decide, y el dato tambien).
        $canViewFloors = $this->policy()->viewFloorsOf($request->user(), $this->complexId());

        // Transform for Vue
        $buildings->getCollection()->transform(function ($building) use ($canViewFloors) {
            return [
                'id' => $building->id,
                'uuid' => $building->uuid,
                'name' => $building->name,
                'code' => $building->code,
                'building_type' => $building->building_type->value,
                'building_type_label' => $building->building_type->label(),
                'floor_count' => $building->floor_count,
                'has_elevators' => $building->has_elevators,
                'elevator_count' => $building->elevator_count,
                'status' => $building->status->value,
                'status_label' => $building->status->label(),
                'floors_count' => $canViewFloors ? $building->floors->count() : null,
                'created_at' => $building->created_at->toISOString(),
            ];
        });

        return Inertia::render('Buildings/Index', [
            'buildings' => $buildings,
            'filters' => $request->only(['search', 'building_type', 'status']),
            'buildingTypes' => array_map(fn ($t) => ['value' => $t->value, 'label' => $t->label()], BuildingType::cases()),
            'statuses' => array_map(fn ($s) => ['value' => $s->value, 'label' => $s->label()], BuildingStatus::cases()),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     *
     * El formulario de alta exige `building.create` (spec S124).
     */
    public function create(Request $request): Response
    {
        $this->authorizeCreate($request);

        return Inertia::render('Buildings/Create', [
            'buildingTypes' => array_map(fn ($t) => ['value' => $t->value, 'label' => $t->label()], BuildingType::cases()),
            'statuses' => array_map(fn ($s) => ['value' => $s->value, 'label' => $s->label()], BuildingStatus::cases()),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * El alta exige `building.create` (spec S124): sin el permiso no se
     * escribe nada.
     */
    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        $this->authorizeCreate($request);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:50',
            'building_type' => 'required|string',
            'floor_count' => 'nullable|integer|min:1|max:100',
            'apartments_per_floor_reference' => 'nullable|integer|min:1|max:50',
            'has_elevators' => 'boolean',
            'elevator_count' => 'nullable|integer|min:1|max:20',
            'status' => 'string',
            'metadata' => 'nullable|array',
        ]);

        // Un edificio **desactivado** se crea con la puerta de desactivar:
        // crear uno desactivado no es crear, es materializar un estado que
        // exige `building.delete`.
        if (($validated['status'] ?? null) === BuildingStatus::INACTIVE->value) {
            abort_unless(
                $this->policy()->deactivate($user, $this->complexId()),
                403,
                'No tienes permiso para crear edificios desactivados.'
            );
        }

        // Validate elevator constraint
        if ($validated['has_elevators'] ?? false) {
            $validator = Validator::make($validated, [
                'elevator_count' => 'required|integer|min:1',
            ]);
            if ($validator->fails()) {
                return redirect()->back()->withErrors($validator)->withInput();
            }
        }

        Building::create($validated);

        return redirect()->route('buildings.index')
            ->with('success', 'Edificio creado exitosamente.');
    }

    /**
     * Display the specified resource.
     *
     * La ficha exige `building.view` (spec S124) y solo muestra los pisos
     * del edificio cuando el actor tiene `floor.view` (spec S125).
     */
    public function show(Request $request, Building $building): Response
    {
        $user = $request->user();

        abort_unless(
            $this->policy()->view($user, $building),
            403,
            'No tienes permiso para consultar este edificio.'
        );

        $canViewFloors = $this->policy()->viewFloors($user, $building);

        $building->load(['floors' => function ($query) {
            $query->orderBy('floor_number');
        }]);

        return Inertia::render('Buildings/Show', [
            'building' => [
                'id' => $building->id,
                'uuid' => $building->uuid,
                'name' => $building->name,
                'code' => $building->code,
                'building_type' => $building->building_type->value,
                'building_type_label' => $building->building_type->label(),
                'floor_count' => $building->floor_count,
                'apartments_per_floor_reference' => $building->apartments_per_floor_reference,
                'has_elevators' => $building->has_elevators,
                'elevator_count' => $building->elevator_count,
                'status' => $building->status->value,
                'status_label' => $building->status->label(),
                'created_at' => $building->created_at->toISOString(),
                'updated_at' => $building->updated_at->toISOString(),
                'floors' => $canViewFloors ? $building->floors->map(fn ($floor) => [
                    'id' => $floor->id,
                    'uuid' => $floor->uuid,
                    'floor_number' => $floor->floor_number,
                    'floor_type' => $floor->floor_type->value,
                    'floor_type_label' => $floor->floor_type->label(),
                    'name' => $floor->name,
                    'display_name' => $floor->display_name,
                    'status' => $floor->status,
                    'units_count' => $floor->units->count(),
                ]) : [],
            ],
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     *
     * El formulario de edicion exige `building.edit` (spec S124).
     */
    public function edit(Request $request, Building $building): Response
    {
        $user = $request->user();

        abort_unless(
            $this->policy()->update($user, $building),
            403,
            'No tienes permiso para editar este edificio.'
        );

        return Inertia::render('Buildings/Edit', [
            'building' => [
                'id' => $building->id,
                'uuid' => $building->uuid,
                'name' => $building->name,
                'code' => $building->code,
                'building_type' => $building->building_type->value,
                'floor_count' => $building->floor_count,
                'apartments_per_floor_reference' => $building->apartments_per_floor_reference,
                'has_elevators' => $building->has_elevators,
                'elevator_count' => $building->elevator_count,
                'status' => $building->status->value,
            ],
            'buildingTypes' => array_map(fn ($t) => ['value' => $t->value, 'label' => $t->label()], BuildingType::cases()),
            'statuses' => array_map(fn ($s) => ['value' => $s->value, 'label' => $s->label()], BuildingStatus::cases()),
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * La edicion exige `building.edit` (spec S124): sin el permiso el
     * edificio queda como estaba.
     *
     * Cambiar el **estado** del edificio es una desactivacion (o una
     * reactivacion) y por eso exige su propia puerta, `building.delete`
     * (spec S124): de lo contrario la puerta de desactivar se esquivaria
     * escribiendo `status` por el `PUT` (hallazgo `R1-building-edit-status-bypass`
     * de la ronda nativa).
     */
    public function update(Request $request, Building $building): RedirectResponse
    {
        $user = $request->user();

        // La puerta va **antes** de la validacion: un actor sin
        // `building.edit` recibe 403 aunque mande un payload invalido (la
        // validacion no puede responder primero: quien decide es el permiso).
        abort_unless(
            $this->policy()->update($user, $building),
            403,
            'No tienes permiso para editar este edificio.'
        );

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:50',
            'building_type' => 'required|string',
            'floor_count' => 'nullable|integer|min:1|max:100',
            'apartments_per_floor_reference' => 'nullable|integer|min:1|max:50',
            'has_elevators' => 'boolean',
            'elevator_count' => 'nullable|integer|min:1|max:20',
            'status' => 'string',
            'metadata' => 'nullable|array',
        ]);

        // Validate elevator constraint
        if ($validated['has_elevators'] ?? false) {
            $validator = Validator::make($validated, [
                'elevator_count' => 'required|integer|min:1',
            ]);
            if ($validator->fails()) {
                return redirect()->back()->withErrors($validator)->withInput();
            }
        }

        // La escritura y las dos comprobaciones de puerta van en la misma
        // transaccion, con la fila bloqueada: si el estado o los permisos
        // cambian entre el chequeo y la escritura, la comparacion se hace
        // contra el estado **vigente** y el permiso se resuelve en el mismo
        // instante de la escritura (hallazgos `R3-001` y
        // `R3-permission-check-before-write` de las rondas nativas).
        DB::transaction(function () use ($user, $building, $validated): void {
            $current = Building::query()
                ->whereKey($building->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless(
                $this->policy()->update($user, $current),
                403,
                'No tienes permiso para editar este edificio.'
            );

            $this->authorizeStatusChange($user, $current, $validated);

            $current->update($validated);
        });

        return redirect()->route('buildings.show', $building->uuid)
            ->with('success', 'Edificio actualizado exitosamente.');
    }

    /**
     * Remove the specified resource from storage.
     *
     * La baja es una **desactivacion** (`status = inactive`) y exige
     * `building.delete` (spec S124).
     */
    public function destroy(Request $request, Building $building): RedirectResponse
    {
        $user = $request->user();

        abort_unless(
            $this->policy()->disable($user, $building),
            403,
            'No tienes permiso para desactivar este edificio.'
        );

        // Soft delete by setting status to inactive
        $building->update(['status' => BuildingStatus::INACTIVE->value]);

        return redirect()->route('buildings.index')
            ->with('success', 'Edificio desactivado exitosamente.');
    }

    /**
     * Generate floors for a building.
     *
     * La generacion asistida exige `floor.create` (spec S125).
     */
    public function generateFloors(Request $request, Building $building): RedirectResponse
    {
        $user = $request->user();

        abort_unless(
            $this->policy()->createFloors($user, $building),
            403,
            'No tienes permiso para generar pisos en este edificio.'
        );

        $validated = $request->validate([
            'start_floor' => 'required|integer|min:-10|max:100',
            'end_floor' => 'required|integer|gte:start_floor|max:100',
            'basement_floors' => 'nullable|integer|min:0|max:10',
        ]);

        $floors = [];
        $floorNumber = $validated['start_floor'];

        // Generate basement floors first (negative numbers)
        $basementCount = $validated['basement_floors'] ?? 0;
        for ($i = 1; $i <= $basementCount; $i++) {
            $floors[] = [
                'building_id' => $building->id,
                'floor_number' => -$i,
                'floor_type' => 'basement',
                'name' => "Sótano {$i}",
                'status' => 'active',
            ];
        }

        // Generate floors from start to end
        for ($f = $validated['start_floor']; $f <= $validated['end_floor']; $f++) {
            if ($f === 0) {
                continue; // Skip ground floor (usually)
            }
            $floors[] = [
                'building_id' => $building->id,
                'floor_number' => $f,
                'floor_type' => 'residential',
                'name' => $f > 0 ? "Piso {$f}" : null,
                'status' => 'active',
            ];
        }

        // The floors are written through the model: the bulk insert skipped
        // the model events, so the floors had no uuid, no complex and no
        // trail (spec S106). The whole range is written inside a
        // transaction: the bulk insert it replaced was a single statement,
        // and writing the floors one by one would leave the floors written
        // before a failure committed, so a failed generation would report a
        // failure and leave a half-built building.
        try {
            DB::transaction(function () use ($floors): void {
                foreach ($floors as $floor) {
                    BuildingFloor::create($floor);
                }
            });
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->route('buildings.show', $building->uuid)
                ->withErrors(['floors' => 'No se pudieron generar los pisos: el rango ya existe o la escritura falló.']);
        }

        return redirect()->route('buildings.show', $building->uuid)
            ->with('success', count($floors).' pisos creados exitosamente.');
    }

    // ==================== Helpers ====================

    /**
     * La politica de la estructura fisica.
     */
    protected function policy(): BuildingPolicy
    {
        return app(BuildingPolicy::class);
    }

    /**
     * El conjunto activo.
     *
     * Es el mismo contexto que manda en el ambito global de `BelongsToComplex`:
     * la puerta y los datos que se ven hablan del mismo conjunto.
     */
    protected function complexId(): ?int
    {
        $complexId = ComplexContext::getCurrentComplexId();

        return $complexId === null ? null : (int) $complexId;
    }

    /**
     * El listado exige `building.view` en el conjunto activo.
     */
    protected function authorizeViewAny(Request $request): void
    {
        $user = $request->user();

        abort_unless(
            $this->policy()->viewAny($user, $this->complexId()),
            403,
            'No tienes permiso para consultar los edificios del conjunto.'
        );
    }

    /**
     * El alta exige `building.create` en el conjunto activo.
     */
    protected function authorizeCreate(Request $request): void
    {
        $user = $request->user();

        abort_unless(
            $this->policy()->create($user, $this->complexId()),
            403,
            'No tienes permiso para crear edificios en este conjunto.'
        );
    }

    /**
     * Cambiar el estado del edificio exige la puerta de desactivar.
     *
     * Sin ella, `building.edit` alcanza para desactivar el edificio
     * escribiendo `status` en la edicion, y la puerta de `destroy` no seria
     * una puerta: el permiso decide, y el permiso de desactivar es el de
     * desactivar (spec S124).
     */
    protected function authorizeStatusChange(User $user, Building $building, array $validated): void
    {
        $status = $validated['status'] ?? null;

        if ($status === null || $status === $building->status->value) {
            return;
        }

        abort_unless(
            $this->policy()->disable($user, $building),
            403,
            'No tienes permiso para cambiar el estado de este edificio.'
        );
    }
}
