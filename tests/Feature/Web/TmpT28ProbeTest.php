<?php

namespace Tests\Feature\Web;

use App\Enums\ComplexModule;
use App\Enums\SystemRole;
use App\Models\AuditLog;
use App\Models\ResidentialComplexModule;
use App\Models\User;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Core\CoreTestCase;

/**
 * TEMPORARY adversarial probes for the work unit T28 (spec S110).
 * They are deleted at the end of the review.
 */
class TmpT28ProbeTest extends CoreTestCase
{
    // ===================== (a) The gate =====================

    public function test_tmp_a_member_without_permission_gets_403_and_no_change(): void
    {
        $complex = $this->makeComplex('Torres');
        [$resident] = $this->makeMember($complex, SystemRole::RESIDENT);

        $response = $this->actingAs($resident)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1]);

        $status = $response->getStatusCode();
        $row = ResidentialComplexModule::query()
            ->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first();

        fwrite(STDERR, "\n[a1] status={$status} enabled=" . var_export($row?->enabled, true) . "\n");
        $this->assertSame(403, $status);
        $this->assertFalse((bool) $row?->enabled);
    }

    public function test_tmp_a_platform_admin_can_toggle_a_complex_it_does_not_belong_to(): void
    {
        $mine = $this->makeComplex('Mine');
        $target = $this->makeComplex('Target');
        [$platform] = $this->makeMember($mine, SystemRole::PLATFORM_ADMIN);

        $response = $this->actingAs($platform)
            ->post("/complexes/{$target->uuid}/modules/parking", ['enabled' => 1]);

        $status = $response->getStatusCode();
        $row = ResidentialComplexModule::query()
            ->where('residential_complex_id', $target->id)->where('module_key', 'parking')->first();

        fwrite(STDERR, "\n[a2 platform admin on foreign complex] status={$status} enabled=" . var_export($row?->enabled, true) . "\n");
        $this->assertNotSame(403, $status);
    }

    public function test_tmp_a_member_of_two_complexes_can_toggle_either(): void
    {
        $a = $this->makeComplex('A');
        $b = $this->makeComplex('B');
        $c = $this->makeComplex('C');

        [$admin] = $this->makeMember($a, SystemRole::COMPLEX_ADMIN);
        $this->makeMember($b, SystemRole::COMPLEX_ADMIN, $admin);

        $ra = $this->actingAs($admin)->post("/complexes/{$a->uuid}/modules/parking", ['enabled' => 1]);
        $rb = $this->actingAs($admin)->post("/complexes/{$b->uuid}/modules/reservations", ['enabled' => 1]);
        $rc = $this->actingAs($admin)->post("/complexes/{$c->uuid}/modules/parking", ['enabled' => 1]);

        $rowA = ResidentialComplexModule::query()->where('residential_complex_id', $a->id)->where('module_key', 'parking')->first();
        $rowB = ResidentialComplexModule::query()->where('residential_complex_id', $b->id)->where('module_key', 'reservations')->first();

        fwrite(STDERR, "\n[b1] A={$ra->getStatusCode()} B={$rb->getStatusCode()} C={$rc->getStatusCode()}"
            . " rowA=" . var_export($rowA?->enabled, true) . " rowB=" . var_export($rowB?->enabled, true) . "\n");
        $this->assertNotSame(404, $ra->getStatusCode());
        $this->assertNotSame(404, $rb->getStatusCode());
        $this->assertSame(404, $rc->getStatusCode());
    }

    public function test_tmp_a_actor_without_any_complex_gets_404(): void
    {
        $complex = $this->makeComplex('Torres');
        $stranger = User::factory()->create();

        $response = $this->actingAs($stranger)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1]);

        fwrite(STDERR, "\n[b2 stranger] status=" . $response->getStatusCode() . "\n");
        $this->assertSame(404, $response->getStatusCode());
    }

    public function test_tmp_a_suspended_member_gets_404_not_403(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin, $membership] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $membership->update(['status' => 'suspended']);

        $response = $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1]);

        fwrite(STDERR, "\n[b3 suspended member] status=" . $response->getStatusCode() . "\n");
        $this->assertNotSame(403, $response->getStatusCode());
    }

    // ===================== (c) The catalog =====================

    public function test_tmp_c_unknown_module_is_404_and_creates_nothing(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $r1 = $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/teleportation", ['enabled' => 1]);
        $r2 = $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/PARKING", ['enabled' => 1]);
        $r3 = $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/core", ['enabled' => 1]);

        $rows = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->count();

        fwrite(STDERR, "\n[c1] teleportation={$r1->getStatusCode()} PARKING={$r2->getStatusCode()} core={$r3->getStatusCode()} rows={$rows}\n");
        $this->assertSame(6, $rows);
    }

    public function test_tmp_c_core_module_is_422_and_stays_enabled(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $r = $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/core.structure", ['enabled' => 0]);
        $row = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'core.structure')->first();

        fwrite(STDERR, "\n[c2] status={$r->getStatusCode()} enabled=" . var_export($row?->enabled, true) . "\n");
        $this->assertSame(422, $r->getStatusCode());
        $this->assertTrue((bool) $row?->enabled);
    }

    public function test_tmp_c_core_module_cannot_be_disabled_by_the_toggle_route_in_any_spelling(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        foreach (['core.structure', 'core.people'] as $core) {
            $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/{$core}", ['enabled' => 0]);
        }

        $disabled = ResidentialComplexModule::query()
            ->where('residential_complex_id', $complex->id)
            ->whereIn('module_key', ['core.structure', 'core.people'])
            ->where('enabled', false)->count();

        fwrite(STDERR, "\n[c3] core rows disabled={$disabled}\n");
        $this->assertSame(0, $disabled);
    }

    // ===================== (d) The state =====================

    public function test_tmp_d_malformed_states_are_rejected_and_the_state_is_kept(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $complex->enableModule(ComplexModule::PARKING_MANAGEMENT);

        $cases = ['tru' => 'tru', 'maybe' => 'maybe', 'array' => [], 'two' => '2', 'empty' => ''];
        $out = [];

        foreach ($cases as $label => $value) {
            $response = $this->actingAs($admin)
                ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => $value]);
            $row = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first();
            $out[] = "{$label}:status={$response->getStatusCode()},errors=" . (session()->has('errors') ? 'yes' : 'no')
                . ",enabled=" . var_export($row?->enabled, true);
        }

        fwrite(STDERR, "\n[d1 malformed]\n  " . implode("\n  ", $out) . "\n");
        $this->assertTrue(true);
    }

    public function test_tmp_d_valid_states(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $complex->enableModule(ComplexModule::PARKING_MANAGEMENT);

        $out = [];

        $cases = [
            'int0' => 0,
            'int1' => 1,
            'str_true' => 'true',
            'str_false' => 'false',
            'str_on' => 'on',
            'str_off' => 'off',
            'bool_true' => true,
            'bool_false' => false,
        ];

        foreach ($cases as $label => $value) {
            $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => $value]);
            $row = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first();
            $out[] = "{$label} => enabled=" . var_export($row?->enabled, true);
        }

        fwrite(STDERR, "\n[d2 valid]\n  " . implode("\n  ", $out) . "\n");
        $this->assertTrue(true);
    }

    public function test_tmp_d_absent_state_alternates(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/parking");
        $first = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first()?->enabled;

        $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/parking");
        $second = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first()?->enabled;

        fwrite(STDERR, "\n[d3 toggle] first=" . var_export($first, true) . " second=" . var_export($second, true) . "\n");
        $this->assertTrue($first);
        $this->assertFalse($second);
    }

    // ===================== (e) The missing row =====================

    public function test_tmp_e_missing_row_is_created_with_the_requested_state(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'reservations')->delete();

        $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/reservations", ['enabled' => 1]);
        $on = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'reservations')->first();

        ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'reservations')->delete();
        $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/reservations", ['enabled' => 0]);
        $off = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'reservations')->first();

        fwrite(STDERR, "\n[e1] created_on=" . var_export($on?->enabled, true) . " settings=" . json_encode($on?->settings)
            . " created_off=" . var_export($off?->enabled, true) . " settings=" . json_encode($off?->settings) . "\n");
        $this->assertNotNull($on);
        $this->assertNotNull($off);
    }

    public function test_tmp_e_enabling_an_existing_row_keeps_the_null_settings_of_the_default_row(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $before = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first();
        $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1]);
        $after = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first();

        $viaModel = $complex->enableModule(ComplexModule::RESERVATIONS);

        fwrite(STDERR, "\n[e2] settings_before=" . json_encode($before?->settings)
            . " settings_after_route=" . json_encode($after?->settings)
            . " settings_via_model=" . json_encode($viaModel->settings) . "\n");
        $this->assertTrue(true);
    }

    // ===================== (f) The catalog in the prop =====================

    public function test_tmp_f_the_prop_has_the_whole_catalog_with_its_state(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        // A disabled module and a core module whose row says disabled.
        ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->update(['enabled' => false]);
        ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'core.people')->update(['enabled' => false]);

        $response = $this->actingAs($admin)->get("/complexes/{$complex->uuid}");
        $props = $response->viewData('page')['props'];

        $out = [];
        foreach ($props['modules'] as $module) {
            $out[] = "{$module['key']} enabled=" . var_export($module['enabled'], true) . " core=" . var_export($module['core'], true);
        }

        fwrite(STDERR, "\n[f1] count=" . count($props['modules']) . " keys=" . implode(',', array_column($props['modules'], 'key')) . "\n  " . implode("\n  ", $out) . "\n");
        $this->assertCount(6, $props['modules']);
    }

    public function test_tmp_f_the_prop_of_a_member_without_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        [$resident] = $this->makeMember($complex, SystemRole::RESIDENT);

        $props = $this->actingAs($resident)->get("/complexes/{$complex->uuid}")->viewData('page')['props'];
        fwrite(STDERR, "\n[f2] canManageModules=" . var_export($props['canManageModules'], true) . " modules=" . count($props['modules']) . "\n");
        $this->assertFalse($props['canManageModules']);
    }

    // ===================== (h) The audit =====================

    public function test_tmp_h_no_audit_rows_are_created(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $before = AuditLog::query()->count();

        $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1]);
        $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 0]);
        $this->actingAs($admin)->get("/complexes/{$complex->uuid}");

        $after = AuditLog::query()->count();
        $rows = AuditLog::query()->get()->map(fn ($log) => $log->auditable_type . ':' . $log->action)->all();

        fwrite(STDERR, "\n[h1] before={$before} after={$after} rows=" . json_encode(array_slice($rows, 0, 10)) . "\n");
        $this->assertSame($before, $after);
    }

    // ===================== (j) The route only toggles =====================

    public function test_tmp_j_the_route_does_not_write_anything_else(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $reservationsBefore = ResidentialComplexModule::query()
            ->where('residential_complex_id', $complex->id)->where('module_key', 'reservations')->first();

        $response = $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/parking", [
            'enabled' => 1,
            'settings' => ['hacked' => true],
            'module_key' => 'reservations',
            'residential_complex_id' => $complex->id + 999,
        ]);

        $parking = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first();
        $reservationsAfter = ResidentialComplexModule::query()
            ->where('residential_complex_id', $complex->id)->where('module_key', 'reservations')->first();
        $count = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->count();
        $other = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id + 999)->count();

        fwrite(STDERR, "\n[j1] status={$response->getStatusCode()} parking_settings=" . json_encode($parking?->settings)
            . " reservations_unchanged=" . var_export($reservationsBefore?->enabled === $reservationsAfter?->enabled, true)
            . " rows={$count} rows_in_other_complex={$other}\n");
        $this->assertSame(6, $count);
    }

    public function test_tmp_j_the_route_is_post_only(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $get = $this->actingAs($admin)->get("/complexes/{$complex->uuid}/modules/parking");
        $put = $this->actingAs($admin)->put("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 0]);

        fwrite(STDERR, "\n[j2] get={$get->getStatusCode()} put={$put->getStatusCode()}\n");
        $this->assertSame(405, $get->getStatusCode());
    }

    // ===================== (i) The pin of the Vue component =====================

    public function test_tmp_i_the_pin_of_the_vue_component_detects_broken_wiring(): void
    {
        $show = file_get_contents(resource_path('js/Pages/Complexes/Show.vue'));

        // The pin of the suite, applied to the real component.
        $pin = function (string $content): bool {
            return str_contains($content, 'modules')
                && str_contains($content, 'complexes.modules.toggle')
                && str_contains($content, 'props.canManageModules');
        };

        // Mutation 1: the button no longer calls the action (the wiring breaks,
        // the component no longer toggles anything).
        $broken = str_replace('@click="toggleModule(module)"', '@click="noop(module)"', (string) $show);

        // Mutation 2: the action posts to the wrong route.
        $broken2 = str_replace("route('complexes.modules.toggle', [props.complex.uuid, module.key])", "route('complexes.select', [props.complex.uuid])", (string) $show);

        // Mutation 3: the whole action is gone.
        $broken3 = str_replace('complexes.modules.toggle', 'complexes.select', (string) $show);

        fwrite(STDERR, "\n[i1] pin(real)=" . var_export($pin((string) $show), true)
            . " pin(no click)=" . var_export($pin($broken), true)
            . " pin(wrong route)=" . var_export($pin($broken2), true)
            . " pin(action removed)=" . var_export($pin($broken3), true) . "\n");
        $this->assertTrue($pin((string) $show));
    }

    public function test_tmp_i_the_sidebar_pin_detects_a_broken_menu(): void
    {
        $sidebar = (string) file_get_contents(resource_path('js/Components/Sidebar.vue'));

        $pin = function (string $content): bool {
            return ! str_contains($content, 'Próximamente')
                && ! str_contains($content, 'Áreas Comunes')
                && ! str_contains($content, 'Propietarios')
                && ! str_contains($content, 'Rentas Cortas')
                && ! str_contains($content, "route: ''")
                && str_contains($content, "route: 'complexes.index'")
                && str_contains($content, "route: 'buildings.index'")
                && str_contains($content, "route: 'units.index'")
                && str_contains($content, "route: 'people.index'")
                && str_contains($content, "route: 'auditoria.index'");
        };

        // Mutation: the entry of Conjuntos loses its route (the menu breaks).
        $broken = str_replace("route: 'complexes.index'", "route: ''", $sidebar);
        // Mutation: a new area that does not exist is announced again.
        $broken2 = str_replace("title: 'Menu'", "title: 'Próximamente'", $sidebar);

        fwrite(STDERR, "\n[i2] pin(real)=" . var_export($pin($sidebar), true)
            . " pin(route removed)=" . var_export($pin($broken), true)
            . " pin(new dead area)=" . var_export($pin($broken2), true) . "\n");
        $this->assertTrue($pin($sidebar));
    }
}
