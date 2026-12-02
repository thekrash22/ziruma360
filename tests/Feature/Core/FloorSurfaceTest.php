<?php

namespace Tests\Feature\Core;

use App\Enums\MembershipStatus;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\BuildingFloor;
use App\Models\PropertyUnit;
use App\Models\ResidentialComplex;
use App\Models\ResidentialComplexMembership;
use App\Models\Role;
use App\Models\User;
use App\Policies\BuildingFloorPolicy;
use App\Services\ComplexContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

/**
 * La superficie de los pisos (`building_floors`, specs S136-S139).
 *
 * Los pisos existian en el modelo y en la base de datos, y la generacion
 * asistida existia, pero no habia ninguna superficie de pisos: no habia
 * listado, ni alta, ni edicion, ni desactivacion. Este archivo afirma el
 * efecto observable por la interfaz publica: el codigo de respuesta (403 sin
 * permiso, 200/302 con permiso, 404 para lo ajeno), las props de Inertia y el
 * estado persistido; y cuando la peticion se rechaza, que **el dato queda sin
 * cambios**.
 *
 * `building_floors` NO usa el trait `BelongsToComplex`: su conjunto se
 * resuelve leyendo el edificio del piso, asi que el aislamiento es
 * explicito y se repite en toda la superficie (spec S137).
 */
class FloorSurfaceTest extends CoreTestCase
{
    // ==================== S136: la superficie ====================

