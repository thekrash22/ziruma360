<?php

use App\Enums\MembershipStatus;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\Web\ApartmentController;
use App\Http\Controllers\Web\ApartmentTypeController;
use App\Http\Controllers\Web\AuditLogController;
use App\Http\Controllers\Web\BuildingController;
use App\Http\Controllers\Web\ComplexController;
use App\Http\Controllers\Web\Core\PersonController;
use App\Http\Controllers\Web\Core\PropertyUnitController;
use App\Http\Controllers\Web\FloorController;
use App\Http\Middleware\ResolveActiveComplex;
use App\Models\Building;
use App\Models\Person;
use App\Models\PropertyUnit;
use App\Models\ResidentialComplexMembership;
use App\Services\ComplexContext;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
});

/*
| Dashboard: los conteos reales del conjunto activo (spec S95).
|
| El dashboard dejo de ser mock: en vez de las cifras de ejemplo del
| template muestra los conteos reales del conjunto activo (edificios,
| unidades, personas y miembros activos). Cuando no hay conjunto activo no
| inventa cifras: explica que hay que elegir uno.
*/
Route::get('/dashboard', function () {
    $complex = ComplexContext::getCurrentComplex();

    $stats = $complex === null ? null : [
        'buildings' => Building::forComplex($complex->id)->count(),
        'units' => PropertyUnit::forComplex($complex->id)->count(),
        'people' => Person::forComplex($complex->id)->count(),
        'members' => ResidentialComplexMembership::query()
            ->where('residential_complex_id', $complex->id)
            ->where('status', MembershipStatus::ACTIVE->value)
            ->count(),
    ];

    return Inertia::render('Dashboard', [
        'stats' => $stats,
        'needsComplex' => $complex === null,
    ]);
})->middleware(['auth', 'verified'])->name('dashboard');

Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Buildings CRUD
    Route::get('/buildings', [BuildingController::class, 'index'])->name('buildings.index');
    Route::get('/buildings/create', [BuildingController::class, 'create'])->name('buildings.create');
    Route::post('/buildings', [BuildingController::class, 'store'])->name('buildings.store');
    Route::get('/buildings/{building}', [BuildingController::class, 'show'])->name('buildings.show');
    Route::get('/buildings/{building}/edit', [BuildingController::class, 'edit'])->name('buildings.edit');
    Route::put('/buildings/{building}', [BuildingController::class, 'update'])->name('buildings.update');
    Route::delete('/buildings/{building}', [BuildingController::class, 'destroy'])->name('buildings.destroy');
    Route::post('/buildings/{building}/floors/generate', [BuildingController::class, 'generateFloors'])->name('buildings.floors.generate');

    /*
    | Apartment types CRUD: los valores de referencia de los apartamentos.
    |
    | Las tipologias son datos de referencia de la estructura fisica (spec
    | §3.4): codigo, nombre, area, coeficiente, caracteristicas y estado. La
    | puerta es la de la estructura fisica (spec S128): `building.view` para
    | leer, `building.create` para el alta, `building.edit` para editar y
    | `building.delete` para desactivar.
    |
    | No hay borrado duro (spec S130, S135): la baja es una **desactivacion**
    | (`status = inactive`), asi que la superficie de baja es un POST a su
    | propia ruta y el recurso nunca se borra. El aislamiento lo da el
    | ambito global del modelo (`BelongsToComplex`): una tipologia de otro
    | conjunto es 404 (spec S134).
    */
    Route::get('/apartment-types', [ApartmentTypeController::class, 'index'])->name('apartment-types.index');
    Route::get('/apartment-types/create', [ApartmentTypeController::class, 'create'])->name('apartment-types.create');
    Route::post('/apartment-types', [ApartmentTypeController::class, 'store'])->name('apartment-types.store');
    Route::get('/apartment-types/{apartmentType}/edit', [ApartmentTypeController::class, 'edit'])->name('apartment-types.edit');
    Route::put('/apartment-types/{apartmentType}', [ApartmentTypeController::class, 'update'])->name('apartment-types.update');
    Route::post('/apartment-types/{apartmentType}/deactivate', [ApartmentTypeController::class, 'deactivate'])->name('apartment-types.deactivate');

    /*
    | Floors CRUD: la estructura fisica por pisos (spec §3.3).
    |
    | Los pisos (`building_floors`) son estructura fisica del conjunto: la
    | puerta es la de los pisos (spec S128): `floor.view` para leer,
    | `floor.create` para el alta y la generacion asistida, `floor.edit`
    | para editar y `floor.delete` para desactivar. La generacion asistida
    | que ya existia (`/buildings/{building}/floors/generate`) mantiene su
    | puerta y su semantica.
    |
    | El aislamiento es **explicito** (spec S137): `building_floors` no usa
    | el trait `BelongsToComplex` (su conjunto se resuelve leyendo el
    | edificio del piso), asi que el listado solo muestra los pisos de los
    | edificios del conjunto activo y un piso de otro conjunto es 404 (no
    | 403) en su edicion y su desactivacion.
    |
    | No hay borrado duro (spec S130, S138): la baja es una **desactivacion**
    | (`status = inactive`), asi que la superficie de baja es un POST a su
    | propia ruta y el recurso nunca se borra (la FK
    | `property_units_building_floor_fk` es `ON DELETE RESTRICT`).
    */
    Route::get('/floors', [FloorController::class, 'index'])->name('floors.index');
    Route::get('/floors/create', [FloorController::class, 'create'])->name('floors.create');
    Route::post('/floors', [FloorController::class, 'store'])->name('floors.store');
    Route::get('/floors/{floor}/edit', [FloorController::class, 'edit'])->name('floors.edit');
    Route::put('/floors/{floor}', [FloorController::class, 'update'])->name('floors.update');
    Route::post('/floors/{floor}/deactivate', [FloorController::class, 'deactivate'])->name('floors.deactivate');

    // El listado de los pisos de un edificio (spec S136).
    Route::get('/buildings/{building}/floors', [FloorController::class, 'indexByBuilding'])->name('buildings.floors.index');

    /*
    | Complexes: la UI del tenant root (spec S94).
    |
    | El conjunto tiene nombre propio en la web. Estas rutas no pasan por
    | `ResolveActiveComplex`: la pantalla de conjuntos muestra los conjuntos
    | del actor, no solo el activo, y por ahi se elige el conjunto activo
    | (`POST /complexes/{complex}/select`).
    */
    Route::get('/complexes', [ComplexController::class, 'index'])->name('complexes.index');
    Route::get('/complexes/create', [ComplexController::class, 'create'])->name('complexes.create');
    Route::post('/complexes', [ComplexController::class, 'store'])->name('complexes.store');
    Route::get('/complexes/{complex}', [ComplexController::class, 'show'])->name('complexes.show');
    Route::post('/complexes/{complex}/select', [ComplexController::class, 'select'])->name('complexes.select');

    /*
    | Modules of the complex (spec S110).
    |
    | The detail enables and disables the optional modules of the catalog.
    | The write is gated by the write gate of the complex
    | (`complex.manage_settings`) and the complex is resolved like in the
    | other complex routes: the actor has to belong to it or be a platform
    | administrator, otherwise the answer is 404.
    */
    Route::post('/complexes/{complex}/modules/{module}', [ComplexController::class, 'toggleModule'])
        ->name('complexes.modules.toggle');

    /*
    | Units CRUD: dominio nuevo (property_units).
    |
    | El conjunto activo se resuelve en el servidor contra las membresias
    | activas del actor (S9); nunca se toma del cliente. Los controllers
    | legacy siguen vivos hasta que la unidad de retiro los elimine.
    */
    Route::middleware(ResolveActiveComplex::class)->group(function (): void {
        Route::get('/units', [PropertyUnitController::class, 'index'])->name('units.index');
        Route::get('/units/create', [PropertyUnitController::class, 'create'])->name('units.create');
        Route::post('/units', [PropertyUnitController::class, 'store'])->name('units.store');
        Route::get('/units/{uuid}', [PropertyUnitController::class, 'show'])->name('units.show');
        Route::get('/units/{uuid}/edit', [PropertyUnitController::class, 'edit'])->name('units.edit');
        Route::put('/units/{uuid}', [PropertyUnitController::class, 'update'])->name('units.update');
        Route::delete('/units/{uuid}', [PropertyUnitController::class, 'destroy'])->name('units.destroy');

        /*
        | Apartments: sub-recurso de la unidad (spec §3.6, specs S140-S143).
        |
        | Los apartamentos son una extension 1:1 de una unidad
        | (`UNIQUE(property_unit_id)`) y **no** tienen pantalla propia:
        | viven en la ficha de la unidad (`Units/Show`), que publica el
        | sub-recurso en sus props (`PropertyUnitController::show`). Aqui solo
        | esta su **escritura**: alta, edicion y desactivacion.
        |
        | La puerta es la de las unidades (spec S128): `unit.edit` para
        | escribir, **con el alcance de la unidad** (`PropertyUnitPolicy`): el
        | propietario o el residente con permiso gestionan los de su unidad
        | y el administrador del conjunto, todos.
        |
        | El aislamiento lo trae la unidad (spec S143): una unidad de otro
        | conjunto es 404. Nada se borra (spec S130, S143): la baja es una
        | **desactivacion** (`operational_status = inactive`) por POST a su
        | propia ruta, y el recurso nunca se borra (un `DELETE` es 405).
        */
        Route::post('/units/{unit}/apartment', [ApartmentController::class, 'store'])->name('units.apartment.store');
        Route::put('/units/{unit}/apartment', [ApartmentController::class, 'update'])->name('units.apartment.update');
        Route::post('/units/{unit}/apartment/deactivate', [ApartmentController::class, 'deactivate'])->name('units.apartment.deactivate');
    });

    /*
    | People CRUD: dominio nuevo (people).
    |
    | Mismo criterio de conjunto activo que las unidades.
    */
    Route::middleware(ResolveActiveComplex::class)->group(function (): void {
        Route::get('/people', [PersonController::class, 'index'])->name('people.index');
        Route::get('/people/create', [PersonController::class, 'create'])->name('people.create');
        Route::post('/people', [PersonController::class, 'store'])->name('people.store');
        Route::get('/people/{uuid}', [PersonController::class, 'show'])->name('people.show');
        Route::get('/people/{uuid}/edit', [PersonController::class, 'edit'])->name('people.edit');
        Route::put('/people/{uuid}', [PersonController::class, 'update'])->name('people.update');
        Route::delete('/people/{uuid}', [PersonController::class, 'destroy'])->name('people.destroy');
    });

    /*
    | Audit trail of the complex (spec S102).
    |
    | The screen is read only: it lists the trail of the active complex with
    | the filters of the API (action, entity, actor and date range) and shows
    | the diff of every record. It requires `complex.view_audit`: without it
    | the answer is 403, never an empty screen.
    |
    | The export (`/auditoria/export`) downloads the filtered trail as a CSV
    | file (spec S109). It is a read surface: it never changes a trail.
    */
    Route::middleware(ResolveActiveComplex::class)->group(function (): void {
        Route::get('/auditoria', [AuditLogController::class, 'index'])->name('auditoria.index');
        Route::get('/auditoria/export', [AuditLogController::class, 'export'])->name('auditoria.export');
    });
});

require __DIR__.'/auth.php';
