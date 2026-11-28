<?php

namespace Tests\Feature\Core;

use App\Enums\MembershipStatus;
use App\Enums\SystemRole;
use App\Http\Controllers\Api\Core\MembershipController;
use App\Models\Person;
use App\Models\ResidentialComplex;
use App\Models\ResidentialComplexMembership;
use App\Models\Role;
use App\Models\User;
use App\Services\ComplexContext;
use Database\Seeders\SystemRoleSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PDO;
use PDOException;
use Tests\TestCase;
use Throwable;

/**
 * The concurrent invitation of a membership (specs S113 and S115).
 *
 * Two invitations of the same account to the same complex race each other.
 * The second one finds the pair already taken: it has to answer 422 with the
 * duplicated membership message, never a 500.
 *
 * The race is real, with two PostgreSQL connections against the same
 * database. The test runs against a database of its own
 * (`z360_concurrency_test`): a second connection to `z360_test` inside the
 * transaction of `RefreshDatabase` deadlocks, because the fixture rows of the
 * test are not visible outside that transaction and the locks of the
 * transaction block the other connection.
 *
 * The detection of the duplicate rests on the SQLSTATE and on the state of
 * the pair, never on the name of the table: a uniqueness violation of
 * another constraint is not a duplicated membership.
 */
class MembershipConcurrencyTest extends TestCase
{
    private const DATABASE = 'z360_concurrency_test';

    /**
     * The database of this run.
     *
     * The name carries the process id: the test drops the database when it
     * finishes, and it must never drop a database that belongs to another
     * run (nor one that somebody else had on the server).
     */
    private static string $database = '';

    private const INVITEE_EMAIL = 'invitado@example.com';

    private const DOCUMENT_TYPE = 'CC';

    private const DOCUMENT_NUMBER = '1010101010';

    private const DUPLICATED_MESSAGE = 'Esta cuenta ya tiene una membresía en el conjunto.';

    /**
     * The socket with the child process of the concurrent invitation.
     */
    private mixed $socket = null;

    /**
     * The connection details of the database of the test.
     *
     * @var array<string, mixed>
     */
    private static array $connection = [];

    protected function setUp(): void
    {
        parent::setUp();

        ComplexContext::clear();

        self::$connection = config('database.connections.pgsql');

        $this->useConcurrencyDatabase();

        $this->seed(SystemRoleSeeder::class);
    }

