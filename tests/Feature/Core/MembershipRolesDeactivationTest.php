<?php

namespace Tests\Feature\Core;

use App\Enums\SystemRole;
use App\Models\ResidentialComplex;
use App\Models\ResidentialComplexMembership;
use App\Models\Role;

/**
 * A deactivated role can not be assigned to a membership (spec S114).
 *
 * A deactivated role keeps its trail and its assignments, but it is not in
 * force: it grants nothing. The membership surface does not let it in: the
 * request is rejected with 422 and a clear message, and the set of roles of
 * the membership stays exactly as it was (the rejection does not leave the
 * membership half done).
 */
class MembershipRolesDeactivationTest extends CoreTestCase
{
    private const DEACTIVATED_MESSAGE = 'El rol indicado está desactivado.';

    public function test_a_deactivated_role_is_not_assigned_to_a_membership(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [, $membership] = $this->makeMember($complex, SystemRole::RESIDENT);

        $role = $this->makeComplexRole($complex, 'seguridad', false);

        $this->actingAs($admin)
            ->putJson("/api/v1/core/members/{$membership->id}/roles", [
                'roles' => [['role_id' => $role->id]],
            ])
            ->assertStatus(422)
            ->assertJsonFragment([self::DEACTIVATED_MESSAGE]);

        $this->assertDatabaseMissing('membership_roles', [
            'membership_id' => $membership->id,
            'role_id' => $role->id,
        ]);

        // The set of roles of the membership stays as it was.
        $this->assertSame([SystemRole::RESIDENT->value], $this->roleKeysOf($membership));
    }

    public function test_a_deactivated_role_requested_by_key_is_not_assigned(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [, $membership] = $this->makeMember($complex, SystemRole::RESIDENT);

        $role = $this->makeComplexRole($complex, 'seguridad', false);

        $this->actingAs($admin)
            ->putJson("/api/v1/core/members/{$membership->id}/roles", [
                'roles' => [['role_key' => 'seguridad']],
            ])
            ->assertStatus(422)
            ->assertJsonFragment([self::DEACTIVATED_MESSAGE]);

        $this->assertDatabaseMissing('membership_roles', [
            'membership_id' => $membership->id,
            'role_id' => $role->id,
        ]);

        $this->assertSame([SystemRole::RESIDENT->value], $this->roleKeysOf($membership));
    }

    public function test_the_roles_of_a_membership_are_not_replaced_with_a_deactivated_role(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [, $membership] = $this->makeMember($complex, SystemRole::RESIDENT);

        $ownerRole = Role::where('key', SystemRole::OWNER->value)->firstOrFail();
        $deactivated = $this->makeComplexRole($complex, 'seguridad', false);

        $this->actingAs($admin)
            ->putJson("/api/v1/core/members/{$membership->id}/roles", [
                'roles' => [
                    ['role_id' => $ownerRole->id],
                    ['role_id' => $deactivated->id],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonFragment([self::DEACTIVATED_MESSAGE]);

        // The rejection does not replace the set of roles: the resident role
        // is still there and the deactivated one was never written.
        $this->assertSame([SystemRole::RESIDENT->value], $this->roleKeysOf($membership));

        $this->assertDatabaseMissing('membership_roles', [
            'membership_id' => $membership->id,
            'role_id' => $deactivated->id,
        ]);
    }

    public function test_a_deactivated_role_of_another_complex_is_not_assigned(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Otro conjunto');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [, $membership] = $this->makeMember($complex, SystemRole::RESIDENT);

        $foreign = Role::factory()->complexLevel($other)->create([
            'key' => 'rol_ajeno',
            'is_active' => false,
        ]);

        $this->actingAs($admin)
            ->putJson("/api/v1/core/members/{$membership->id}/roles", [
                'roles' => [['role_id' => $foreign->id]],
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('membership_roles', [
            'membership_id' => $membership->id,
            'role_id' => $foreign->id,
        ]);

        $this->assertSame([SystemRole::RESIDENT->value], $this->roleKeysOf($membership));
    }

    public function test_an_active_role_is_assigned(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [, $membership] = $this->makeMember($complex, SystemRole::RESIDENT);

        $role = $this->makeComplexRole($complex, 'seguridad', true);

        $this->actingAs($admin)
            ->putJson("/api/v1/core/members/{$membership->id}/roles", [
                'roles' => [['role_id' => $role->id]],
            ])
            ->assertOk();

        $this->assertSame(['seguridad'], $this->roleKeysOf($membership));
    }

    // ------------------------------------------------------------- helpers

    /**
     * A role of the complex, in force or deactivated.
     */
    private function makeComplexRole(ResidentialComplex $complex, string $key, bool $isActive): Role
    {
        return Role::factory()->complexLevel($complex)->create([
            'key' => $key,
            'name' => 'Seguridad',
            'is_active' => $isActive,
        ]);
    }

    /**
     * The keys of the roles in force of a membership.
     *
     * @return array<int, string>
     */
    private function roleKeysOf(ResidentialComplexMembership $membership): array
    {
        return $membership->fresh()->roles()
            ->pluck('key')
            ->sort()
            ->values()
            ->all();
    }
}
