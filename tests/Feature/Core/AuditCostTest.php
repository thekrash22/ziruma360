<?php

namespace Tests\Feature\Core;

use App\Enums\LeaseStatus;
use App\Enums\SystemRole;
use App\Enums\TipoDocumento;
use App\Models\AuditLog;
use App\Models\Building;
use App\Models\BuildingFloor;
use App\Models\MembershipRole;
use App\Models\Person;
use App\Models\PropertyUnit;
use App\Models\PropertyUnitOwnership;
use App\Models\ResidentialComplex;
use App\Models\ResidentialComplexMembership;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\UnitLease;
use App\Models\UnitOccupancy;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Cost of an audited write (spec S107).
 *
 * The trail is written synchronously, inside the same operation that changed
 * the record (no queue), but it has to be cheap: an audited write of one of
 * the seven domains executes at most four queries against the database (the
 * write of the model plus the write of the trail) and the trail does not pay
 * the lifecycle of an Eloquent model.
 */
class AuditCostTest extends CoreTestCase
{
    /**
     * The maximum number of queries of an audited write.
     */
    private const MAXIMUM_QUERIES = 4;

    /**
     * The queries of a write.
     */
    private int $queries = 0;

    /**
     * The events of the audit model during a write.
     *
     * @var list<string>
     */
    private array $auditEvents = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->queries = 0;
        $this->auditEvents = [];

        DB::listen(function (): void {
            $this->queries++;
        });