    public static function tearDownAfterClass(): void
    {
        // The database of the test does not outlive the class.
        try {
            $pdo = new PDO(
                sprintf(
                    'pgsql:host=%s;port=%s;dbname=postgres',
                    self::$connection['host'],
                    self::$connection['port'],
                ),
                self::$connection['username'],
                self::$connection['password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
            );

            // Only the database of this run is dropped: the name carries the
            // process id, so a database of another run (or one that somebody
            // else had) is never touched.
            if (self::$database !== '' && self::$database !== self::DATABASE) {
                $pdo->exec(sprintf('DROP DATABASE IF EXISTS "%s" WITH (FORCE)', self::$database));
            }
        } catch (Throwable) {
            // The database stays: it is an artifact of the tests.
        }

        self::$connection = [];

        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        if ($this->socket !== null) {
            fclose($this->socket);
            $this->socket = null;
        }

        // The trigger and the session setting of the simulation are removed:
        // the connection of the application outlives the test.
        try {
            DB::statement('DROP TRIGGER IF EXISTS z360_test_serialization_failure ON residential_complex_memberships');
            DB::statement('RESET z360.simulate_failure');
        } catch (Throwable) {
            // The database is not reachable: there is nothing to clean up.
        }

        ComplexContext::clear();

        parent::tearDown();
    }

    public function test_the_second_of_two_concurrent_invitations_is_rejected_as_duplicated(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $account = User::factory()->create(['email' => self::INVITEE_EMAIL]);
        $person = $this->makePerson($complex);

        // The first invitation: another connection inserts the membership of
        // the pair and keeps its transaction open, so the unique constraint
        // of the pair blocks the second invitation until it commits.
        $pid = $this->startConcurrentInvitation($complex->id, $account->id);

        $this->actingAs($admin)
            ->postJson('/api/v1/core/members', $this->invitationPayload())
            ->assertStatus(422)
            ->assertJsonPath('message', self::DUPLICATED_MESSAGE);

        $this->waitForConcurrentInvitation($pid);

        // There is only one membership of the pair: the one of the first
        // invitation.
        $this->assertSame(1, ResidentialComplexMembership::query()
            ->where('residential_complex_id', $complex->id)
            ->where('user_id', $account->id)
            ->count());

        // The person is not left linked to an account without a membership.
        $this->assertNull($person->fresh()->user_id);
    }

    public function test_a_concurrency_failure_that_is_not_a_uniqueness_violation_is_rejected_as_duplicated(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $account = User::factory()->create(['email' => self::INVITEE_EMAIL]);
        $this->makePerson($complex);

        $this->installSerializationFailureTrigger();

        // The session of the application fails with a serialization failure
        // (SQLSTATE 40001). The trigger only fires for that session.
        DB::statement("SET z360.simulate_failure = 'serialization_failure'");

        // The first invitation wins the race: it commits the membership of
        // the pair while this request is being validated.
        Event::listen(
            'eloquent.creating: '.ResidentialComplexMembership::class,
            function () use ($complex, $account): void {
                $this->rawConnection()->exec($this->membershipInsertSql($complex->id, $account->id));
            }
        );

        $this->actingAs($admin)
            ->postJson('/api/v1/core/members', $this->invitationPayload())
            ->assertStatus(422)
            ->assertJsonPath('message', self::DUPLICATED_MESSAGE);

        $this->assertSame(1, ResidentialComplexMembership::query()
            ->where('residential_complex_id', $complex->id)
            ->where('user_id', $account->id)
            ->count());
    }

    public function test_a_concurrency_failure_without_a_duplicated_membership_is_not_disguised(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        User::factory()->create(['email' => self::INVITEE_EMAIL]);
        $this->makePerson($complex);

        $this->installSerializationFailureTrigger();

        DB::statement("SET z360.simulate_failure = 'serialization_failure'");

        $response = $this->actingAs($admin)
            ->postJson('/api/v1/core/members', $this->invitationPayload());

        // There is no membership of the pair: the failure is not a
        // duplicate and it stays an error instead of being disguised as one.
        $response->assertStatus(500);

        $this->assertNotSame(self::DUPLICATED_MESSAGE, $response->json('message'));

        $this->assertSame(0, ResidentialComplexMembership::query()
            ->where('residential_complex_id', $complex->id)
            ->where('user_id', $this->inviteeId())
            ->count());
    }

    public function test_a_uniqueness_violation_of_another_constraint_is_not_a_duplicated_membership(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin, $adminMembership] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        User::factory()->create(['email' => self::INVITEE_EMAIL]);
        $this->makePerson($complex);

        // The insert of the membership violates the primary key of another
        // membership: it is a uniqueness violation, but not the one of the
        // pair (complex, account).
        Event::listen(
            'eloquent.creating: '.ResidentialComplexMembership::class,
            function ($membership) use ($adminMembership): void {
                $membership->id = $adminMembership->id;
            }
        );

        $response = $this->actingAs($admin)
            ->postJson('/api/v1/core/members', $this->invitationPayload());

        $response->assertStatus(500);

        $this->assertNotSame(self::DUPLICATED_MESSAGE, $response->json('message'));

        $this->assertSame(0, ResidentialComplexMembership::query()
            ->where('residential_complex_id', $complex->id)
            ->where('user_id', $this->inviteeId())
            ->count());
    }

