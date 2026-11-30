<?php

namespace Tests\Feature\Web;

use App\Enums\SystemRole;
use App\Models\AuditLog;
use App\Models\ResidentialComplex;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Core\CoreTestCase;

/**
 * Export of the audit trail and filter by actor in the screen (spec S109).
 *
 * The screen is `/auditoria`: it offers the actors of the trail of the
 * active complex as a filter and downloads the filtered trail as a CSV file
 * from `/auditoria/export`.
 *
 * The assertions are on the public interface: the status code, the Inertia
 * props and the body of the file.
 */
class AuditExportPageTest extends CoreTestCase
{
    // ------------------------------------------------------ the actor filter

    public function test_the_screen_offers_the_actors_of_the_trail_of_the_active_complex(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$other] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, ['actor_user_id' => $admin->id]);
        $this->makeAuditLog($complex, ['actor_user_id' => $other->id]);

        $response = $this->actingAs($admin)->get('/auditoria');

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Auditoria/Index')
            ->where('actors', function (Collection $actors) use ($admin, $other): bool {
                $values = $actors->pluck('value')->all();

                return in_array((string) $admin->id, $values, true)
                    && in_array((string) $other->id, $values, true);
            })
        );
    }

    public function test_the_screen_does_not_offer_the_actors_of_another_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Otro conjunto');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$foreign] = $this->makeMember($other, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, ['actor_user_id' => $admin->id]);
        $this->makeAuditLog($other, ['actor_user_id' => $foreign->id]);

        $response = $this->actingAs($admin)->get('/auditoria');

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('actors', function (Collection $actors) use ($foreign): bool {
                return ! in_array((string) $foreign->id, $actors->pluck('value')->all(), true);
            })
        );
    }

    public function test_the_screen_publishes_the_actor_filter(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, ['actor_user_id' => $admin->id]);

        $response = $this->actingAs($admin)->get('/auditoria?actor_user_id='.$admin->id);

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filters.actor_user_id', $admin->id)
            ->where('logs.data', function (Collection $rows) use ($admin): bool {
                foreach ($rows as $row) {
                    if ($row['entity_type'] === 'App\Models\Person') {
                        return $row['actor']['id'] === $admin->id;
                    }
                }

                return false;
            })
        );
    }

    public function test_the_screen_with_an_actor_without_trail_answers_an_empty_list(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$stranger] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, ['actor_user_id' => $admin->id]);

        $response = $this->actingAs($admin)->get('/auditoria?actor_user_id='.$stranger->id);

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('logs.data', function (Collection $rows): bool {
                foreach ($rows as $row) {
                    if ($row['entity_type'] === 'App\Models\Person') {
                        return false;
                    }
                }

                return true;
            })
        );
    }

    // ---------------------------------------------------------- the export

    public function test_the_export_of_the_screen_downloads_the_trail_as_csv(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, [
            'actor_user_id' => $admin->id,
            'entity_type' => 'App\Models\Person',
            'entity_id' => '42',
        ]);

        $response = $this->actingAs($admin)->get('/auditoria/export');

        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('attachment;', (string) $response->headers->get('content-disposition'));

        $rows = $this->csvRows((string) $response->getContent());

        $this->assertSame([
            'id',
            'occurred_at',
            'action',
            'entity_type',
            'entity_id',
            'correlation_id',
            'actor_id',
            'actor_name',
            'before_data',
            'after_data',
        ], $rows[0]);

        $this->assertContains('42', $this->entityIdsOf($rows));
    }

    public function test_the_export_of_the_screen_applies_the_filters_of_the_screen(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$other] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, [
            'actor_user_id' => $admin->id,
            'action' => 'deleted',
            'entity_id' => 'keep',
        ]);
        $this->makeAuditLog($complex, [
            'actor_user_id' => $other->id,
            'action' => 'created',
            'entity_id' => 'drop',
        ]);

        $response = $this->actingAs($admin)
            ->get('/auditoria/export?action=deleted&actor_user_id='.$admin->id)
            ->assertOk();

        $rows = $this->csvRows((string) $response->getContent());

        $this->assertSame(['keep'], $this->entityIdsOf($rows));
    }

    public function test_the_export_of_the_screen_does_not_hold_the_trail_of_another_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Otro conjunto');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->makeAuditLog($complex, ['entity_id' => 'mine']);
        $this->makeAuditLog($other, ['entity_id' => 'foreign']);

        $response = $this->actingAs($admin)->get('/auditoria/export')->assertOk();

        $rows = $this->csvRows((string) $response->getContent());

        $this->assertSame(['mine'], $this->entityIdsOf($rows));
    }

    public function test_the_export_of_the_screen_without_the_permission_is_forbidden(): void
    {
        $complex = $this->makeComplex('Torres');

        [$resident] = $this->makeMember($complex, SystemRole::RESIDENT);

        $this->makeAuditLog($complex);

        $response = $this->actingAs($resident)->get('/auditoria/export')->assertForbidden();

        $this->assertStringNotContainsString('occurred_at', (string) $response->getContent());
    }

    public function test_the_export_of_the_screen_is_bounded_to_ten_thousand_rows(): void
    {
        $complex = $this->makeComplex('Torres');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->fillTrailTo($complex, 10001);

        $response = $this->actingAs($admin)->get('/auditoria/export');

        $response->assertStatus(422);

        $this->assertStringContainsString('10000', (string) $response->getContent());
    }

    // ---------------------------------------------------- the screen itself

    public function test_the_screen_offers_the_export_button_and_the_actor_column(): void
    {
        // The screen is a Vue component and the project has no runner of
        // JavaScript tests: the wiring of the export and of the actor is
        // pinned here.
        $screen = file_get_contents(resource_path('js/Pages/Auditoria/Index.vue'));

        $this->assertIsString($screen);
        $this->assertStringContainsString("route('auditoria.export')", $screen);
        $this->assertStringContainsString('actor_user_id', $screen);
        $this->assertStringContainsString('props.actors', $screen);
    }

    public function test_the_export_link_carries_the_filters_that_are_applied(): void
    {
        // The file has to hold what the screen shows: the link is built
        // with the filters of the page (the ones already applied), not with
        // the pending ones of the form. An input that was edited but not
        // applied cannot make the file disagree with the table.
        $screen = file_get_contents(resource_path('js/Pages/Auditoria/Index.vue'));

        $this->assertIsString($screen);

        $export = $this->exportUrlOf($screen);

        $this->assertStringContainsString('props.filters', $export);
        $this->assertStringNotContainsString('action.value', $export);
        $this->assertStringNotContainsString('actorUserId.value', $export);
    }

    /**
     * The body of the computed that builds the export link.
     */
    private function exportUrlOf(string $screen): string
    {
        $start = strpos($screen, 'const exportUrl = computed(');

        $this->assertNotFalse($start, 'The screen has to build the export link.');

        $end = strpos($screen, '});', $start);

        $this->assertNotFalse($end);

        return substr($screen, (int) $start, (int) $end - (int) $start);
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
     * The entity ids of the rows of one entity type.
     *
     * @param  list<list<string>>  $rows
     * @return list<string>
     */
    protected function entityIdsOf(array $rows): array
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