        Event::listen('eloquent.*: '.AuditLog::class, function (string $event): void {
            // Only the events of a write: reading the trail is not a cost of
            // the write.
            foreach (['creating', 'inserting', 'created', 'inserted', 'updating', 'updated'] as $write) {
                if (str_contains($event, 'eloquent.'.$write)) {
                    $this->auditEvents[] = $event;

                    return;
                }
            }
        });
    }

    /*
    |--------------------------------------------------------------------------
    | The budget of queries of an audited write.
    |--------------------------------------------------------------------------
    */

    public function test_an_audited_write_costs_at_most_four_queries(): void
    {
        [$complex] = $this->complexWithAdmin();

        $user = User::factory()->create();
        $anotherUser = User::factory()->create();
        $building = Building::factory()->create(['residential_complex_id' => $complex->id]);
        $unit = PropertyUnit::factory()->create(['residential_complex_id' => $complex->id]);
        $person = Person::factory()->forComplex($complex)->create(['full_name' => 'Ana Perez']);
        $membership = ResidentialComplexMembership::factory()->create([
            'residential_complex_id' => $complex->id,
            'user_id' => $user->id,
        ]);
        $role = Role::factory()->complexLevel($complex)->create([
            'key' => 'auditor_'.uniqid(),
            'name' => 'Auditor '.uniqid(),
        ]);
        $assignmentRole = Role::query()->where('key', SystemRole::DOORMAN->value)->firstOrFail();

        // The lease writes an occupancy through a trigger of the database.
        $leaseUnit = PropertyUnit::factory()->create(['residential_complex_id' => $complex->id]);
        $leasePerson = Person::factory()->forComplex($complex)->create(['full_name' => 'Luis Gomez']);

        $writes = [
            // The memberships.
            'membership' => fn () => ResidentialComplexMembership::factory()->create([
                'residential_complex_id' => $complex->id,
                'user_id' => $anotherUser->id,
            ]),
            // The roles.
            'role' => fn () => Role::factory()->complexLevel($complex)->create([
                'key' => 'porter_'.uniqid(),
                'name' => 'Porter '.uniqid(),
            ]),
            'role assignment' => fn () => MembershipRole::factory()
                ->forMembership($membership)
                ->forRole($assignmentRole)
                ->create(),
            'role permission' => fn () => RolePermission::factory()->forRole($role)->create([
                'permission_key' => 'unit.view',
            ]),
            // The policies of the complex.
            'complex policies' => fn () => $complex->update([
                'settings' => ['access' => ['invitation_expiry_days' => 5]],
            ]),
            // The ownership.
            'ownership' => fn () => PropertyUnitOwnership::factory()->create([
                'residential_complex_id' => $complex->id,
                'property_unit_id' => $unit->id,
                'person_id' => $person->id,
            ]),
            // The occupants.
            'occupancy' => fn () => UnitOccupancy::factory()->forComplex($complex)->create([
                'property_unit_id' => $unit->id,
                'person_id' => $person->id,
            ]),
            'lease' => fn () => UnitLease::factory()->forComplex($complex)->create([
                'property_unit_id' => $leaseUnit->id,
                'tenant_person_id' => $leasePerson->id,
                'status' => LeaseStatus::ACTIVE,
            ]),
            // The physical structure.
            'building' => fn () => Building::factory()->create([
                'residential_complex_id' => $complex->id,
            ]),
            'floor' => fn () => BuildingFloor::factory()->create([
                'building_id' => $building->id,
            ]),
        ];

        foreach ($writes as $domain => $write) {
            $queries = $this->countQueries($write);

            $this->assertLessThanOrEqual(
                self::MAXIMUM_QUERIES,
                $queries,
                "The audited write of the {$domain} domain costs {$queries} queries."
            );
        }
    }

    public function test_the_update_of_an_audited_record_costs_at_most_four_queries(): void
    {
        [$complex] = $this->complexWithAdmin();

        $person = Person::factory()->forComplex($complex)->create(['full_name' => 'Ana Perez']);

        $queries = $this->countQueries(fn () => $person->update(['full_name' => 'Ana Maria Perez']));

        $this->assertLessThanOrEqual(
            self::MAXIMUM_QUERIES,
            $queries,
            "The audited update costs {$queries} queries."
        );
    }

    public function test_the_deletion_of_an_audited_record_costs_at_most_four_queries(): void
    {
        [$complex] = $this->complexWithAdmin();

        $unit = PropertyUnit::factory()->create(['residential_complex_id' => $complex->id]);

        $queries = $this->countQueries(fn () => $unit->delete());

        $this->assertLessThanOrEqual(
            self::MAXIMUM_QUERIES,
            $queries,
            "The audited deletion costs {$queries} queries."
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The trail does not pay the lifecycle of a model.
    |--------------------------------------------------------------------------
    */

    public function test_the_trail_is_written_without_the_lifecycle_of_the_audit_model(): void
    {
        [$complex] = $this->complexWithAdmin();

        $this->auditEvents = [];

        $trails = AuditLog::query()->count();

        PropertyUnit::factory()->create(['residential_complex_id' => $complex->id]);

        $this->assertSame(
            [],
            $this->auditEvents,
            'The trail cannot pay the events of an Eloquent model: it is written with a direct insert.'
        );

        $this->assertSame($trails + 1, AuditLog::query()->count());
    }

    /*
    |--------------------------------------------------------------------------
    | The trail keeps every field of the trace.
    |--------------------------------------------------------------------------
    */

    public function test_the_trail_keeps_the_actor_the_instant_the_values_and_the_complex(): void
    {
        [$complex, $admin] = $this->complexWithAdmin();

        $person = Person::factory()->forComplex($complex)->create([
            'full_name' => 'Ana Perez',
            'document_type' => TipoDocumento::CC,
            'document_number' => '1010101010',
        ]);

        $person->update(['full_name' => 'Ana Maria Perez', 'document_number' => '2020202020']);

        $trail = AuditLog::query()
            ->where('entity_type', Person::class)
            ->where('action', 'updated')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($trail);
        $this->assertSame($admin->id, (int) $trail->actor_user_id);
        $this->assertSame($complex->id, (int) $trail->residential_complex_id);
        $this->assertNotNull($trail->occurred_at);
        $this->assertSame('Ana Perez', $trail->before_data['full_name']);
        $this->assertSame('Ana Maria Perez', $trail->after_data['full_name']);

        // The sensitive values never reach the trail, but their keys do.
        $this->assertSame('[redacted]', $trail->before_data['document_number']);
        $this->assertSame('[redacted]', $trail->after_data['document_number']);
        $this->assertStringNotContainsString('2020202020', (string) json_encode($trail->after_data));
    }

    /**
     * The number of queries of a write.
     */
    private function countQueries(callable $write): int
    {
        $before = $this->queries;

        $write();

        return $this->queries - $before;
    }

    /**
     * A complex with an administrator acting as the current user.
     *
     * @return array{0: ResidentialComplex, 1: User}
     */
    private function complexWithAdmin(string $name = 'Torres'): array
    {
        $complex = $this->makeComplex($name);

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin);

        return [$complex, $admin];
    }
}