    /**
     * The constraint that rejected the insert is compared with normalized
     * names.
     *
     * MySQL names the key of the error with the table in front and the
     * schema can return the index without it: a plain comparison would never
     * match and the duplicated invitation would answer 500 instead of 422.
     */
    public function test_the_constraint_of_the_pair_is_recognized_with_and_without_the_table_in_front(): void
    {
        $controller = new class extends MembershipController
        {
            public function matches(?string $violated, ?string $expected): bool
            {
                return $this->isThePairConstraint($violated, $expected);
            }
        };

        $qualified = 'residential_complex_memberships_residential_complex_id_user_id_unique';
        $unqualified = 'residential_complex_id_user_id_unique';

        $this->assertTrue($controller->matches($qualified, $qualified));
        $this->assertTrue($controller->matches($unqualified, $qualified));
        $this->assertTrue($controller->matches($qualified, $unqualified));

        // Another constraint of the same table is not the pair.
        $this->assertFalse($controller->matches('residential_complex_memberships_pkey', $qualified));

        // Without the two names there is nothing to compare.
        $this->assertFalse($controller->matches(null, $qualified));
        $this->assertFalse($controller->matches($qualified, null));
    }

    // ------------------------------------------------------------- helpers

    /**
     * The application runs against a database of its own.
     */
    private function useConcurrencyDatabase(): void
    {
        $config = config('database.connections.pgsql');

        // The database of this run carries the process id: the test drops it
        // when it finishes, and it must never drop the database of another
        // run (the name is fixed, so it could be one that already existed).
        self::$database = self::DATABASE.'_'.getmypid();

        $this->ensureDatabaseExists();

        config([
            'database.connections.concurrency' => array_merge($config, ['database' => self::$database]),
            'database.default' => 'concurrency',
        ]);

        DB::purge();

        Artisan::call('migrate', ['--database' => 'concurrency', '--force' => true]);

        $this->emptyTables();
    }

    /**
     * The database of the test is created if it does not exist.
     */
    private function ensureDatabaseExists(): void
    {
        $config = config('database.connections.pgsql');

        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=postgres', $config['host'], $config['port']),
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );

        $statement = $pdo->prepare('SELECT 1 FROM pg_database WHERE datname = :database');
        $statement->execute(['database' => self::$database]);