    public function test_the_listing_is_closed_without_the_view_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, []);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->makeFloor($this->makeBuilding($complex), 3);

        // Nunca una vista vacia: sin permiso la respuesta es 403.
        $this->actingAs($member)->get('/floors')->assertForbidden();
    }

    public function test_the_creation_form_is_closed_without_the_create_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->actingAs($member)->get('/floors/create')->assertForbidden();
    }

    public function test_a_member_with_the_create_permission_cannot_create_a_deactivated_floor(): void
    {
        $complex = $this->makeComplex('Torres');
        // Con `floor.create` pero **sin** `floor.delete`: crear un piso
        // desactivado es materializar un estado que exige su propia puerta.
        $member = $this->makeMemberWithPermissions($complex, ['floor.create']);
        $tower = $this->makeBuilding($complex, 'Torre A');
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->post('/floors', [
            'building_id' => $tower->uuid,
            'floor_number' => 4,
            'floor_type' => 'residential',
            'status' => 'inactive',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('building_floors', [
            'building_id' => $tower->id,
            'floor_number' => 4,
        ]);
    }

    public function test_a_member_with_the_create_permission_cannot_create_a_floor(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view']);
        $building = $this->makeBuilding($complex);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->post('/floors', [
            'building_id' => $building->id,
            'floor_number' => 3,
            'floor_type' => 'residential',
            'name' => 'Piso 3',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('building_floors', [
            'building_id' => $building->id,
            'floor_number' => 3,
        ]);
    }

    public function test_the_complex_admin_can_create_a_floor(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $building = $this->makeBuilding($complex);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($admin)->post('/floors', [
            'building_id' => $building->id,
            'floor_number' => 3,
            'floor_type' => 'residential',
            'name' => 'Piso 3',
        ]);

        $response->assertRedirect(route('floors.index'));

        $this->assertDatabaseHas('building_floors', [
            'building_id' => $building->id,
            'floor_number' => 3,
            'floor_type' => 'residential',
            'name' => 'Piso 3',
            'status' => 'active',
            'residential_complex_id' => $complex->id,
        ]);
    }

    public function test_the_listing_shows_the_floor_data(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');
        $this->makeFloor($building, -1, 'basement', 'Sotano 1');

        $response = $this->actingAs($admin)->get('/floors');

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Floors/Index')
            ->has('floors.data', 1)
            ->where('floors.data.0.building', 'Torre A')
            ->where('floors.data.0.floor_number', -1)
            ->where('floors.data.0.floor_type', 'basement')
            ->where('floors.data.0.floor_type_label', 'Sótano')
            ->where('floors.data.0.name', 'Sotano 1')
            ->where('floors.data.0.status', 'active')
            ->where('floors.data.0.status_label', 'Activo')
        );
    }

    public function test_the_listing_can_be_filtered_by_building(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $tower = $this->makeBuilding($complex, 'Torre A');
        $block = $this->makeBuilding($complex, 'Bloque B');
        $this->makeFloor($tower, 1, 'residential', 'Piso 1 de la torre');
        $this->makeFloor($block, 1, 'residential', 'Piso 1 del bloque');

        $response = $this->actingAs($admin)->get("/floors?building={$block->uuid}");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->has('floors.data', 1)
            ->where('floors.data.0.building', 'Bloque B')
        );
    }

    public function test_the_listing_by_building_is_closed_without_the_view_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.create']);
        $tower = $this->makeBuilding($complex, 'Torre A');
        $this->makeFloor($tower, 1, 'residential', 'Piso 1 de la torre');
        ComplexContext::setCurrentComplexId($complex->id);

        // La ruta de pisos por edificio tiene su propia puerta: quitarle el
        // `floor.view` no puede dejar de romper esta prueba.
        $response = $this->actingAs($member)->get("/buildings/{$tower->uuid}/floors");

        $response->assertForbidden();

        // El rechazo no escribe nada: sigue solo el piso que ya estaba.
        $this->assertDatabaseCount('building_floors', 1);
    }

    public function test_the_listing_by_building_shows_only_the_floors_of_that_building(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $tower = $this->makeBuilding($complex, 'Torre A');
        $block = $this->makeBuilding($complex, 'Bloque B');
        $this->makeFloor($tower, 1, 'residential', 'Piso 1 de la torre');
        $this->makeFloor($block, 1, 'residential', 'Piso 1 del bloque');

        $response = $this->actingAs($admin)->get("/buildings/{$block->uuid}/floors");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Floors/Index')
            ->has('floors.data', 1)
            ->where('floors.data.0.building', 'Bloque B')
        );
    }

    public function test_the_edit_form_is_closed_without_the_edit_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $floor = $this->makeFloor($this->makeBuilding($complex), 3);

        $this->actingAs($member)->get("/floors/{$floor->uuid}/edit")->assertForbidden();
    }

    public function test_a_member_without_the_edit_permission_cannot_edit_a_floor(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view']);
        $floor = $this->makeFloor($this->makeBuilding($complex), 3, 'residential', 'Piso 3');
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->put("/floors/{$floor->uuid}", [
            'floor_number' => 4,
            'floor_type' => 'residential',
            'name' => 'Piso 4',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('building_floors', [
            'id' => $floor->id,
            'floor_number' => 3,
            'name' => 'Piso 3',
        ]);
    }

    public function test_the_complex_admin_can_edit_a_floor(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $floor = $this->makeFloor($this->makeBuilding($complex), 3, 'residential', 'Piso 3');
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($admin)->put("/floors/{$floor->uuid}", [
            'floor_number' => 4,
            'floor_type' => 'terrace',
            'name' => 'Terraza',
        ]);

        $response->assertRedirect(route('floors.index'));

        $this->assertDatabaseHas('building_floors', [
            'id' => $floor->id,
            'floor_number' => 4,
            'floor_type' => 'terrace',
            'name' => 'Terraza',
        ]);
    }

    public function test_the_deactivation_is_closed_without_the_delete_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view', 'floor.edit']);
        $floor = $this->makeFloor($this->makeBuilding($complex), 3);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->post("/floors/{$floor->uuid}/deactivate");

        $response->assertForbidden();

        $this->assertDatabaseHas('building_floors', [
            'id' => $floor->id,
            'status' => 'active',
        ]);
    }

    public function test_the_complex_admin_can_deactivate_a_floor(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $floor = $this->makeFloor($this->makeBuilding($complex), 3);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($admin)->post("/floors/{$floor->uuid}/deactivate");

        $response->assertRedirect(route('floors.index'));

        $this->assertDatabaseHas('building_floors', [
            'id' => $floor->id,
            'status' => 'inactive',
        ]);
    }

    // ==================== S136: la generacion asistida conserva su puerta ====================

    public function test_the_assisted_generation_is_closed_without_the_create_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view']);
        $building = $this->makeBuilding($complex);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->post("/buildings/{$building->uuid}/floors/generate", [
            'start_floor' => 1,
            'end_floor' => 3,
        ]);

        $response->assertForbidden();

        $this->assertSame(0, BuildingFloor::query()->where('building_id', $building->id)->count());
    }

    public function test_the_assisted_generation_writes_the_floors_through_the_model(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $building = $this->makeBuilding($complex);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($admin)->post("/buildings/{$building->uuid}/floors/generate", [
            'start_floor' => 1,
            'end_floor' => 3,
        ]);

        $response->assertRedirect();

        $floors = BuildingFloor::query()->where('building_id', $building->id)->get();

        $this->assertCount(3, $floors);
        // La escritura va por el modelo: cada piso tiene su uuid y su
        // conjunto (spec S106).
        foreach ($floors as $floor) {
            $this->assertNotEmpty($floor->uuid);
            $this->assertSame($complex->id, (int) $floor->residential_complex_id);
        }
    }

    public function test_the_assisted_generation_leaves_no_floors_half_written(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $building = $this->makeBuilding($complex);
        ComplexContext::setCurrentComplexId($complex->id);

        // El piso 2 ya existe: la generacion choca y **no** deja pisos a
        // medias (la transaccion se revierte entera).
        $this->makeFloor($building, 2);

        $this->actingAs($admin)->post("/buildings/{$building->uuid}/floors/generate", [
            'start_floor' => 1,
            'end_floor' => 3,
        ])->assertRedirect();

        $numbers = BuildingFloor::query()
            ->where('building_id', $building->id)
            ->orderBy('floor_number')
            ->pluck('floor_number')
            ->all();

        $this->assertSame([2], $numbers);
    }

    // ==================== S137: el aislamiento explicito ====================

    public function test_the_listing_only_shows_the_floors_of_the_active_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->makeFloor($this->makeBuilding($complex, 'Torre A'), 1, 'residential', 'Piso propio');
        $this->makeFloor($this->makeBuilding($other, 'Torre Ajena'), 1, 'residential', 'Piso ajeno');

        $response = $this->actingAs($admin)->get('/floors');

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->has('floors.data', 1)
            ->where('floors.data.0.name', 'Piso propio')
        );
        $response->assertDontSee('Piso ajeno');
    }

    public function test_a_floor_of_another_complex_is_not_found(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $foreign = $this->makeFloor($this->makeBuilding($other, 'Torre Ajena'), 1);
        $own = $this->makeFloor($this->makeBuilding($complex, 'Torre A'), 1);

        // La superficie existe (el piso propio se abre): el 404 del piso
        // ajeno no es un 404 de "no hay rutas".
        $this->actingAs($admin)->get("/floors/{$own->uuid}/edit")->assertOk();

        // 404 y no 403: el recurso no existe para este conjunto.
        $this->actingAs($admin)->get("/floors/{$foreign->uuid}/edit")->assertNotFound();
        $this->actingAs($admin)->put("/floors/{$foreign->uuid}", [
            'floor_number' => 5,
            'floor_type' => 'residential',
        ])->assertNotFound();
        $this->actingAs($admin)->post("/floors/{$foreign->uuid}/deactivate")->assertNotFound();

        // El piso ajeno sigue como estaba.
        $this->assertDatabaseHas('building_floors', [
            'id' => $foreign->id,
            'floor_number' => 1,
            'status' => 'active',
        ]);
    }

    public function test_the_policy_grants_nothing_for_a_floor_of_another_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $foreign = $this->makeFloor($this->makeBuilding($other, 'Torre Ajena'), 1);

        ComplexContext::setCurrentComplexId($complex->id);

        // El actor tiene el permiso en su conjunto, pero el piso es de
        // otro: la puerta no se abre.
        $this->assertFalse(app(BuildingFloorPolicy::class)->update($admin, $foreign));
        $this->assertFalse(app(BuildingFloorPolicy::class)->disable($admin, $foreign));
        $this->assertFalse(app(BuildingFloorPolicy::class)->view($admin, $foreign));
    }

    public function test_the_gate_fails_closed_without_a_resolved_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $floor = $this->makeFloor($this->makeBuilding($complex), 1);

        // Sin conjunto activo no hay conjunto resuelto: la puerta no
        // concede nada.
        ComplexContext::clear();

        $this->assertFalse(app(BuildingFloorPolicy::class)->update($admin, $floor));
        $this->assertFalse(app(BuildingFloorPolicy::class)->view($admin, $floor));
        $this->assertFalse(app(BuildingFloorPolicy::class)->viewAny($admin, null));

        // Un actor sin membresia activa no resuelve conjunto: la puerta no
        // concede nada y la pantalla no se abre. (Un miembro con una sola
        // membresia si lo resuelve: el middleware elige el conjunto, y su
        // superficie se abre con normalidad.)
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->get('/floors')->assertForbidden();
        $this->actingAs($outsider)->get('/floors/create')->assertForbidden();
    }

    public function test_a_floor_cannot_be_created_in_a_building_of_another_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $foreignBuilding = $this->makeBuilding($other, 'Torre Ajena');
        $ownBuilding = $this->makeBuilding($complex, 'Torre A');
        ComplexContext::setCurrentComplexId($complex->id);

        // La superficie existe (un piso propio si se crea): el 404 del
        // edificio ajeno no es un 404 de "no hay rutas".
        $this->actingAs($admin)->post('/floors', [
            'building_id' => $ownBuilding->id,
            'floor_number' => 7,
            'floor_type' => 'residential',
        ])->assertRedirect(route('floors.index'));

        $response = $this->actingAs($admin)->post('/floors', [
            'building_id' => $foreignBuilding->id,
            'floor_number' => 1,
            'floor_type' => 'residential',
        ]);

        $response->assertNotFound();

        $this->assertDatabaseMissing('building_floors', [
            'building_id' => $foreignBuilding->id,
        ]);
    }

    // ==================== S138: nada se borra ====================

    public function test_the_deactivation_keeps_the_floor_and_its_units(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex);
        $floor = $this->makeFloor($building, 3);
        $unit = PropertyUnit::factory()->create([
            'residential_complex_id' => $complex->id,
            'building_id' => $building->id,
            'building_floor_id' => $floor->id,
        ]);

        $this->actingAs($admin)->post("/floors/{$floor->uuid}/deactivate")->assertRedirect();

        // El piso se desactiva y la unidad que lo referencia sigue ahi: no
        // hay borrado duro.
        $this->assertDatabaseHas('building_floors', [
            'id' => $floor->id,
            'status' => 'inactive',
        ]);
        $this->assertDatabaseHas('property_units', [
            'id' => $unit->id,
            'building_floor_id' => $floor->id,
        ]);
        $this->assertSame(1, BuildingFloor::query()->whereKey($floor->id)->count());
    }

    public function test_there_is_no_hard_delete_surface(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $floor = $this->makeFloor($this->makeBuilding($complex), 3);

        // No existe superficie de borrado: el metodo no esta ni siquiera
        // registrado para el recurso.
        $this->actingAs($admin)->delete("/floors/{$floor->uuid}")->assertStatus(405);

        $this->assertDatabaseHas('building_floors', [
            'id' => $floor->id,
            'status' => 'active',
        ]);
    }

    public function test_a_floor_with_units_cannot_be_deleted(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex);
        $floor = $this->makeFloor($building, 3);
        PropertyUnit::factory()->create([
            'residential_complex_id' => $complex->id,
            'building_id' => $building->id,
            'building_floor_id' => $floor->id,
        ]);

        // La FK `property_units_building_floor_fk` es `ON DELETE RESTRICT`:
        // un piso con unidades no se puede borrar.
        $this->expectException(QueryException::class);

        BuildingFloor::query()->whereKey($floor->id)->delete();
    }

    // ==================== S139: la puerta va antes de validar ====================

    public function test_a_member_without_the_create_permission_gets_403_even_with_an_invalid_payload(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        // La puerta va antes que la validacion: decide el permiso, no la
        // forma del payload.
        $response = $this->actingAs($member)->post('/floors', [
            'building_id' => 'no-existe',
            'floor_number' => 'no-es-un-numero',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('building_floors', [
            'residential_complex_id' => $complex->id,
        ]);
    }

    public function test_a_member_without_the_edit_permission_gets_403_even_with_an_invalid_payload(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view']);
        $floor = $this->makeFloor($this->makeBuilding($complex), 3, 'residential', 'Piso 3');
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->put("/floors/{$floor->uuid}", [
            'floor_number' => 'no-es-un-numero',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('building_floors', [
            'id' => $floor->id,
            'floor_number' => 3,
            'name' => 'Piso 3',
        ]);
    }

    public function test_a_member_with_the_edit_permission_cannot_deactivate_a_floor_by_editing_it(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view', 'floor.edit']);
        $floor = $this->makeFloor($this->makeBuilding($complex), 3, 'residential', 'Piso 3');
        ComplexContext::setCurrentComplexId($complex->id);

        // La puerta de desactivar no se esquiva escribiendo el estado.
        $response = $this->actingAs($member)->put("/floors/{$floor->uuid}", [
            'floor_number' => 3,
            'floor_type' => 'residential',
            'name' => 'Piso 3',
            'status' => 'inactive',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('building_floors', [
            'id' => $floor->id,
            'status' => 'active',
        ]);
    }

    // ==================== la validacion inline y la traduccion del error de la base ====================

    public function test_the_validation_requires_the_building_the_number_and_the_type(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($admin)->post('/floors', [
            'name' => 'Piso sin numero',
        ]);

        $response->assertSessionHasErrors(['building_id', 'floor_number', 'floor_type']);

        $this->assertDatabaseMissing('building_floors', [
            'residential_complex_id' => $complex->id,
        ]);
    }

    public function test_the_floor_number_accepts_negative_values_for_the_basements(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $building = $this->makeBuilding($complex);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->actingAs($admin)->post('/floors', [
            'building_id' => $building->id,
            'floor_number' => -1,
            'floor_type' => 'basement',
            'name' => 'Sotano 1',
        ])->assertRedirect();

        $this->assertDatabaseHas('building_floors', [
            'building_id' => $building->id,
            'floor_number' => -1,
            'floor_type' => 'basement',
        ]);
    }

    public function test_the_duplicate_floor_number_is_translated_to_a_422_with_its_own_message(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $building = $this->makeBuilding($complex);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->makeFloor($building, 3);

        $response = $this->actingAs($admin)->post('/floors', [
            'building_id' => $building->id,
            'floor_number' => 3,
            'floor_type' => 'residential',
            'name' => 'Otro piso 3',
        ]);

        $response->assertStatus(422);

        $body = $response->getContent();
        $this->assertStringContainsString('ya existe en este edificio', $body);
        // El error crudo de Postgres no se expone.
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('duplicate key', $body);
        $this->assertStringNotContainsString('building_floors_building_id_floor_number_unique', $body);

        // Solo queda el piso original.
        $this->assertSame(1, BuildingFloor::query()->where('building_id', $building->id)->count());
    }

    public function test_the_duplicate_floor_number_is_translated_to_422_when_editing(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $building = $this->makeBuilding($complex);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->makeFloor($building, 3);
        $other = $this->makeFloor($building, 4, 'residential', 'Piso 4');

        $response = $this->actingAs($admin)->put("/floors/{$other->uuid}", [
            'floor_number' => 3,
            'floor_type' => 'residential',
            'name' => 'Piso 4',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('ya existe en este edificio', $response->getContent());

        // El dato rechazado queda sin cambios.
        $this->assertDatabaseHas('building_floors', [
            'id' => $other->id,
            'floor_number' => 4,
            'name' => 'Piso 4',
        ]);
    }

    public function test_a_member_with_the_delete_permission_can_deactivate_a_floor_by_editing_it(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view', 'floor.edit', 'floor.delete']);
        $floor = $this->makeFloor($this->makeBuilding($complex), 3, 'residential', 'Piso 3');
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->put("/floors/{$floor->uuid}", [
            'floor_number' => 3,
            'floor_type' => 'residential',
            'name' => 'Piso 3',
            'status' => 'inactive',
        ]);

        $response->assertRedirect();

        $this->assertSame('inactive', $floor->fresh()->status);
    }

    public function test_the_listing_survives_a_malformed_filter(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        // Un filtro que llega como lista no es un filtro: no puede romper la
        // pagina con un error de base.
        $this->actingAs($member)->get('/floors?search[]=x&status[]=y&floor_type[]=z')->assertOk();
    }

    public function test_the_listing_searches_a_name_that_is_zero(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['floor.view']);
        $building = $this->makeBuilding($complex);
        $this->makeFloor($building, 1, 'residential', '0');
        $this->makeFloor($building, 2, 'residential', 'Piso 2');
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->get('/floors?search=0');

        $response->assertOk();
        // El filtro se aplica de verdad: con dos pisos en el conjunto, la
        // busqueda devuelve **solo** el que su nombre es "0" (un filtro
        // ignorado devolveria los dos).
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->has('floors.data', 1)
            ->where('floors.data.0.name', '0')
        );
    }

    public function test_the_platform_admin_keeps_every_floor_door(): void
    {
        $complex = $this->makeComplex('Torres');
        [$platform] = $this->makeMember($complex, SystemRole::PLATFORM_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex);
        $floor = $this->makeFloor($building, 3);

        $this->actingAs($platform)->get('/floors')->assertOk();
        $this->actingAs($platform)->get('/floors/create')->assertOk();
        $this->actingAs($platform)->get("/floors/{$floor->uuid}/edit")->assertOk();
        $this->actingAs($platform)->post('/floors', [
            'building_id' => $building->id,
            'floor_number' => 4,
            'floor_type' => 'residential',
        ])->assertRedirect(route('floors.index'));
        $this->actingAs($platform)->put("/floors/{$floor->uuid}", [
            'floor_number' => 5,
            'floor_type' => 'residential',
        ])->assertRedirect();
        $this->actingAs($platform)->post("/floors/{$floor->uuid}/deactivate")->assertRedirect(route('floors.index'));
    }

    public function test_a_suspended_membership_loses_the_floor_doors(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin, $membership] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $floor = $this->makeFloor($this->makeBuilding($complex), 3);

        // El permiso sembrado sigue en el rol, pero la membresia ya no esta
        // vigente: la puerta se cierra.
        $membership->update(['status' => MembershipStatus::SUSPENDED]);

        $this->actingAs($admin)->get('/floors')->assertForbidden();
        $this->actingAs($admin)->get("/floors/{$floor->uuid}/edit")->assertForbidden();
        $this->actingAs($admin)->post("/floors/{$floor->uuid}/deactivate")->assertForbidden();

        $this->assertDatabaseHas('building_floors', [
            'id' => $floor->id,
            'status' => 'active',
        ]);
    }

    public function test_the_gate_idiom_of_the_policy_fails_closed(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->actingAs($admin);

        // La politica se llama `BuildingFloorPolicy`, como el modelo
        // `BuildingFloor`: el descubrimiento automatico del Gate la encuentra
        // (sin registrarla a mano).
        $this->assertInstanceOf(BuildingFloorPolicy::class, Gate::getPolicyFor(BuildingFloor::class));

        // La forma estandar del Gate pasa la clase del modelo: la puerta no
        // puede reventar con un TypeError, y tampoco puede abrirse.
        $this->assertFalse(Gate::allows('viewAny', BuildingFloor::class));
        $this->assertTrue(Gate::allows('viewAny', [BuildingFloor::class, $complex->id]));

        // Y la puerta de un piso concreto se resuelve por el Gate.
        $floor = $this->makeFloor($this->makeBuilding($complex), 1);
        $this->assertTrue(Gate::allows('view', $floor));
    }

    // ==================== helpers ====================

    /**
     * Miembro activo con un rol propio del conjunto que concede solo las
     * claves indicadas (ninguna, si la lista esta vacia).
     */
    private function makeMemberWithPermissions(ResidentialComplex $complex, array $permissions): User
    {
        $user = User::factory()->create();

        $membership = ResidentialComplexMembership::factory()->create([
            'user_id' => $user->id,
            'residential_complex_id' => $complex->id,
            'status' => MembershipStatus::ACTIVE,
        ]);

        $role = Role::factory()->complexLevel($complex)->create([
            'key' => 'rol_'.uniqid(),
            'name' => 'Rol de prueba',
        ]);

        foreach ($permissions as $permission) {
            $role->grantPermission($permission);
        }

        $membership->roles()->attach($role->id);

        return $user;
    }

    private function makeBuilding(ResidentialComplex $complex, string $name = 'Torre A'): Building
    {
        return Building::factory()->create([
            'residential_complex_id' => $complex->id,
            'name' => $name,
            'code' => strtoupper(fake()->unique()->lexify('???')),
        ]);
    }

    private function makeFloor(
        Building $building,
        int $floorNumber = 1,
        string $floorType = 'residential',
        ?string $name = null
    ): BuildingFloor {
        return BuildingFloor::factory()->create([
            'building_id' => $building->id,
            'floor_number' => $floorNumber,
            'floor_type' => $floorType,
            'name' => $name,
            'status' => 'active',
        ]);
    }
}
