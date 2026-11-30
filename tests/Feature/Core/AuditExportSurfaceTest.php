<?php

namespace Tests\Feature\Core;

use App\Enums\SystemRole;
use App\Models\AuditLog;
use App\Models\ResidentialComplex;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Export of the audit trail and filter by actor (spec S109).
 *
 * The surface is `GET /api/v1/core/audit-logs/export`: it returns the
 * filtered trail of the active complex as a CSV file. It is a read surface:
 * it never changes or deletes a trail.
 *
 * Rules that are checked here:
 * - The door: `complex.view_audit`. Without it the answer is 403, never an
 *   empty file.
 * - The scope: only the trail of the active complex.
 * - The filter by actor narrows the trail, and an actor without trail in the
 *   complex returns an empty list (never a 403 and never an error).
 * - The export is bounded to ten thousand rows: a bigger set answers 422 and
 *   explains that the filters have to be narrowed.
 * - The actor is exposed by id and name, never by email.
 * - The file publishes a summary of the change (the names of the
 *   attributes), never the values of the snapshot (specs S121 and S122).
 * - The read surface (the JSON endpoint) still publishes the whole diff
 *   (spec S123).
 */
class AuditExportSurfaceTest extends CoreTestCase
{
    // ---------------------------------------------------------- the export

    public function test_the_export_returns_the_trail_of_the_active_complex_as_csv(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, [
            'actor_user_id' => $admin->id,
            'action' => 'updated',
            'entity_type' => 'App\Models\Person',
            'entity_id' => '42',
            'correlation_id' => 'corr-1',
            'before_data' => ['full_name' => 'Ana'],
            'after_data' => ['full_name' => 'Ana Ruiz'],
            'occurred_at' => Carbon::parse('2026-01-10 09:00:00'),
        ]);

        $response = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export')
            ->assertOk();

        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('attachment;', (string) $response->headers->get('content-disposition'));

        $rows = $this->csvRows((string) $response->getContent());

        // The header and the row of the trail (the trail of the complex
        // itself is also part of the trail).
        $this->assertSame([
            'id',
            'occurred_at',
            'action',
            'entity_type',
            'entity_id',
            'correlation_id',
            'actor_id',
            'actor_name',
            'changes',
        ], $rows[0]);

        $person = $this->rowOf($rows, 'App\Models\Person');

        $this->assertNotNull($person);
        $this->assertSame('updated', $person[2]);
        $this->assertSame('42', $person[4]);
        $this->assertSame('corr-1', $person[5]);
        $this->assertSame((string) $admin->id, $person[6]);
        $this->assertSame($admin->name, $person[7]);