        if ($statement->fetchColumn() === false) {
            try {
                $pdo->exec(sprintf('CREATE DATABASE "%s"', self::$database));
            } catch (PDOException $exception) {
                // Another process may have created it at the same time: the
                // database that already exists is not a failure.
                if (! str_contains($exception->getMessage(), '42P04')
                    && ! str_contains($exception->getMessage(), 'already exists')) {
                    throw $exception;
                }
            }
        }
    }

    /**
     * The tables of the test start empty in every test.
     *
     * The rows are deleted and not truncated: two tables of the schema
     * forbid the TRUNCATE.
     */
    private function emptyTables(): void
    {
        $tables = [
            'audit_logs',
            'membership_roles',
            'residential_complex_memberships',
            'people',
            'role_permissions',
            'roles',
            'users',
            'residential_complexes',
        ];

        foreach ($tables as $table) {
            DB::statement('DELETE FROM "'.$table.'"');
        }
    }

    /**
     * A raw connection to the database of the test.
     */
    private function rawConnection(): PDO
    {
        $config = config('database.connections.concurrency');

        return new PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                $config['host'],
                $config['port'],
                $config['database'],
            ),
            $config['username'],
            $config['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * The first of the two concurrent invitations, in another process.
     *
     * The child inserts the membership of the pair in an open transaction:
     * the unique constraint of the pair blocks the second invitation until
     * the child commits.
     */
    private function startConcurrentInvitation(int $complexId, int $userId): int
    {
        [$parentSide, $childSide] = stream_socket_pair(
            STREAM_PF_UNIX,
            STREAM_SOCK_STREAM,
            STREAM_IPPROTO_IP
        );

        $pid = pcntl_fork();

        if ($pid === 0) {
            fclose($parentSide);

            $connection = $this->rawConnection();
            $connection->beginTransaction();
            $connection->exec($this->membershipInsertSql($complexId, $userId));

            fwrite($childSide, "inserted\n");
            fflush($childSide);

            // The second invitation is already waiting for the lock.
            usleep(300000);

            $connection->commit();

            fwrite($childSide, "committed\n");
            fflush($childSide);

            // Hard exit: the ordered shutdown of PHP would destroy the PDO
            // connections inherited from the parent.
            posix_kill(posix_getpid(), SIGKILL);
        }

        fclose($childSide);

        $this->socket = $parentSide;

        // The child holds the row: the second invitation can start.
        $this->assertSame("inserted\n", fgets($parentSide));

        return $pid;
    }

    /**
     * The first invitation finished: the second one is free.
     */
    private function waitForConcurrentInvitation(int $pid): void
    {
        $this->assertSame("committed\n", fgets($this->socket));

        fclose($this->socket);
        $this->socket = null;

        pcntl_waitpid($pid, $status);
    }

    /**
     * A trigger that fails with a serialization failure (SQLSTATE 40001).
     *
     * It only fires for the sessions that ask for it, so the other connection
     * of the test writes normally.
     */
    private function installSerializationFailureTrigger(): void
    {
        $connection = $this->rawConnection();

        $connection->exec(<<<'SQL'
            CREATE OR REPLACE FUNCTION z360_test_serialization_failure() RETURNS trigger AS $$
            BEGIN
                IF current_setting('z360.simulate_failure', true) = 'serialization_failure' THEN
                    RAISE EXCEPTION 'simulated serialization failure' USING ERRCODE = '40001';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            SQL);

        $connection->exec(<<<'SQL'
            DROP TRIGGER IF EXISTS z360_test_serialization_failure ON residential_complex_memberships;
            SQL);

        $connection->exec(<<<'SQL'
            CREATE TRIGGER z360_test_serialization_failure
            BEFORE INSERT ON residential_complex_memberships
            FOR EACH ROW EXECUTE FUNCTION z360_test_serialization_failure();
            SQL);
    }

    /**
     * The insert of a membership of the pair.
     */
    private function membershipInsertSql(int $complexId, int $userId): string
    {
        return sprintf(
            'INSERT INTO residential_complex_memberships '
            .'(residential_complex_id, user_id, status, invited_at, created_at, updated_at) '
            ."VALUES (%d, %d, 'invited', NOW(), NOW(), NOW())",
            $complexId,
            $userId,
        );
    }

    /**
     * The account invited in the tests.
     */
    private function inviteeId(): int
    {
        return (int) User::where('email', self::INVITEE_EMAIL)->value('id');
    }

    private function makeComplex(string $name): ResidentialComplex
    {
        return ResidentialComplex::factory()->create([
            'name' => $name,
            'code' => strtolower(str_replace(' ', '-', $name)).'-'.uniqid(),
        ]);
    }

    /**
     * An active member of the complex with a role of the catalog.
     *
     * @return array{0: User, 1: ResidentialComplexMembership}
     */
    private function makeMember(ResidentialComplex $complex, SystemRole $role): array
    {
        $user = User::factory()->create();

        $membership = ResidentialComplexMembership::factory()->create([
            'user_id' => $user->id,
            'residential_complex_id' => $complex->id,
            'status' => MembershipStatus::ACTIVE,
        ]);

        $roleModel = Role::where('key', $role->value)->firstOrFail();

        $membership->roles()->attach($roleModel->id);

        return [$user, $membership];
    }

    /**
     * A person of the complex with a known document and without an account.
     */
    private function makePerson(ResidentialComplex $complex): Person
    {
        return Person::factory()
            ->forComplex($complex)
            ->withDocument(self::DOCUMENT_TYPE, self::DOCUMENT_NUMBER)
            ->create(['user_id' => null]);
    }

    /**
     * The payload of the invitation.
     *
     * @return array<string, string>
     */
    private function invitationPayload(): array
    {
        return [
            'document_type' => self::DOCUMENT_TYPE,
            'document_number' => self::DOCUMENT_NUMBER,
            'email' => self::INVITEE_EMAIL,
        ];
    }
}
