<?php

namespace Tests\Feature\Core;

use App\Enums\MembershipStatus;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\BuildingFloor;
use App\Models\ResidentialComplex;
use App\Models\ResidentialComplexMembership;
use App\Models\Role;
use App\Models\User;
use App\Policies\BuildingPolicy;
use App\Services\ComplexContext;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

/**
 * Las puertas de la estructura fisica (specs S124-S127).
 *
 * La pantalla de edificios no consultaba ningun permiso: `BuildingController`
 * no pedia ninguna puerta, asi que cualquier miembro autenticado creaba,
 * editaba y desactivaba edificios (la matriz §1.3 reserva la gestion de la
 * estructura fisica al administrador del conjunto y la regla SEG-C02 exige
 * que el backend valide membresia, permiso y alcance).
 *
 * Estas pruebas afirman el efecto observable por la interfaz publica: el
 * codigo de respuesta (403 sin permiso, 200/302 con permiso) y que el dato
 * **queda sin cambios** cuando la peticion se rechaza.
 */
class BuildingPermissionTest extends CoreTestCase
{
    // ==================== S124: la puerta de los edificios ====================

    public function test_a_member_without_the_building_permissions_cannot_create_a_building(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, []);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->post('/buildings', [
            'name' => 'Torre A',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'active',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('buildings', [
            'residential_complex_id' => $complex->id,
            'name' => 'Torre A',
        ]);

        // The rejected building never reaches the listing of the complex.
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)->get('/buildings')->assertOk()->assertDontSee('Torre A');
    }

    public function test_a_member_with_only_the_view_permission_cannot_create_a_building(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->post('/buildings', [
            'name' => 'Torre A',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'active',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('buildings', [
            'residential_complex_id' => $complex->id,
            'name' => 'Torre A',
        ]);
    }

    public function test_the_complex_admin_can_create_a_building(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($admin)->post('/buildings', [
            'name' => 'Torre A',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'active',
        ]);

        $response->assertRedirect(route('buildings.index'));

        $this->assertDatabaseHas('buildings', [
            'residential_complex_id' => $complex->id,
            'name' => 'Torre A',
        ]);
    }

    public function test_a_member_without_the_edit_permission_cannot_rename_a_building(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $response = $this->actingAs($member)->put("/buildings/{$building->uuid}", [
            'name' => 'Torre B',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'active',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('buildings', [
            'id' => $building->id,
            'name' => 'Torre A',
        ]);

        // The rejected rename leaves the detail as it was.
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)
            ->get("/buildings/{$building->uuid}")
            ->assertOk()
            ->assertSee('Torre A')
            ->assertDontSee('Torre B');
    }

    public function test_the_complex_admin_can_rename_a_building(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $response = $this->actingAs($admin)->put("/buildings/{$building->uuid}", [
            'name' => 'Torre B',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'active',
        ]);

        $response->assertRedirect("/buildings/{$building->uuid}");

        $this->assertDatabaseHas('buildings', [
            'id' => $building->id,
            'name' => 'Torre B',
        ]);
    }

    public function test_a_member_without_the_delete_permission_cannot_deactivate_a_building(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit']);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $response = $this->actingAs($member)->delete("/buildings/{$building->uuid}");

        $response->assertForbidden();

        $this->assertDatabaseHas('buildings', [
            'id' => $building->id,
            'status' => 'active',
        ]);

        // The rejected deactivation leaves the building active in the detail.
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)
            ->get("/buildings/{$building->uuid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Buildings/Show')
                ->where('building.status', 'active')
            );
    }

    public function test_the_complex_admin_can_deactivate_a_building(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $response = $this->actingAs($admin)->delete("/buildings/{$building->uuid}");

        $response->assertRedirect(route('buildings.index'));

        $this->assertDatabaseHas('buildings', [
            'id' => $building->id,
            'status' => 'inactive',
        ]);
    }

    public function test_the_listing_is_closed_without_the_view_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, []);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->makeBuilding($complex, 'Torre A');

        // Nunca una vista vacia: sin permiso la respuesta es 403.
        $this->actingAs($member)->get('/buildings')->assertForbidden();
    }

