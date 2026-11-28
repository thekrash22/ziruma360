<?php

namespace Tests\Feature\Core;

use App\Console\Commands\AuditBackfillCommand;
use App\Models\ResidentialComplex;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Portability of the audit backfill (spec S108).
 *
 * The command does not depend on PostgreSQL: it runs on any engine that
 * supports the database and it returns the same result (filled, platform and
 * orphans) on all of them. The exit codes are kept: 0 when every row
 * resolves its complex, 1 when orphans remain.
 *
 * The in memory SQLite is configured at runtime: the configuration of the
 * project is not touched and the PostgreSQL connection of the test is not
 * used while the command runs over SQLite.
 */
class AuditBackfillCommandTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The complex of the fixture.
     */
    private int $complexId = 1;

    /**
     * The id of the row that cannot resolve its complex.
     */
    private ?int $orphanFloorId = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->complexId = 1;
        $this->orphanFloorId = null;
    }

    protected function tearDown(): void
    {
        // The default connection goes back to the one of the project: the
        // transaction of the test belongs to it.
        DB::setDefaultConnection('pgsql');

        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | SQLite in memory: the command does not depend on PostgreSQL.
    |--------------------------------------------------------------------------
    */

    public function test_the_backfill_command_fills_the_complex_on_sqlite(): void
    {
        $this->useSqlite();
        $this->seedFixture();

        $this->artisan('z360:audit-backfill')
            ->expectsOutputToContain('building_floors: 1')
            ->expectsOutputToContain('membership_roles: 1')
            ->expectsOutputToContain('role_permissions: 1')
            ->assertSuccessful();

        $this->assertSame(
            $this->complexId,
            (int) DB::table('building_floors')->where('floor_number', 1)->value('residential_complex_id')
        );

        $this->assertSame(
            $this->complexId,
            (int) DB::table('membership_roles')->value('residential_complex_id')
        );

        $this->assertSame(
            $this->complexId,
            (int) DB::table('role_permissions')
                ->where('role_id', $this->complexRoleId())
                ->value('residential_complex_id')
        );
    }

    public function test_the_backfill_command_reports_the_orphans_on_sqlite(): void
    {
        $this->useSqlite();
        $this->seedFixture(withOrphan: true);

        $this->artisan('z360:audit-backfill')
            ->expectsOutputToContain('building_floors: id='.$this->orphanFloorId.' building_id=987654')
            ->assertFailed();

        $this->assertNull(
            DB::table('building_floors')->where('id', $this->orphanFloorId)->value('residential_complex_id')
        );
    }

    public function test_the_backfill_command_leaves_the_catalog_permissions_without_complex_on_sqlite(): void
    {
        $this->useSqlite();
        $this->seedFixture();

        $this->artisan('z360:audit-backfill')->assertSuccessful();

        $this->assertNull(
            DB::table('role_permissions')
                ->where('role_id', $this->platformRoleId())
                ->value('residential_complex_id')
        );
    }

    /*
    |--------------------------------------------------------------------------
    | The portability contract: no dialect of a single engine.
    |--------------------------------------------------------------------------
    */

    public function test_the_backfill_command_does_not_use_the_postgresql_update_from_syntax(): void
    {
        $this->useSqlite();
        $this->seedFixture();

        $queries = [];

        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->artisan('z360:audit-backfill')->assertSuccessful();

        $updates = array_values(array_filter(
            $queries,
            fn (string $sql): bool => str_starts_with(strtolower(ltrim($sql)), 'update ')
        ));

        $this->assertNotEmpty($updates, 'The command has to update the tables of the audit scope.');

        foreach ($updates as $sql) {
            $this->assertDoesNotMatchRegularExpression(
                '/set\s+\w+\s*=\s*\w+\.\w+\s+from\s/i',
                $sql,
                'The backfill cannot use the UPDATE ... SET ... FROM of PostgreSQL: it has to work on any engine.'
            );

            $this->assertStringContainsString(
                '(select',
                strtolower($sql),
                'The backfill resolves the complex of the relation with a correlated subquery.'
            );
        }
    }

    /*
    |--------------------------------------------------------------------------
    | The same result on every engine.
    |--------------------------------------------------------------------------
    */

    public function test_the_backfill_command_returns_the_same_result_on_sqlite_and_on_postgres(): void
    {
        // PostgreSQL.
        $this->seedFixture();
        $postgres = $this->backfillResult();

        // SQLite in memory.
        $this->useSqlite();
        $this->seedFixture();
        $sqlite = $this->backfillResult();

        $this->assertSame($postgres['filled'], $sqlite['filled']);
        $this->assertSame($postgres['platform'], $sqlite['platform']);
        $this->assertSame($postgres['orphans'], $sqlite['orphans']);
    }

    /*
    |--------------------------------------------------------------------------
    | PostgreSQL keeps working.
    |--------------------------------------------------------------------------
    */

    public function test_the_backfill_command_fills_the_complex_on_postgres(): void
    {
        $this->seedFixture();

        $this->artisan('z360:audit-backfill')
            ->expectsOutputToContain('building_floors: 1')
            ->expectsOutputToContain('membership_roles: 1')
            ->expectsOutputToContain('role_permissions: 1')
            ->assertSuccessful();

        $this->assertSame(
            $this->complexId,
            (int) DB::table('building_floors')->where('floor_number', 1)->value('residential_complex_id')
        );

        $this->assertSame(
            $this->complexId,
            (int) DB::table('membership_roles')->value('residential_complex_id')
        );
    }

    /**
     * The result of the command in the current connection.
     *
     * @return array{filled: array<string, int>, platform: array<string, int>, orphans: array<string, list<array{id: int, relation: string, relation_id: int}>>}
     */
    private function backfillResult(): array
    {
        return app(AuditBackfillCommand::class)->backfill();
    }

    /**
     * The role of the complex of the fixture.
     */
    private function complexRoleId(): int
    {
        return (int) DB::table('roles')->where('key', 'auditor')->value('id');
    }

    /**
     * The catalog role of the platform of the fixture.
     */
    private function platformRoleId(): int
    {
        return (int) DB::table('roles')->where('key', 'platform_catalog')->value('id');
    }

    /**
     * Runs the command over the in memory SQLite.
     *
     * The connection is configured at runtime (the project configuration is
     * not touched) and the schema of the command is created on it.
     */
    private function useSqlite(): void
    {
        config([
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.foreign_key_constraints' => false,
        ]);

        // A fresh in memory database for every test.
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $this->createSqliteSchema();
    }

    /**
     * The tables the command reads, in SQLite.
     */
    private function createSqliteSchema(): void
    {
        $schema = Schema::connection('sqlite');

        $schema->create('buildings', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid');
            $table->unsignedBigInteger('residential_complex_id');
            $table->string('name');
            $table->string('code');
            $table->string('building_type');
            $table->string('status')->default('active');
            $table->boolean('has_elevators')->default(false);
            $table->timestamps();
        });

        $schema->create('building_floors', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid');
            $table->unsignedBigInteger('building_id');
            $table->smallInteger('floor_number');
            $table->string('floor_type');
            $table->string('status')->default('active');
            $table->unsignedBigInteger('residential_complex_id')->nullable();
            $table->timestamps();
        });

        $schema->create('roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('residential_complex_id')->nullable();
            $table->string('key');
            $table->string('name');
            $table->boolean('is_system')->default(false);
            $table->boolean('is_editable')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $schema->create('role_permissions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('role_id');
            $table->string('permission_key');
            $table->unsignedBigInteger('residential_complex_id')->nullable();
            $table->timestamps();
        });

        $schema->create('residential_complex_memberships', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('residential_complex_id');
            $table->unsignedBigInteger('user_id');
            $table->string('status')->default('invited');
            $table->timestamps();
        });

        $schema->create('membership_roles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('membership_id');
            $table->unsignedBigInteger('role_id');
            $table->unsignedBigInteger('residential_complex_id')->nullable();
            $table->timestamps();
        });
    }

    /**
     * The fixture of the backfill: a complex, a building with a floor whose
     * complex is empty, a role with a permission whose complex is empty, a
     * membership with an assignment whose complex is empty and a catalog role
     * of the platform (no complex by design).
     *
     * The orphan (a floor whose building does not exist anymore) is only
     * written on SQLite: on PostgreSQL the constraint of the database would
     * have to be dropped, and dropping it takes a lock on the table of the
     * suite. The orphan of PostgreSQL is covered by the coverage test of the
     * domains.
     */
    private function seedFixture(bool $withOrphan = false): void
    {
        $userId = 1;

        if (DB::getDefaultConnection() === 'pgsql') {
            $complex = ResidentialComplex::factory()->create();
            $user = User::factory()->create();

            $this->complexId = (int) $complex->id;
            $userId = (int) $user->id;
        }

        $buildingId = (int) DB::table('buildings')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'residential_complex_id' => $this->complexId,
            'name' => 'Torre A',
            'code' => 'torre-a',
            'building_type' => 'tower',
            'status' => 'active',
            'has_elevators' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // The floor of the building: its complex is empty and the backfill
        // resolves it from the building.
        DB::table('building_floors')->insert([
            'uuid' => (string) Str::uuid(),
            'building_id' => $buildingId,
            'floor_number' => 1,
            'floor_type' => 'residential',
            'status' => 'active',
            'residential_complex_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($withOrphan) {
            // The orphan: its building does not exist anymore.
            DB::table('building_floors')->insert([
                'uuid' => (string) Str::uuid(),
                'building_id' => 987654,
                'floor_number' => 77,
                'floor_type' => 'residential',
                'status' => 'active',
                'residential_complex_id' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->orphanFloorId = (int) DB::table('building_floors')
                ->where('building_id', 987654)
                ->value('id');
        }

        $roleId = (int) DB::table('roles')->insertGetId([
            'residential_complex_id' => $this->complexId,
            'key' => 'auditor',
            'name' => 'Auditor',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // The catalog role of the platform: it belongs to no complex by
        // design, so its permissions are not orphans.
        DB::table('roles')->insert([
            'residential_complex_id' => null,
            'key' => 'platform_catalog',
            'name' => 'Platform Catalog',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('role_permissions')->insert([
            'role_id' => $roleId,
            'permission_key' => 'unit.view',
            'residential_complex_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('role_permissions')->insert([
            'role_id' => $this->platformRoleId(),
            'permission_key' => 'unit.view',
            'residential_complex_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $membershipId = (int) DB::table('residential_complex_memberships')->insertGetId([
            'residential_complex_id' => $this->complexId,
            'user_id' => $userId,
            'status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('membership_roles')->insert([
            'membership_id' => $membershipId,
            'role_id' => $roleId,
            'residential_complex_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
