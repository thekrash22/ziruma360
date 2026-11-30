<?php

namespace Tests\Feature\Core;

use App\Enums\ComplexModule;
use App\Enums\SystemRole;
use App\Models\AuditLog;
use App\Models\ResidentialComplex;
use App\Models\ResidentialComplexModule;
use App\Services\AuditTrail;

/**
 * The change of state of a module of the complex is audited (spec S117).
 *
 * The module of a complex is an audited domain: enabling or disabling it,
 * and changing its settings, leave a trail with the actor, the instant, the
 * complex and the previous and the new value. The seeding of the default
 * modules is the initialization of the complex and leaves no trail, and no
 * write path can dodge the trail (the complex disables a module with a mass
 * update over the relation, which skips the model events).
 *
 * The assertions are on the public interface: the status code of the route,
 * the state of the module and the content of the trail.
 */
class AuditModuleStateTest extends CoreTestCase
{
    // ==================== The change of state is audited ====================

    public function test_the_change_of_state_of_a_module_leaves_a_trail(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $module = $complex->modules()->byModule(ComplexModule::PARKING_MANAGEMENT->value)->first();

        $this->assertNotNull($module);
        $this->assertFalse($module->enabled);

        $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1])
            ->assertRedirect();

        $this->assertTrue($module->fresh()->enabled);

        $trail = $this->trailOf($module);

        $this->assertNotNull($trail, 'El cambio de estado del modulo no dejo traza.');
        $this->assertSame('updated', $trail->action);
        $this->assertSame($admin->id, $trail->actor_user_id);
        $this->assertSame($complex->id, $trail->residential_complex_id);
        $this->assertNotEquals(true, $trail->before_data['enabled'] ?? null);
        $this->assertTrue($trail->after_data['enabled'] ?? null);
    }

    public function test_the_settings_of_a_module_leave_a_trail(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $module = $complex->modules()->byModule(ComplexModule::ACCESS_CONTROL->value)->first();

        $this->assertNotNull($module);

        $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/access_control", ['enabled' => 1])
            ->assertRedirect();

        $module->setSetting('require_photo', true);

        $trails = AuditLog::query()
            ->where('entity_type', ResidentialComplexModule::class)
            ->where('entity_id', $module->id)
            ->orderBy('id')
            ->get();

        $this->assertCount(2, $trails, 'El cambio de ajustes del modulo no dejo traza.');
        $this->assertSame('updated', $trails->last()->action);
        $this->assertArrayHasKey('settings', $trails->last()->after_data);
    }

    // ==================== The seeding leaves no trail ====================

    public function test_the_seeding_of_the_modules_leaves_no_trail(): void
    {
        $complex = $this->makeComplex('Torres');

        $this->assertSame(0, AuditLog::query()
            ->where('entity_type', ResidentialComplexModule::class)
            ->count(), 'La siembra de los modulos escribio traza.');

        // The creation of the complex keeps its own trail: the initialization
        // of the complex is an audited write, the seeding of its modules is
        // not a change of state.
        $this->assertGreaterThan(0, AuditLog::query()
            ->where('entity_type', ResidentialComplex::class)
            ->where('entity_id', $complex->id)
            ->count(), 'La creacion del conjunto no dejo traza.');
    }

    // ==================== No write path dodges the trail ====================

    public function test_disabling_a_module_from_the_complex_leaves_a_trail(): void
    {
        $complex = $this->makeComplex('Torres');

        $complex->enableModule(ComplexModule::PARKING_MANAGEMENT);
        $module = $complex->modules()->byModule(ComplexModule::PARKING_MANAGEMENT->value)->first();

        $this->assertNotNull($module);
        $this->assertTrue($module->enabled);

        $complex->disableModule(ComplexModule::PARKING_MANAGEMENT);

        $this->assertFalse($module->fresh()->enabled);

        $trail = $this->trailOf($module);

        $this->assertNotNull($trail, 'El conjunto deshabilito el modulo sin dejar traza.');
        $this->assertSame('updated', $trail->action);
        $this->assertSame($complex->id, $trail->residential_complex_id);
        $this->assertTrue($trail->before_data['enabled'] ?? null);
        $this->assertNotEquals(true, $trail->after_data['enabled'] ?? null);
    }

    public function test_enabling_a_module_from_the_complex_leaves_a_trail(): void
    {
        $complex = $this->makeComplex('Torres');

        $complex->enableModule(ComplexModule::SHORT_TERM_RENTAL);

        $module = $complex->modules()->byModule(ComplexModule::SHORT_TERM_RENTAL->value)->first();

        $this->assertNotNull($module);

        $trail = $this->trailOf($module);

        $this->assertNotNull($trail, 'El conjunto habilito el modulo sin dejar traza.');
        $this->assertSame('updated', $trail->action);
        $this->assertTrue($trail->after_data['enabled'] ?? null);
    }

    // ==================== The module has its own label ====================

    public function test_the_module_has_its_own_label_in_the_trail(): void
    {
        $this->assertSame('Modulo del conjunto', AuditTrail::entityLabel(ResidentialComplexModule::class));
    }

    /**
     * The last trail of a module.
     */
    private function trailOf(ResidentialComplexModule $module): ?AuditLog
    {
        return AuditLog::query()
            ->where('entity_type', ResidentialComplexModule::class)
            ->where('entity_id', $module->id)
            ->orderByDesc('id')
            ->first();
    }
}
