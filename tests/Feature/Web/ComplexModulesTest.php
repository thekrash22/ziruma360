<?php

namespace Tests\Feature\Web;

use App\Enums\ComplexModule;
use App\Enums\SystemRole;
use App\Models\AuditLog;
use App\Models\ResidentialComplexModule;
use App\Models\User;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\Feature\Core\CoreTestCase;

/**
 * The modules of the complex in its detail screen (spec S110).
 *
 * The detail lists **every** module of the catalog with its state, and the
 * optional ones can be enabled and disabled from there. The write is gated
 * by the write gate of the complex (`complex.manage_settings`) and the
 * complex is resolved like in the other complex routes: the actor has to
 * belong to it or be a platform administrator.
 *
 * The assertions are on the public interface: the status code, the Inertia
 * props, the state of the module and the trail that the change of state
 * leaves.
 */
class ComplexModulesTest extends CoreTestCase
{
    // ==================== The detail lists every module ====================

    public function test_the_detail_lists_every_module_of_the_catalog_with_its_state(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $response = $this->actingAs($admin)->get("/complexes/{$complex->uuid}");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Complexes/Show')
            // The whole catalog, not only the enabled modules.
            ->has('modules', count(ComplexModule::cases()))
            ->where('modules.0.key', 'core.structure')
            ->where('modules.0.enabled', true)
            ->where('modules.0.core', true)
            ->where('modules.1.key', 'core.people')
            ->where('modules.1.enabled', true)
            ->where('modules.1.core', true)
            // An optional module is listed with its state: disabled.
            ->where('modules.2.key', 'short_term_rental')
            ->where('modules.2.enabled', false)
            ->where('modules.2.core', false)
            ->where('modules.5.key', 'access_control')
            ->where('modules.5.enabled', false)
        );
    }

    public function test_the_detail_lists_an_enabled_module_as_enabled(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $complex->enableModule(ComplexModule::ACCESS_CONTROL);

        $response = $this->actingAs($admin)->get("/complexes/{$complex->uuid}");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->where('modules.5.key', 'access_control')
            ->where('modules.5.enabled', true)
        );
    }

    public function test_a_core_module_is_always_listed_as_enabled(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        // Even without a row of its own, a core module is always enabled.
        ResidentialComplexModule::query()
            ->where('residential_complex_id', $complex->id)
            ->where('module_key', 'core.people')
            ->delete();

        $this->actingAs($admin)->get("/complexes/{$complex->uuid}")->assertInertia(
            fn (AssertableInertia $page) => $page
                ->where('modules.1.key', 'core.people')
                ->where('modules.1.enabled', true)
                ->where('modules.1.core', true)
        );
    }

    public function test_the_detail_publishes_whether_the_actor_can_manage_the_modules(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        [$resident] = $this->makeMember($complex, SystemRole::RESIDENT);

        $this->actingAs($admin)->get("/complexes/{$complex->uuid}")->assertInertia(
            fn (AssertableInertia $page) => $page->where('canManageModules', true)
        );

        $this->actingAs($resident)->get("/complexes/{$complex->uuid}")->assertInertia(
            fn (AssertableInertia $page) => $page->where('canManageModules', false)
        );
    }

    // ==================== Enable and disable ====================

    public function test_an_optional_module_can_be_enabled_from_the_detail(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $response = $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1]);

        $response->assertRedirect("/complexes/{$complex->uuid}");

        $this->assertDatabaseHas('residential_complex_modules', [
            'residential_complex_id' => $complex->id,
            'module_key' => 'parking',
            'enabled' => true,
        ]);

        // The state is visible in the detail after the action.
        $this->actingAs($admin)->get("/complexes/{$complex->uuid}")->assertInertia(
            fn (AssertableInertia $page) => $page
                ->where('modules.4.key', 'parking')
                ->where('modules.4.enabled', true)
        );
    }

    public function test_an_enabled_module_can_be_disabled_from_the_detail(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $complex->enableModule(ComplexModule::PARKING_MANAGEMENT);

        $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 0])
            ->assertRedirect("/complexes/{$complex->uuid}");

        $this->assertDatabaseHas('residential_complex_modules', [
            'residential_complex_id' => $complex->id,
            'module_key' => 'parking',
            'enabled' => false,
        ]);

        $this->actingAs($admin)->get("/complexes/{$complex->uuid}")->assertInertia(
            fn (AssertableInertia $page) => $page
                ->where('modules.4.key', 'parking')
                ->where('modules.4.enabled', false)
        );
    }

    public function test_a_malformed_state_is_rejected_and_the_module_keeps_its_state(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $complex->enableModule(ComplexModule::PARKING_MANAGEMENT);

        // A state that is not a boolean is not coerced to false: the module
        // would be disabled by a typo and the action would report success.
        $response = $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 'tru']);

        $response->assertSessionHasErrors('enabled');

        $this->assertDatabaseHas('residential_complex_modules', [
            'residential_complex_id' => $complex->id,
            'module_key' => 'parking',
            'enabled' => true,
        ]);
    }

    public function test_a_boolean_state_is_accepted_as_it_is(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $complex->enableModule(ComplexModule::PARKING_MANAGEMENT);

        // The boolean `false` of a JSON client is a state, not a missing
        // value: it has to disable the module.
        $this->actingAs($admin)
            ->postJson("/complexes/{$complex->uuid}/modules/parking", ['enabled' => false])
            ->assertRedirect("/complexes/{$complex->uuid}");

        $this->assertDatabaseHas('residential_complex_modules', [
            'residential_complex_id' => $complex->id,
            'module_key' => 'parking',
            'enabled' => false,
        ]);

        $this->actingAs($admin)
            ->postJson("/complexes/{$complex->uuid}/modules/parking", ['enabled' => true])
            ->assertRedirect("/complexes/{$complex->uuid}");

        $this->assertDatabaseHas('residential_complex_modules', [
            'residential_complex_id' => $complex->id,
            'module_key' => 'parking',
            'enabled' => true,
        ]);
    }

    public function test_an_enabled_module_keeps_its_configuration(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        // The observer seeds the optional modules without configuration: a
        // module that is enabled has to have its default configuration.
        $complex->enableModule(ComplexModule::PARKING_MANAGEMENT);

        $row = ResidentialComplexModule::query()
            ->where('residential_complex_id', $complex->id)
            ->where('module_key', 'parking')
            ->firstOrFail();

        $row->update(['enabled' => false, 'settings' => null]);

        $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1])
            ->assertRedirect("/complexes/{$complex->uuid}");

        $row->refresh();

        $this->assertTrue($row->enabled);
        $this->assertSame(
            ComplexModule::PARKING_MANAGEMENT->defaultSettings(),
            $row->settings,
            'An enabled module has to carry its default configuration.'
        );
    }

    public function test_a_core_module_cannot_be_disabled_from_the_model(): void
    {
        $complex = $this->makeComplex('Torres');

        // The invariant is kept in the model, not only in the route: the
        // stored state and the detail cannot diverge.
        $this->expectException(LogicException::class);

        $complex->disableModule(ComplexModule::CORE_STRUCTURE);
    }

    public function test_a_module_without_a_row_is_created_with_the_requested_state(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        // The complex does not have a row for this module.
        ResidentialComplexModule::query()
            ->where('residential_complex_id', $complex->id)
            ->where('module_key', 'reservations')
            ->delete();

        $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/reservations", ['enabled' => 1])
            ->assertRedirect("/complexes/{$complex->uuid}");

        $this->assertDatabaseHas('residential_complex_modules', [
            'residential_complex_id' => $complex->id,
            'module_key' => 'reservations',
            'enabled' => true,
        ]);

        // The row is created with the default settings of the module.
        $row = ResidentialComplexModule::query()
            ->where('residential_complex_id', $complex->id)
            ->where('module_key', 'reservations')
            ->first();

        $this->assertNotNull($row);
        $this->assertEquals(ComplexModule::RESERVATIONS->defaultSettings(), $row->settings);
    }

    public function test_the_action_alternates_the_state_when_the_requested_one_does_not_come(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->assertFalse($complex->hasModule(ComplexModule::PARKING_MANAGEMENT));

        $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/parking")
            ->assertRedirect("/complexes/{$complex->uuid}");

        $this->assertTrue($complex->fresh()->hasModule(ComplexModule::PARKING_MANAGEMENT));
    }

    // ==================== Gates ====================

    public function test_a_member_without_the_permission_cannot_toggle_a_module(): void
    {
        $complex = $this->makeComplex('Torres');
        [$resident] = $this->makeMember($complex, SystemRole::RESIDENT);

        $this->actingAs($resident)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1])
            ->assertForbidden();

        $this->assertDatabaseHas('residential_complex_modules', [
            'residential_complex_id' => $complex->id,
            'module_key' => 'parking',
            'enabled' => false,
        ]);
    }

    public function test_a_complex_of_another_actor_is_not_found(): void
    {
        $mine = $this->makeComplex('Conjunto Propio');
        $other = $this->makeComplex('Conjunto Ajeno');

        [$admin] = $this->makeMember($mine, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)
            ->post("/complexes/{$other->uuid}/modules/parking", ['enabled' => 1])
            ->assertNotFound();

        $this->assertDatabaseHas('residential_complex_modules', [
            'residential_complex_id' => $other->id,
            'module_key' => 'parking',
            'enabled' => false,
        ]);
    }

    public function test_an_actor_without_any_complex_is_not_found(): void
    {
        $complex = $this->makeComplex('Torres');
        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1])
            ->assertNotFound();
    }

    public function test_a_module_that_is_not_in_the_catalog_is_not_found(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/teleportation", ['enabled' => 1])
            ->assertNotFound();

        $this->assertDatabaseMissing('residential_complex_modules', [
            'residential_complex_id' => $complex->id,
            'module_key' => 'teleportation',
        ]);
    }

    public function test_a_core_module_cannot_be_disabled(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/core.structure", ['enabled' => 0])
            ->assertStatus(422);

        $this->assertDatabaseHas('residential_complex_modules', [
            'residential_complex_id' => $complex->id,
            'module_key' => 'core.structure',
            'enabled' => true,
        ]);
    }

    // ==================== The change is audited ====================

    public function test_the_change_of_state_of_a_module_is_audited(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);

        $module = $complex->modules()->byModule(ComplexModule::PARKING_MANAGEMENT->value)->first();

        $this->assertNotNull($module);
        $this->assertFalse($module->enabled);

        $this->actingAs($admin)
            ->post("/complexes/{$complex->uuid}/modules/parking", ['enabled' => 1])
            ->assertRedirect("/complexes/{$complex->uuid}");

        // The state changed...
        $this->assertTrue($module->fresh()->enabled);

        // ...and the change left a trail with the actor, the instant, the
        // complex and the previous and the new value (spec S117).
        $trail = AuditLog::query()
            ->where('entity_type', ResidentialComplexModule::class)
            ->where('entity_id', $module->id)
            ->where('action', 'updated')
            ->orderByDesc('id')
            ->first();

        $this->assertNotNull($trail, 'El cambio de estado del modulo no dejo traza.');
        $this->assertSame($admin->id, (int) $trail->actor_user_id);
        $this->assertSame($complex->id, (int) $trail->residential_complex_id);
        $this->assertNotNull($trail->occurred_at);
        $this->assertFalse($trail->before_data['enabled'] ?? null);
        $this->assertTrue($trail->after_data['enabled'] ?? null);
    }

    // ==================== The menu ====================

    public function test_the_sidebar_does_not_announce_areas_that_do_not_exist(): void
    {
        // The menu is a Vue component and the project has no runner of
        // JavaScript tests: the menu is pinned here, reading the component.
        $sidebar = file_get_contents(resource_path('js/Components/Sidebar.vue'));

        $this->assertIsString($sidebar);

        // The "coming soon" section is gone: no area that does not exist is
        // announced.
        $this->assertStringNotContainsString('Próximamente', $sidebar);
        $this->assertStringNotContainsString('Áreas Comunes', $sidebar);
        $this->assertStringNotContainsString('Propietarios', $sidebar);
        $this->assertStringNotContainsString('Rentas Cortas', $sidebar);

        // No entry without a route is left either.
        $this->assertStringNotContainsString("route: ''", $sidebar);

        // The areas that do exist are still in the menu.
        $this->assertStringContainsString("route: 'complexes.index'", $sidebar);
        $this->assertStringContainsString("route: 'buildings.index'", $sidebar);
        $this->assertStringContainsString("route: 'units.index'", $sidebar);
        $this->assertStringContainsString("route: 'people.index'", $sidebar);
        $this->assertStringContainsString("route: 'auditoria.index'", $sidebar);
    }

    public function test_the_detail_page_offers_the_action_that_toggles_a_module(): void
    {
        // The detail is a Vue component and the project has no runner of
        // JavaScript tests: the wiring of the action is pinned here. The pin
        // has to catch a broken wiring, not only the presence of a name: it
        // asserts the click, the state that travels and the conditions that
        // decide who sees the button.
        $show = file_get_contents(resource_path('js/Pages/Complexes/Show.vue'));

        $this->assertIsString($show);

        // The button calls the action of the module.
        $this->assertStringContainsString('@click="toggleModule(module)"', $show);

        // The action goes to the route of the module with the state that the
        // module has (habilitado -> 0, deshabilitado -> 1).
        $this->assertStringContainsString(
            "route('complexes.modules.toggle', [props.complex.uuid, module.key])",
            $show
        );
        $this->assertStringContainsString('{ enabled: module.enabled ? 0 : 1 }', $show);

        // The button solo existe para un modulo opcional y solo si el actor
        // puede gestionarlos.
        $this->assertStringContainsString('v-if="module.core"', $show);
        $this->assertStringContainsString('v-else-if="!props.canManageModules"', $show);

        // El error de una accion rechazada se ve en la pagina.
        $this->assertStringContainsString('page.props.errors', $show);
    }
}
