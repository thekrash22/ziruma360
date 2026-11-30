<?php

namespace Tests\Feature\Core;

use App\Enums\SystemRole;
use App\Models\AuditLog;
use App\Models\Building;
use App\Models\BuildingFloor;
use App\Models\MembershipRole;
use App\Models\ResidentialComplexMembership;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\ComplexContext;
use RuntimeException;

/**
 * Integrity of the trail on the paths that bypass the model (specs S105 and
 * S106 of the debt program).
 *
 * The cascade of the database and the bulk insert do not fire the model
 * events: the rows they remove disappear without leaving their trail, and the
 * rows they create stay without a complex. Both are silent holes of the audit
 * promise of the seven domains, so both are pinned here.
 */
class AuditDebtIntegrityTest extends CoreTestCase
{
    /**
     * The membership whose deletion fails, when the test asks for it.
     */
    private static ?int $failingMembershipId = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The listener is inert unless a test asks for the failure, and it
        // lets the test stop the deletion in the middle of the set.
        ResidentialComplexMembership::deleting(function (ResidentialComplexMembership $membership): void {
            if (self::$failingMembershipId !== null && $membership->id === self::$failingMembershipId) {
                throw new RuntimeException('The membership cannot be removed.');
            }
        });
    }

    protected function tearDown(): void
    {
        self::$failingMembershipId = null;

        parent::tearDown();
    }

    /**
     * The last trail of an entity type and action.
     */
    private function trail(string $entityType, string $action = 'created'): ?AuditLog
    {
        return AuditLog::query()
            ->where('entity_type', $entityType)
            ->where('action', $action)
            ->orderByDesc('id')
            ->first();
    }

    /**
     * S105: deleting a user must not lose the trail of its memberships and of
     * their role assignments.
     */
    public function test_deleting_a_user_leaves_the_trail_of_its_memberships_and_role_assignments(): void
    {
        $complex = $this->makeComplex('Torres');
        [$user, $membership] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $assignment = $membership->membershipRoles()->firstOrFail();

        $user->delete();

        $this->assertDatabaseMissing('residential_complex_memberships', ['id' => $membership->id]);
        $this->assertDatabaseMissing('membership_roles', ['id' => $assignment->id]);

        $membershipTrail = $this->trail(ResidentialComplexMembership::class, 'deleted');
        $this->assertNotNull($membershipTrail, 'The deletion of the membership must leave its trail.');
        $this->assertSame((string) $membership->id, $membershipTrail->entity_id);
        $this->assertSame($complex->id, (int) $membershipTrail->residential_complex_id);

        $assignmentTrail = $this->trail(MembershipRole::class, 'deleted');
        $this->assertNotNull($assignmentTrail, 'The deletion of the role assignment must leave its trail.');
        $this->assertSame((string) $assignment->id, $assignmentTrail->entity_id);
        $this->assertSame($complex->id, (int) $assignmentTrail->residential_complex_id);
    }

    /**
     * S105: the promise does not depend on how the deletion was written. A
     * mass delete goes straight to the database and would take the
     * memberships (and their role assignments) without any model event, so
     * their trails would be lost silently.
     */
    public function test_a_mass_deletion_of_users_leaves_the_trail_of_their_memberships(): void
    {
        $complex = $this->makeComplex('Torres');
        [$user, $membership] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $assignment = $membership->membershipRoles()->firstOrFail();

        User::query()->whereKey($user->id)->delete();

        $this->assertDatabaseMissing('residential_complex_memberships', ['id' => $membership->id]);
        $this->assertDatabaseMissing('membership_roles', ['id' => $assignment->id]);

        $membershipTrail = $this->trail(ResidentialComplexMembership::class, 'deleted');
        $this->assertNotNull($membershipTrail, 'A mass deletion must leave the trail of the membership.');
        $this->assertSame((string) $membership->id, $membershipTrail->entity_id);

        $assignmentTrail = $this->trail(MembershipRole::class, 'deleted');
        $this->assertNotNull($assignmentTrail, 'A mass deletion must leave the trail of the role assignment.');
        $this->assertSame((string) $assignment->id, $assignmentTrail->entity_id);
    }

    /**
     * S105: the trail of a membership does not depend on the complex the
     * deletion comes from. A user can belong to more than one complex, and
     * every one of those memberships leaves its own trail.
     */
    public function test_a_user_with_memberships_in_two_complexes_leaves_a_trail_in_both(): void
    {
        $first = $this->makeComplex('Torres');
        $second = $this->makeComplex('Altos');

        [$user, $firstMembership] = $this->makeMember($first, SystemRole::COMPLEX_ADMIN);
        $secondMembership = ResidentialComplexMembership::factory()->create([
            'user_id' => $user->id,
            'residential_complex_id' => $second->id,
        ]);

        $user->delete();

        $this->assertDatabaseMissing('residential_complex_memberships', ['id' => $firstMembership->id]);
        $this->assertDatabaseMissing('residential_complex_memberships', ['id' => $secondMembership->id]);

        $trails = AuditLog::query()
            ->where('entity_type', ResidentialComplexMembership::class)
            ->where('action', 'deleted')
            ->get();

        $this->assertCount(2, $trails, 'Every membership of the user must leave its trail.');

        $complexes = $trails->map(fn (AuditLog $trail) => (int) $trail->residential_complex_id)->sort()->values()->all();

        $this->assertSame([$first->id, $second->id], $complexes);
    }

    /**
     * S105: the deletion of a user is atomic. The memberships are removed
     * one by one (so each one leaves its trail), and a failure in the middle
     * of that set cannot leave the user with a part of its memberships gone
     * and the rest not.
     */
    public function test_a_failed_user_deletion_leaves_every_membership_in_place(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');

        [$user, $first] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $second = ResidentialComplexMembership::factory()->create([
            'user_id' => $user->id,
            'residential_complex_id' => $other->id,
        ]);

        self::$failingMembershipId = $second->id;

        try {
            $user->delete();
            $this->fail('The deletion of the user must fail when a membership cannot be removed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The membership cannot be removed.', $exception->getMessage());
        }

        $this->assertDatabaseHas('residential_complex_memberships', ['id' => $first->id]);
        $this->assertDatabaseHas('residential_complex_memberships', ['id' => $second->id]);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    /**
     * S106: a floor written outside the model has no complex and no trail.
     */
    public function test_the_generated_floors_leave_their_trail_with_the_complex_of_the_building(): void
    {
        $complex = $this->makeComplex('Torres');
        ComplexContext::setCurrentComplexId($complex->id);

        $building = Building::factory()->for($complex)->create([
            'name' => 'Torre A',
            'code' => 'A',
        ]);

        // The actor is the administrator of the complex: the assisted
        // generation of floors has a door (`floor.create`, spec S125), so an
        // actor without the permission is no longer a legitimate operation.
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $response = $this->actingAs($admin)
            ->post("/buildings/{$building->uuid}/floors/generate", [
                'start_floor' => 1,
                'end_floor' => 3,
            ]);

        $response->assertRedirect("/buildings/{$building->uuid}");

        $floors = BuildingFloor::query()->where('building_id', $building->id)->get();
        $this->assertCount(3, $floors);

        foreach ($floors as $floor) {
            $this->assertNotEmpty($floor->uuid, 'A generated floor must have its own uuid.');
            $this->assertSame(
                $complex->id,
                (int) $floor->residential_complex_id,
                'A generated floor must carry the complex of its building.'
            );
        }

        $trails = AuditLog::query()
            ->where('entity_type', BuildingFloor::class)
            ->where('action', 'created')
            ->get();

        $this->assertCount(3, $trails, 'Every generated floor must leave its trail.');

        foreach ($trails as $trail) {
            $this->assertSame($complex->id, (int) $trail->residential_complex_id);
        }
    }

    /**
     * S106: the generation of floors is atomic. The bulk insert it replaced
     * was a single statement; writing the floors one by one would leave the
     * floors written before the failure committed, so a failed generation
     * would report a failure and leave a half-built building.
     */
    public function test_a_failed_floor_generation_leaves_no_floor_behind(): void
    {
        $complex = $this->makeComplex('Torres');
        ComplexContext::setCurrentComplexId($complex->id);

        $building = Building::factory()->for($complex)->create([
            'name' => 'Torre A',
            'code' => 'A',
        ]);

        // The floor number is unique per building: the second floor of the
        // range already exists, so the generation fails on it.
        BuildingFloor::factory()->for($building)->create(['floor_number' => 2]);

        // The actor is the administrator of the complex: the assisted
        // generation of floors has a door (`floor.create`, spec S125).
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $response = $this->actingAs($admin)
            ->post("/buildings/{$building->uuid}/floors/generate", [
                'start_floor' => 1,
                'end_floor' => 3,
            ]);

        // The failure is reported to the actor, not as a broken request.
        $response->assertRedirect("/buildings/{$building->uuid}");
        $response->assertSessionHasErrors('floors');

        $this->assertSame(
            1,
            BuildingFloor::query()->where('building_id', $building->id)->count(),
            'A failed generation must not leave the floors written before the failure.'
        );
    }

    /**
     * S106: the floors of another complex are not reachable from the active
     * one, neither by the scope nor by the unit form.
     */
    public function test_the_floors_of_another_complex_are_not_reachable_from_the_active_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        ComplexContext::setCurrentComplexId($complex->id);

        $building = Building::factory()->for($complex)->create();
        $foreignBuilding = Building::factory()->for($other)->create();
        $foreignFloor = BuildingFloor::factory()->for($foreignBuilding)->create();

        $this->assertNull(
            BuildingFloor::forComplex($complex->id)->find($foreignFloor->id),
            'The scope of the complex must not reach the floors of another complex.'
        );

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $response = $this->actingAs($admin)->post('/units', [
            'number' => 'A-606',
            'unit_type' => 'apartment',
            'building_id' => $building->id,
            'building_floor_id' => $foreignFloor->id,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'building_floor_id' => 'El piso seleccionado no pertenece al conjunto activo.',
        ]);
        $this->assertDatabaseCount('property_units', 0);
    }

    /**
     * S106: the API surface refuses a floor of another complex with the same
     * explicit rule, and it refuses it before touching the data.
     */
    public function test_the_api_surface_refuses_a_floor_of_another_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        ComplexContext::setCurrentComplexId($complex->id);

        $building = Building::factory()->for($complex)->create();
        $foreignBuilding = Building::factory()->for($other)->create();
        $foreignFloor = BuildingFloor::factory()->for($foreignBuilding)->create();

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $response = $this->actingAs($admin)->postJson('/api/v1/units', [
            'number' => 'A-707',
            'unit_type' => 'apartment',
            'building_id' => $building->id,
            'building_floor_id' => $foreignFloor->id,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors([
            'building_floor_id' => 'El piso no pertenece al conjunto activo.',
        ]);
        $this->assertDatabaseCount('property_units', 0);
    }

    /**
     * S106: the two pivot tables carry the complex of their parent, so their
     * isolation is explicit and not inherited by accident.
     */
    public function test_the_role_assignments_and_permissions_carry_the_complex_of_their_parent(): void
    {
        $complex = $this->makeComplex('Torres');
        [$user, $membership] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $assignment = $membership->membershipRoles()->firstOrFail();
        $this->assertSame($complex->id, (int) $assignment->residential_complex_id);

        // The permissions of a role of the complex carry the complex of the
        // role.
        $role = Role::factory()->complexLevel($complex)->create([
            'key' => 'custom_admin',
            'name' => 'Administrador propio',
        ]);

        $permission = $role->permissions()->firstOrCreate(['permission_key' => 'complex.view']);

        $this->assertSame(
            $complex->id,
            (int) $permission->residential_complex_id,
            'A permission of a role of the complex must carry the complex of its role.'
        );

        // The catalog role belongs to the platform: it has no complex, and
        // neither do its permissions.
        $catalogRole = Role::where('key', SystemRole::COMPLEX_ADMIN->value)->firstOrFail();
        $catalogPermission = $catalogRole->permissions()->firstOrCreate(['permission_key' => 'complex.view']);

        $this->assertNull($catalogPermission->residential_complex_id);

        $this->assertInstanceOf(RolePermission::class, $permission);
        $this->assertInstanceOf(MembershipRole::class, $assignment);
    }
}
