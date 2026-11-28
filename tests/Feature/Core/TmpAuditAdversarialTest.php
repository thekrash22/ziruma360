<?php

namespace Tests\Feature\Core;

use App\Enums\SystemRole;
use App\Models\AuditLog;
use App\Models\Person;
use App\Models\ResidentialComplex;
use App\Models\User;
use App\Services\AuditTrail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Temporary adversarial probe for T27 / S109. Deleted at the end of the review.
 */
class TmpAuditAdversarialTest extends CoreTestCase
{
    protected function log(ResidentialComplex $complex, array $attributes = []): AuditLog
    {
        return AuditLog::create(array_merge([
            'residential_complex_id' => $complex->id,
            'actor_user_id' => null,
            'action' => 'created',
            'entity_type' => 'App\Models\Person',
            'entity_id' => '1',
            'before_data' => null,
            'after_data' => null,
            'occurred_at' => Carbon::parse('2026-01-01 10:00:00'),
            'correlation_id' => null,
        ], $attributes));
    }

    protected function csvRows(string $content): array
    {
        $handle = fopen('php://memory', 'r+');
        fwrite($handle, $content);
        rewind($handle);

        $rows = [];
        while (($row = fgetcsv($handle)) !== false) {
            $rows[] = $row;
        }
        fclose($handle);

        return $rows;
    }

    protected function idsOfApi(array $body): array
    {
        return array_map(fn ($row) => (string) $row['entity_id'], $body['data']);
    }

    protected function idsOfCsv(array $rows, string $entityType = 'App\Models\Person'): array
    {
        $ids = [];
        foreach (array_slice($rows, 1) as $row) {
            if (($row[2] ?? null) === $entityType) {
                $ids[] = (string) $row[3];
            }
        }

        return $ids;
    }

    // ------------------------------------------------- (a) filtro por actor

    public function test_a1_filtering_by_an_actor_of_another_complex_returns_nothing(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Otro');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$foreign] = $this->makeMember($other, SystemRole::COMPLEX_ADMIN);

        $this->log($complex, ['actor_user_id' => $admin->id, 'entity_id' => 'mine']);
        $this->log($other, ['actor_user_id' => $foreign->id, 'entity_id' => 'theirs']);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/core/audit-logs?actor_user_id='.$foreign->id)
            ->assertOk();

        $body = $response->json();

        $this->assertSame([], $this->idsOfApi($body), 'El filtro por actor devolvio filas.');
        $this->assertSame(0, $body['total']);

        $export = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export?actor_user_id='.$foreign->id)
            ->assertOk();

        $rows = $this->csvRows((string) $export->getContent());

        $this->assertCount(1, $rows, 'El CSV del actor extranjero no deberia tener filas.');
        $this->assertSame([], $this->idsOfCsv($rows));
        $this->assertStringNotContainsString('theirs', (string) $export->getContent());
    }

    public function test_a2_the_export_filtered_by_a_foreign_actor_holds_no_row_of_the_other_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Otro');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$foreign] = $this->makeMember($other, SystemRole::COMPLEX_ADMIN);

        $this->log($complex, ['actor_user_id' => $foreign->id, 'entity_id' => 'in-active']);
        $this->log($other, ['actor_user_id' => $foreign->id, 'entity_id' => 'in-other']);

        $export = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export?actor_user_id='.$foreign->id)
            ->assertOk();

        $content = (string) $export->getContent();
        $rows = $this->csvRows($content);

