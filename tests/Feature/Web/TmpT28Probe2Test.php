<?php

namespace Tests\Feature\Web;

use App\Enums\ComplexModule;
use App\Enums\SystemRole;
use App\Models\ResidentialComplexModule;
use Tests\Feature\Core\CoreTestCase;

class TmpT28Probe2Test extends CoreTestCase
{
    public function test_tmp2_bool_false_in_isolation(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $complex->enableModule(ComplexModule::PARKING_MANAGEMENT);

        $response = $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => false]);

        $row = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first();

        fwrite(STDERR, "\n[x1 bool false] status={$response->getStatusCode()} enabled=" . var_export($row?->enabled, true)
            . " errors=" . json_encode(session('errors') ?? []) . "\n");
        $this->assertTrue(true);
    }

    public function test_tmp2_json_request_with_boolean_false(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $complex->enableModule(ComplexModule::PARKING_MANAGEMENT);

        $response = $this->actingAs($admin)
            ->postJson("/complexes/{$complex->uuid}/modules/parking", ['enabled' => false]);

        $row = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first();

        fwrite(STDERR, "\n[x2 json bool false] status={$response->getStatusCode()} enabled=" . var_export($row?->enabled, true)
            . " body=" . substr($response->getContent(), 0, 200) . "\n");
        $this->assertTrue(true);
    }

    public function test_tmp2_json_request_with_malformed_state(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $complex->enableModule(ComplexModule::PARKING_MANAGEMENT);

        $response = $this->actingAs($admin)
            ->postJson("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 'tru']);

        $row = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first();

        fwrite(STDERR, "\n[x3 json malformed] status={$response->getStatusCode()} enabled=" . var_export($row?->enabled, true) . "\n");
        $this->assertTrue(true);
    }

    public function test_tmp2_missing_row_with_malformed_state_creates_nothing(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'reservations')->delete();

        $response = $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/reservations", ['enabled' => 'maybe']);

        $row = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'reservations')->first();

        fwrite(STDERR, "\n[x4 missing row + malformed] status={$response->getStatusCode()} row=" . var_export($row, true) . "\n");
        $this->assertNull($row);
    }

    public function test_tmp2_missing_row_with_bool_false_creates_nothing(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'reservations')->delete();

        $response = $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/reservations", ['enabled' => false]);

        $row = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'reservations')->first();

        fwrite(STDERR, "\n[x5 missing row + bool false] status={$response->getStatusCode()} row=" . var_export($row?->enabled, true) . "\n");
        $this->assertNull($row);
    }

    public function test_tmp2_platform_admin_prop_can_manage(): void
    {
        $mine = $this->makeComplex('Mine');
        $target = $this->makeComplex('Target');
        [$platform] = $this->makeMember($mine, SystemRole::PLATFORM_ADMIN);

        $props = $this->actingAs($platform)->get("/complexes/{$target->uuid}")->viewData('page')['props'];
        fwrite(STDERR, "\n[x6 platform admin] canManageModules=" . var_export($props['canManageModules'], true) . "\n");
        $this->assertTrue(true);
    }

    public function test_tmp2_toggle_of_a_suspended_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $complex->update(['status' => 'suspended']);

        $response = $this->actingAs($admin)->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1]);
        $row = ResidentialComplexModule::query()->where('residential_complex_id', $complex->id)->where('module_key', 'parking')->first();

        fwrite(STDERR, "\n[x7 suspended complex] status={$response->getStatusCode()} enabled=" . var_export($row?->enabled, true) . "\n");
        $this->assertTrue(true);
    }
}