        // The snapshot column is a summary: it names the attributes that
        // changed, it does not publish their values.
        $this->assertSame(['full_name'], json_decode($person[8], true));
    }

    public function test_the_export_does_not_publish_the_values_of_the_snapshot(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, [
            'actor_user_id' => $admin->id,
            'action' => 'updated',
            'entity_type' => 'App\Models\Person',
            'entity_id' => '42',
            'before_data' => ['full_name' => 'VALOR-MARCADOR-ANTES'],
            'after_data' => [
                'full_name' => 'VALOR-MARCADOR-DESPUES',
                'document_number' => 'DOCUMENTO-MARCADOR',
            ],
        ]);

        $response = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export')
            ->assertOk();

        $content = (string) $response->getContent();

        // No value of the snapshot leaves the system in the file.
        $this->assertStringNotContainsString('VALOR-MARCADOR-ANTES', $content);
        $this->assertStringNotContainsString('VALOR-MARCADOR-DESPUES', $content);
        $this->assertStringNotContainsString('DOCUMENTO-MARCADOR', $content);

        $rows = $this->csvRows($content);
        $person = $this->rowOf($rows, 'App\Models\Person');

        $this->assertNotNull($person);

        // The summary names the attributes of the change.
        $this->assertSame(
            ['document_number', 'full_name'],
            json_decode($person[8], true)
        );
    }

    public function test_the_summary_of_the_export_depends_on_the_action(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        // A creation: the summary names every attribute of the record.
        $this->makeAuditLog($complex, [
            'action' => 'created',
            'entity_type' => 'App\Models\Person',
            'entity_id' => 'created-1',
            'before_data' => null,
            'after_data' => ['full_name' => 'Ana', 'phone' => '300'],
        ]);

        // An update: the summary names the attributes that changed, not
        // every attribute of the record.
        $this->makeAuditLog($complex, [
            'action' => 'updated',
            'entity_type' => 'App\Models\Person',
            'entity_id' => 'updated-1',
            'before_data' => ['full_name' => 'Ana', 'phone' => '300'],
            'after_data' => ['full_name' => 'Ana Ruiz'],
        ]);

        // A deletion: the summary names the attributes of the record that
        // was deleted.
        $this->makeAuditLog($complex, [
            'action' => 'deleted',
            'entity_type' => 'App\Models\Person',
            'entity_id' => 'deleted-1',
            'before_data' => ['full_name' => 'Ana', 'document_number' => '111'],
            'after_data' => null,
        ]);

        $response = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export')
            ->assertOk();

        $rows = $this->csvRows((string) $response->getContent());

        $created = $this->rowWithEntityId($rows, 'created-1');
        $updated = $this->rowWithEntityId($rows, 'updated-1');
        $deleted = $this->rowWithEntityId($rows, 'deleted-1');

        $this->assertNotNull($created);
        $this->assertNotNull($updated);
        $this->assertNotNull($deleted);

        $this->assertSame(['full_name', 'phone'], json_decode($created[8], true));
        $this->assertSame(['full_name'], json_decode($updated[8], true));
        $this->assertSame(['document_number', 'full_name'], json_decode($deleted[8], true));
    }

    public function test_the_summary_cell_of_the_export_is_neutralized_against_the_formulas(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, [
            'action' => 'updated',
            'entity_type' => 'App\Models\Person',
            'entity_id' => '42',
            'before_data' => ['=cmd|calc' => 'VALOR-MARCADOR'],
            'after_data' => ['=cmd|calc' => 'VALOR-MARCADOR'],
        ]);

        $response = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export')
            ->assertOk();

        $rows = $this->csvRows((string) $response->getContent());

        $person = $this->rowOf($rows, 'App\Models\Person');

        $this->assertNotNull($person);

        // The summary cell is neutralized like every other cell of the
        // file: a spreadsheet never reads it as a formula.
        $this->assertStringStartsNotWith(
            '=',
            $person[8],
            'The summary cell of the file cannot start with the sign of a formula.'
        );

        $this->assertStringNotContainsString('VALOR-MARCADOR', (string) $response->getContent());
    }

    public function test_the_read_surface_still_publishes_the_whole_diff(): void
    {
        // The summary is a decision of the downloadable file (S121): the
        // read surface keeps the whole diff (S123).
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, [
            'actor_user_id' => $admin->id,
            'action' => 'updated',
            'entity_type' => 'App\Models\Person',
            'entity_id' => '42',
            'before_data' => ['full_name' => 'Ana'],
            'after_data' => ['full_name' => 'Ana Ruiz'],
        ]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/core/audit-logs')
            ->assertOk();

        $row = null;

        foreach ($response->json('data') as $record) {
            if (($record['entity_id'] ?? null) === '42') {
                $row = $record;

                break;
            }
        }

        $this->assertIsArray($row);
        $this->assertSame(['full_name' => 'Ana'], $row['before_data']);
        $this->assertSame(['full_name' => 'Ana Ruiz'], $row['after_data']);
    }

    public function test_the_export_only_holds_the_trail_of_the_active_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Otro conjunto');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, ['entity_id' => '1']);
        $this->makeAuditLog($other, ['entity_id' => '2']);

        $response = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export')
            ->assertOk();

        $rows = $this->csvRows((string) $response->getContent());

        $this->assertSame(['1'], $this->csvEntityIdsOf($rows));
        $this->assertNotContains('2', $this->csvEntityIdsOf($rows));
    }

    public function test_the_export_without_the_permission_is_forbidden(): void
    {
        $complex = $this->makeComplex('Torres');

        [$resident] = $this->makeMember($complex, SystemRole::RESIDENT);

        $this->makeAuditLog($complex);

        $response = $this->actingAs($resident)
            ->get('/api/v1/core/audit-logs/export')
            ->assertForbidden();

        // Never an empty file: the door answers before the trail is read.
        $this->assertStringNotContainsString('occurred_at', (string) $response->getContent());
    }

    public function test_the_export_never_publishes_the_email_of_the_actor(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, ['actor_user_id' => $admin->id]);

        $response = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export')
            ->assertOk();

        $content = (string) $response->getContent();

        $this->assertStringContainsString($admin->name, $content);
        $this->assertStringNotContainsString($admin->email, $content);
    }

    public function test_the_export_applies_the_filters_of_the_listing(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$other] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, [
            'actor_user_id' => $admin->id,
            'action' => 'deleted',
            'entity_type' => 'App\Models\Person',
            'entity_id' => 'keep',
            'occurred_at' => Carbon::parse('2026-02-10 09:00:00'),
        ]);
        $this->makeAuditLog($complex, [
            'actor_user_id' => $other->id,
            'action' => 'created',
            'entity_type' => 'App\Models\Person',
            'entity_id' => 'drop',
            'occurred_at' => Carbon::parse('2026-03-10 09:00:00'),
        ]);

        $response = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export?action=deleted&actor_user_id='.$admin->id.'&from=2026-01-01&to=2026-02-28')
            ->assertOk();

        $rows = $this->csvRows((string) $response->getContent());

        $this->assertSame(['keep'], $this->csvEntityIdsOf($rows));
    }

    public function test_the_export_does_not_change_the_trail(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex);

        $before = AuditLog::query()->count();

        $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export')
            ->assertOk();

        $this->assertSame($before, AuditLog::query()->count());
    }

    // ------------------------------------------------------ the actor filter

    public function test_the_actor_filter_narrows_the_trail(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$other] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, ['actor_user_id' => $admin->id, 'entity_id' => 'mine']);
        $this->makeAuditLog($complex, ['actor_user_id' => $other->id, 'entity_id' => 'theirs']);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/core/audit-logs?actor_user_id='.$admin->id)
            ->assertOk();

        $this->assertSame(['mine'], $this->entityIdsOf($response->json('data'), 'App\Models\Person'));
    }

    public function test_the_actor_filter_of_an_actor_without_trail_returns_an_empty_list(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$stranger] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, ['actor_user_id' => $admin->id]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/core/audit-logs?actor_user_id='.$stranger->id)
            ->assertOk();

        $this->assertSame([], $response->json('data'));
    }

    public function test_the_actor_filter_of_an_actor_that_does_not_exist_returns_an_empty_list(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, ['actor_user_id' => $admin->id]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/core/audit-logs?actor_user_id=999999')
            ->assertOk();

        $this->assertSame([], $response->json('data'));
    }

    public function test_an_actor_filter_that_is_not_an_id_is_rejected(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)
            ->getJson('/api/v1/core/audit-logs?actor_user_id=someone')
            ->assertStatus(422);
    }

    public function test_the_actor_filter_does_not_reach_the_trail_of_another_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Otro conjunto');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$foreign] = $this->makeMember($other, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($other, ['actor_user_id' => $foreign->id, 'entity_id' => 'foreign']);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/core/audit-logs?actor_user_id='.$foreign->id)
            ->assertOk();

        $this->assertSame([], $response->json('data'));

        $export = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export?actor_user_id='.$foreign->id)
            ->assertOk();

        $rows = $this->csvRows((string) $export->getContent());

        // Only the header: the trail of the other complex is not exported.
        $this->assertCount(1, $rows);
        $this->assertSame([], $this->csvEntityIdsOf($rows));
    }

    // ---------------------------------------------------------- the limit

    public function test_the_export_is_bounded_to_ten_thousand_rows(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->fillTrailTo($complex, 10001);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/core/audit-logs/export')
            ->assertStatus(422);

        $message = (string) $response->json('message');

        $this->assertStringContainsString('10000', $message);
        $this->assertStringContainsString('filtros', $message);
    }

    public function test_the_export_of_exactly_ten_thousand_rows_is_answered(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->fillTrailTo($complex, 10000);

        $response = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export')
            ->assertOk();

        $rows = $this->csvRows((string) $response->getContent());

        // The header and the ten thousand rows.
        $this->assertCount(10001, $rows);
    }

    public function test_the_export_neutralizes_the_formulas_of_the_trail(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        // The name of an actor is a raw cell of the file: opened in a
        // spreadsheet, a cell that starts with the sign of a formula would
        // be executed.
        $admin->update(['name' => "=cmd|'/c calc'!A1"]);

        $this->makeAuditLog($complex, [
            'action' => 'updated',
            'entity_type' => 'App\\Models\\Person',
            'actor_user_id' => $admin->id,
        ]);

        $response = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export')
            ->assertOk();

        $rows = $this->csvRows((string) $response->getContent());

        $this->assertGreaterThan(1, count($rows));

        foreach (array_slice($rows, 1) as $row) {
            foreach ($row as $cell) {
                $this->assertStringStartsNotWith(
                    '=',
                    $cell,
                    'A cell of the file cannot start with the sign of a formula.'
                );
            }
        }

        $content = (string) $response->getContent();

        $this->assertStringContainsString("'=cmd|'/c calc'!A1", $content);
    }

    public function test_the_export_carries_the_id_of_the_trail_record(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $record = $this->makeAuditLog($complex, ['action' => 'created']);

        $response = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export')
            ->assertOk();

        $rows = $this->csvRows((string) $response->getContent());

        $this->assertSame('id', $rows[0][0] ?? null);

        $ids = array_map(static fn (array $row): string => (string) ($row[0] ?? ''), array_slice($rows, 1));

        $this->assertContains((string) $record->id, $ids);
    }

    public function test_the_export_checks_the_limit_with_the_same_statement_that_reads_the_rows(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->fillTrailTo($complex, 3);

        $queries = [];

        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'audit_logs')) {
                $queries[] = $query->sql;
            }
        });

        $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export')
            ->assertOk();

        // One statement, not a count and a later read: a record written
        // between two statements would make the file silently truncated,
        // and the export never truncates in silence.
        $this->assertCount(
            1,
            $queries,
            'The export has to read the trail and check the limit with the same statement.'
        );

        $this->assertStringNotContainsString('count(*)', $queries[0]);
    }

    // ------------------------------------------------------- read only

    public function test_the_export_is_a_read_surface(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $log = $this->makeAuditLog($complex);

        $this->actingAs($admin)
            ->postJson('/api/v1/core/audit-logs/export')
            ->assertStatus(405);

        $this->assertDatabaseHas('audit_logs', ['id' => $log->id]);
    }

    // ------------------------------------------------------------ helpers

    /**
     * The rows of a CSV document.
     *
     * @return list<list<string>>
     */
    protected function csvRows(string $content): array
    {
        $rows = [];
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        while (($row = fgetcsv($handle)) !== false) {
            if ($row === [null]) {
                continue;
            }

            $rows[] = array_map(static fn ($value): string => (string) $value, $row);
        }

        fclose($handle);

        return $rows;
    }

    /**
     * The row of one entity type of a CSV document.
     *
     * @param  list<list<string>>  $rows
     * @return list<string>|null
     */
    protected function rowOf(array $rows, string $entityType): ?array
    {
        $header = $rows[0] ?? [];
        $typeIndex = array_search('entity_type', $header, true);

        if ($typeIndex === false) {
            return null;
        }

        foreach (array_slice($rows, 1) as $row) {
            if (($row[$typeIndex] ?? null) === $entityType) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The row of one entity id of a CSV document.
     *
     * @param  list<list<string>>  $rows
     * @return list<string>|null
     */
    protected function rowWithEntityId(array $rows, string $entityId): ?array
    {
        $header = $rows[0] ?? [];
        $idIndex = array_search('entity_id', $header, true);

        if ($idIndex === false) {
            return null;
        }

        foreach (array_slice($rows, 1) as $row) {
            if (($row[$idIndex] ?? null) === $entityId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * The entity ids of the rows of one entity type of a listing.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<string>
     */
    protected function entityIdsOf(array $rows, string $entityType): array
    {
        return array_values(array_map(
            static fn (array $row): string => (string) $row['entity_id'],
            array_filter($rows, static fn (array $row): bool => $row['entity_type'] === $entityType)
        ));
    }

    /**
     * The entity ids of the rows of one entity type of a CSV document.
     *
     * @param  list<list<string>>  $rows
     * @return list<string>
     */
    protected function csvEntityIdsOf(array $rows): array
    {
        $header = $rows[0] ?? [];
        $typeIndex = array_search('entity_type', $header, true);
        $idIndex = array_search('entity_id', $header, true);

        if ($typeIndex === false || $idIndex === false) {
            return [];
        }

        $ids = [];

        foreach (array_slice($rows, 1) as $row) {
            if (($row[$typeIndex] ?? null) !== 'App\Models\Person') {
                continue;
            }

            $ids[] = $row[$idIndex];
        }

        return $ids;
    }

    /**
     * A record of the trail, written directly.
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function makeAuditLog(ResidentialComplex $complex, array $attributes = []): AuditLog
    {
        return AuditLog::create(array_merge([
            'residential_complex_id' => $complex->id,
            'actor_user_id' => null,
            'action' => 'created',
            'entity_type' => 'App\Models\Person',
            'entity_id' => '1',
            'before_data' => null,
            'after_data' => ['full_name' => 'Ana'],
            'occurred_at' => Carbon::parse('2026-01-01 10:00:00'),
            'correlation_id' => null,
        ], $attributes));
    }

    /**
     * Fills the trail of the complex until it holds a number of records.
     *
     * The trail already holds the records of the setup (the complex and the
     * membership are audited), so the missing ones are written here.
     */
    protected function fillTrailTo(ResidentialComplex $complex, int $total): void
    {
        $existing = AuditLog::query()
            ->where('residential_complex_id', $complex->id)
            ->count();

        $missing = $total - $existing;

        if ($missing <= 0) {
            return;
        }

        $now = Carbon::parse('2026-01-01 10:00:00');
        $rows = [];

        for ($index = 0; $index < $missing; $index++) {
            $rows[] = [
                'residential_complex_id' => $complex->id,
                'actor_user_id' => null,
                'action' => 'created',
                'entity_type' => 'App\Models\Person',
                'entity_id' => (string) $index,
                'before_data' => null,
                'after_data' => null,
                'occurred_at' => $now,
                'correlation_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        // The rows are written in chunks: a single statement with ten
        // thousand rows would exceed the bound of parameters of the driver.
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('audit_logs')->insert($chunk);
        }
    }
}