    public function test_the_detail_is_closed_without_the_view_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, []);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $this->actingAs($member)->get("/buildings/{$building->uuid}")->assertForbidden();
    }

    public function test_the_edit_form_is_closed_without_the_edit_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $this->actingAs($member)->get("/buildings/{$building->uuid}/edit")->assertForbidden();
    }

    public function test_the_creation_form_is_closed_without_the_create_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->actingAs($member)->get('/buildings/create')->assertForbidden();
    }

    // ==================== S125: la puerta de los pisos ====================

    public function test_the_floor_generation_is_closed_without_the_floor_create_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit']);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $response = $this->actingAs($member)->post("/buildings/{$building->uuid}/floors/generate", [
            'start_floor' => 1,
            'end_floor' => 3,
        ]);

        $response->assertForbidden();

        $this->assertSame(
            0,
            BuildingFloor::query()->where('building_id', $building->id)->count(),
            'A rejected generation must not leave a single floor behind.'
        );

        // The rejected generation leaves the detail of the building without floors.
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)
            ->get("/buildings/{$building->uuid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Buildings/Show')
                ->has('building.floors', 0)
            );
    }

    public function test_the_complex_admin_can_generate_the_floors(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $response = $this->actingAs($admin)->post("/buildings/{$building->uuid}/floors/generate", [
            'start_floor' => 1,
            'end_floor' => 3,
        ]);

        $response->assertRedirect("/buildings/{$building->uuid}");

        $this->assertSame(
            3,
            BuildingFloor::query()->where('building_id', $building->id)->count(),
            'The generation of floors must write the range it was asked for.'
        );
    }

    public function test_the_building_detail_only_shows_the_floors_with_the_floor_view_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');
        BuildingFloor::factory()->for($building)->create(['floor_number' => 1]);

        $response = $this->actingAs($member)->get("/buildings/{$building->uuid}");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Buildings/Show')
            ->where('building.uuid', $building->uuid)
            ->has('building.floors', 0)
        );
    }

    public function test_the_building_detail_shows_the_floors_with_the_floor_view_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'floor.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');
        BuildingFloor::factory()->for($building)->create(['floor_number' => 1]);

        $response = $this->actingAs($member)->get("/buildings/{$building->uuid}");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Buildings/Show')
            ->has('building.floors', 1)
        );
    }

    // ==================== S126: el aislamiento no se mueve ====================

    public function test_a_building_of_another_complex_is_not_found(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $foreign = $this->makeBuilding($other, 'Torre C');

        $this->actingAs($admin)->get("/buildings/{$foreign->uuid}")->assertNotFound();
        $this->actingAs($admin)->put("/buildings/{$foreign->uuid}", [
            'name' => 'Torre D',
            'code' => 'C',
            'building_type' => 'tower',
            'status' => 'active',
        ])->assertNotFound();
        $this->actingAs($admin)->delete("/buildings/{$foreign->uuid}")->assertNotFound();
    }

    public function test_the_building_gate_grants_nothing_without_a_resolved_complex(): void
    {
        // Un actor sin membresia activa no resuelve conjunto: la puerta no
        // concede nada y la pantalla no se abre.
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->get('/buildings')->assertForbidden();
        $this->actingAs($outsider)->get('/buildings/create')->assertForbidden();
    }

    // ==================== triangulacion: las puertas son independientes ====================

    public function test_the_doors_are_independent(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.create']);
        ComplexContext::setCurrentComplexId($complex->id);

        // Con `building.create` el alta es legitima...
        $this->actingAs($member)->post('/buildings', [
            'name' => 'Torre A',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'active',
        ])->assertRedirect(route('buildings.index'));

        // ...pero sin `building.view` el listado y la ficha siguen cerradas.
        $this->actingAs($member)->get('/buildings')->assertForbidden();
    }

    public function test_a_suspended_membership_loses_the_building_doors(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin, $membership] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        // El permiso sembrado sigue en el rol, pero la membresia ya no esta
        // vigente: la puerta se cierra (spec §6, membresia suspendida).
        $membership->update(['status' => MembershipStatus::SUSPENDED]);

        $this->actingAs($admin)->get('/buildings')->assertForbidden();
        $this->actingAs($admin)->get("/buildings/{$building->uuid}")->assertForbidden();
        $this->actingAs($admin)->delete("/buildings/{$building->uuid}")->assertForbidden();

        $this->assertDatabaseHas('buildings', [
            'id' => $building->id,
            'status' => 'active',
        ]);
    }

    // ==================== S127: la operacion legitima sigue viva ====================

    public function test_the_complex_admin_keeps_every_building_door(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $this->actingAs($admin)->get('/buildings')->assertOk();
        $this->actingAs($admin)->get('/buildings/create')->assertOk();
        $this->actingAs($admin)->get("/buildings/{$building->uuid}")->assertOk();
        $this->actingAs($admin)->get("/buildings/{$building->uuid}/edit")->assertOk();
        $this->actingAs($admin)->post('/buildings', [
            'name' => 'Torre B',
            'code' => 'B',
            'building_type' => 'tower',
            'status' => 'active',
        ])->assertRedirect(route('buildings.index'));
        $this->actingAs($admin)->put("/buildings/{$building->uuid}", [
            'name' => 'Torre A2',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'active',
        ])->assertRedirect("/buildings/{$building->uuid}");
        $this->actingAs($admin)->post("/buildings/{$building->uuid}/floors/generate", [
            'start_floor' => 1,
            'end_floor' => 2,
        ])->assertRedirect("/buildings/{$building->uuid}");
        $this->actingAs($admin)->delete("/buildings/{$building->uuid}")->assertRedirect(route('buildings.index'));
    }

    public function test_the_platform_admin_keeps_every_building_door(): void
    {
        $complex = $this->makeComplex('Torres');
        [$platform] = $this->makeMember($complex, SystemRole::PLATFORM_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $this->actingAs($platform)->get('/buildings')->assertOk();
        $this->actingAs($platform)->get('/buildings/create')->assertOk();
        $this->actingAs($platform)->get("/buildings/{$building->uuid}")->assertOk();
        $this->actingAs($platform)->get("/buildings/{$building->uuid}/edit")->assertOk();
        $this->actingAs($platform)->post('/buildings', [
            'name' => 'Torre B',
            'code' => 'B',
            'building_type' => 'tower',
            'status' => 'active',
        ])->assertRedirect(route('buildings.index'));
        $this->actingAs($platform)->post("/buildings/{$building->uuid}/floors/generate", [
            'start_floor' => 1,
            'end_floor' => 2,
        ])->assertRedirect("/buildings/{$building->uuid}");
    }

    public function test_a_member_with_the_view_permission_keeps_the_listing_and_the_detail(): void
    {
        $complex = $this->makeComplex('Torres');
        [$doorman] = $this->makeMember($complex, SystemRole::DOORMAN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $this->actingAs($doorman)->get('/buildings')->assertOk()->assertSee('Torre A');
        $this->actingAs($doorman)->get("/buildings/{$building->uuid}")->assertOk()->assertSee('Torre A');
    }

    // ==================== helpers ====================

    /**
     * Miembro activo con un rol propio del conjunto que concede solo las
     * claves indicadas (ninguna, si la lista esta vacia).
     */
    // ==================== La puerta de desactivar no se esquiva editando ====================

    public function test_a_member_with_the_edit_permission_cannot_deactivate_a_building_by_editing_it(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit']);
        $building = $this->makeBuilding($complex, 'Torre A');
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->put("/buildings/{$building->uuid}", [
            'name' => 'Torre A',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'inactive',
        ]);

        $response->assertForbidden();

        // The building is still there, with the state it had.
        $this->assertSame('active', $building->fresh()->status->value);
    }

    public function test_a_member_with_the_delete_permission_can_deactivate_a_building_by_editing_it(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit', 'building.delete']);
        $building = $this->makeBuilding($complex, 'Torre A');
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->put("/buildings/{$building->uuid}", [
            'name' => 'Torre A',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'inactive',
        ]);

        $response->assertRedirect();

        $this->assertSame('inactive', $building->fresh()->status->value);
    }

    public function test_editing_a_building_without_changing_its_state_does_not_ask_for_the_delete_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit']);
        $building = $this->makeBuilding($complex, 'Torre A');
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->put("/buildings/{$building->uuid}", [
            'name' => 'Torre B',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'active',
        ]);

        $response->assertRedirect();

        $this->assertSame('Torre B', $building->fresh()->name);
        $this->assertSame('active', $building->fresh()->status->value);
    }

    public function test_a_member_without_the_floor_view_permission_does_not_see_the_floor_count_in_the_listing(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        $building = $this->makeBuilding($complex, 'Torre A');
        BuildingFloor::factory()->for($building)->create(['floor_number' => 1]);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->get('/buildings');

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('buildings.data.0.floors_count', null)
        );
    }

    public function test_a_member_with_the_floor_view_permission_sees_the_floor_count_in_the_listing(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'floor.view']);
        $building = $this->makeBuilding($complex, 'Torre A');
        BuildingFloor::factory()->for($building)->create(['floor_number' => 1]);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->get('/buildings');

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('buildings.data.0.floors_count', 1)
        );
    }

    public function test_a_member_with_the_create_permission_cannot_create_a_deactivated_building(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.create']);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->post('/buildings', [
            'name' => 'Torre A',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'inactive',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('buildings', [
            'residential_complex_id' => $complex->id,
            'name' => 'Torre A',
        ]);
    }

    public function test_a_member_with_the_delete_permission_can_create_a_deactivated_building(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.create', 'building.delete']);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->post('/buildings', [
            'name' => 'Torre A',
            'code' => 'A',
            'building_type' => 'tower',
            'status' => 'inactive',
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('buildings', [
            'residential_complex_id' => $complex->id,
            'name' => 'Torre A',
            'status' => 'inactive',
        ]);
    }

    public function test_the_gate_idiom_of_the_policy_fails_closed(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        // The standard Gate form passes the model class: the door must not
        // blow up with a TypeError, and it must not open either.
        $this->actingAs($admin);

        $this->assertFalse(Gate::allows('viewAny', Building::class));
        $this->assertTrue(Gate::allows('viewAny', [Building::class, $complex->id]));
    }

    public function test_the_door_does_not_open_for_a_building_of_another_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Otro conjunto');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $foreign = $this->makeBuilding($other, 'Torre Ajena', 'B');

        ComplexContext::setCurrentComplexId($complex->id);

        // The actor has the permission in its own complex, but the building
        // belongs to another one: the door stays closed.
        $this->assertFalse(app(BuildingPolicy::class)->update($admin, $foreign));
        $this->assertFalse(app(BuildingPolicy::class)->disable($admin, $foreign));
    }

    public function test_a_member_without_the_edit_permission_gets_403_even_with_an_invalid_payload(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        $building = $this->makeBuilding($complex, 'Torre A');
        ComplexContext::setCurrentComplexId($complex->id);

        // The door comes before the validation: the permission decides, not
        // the shape of the payload.
        $response = $this->actingAs($member)->put("/buildings/{$building->uuid}", [
            'code' => 'A',
        ]);

        $response->assertForbidden();

        $this->assertSame('Torre A', $building->fresh()->name);
    }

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

    private function makeBuilding(ResidentialComplex $complex, string $name, string $code = 'A'): Building
    {
        return Building::factory()->create([
            'residential_complex_id' => $complex->id,
            'name' => $name,
            'code' => $code,
        ]);
    }
}