        $this->assertSame(['in-active'], $this->idsOfCsv($rows));
        $this->assertStringNotContainsString('in-other', $content);
    }

    public function test_a3_filtering_by_an_actor_that_never_wrote_anything_is_empty_not_an_error(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->log($complex, ['actor_user_id' => $admin->id, 'entity_id' => 'mine']);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/core/audit-logs?actor_user_id=999999')
            ->assertOk();

        $this->assertSame(0, $response->json('total'));

        $export = $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export?actor_user_id=999999')
            ->assertOk();

        $this->assertCount(1, $this->csvRows((string) $export->getContent()));
    }

    public function test_a4_a_nonexistent_actor_id_is_empty_not_403_not_500(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)
            ->getJson('/api/v1/core/audit-logs?actor_user_id=424242')
            ->assertOk()
            ->assertJsonPath('total', 0);

        $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export?actor_user_id=424242')
            ->assertOk();
    }

    // ----------------------------------------------------- (d) validacion

    public function test_d1_a_non_numeric_actor_is_a_bad_request(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)
            ->getJson('/api/v1/core/audit-logs?actor_user_id=abc')
            ->assertStatus(422);

        $this->actingAs($admin)
            ->get('/api/v1/core/audit-logs/export?actor_user_id=abc')
            ->assertStatus(422);
    }

    public function test_d2_out_of_range_actor_values_are_a_bad_request(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        foreach (['0', '-5', '1.5', '99999999999999999999', '1e3', '0x10', ' '] as $value) {
            $this->actingAs($admin)
                ->getJson('/api/v1/core/audit-logs?actor_user_id='.urlencode($value))
                ->assertStatus(422, 'El valor ['.$value.'] deberia ser 422.');
        }
    }

    public function test_d3_a_valid_actor_is_accepted_in_the_web_screen(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)->get('/auditoria?actor_user_id='.$admin->id)->assertOk();
    }

    // -------------------------------------------------- (e) mismos filtros

    public function test_e1_the_export_applies_exactly_the_filters_of_the_listing(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$other] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $rows = [
            ['action' => 'created', 'entity_type' => 'App\Models\Person', 'entity_id' => 'p1', 'actor_user_id' => $admin->id, 'occurred_at' => Carbon::parse('2026-01-05 10:00:00')],
            ['action' => 'updated', 'entity_type' => 'App\Models\Person', 'entity_id' => 'p2', 'actor_user_id' => $other->id, 'occurred_at' => Carbon::parse('2026-02-05 10:00:00')],
            ['action' => 'deleted', 'entity_type' => 'App\Models\PropertyUnit', 'entity_id' => 'u1', 'actor_user_id' => $admin->id, 'occurred_at' => Carbon::parse('2026-03-05 10:00:00')],
            ['action' => 'updated', 'entity_type' => 'App\Models\PropertyUnit', 'entity_id' => 'u2', 'actor_user_id' => $admin->id, 'occurred_at' => Carbon::parse('2026-04-05 10:00:00')],
        ];

        foreach ($rows as $row) {
            $this->log($complex, $row);
        }

        $filters = [
            '',
            '?action=updated',
            '?entity_type=Person',
            '?entity_type=App%5CModels%5CPropertyUnit',
            '?entity_id=u1',
            '?actor_user_id='.$admin->id,
            '?from=2026-02-01&to=2026-03-31',
            '?action=updated&actor_user_id='.$other->id,
            '?action=updated&entity_type=Person&entity_id=p2&actor_user_id='.$other->id.'&from=2026-01-01&to=2026-12-31',
        ];

        foreach ($filters as $filter) {
            $listing = $this->actingAs($admin)
                ->getJson('/api/v1/core/audit-logs'.$filter.'&per_page=100')
                ->assertOk()
                ->json();

            $export = $this->actingAs($admin)
                ->get('/api/v1/core/audit-logs/export'.$filter)
                ->assertOk();

            $csv = $this->csvRows((string) $export->getContent());

            $listingIds = array_map('strval', array_column($listing['data'], 'entity_id'));
            $csvIds = array_map('strval', array_slice(array_column(array_slice($csv, 1), 3), 0));

            sort($listingIds);
            sort($csvIds);

            $this->assertSame(
                $listingIds,
                $csvIds,
                'El CSV y el listado no coinciden con el filtro '.$filter
            );
        }
    }

    public function test_e2_the_web_export_applies_the_filters_too(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->log($complex, ['action' => 'created', 'entity_id' => 'p1', 'actor_user_id' => $admin->id]);
        $this->log($complex, ['action' => 'deleted', 'entity_id' => 'p2', 'actor_user_id' => $admin->id]);

        $export = $this->actingAs($admin)
            ->get('/auditoria/export?action=deleted')
            ->assertOk();

        $csv = $this->csvRows((string) $export->getContent());

        $this->assertSame(['p2'], $this->idsOfCsv($csv));
    }

    // ------------------------------------------------------ (f) aislamiento

    public function test_f1_the_csv_has_the_header_and_only_the_rows_of_the_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Otro');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->log($complex, ['entity_id' => 'p1']);
        $this->log($other, ['entity_id' => 'p2']);

        $export = $this->actingAs($admin)->get('/api/v1/core/audit-logs/export')->assertOk();

        $content = (string) $export->getContent();
        $rows = $this->csvRows($content);

        $this->assertSame('occurred_at', $rows[0][0]);
        $this->assertSame('after_data', $rows[0][8]);
        $this->assertStringNotContainsString('p2', $content);
    }

    // ------------------------------------------------------------ (g) puerta

    public function test_g1_the_export_without_permission_is_403_and_no_file(): void
    {
        $complex = $this->makeComplex('Torres');
        [$resident] = $this->makeMember($complex, SystemRole::RESIDENT);

        $this->log($complex);

        $response = $this->actingAs($resident)->get('/api/v1/core/audit-logs/export');

        $response->assertForbidden();
        $this->assertStringNotContainsString('occurred_at', (string) $response->getContent());
        $this->assertStringNotContainsString('text/csv', (string) $response->headers->get('content-type'));

        $web = $this->actingAs($resident)->get('/auditoria/export');

        $web->assertForbidden();
        $this->assertStringNotContainsString('occurred_at', (string) $web->getContent());
    }

    public function test_g2_the_export_without_an_active_complex_is_403(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/api/v1/core/audit-logs/export')->assertForbidden();
        $this->actingAs($user)->get('/auditoria/export')->assertForbidden();
    }

    public function test_g3_the_export_without_permission_but_with_a_valid_filter_is_403(): void
    {
        $complex = $this->makeComplex('Torres');
        [$resident] = $this->makeMember($complex, SystemRole::RESIDENT);

        $this->log($complex);

        $this->actingAs($resident)
            ->get('/api/v1/core/audit-logs/export?actor_user_id=1')
            ->assertForbidden();
    }

    // -------------------------------------------------------------- (h) tope

    public function test_h1_over_the_limit_is_422_not_a_truncated_file(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->fillTrailTo($complex, AuditTrail::EXPORT_LIMIT + 1);

        $response = $this->actingAs($admin)->get('/api/v1/core/audit-logs/export');

        $response->assertStatus(422);
        $this->assertStringNotContainsString('occurred_at', (string) $response->getContent());
        $this->assertStringNotContainsString('text/csv', (string) $response->headers->get('content-type'));
    }

    public function test_h2_exactly_the_limit_is_200_with_the_whole_file(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->fillTrailTo($complex, AuditTrail::EXPORT_LIMIT);

        $response = $this->actingAs($admin)->get('/api/v1/core/audit-logs/export');

        $response->assertOk();

        $content = (string) $response->getContent();
        $rows = $this->csvRows($content);

        $this->assertCount(AuditTrail::EXPORT_LIMIT + 1, $rows, 'El CSV deberia tener cabecera + 10000 filas.');
        $this->assertSame('occurred_at', $rows[0][0]);
        $this->assertCount(AuditTrail::EXPORT_LIMIT, array_slice($rows, 1));
    }

    // ------------------------------------------- (i) la correccion aplicada

    public function test_i1_the_limit_check_and_the_read_are_the_same_statement(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->log($complex);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->actingAs($admin)->get('/api/v1/core/audit-logs/export')->assertOk();

        $auditQueries = array_values(array_filter(
            $queries,
            fn (string $sql): bool => str_contains($sql, 'audit_logs') && str_starts_with(strtolower(ltrim($sql)), 'select')
        ));

        $this->assertCount(1, $auditQueries, 'El export deberia leer la trail en una sola sentencia. Queries: '.implode(' | ', $queries));

        $this->assertMatchesRegularExpression(
            '/limit\s+'.(AuditTrail::EXPORT_LIMIT + 1).'/i',
            $auditQueries[0],
            'La lectura deberia pedir una fila mas que el tope. Query: '.$auditQueries[0]
        );
    }

    public function test_i2_the_export_never_reads_the_trail_twice(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->log($complex);

        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->actingAs($admin)->get('/api/v1/core/audit-logs/export')->assertOk();

        $auditQueries = array_values(array_filter(
            $queries,
            fn (string $sql): bool => str_contains($sql, 'audit_logs')
        ));

        $this->assertCount(1, $auditQueries, 'Solo una sentencia sobre audit_logs. Queries: '.implode(' | ', $auditQueries));
    }

    public function test_i3_a_row_written_while_the_export_runs_is_not_truncated_in_silence(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->fillTrailTo($complex, AuditTrail::EXPORT_LIMIT - 1);

        $fired = false;
        DB::listen(function () use ($complex, &$fired): void {
            if ($fired) {
                return;
            }
            $fired = true;

            DB::table('audit_logs')->insert([
                'residential_complex_id' => $complex->id,
                'actor_user_id' => null,
                'action' => 'created',
                'entity_type' => 'App\\Models\\Person',
                'entity_id' => 'late',
                'occurred_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });

        $response = $this->actingAs($admin)->get('/api/v1/core/audit-logs/export');

        $response->assertStatus(422);
    }

    // ------------------------------------------------------------- (j) solo lectura

    public function test_j1_there_is_no_write_route_over_the_trail(): void
    {
        $writes = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_contains($uri, 'audit')) {
                continue;
            }

            foreach ($route->methods() as $method) {
                if (! in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
                    $writes[] = $method.' '.$uri;
                }
            }
        }

        $this->assertSame([], $writes, 'Hay rutas de escritura sobre la trail: '.implode(', ', $writes));
    }

    public function test_j2_the_export_does_not_change_the_trail(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->log($complex, ['entity_id' => 'p1']);

        $before = DB::table('audit_logs')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->actingAs($admin)->get('/api/v1/core/audit-logs/export')->assertOk();
        $this->actingAs($admin)->get('/auditoria/export')->assertOk();

        $after = DB::table('audit_logs')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all();

        $this->assertSame($before, $after, 'El export toco la trail.');
    }

    // ------------------------------------------------------------- (k) datos

    public function test_k1_the_csv_does_not_publish_the_email_of_the_actor(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->log($complex, ['actor_user_id' => $admin->id]);

        $content = (string) $this->actingAs($admin)->get('/api/v1/core/audit-logs/export')->getContent();

        $this->assertStringContainsString($admin->name, $content);
        $this->assertStringNotContainsString($admin->email, $content);
    }

    public function test_k2_the_csv_does_not_publish_the_password_of_an_audited_record(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        Person::factory()->forComplex($complex)->create([
            'full_name' => 'Ana Ruiz',
            'password' => 'secreto123',
        ]);

        $content = (string) $this->actingAs($admin)->get('/api/v1/core/audit-logs/export')->getContent();

        $this->assertStringNotContainsString('secreto123', $content);
    }

    public function test_k3_the_csv_is_not_executable_by_a_spreadsheet(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $malicious = '=cmd|\'/c calc\'!A1';

        $this->log($complex, [
            'actor_user_id' => $admin->id,
            'after_data' => ['full_name' => $malicious],
        ]);

        $content = (string) $this->actingAs($admin)->get('/api/v1/core/audit-logs/export')->getContent();

        $this->assertStringNotContainsString(
            $malicious,
            $content,
            'El CSV no neutraliza la inyeccion de formula.'
        );
    }

    // ------------------------------------------------------------- (l) mensaje

    public function test_l1_the_message_mentions_the_limit_and_comes_from_the_constant(): void
    {
        $this->assertStringContainsString(
            (string) AuditTrail::EXPORT_LIMIT,
            AuditTrail::EXPORT_LIMIT_MESSAGE,
            'El mensaje no menciona el tope.'
        );

        $source = file_get_contents(app_path('Services/AuditTrail.php'));

        $this->assertStringContainsString('self::EXPORT_LIMIT', $source);
        $this->assertStringNotContainsString("'El conjunto filtrado supera el tope de 10000", $source);
    }

    public function test_l2_the_422_carries_the_message_with_the_number(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->fillTrailTo($complex, AuditTrail::EXPORT_LIMIT + 1);

        $response = $this->actingAs($admin)->get('/api/v1/core/audit-logs/export');

        $response->assertStatus(422);
        $this->assertStringContainsString((string) AuditTrail::EXPORT_LIMIT, (string) $response->getContent());
    }

    // --------------------------------------------------------------- (c) web

    public function test_c1_the_screen_offers_only_the_actors_of_the_active_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Otro');

        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$foreign] = $this->makeMember($other, SystemRole::COMPLEX_ADMIN);

        $this->log($complex, ['actor_user_id' => $admin->id]);
        $this->log($other, ['actor_user_id' => $foreign->id]);
        $this->log($complex, ['actor_user_id' => null]);

        $response = $this->actingAs($admin)->get('/auditoria')->assertOk();

        $props = $response->viewData('page')['props'];
        $actors = $props['actors'] ?? null;

        $this->assertIsArray($actors);
        $values = array_column($actors, 'value');

        $this->assertContains((string) $admin->id, $values);
        $this->assertNotContains((string) $foreign->id, $values);
    }

    public function test_c2_the_screen_publishes_the_actor_filter_and_keeps_it(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $response = $this->actingAs($admin)->get('/auditoria?actor_user_id='.$admin->id)->assertOk();

        $props = $response->viewData('page')['props'];

        $this->assertSame($admin->id, $props['filters']['actor_user_id'] ?? null);
    }

    public function test_c3_the_export_button_carries_the_filters_of_the_screen(): void
    {
        $vue = file_get_contents(resource_path('js/Pages/Auditoria/Index.vue'));

        $this->assertStringContainsString('auditoria.export', $vue);
        $this->assertStringContainsString('params.actor_user_id = actorUserId.value', $vue);
        $this->assertStringContainsString('params.action = action.value', $vue);
        $this->assertStringContainsString('params.entity_type = entityType.value', $vue);
        $this->assertStringContainsString('params.entity_id = entityId.value', $vue);
        $this->assertStringContainsString('params.from = toRequestValue(from.value)', $vue);
        $this->assertStringContainsString('params.to = toRequestValue(to.value)', $vue);
        $this->assertStringContainsString('filter-actor', $vue);
    }

    // ------------------------------------------------------------- fill

    protected function fillTrailTo(ResidentialComplex $complex, int $total): void
    {
        $existing = DB::table('audit_logs')->where('residential_complex_id', $complex->id)->count();
        $missing = $total - $existing;

        if ($missing <= 0) {
            return;
        }

        $now = Carbon::parse('2026-01-01 10:00:00');
        $rows = [];

        for ($i = 0; $i < $missing; $i++) {
            $rows[] = [
                'residential_complex_id' => $complex->id,
                'actor_user_id' => null,
                'action' => 'created',
                'entity_type' => 'App\\Models\\Person',
                'entity_id' => 'fill-'.$i,
                'before_data' => null,
                'after_data' => null,
                'occurred_at' => $now,
                'correlation_id' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('audit_logs')->insert($chunk);
        }
    }
}
