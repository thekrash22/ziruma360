<?php

namespace Tests\Feature\Core;

use App\Enums\MembershipStatus;
use App\Enums\PropertyUnitType;
use App\Enums\SystemRole;
use App\Models\Apartment;
use App\Models\ApartmentType;
use App\Models\PropertyUnit;
use App\Models\ResidentialComplex;
use App\Models\ResidentialComplexMembership;
use App\Models\Role;
use App\Models\User;
use App\Policies\ApartmentTypePolicy;
use App\Services\ComplexContext;
use Illuminate\Support\Facades\Gate;
use Inertia\Testing\AssertableInertia;

/**
 * La superficie de las tipologias de apartamentos (specs S133-S135).
 *
 * Las tipologias (`apartment_types`) existian en el modelo y en la base de
 * datos, pero no tenian ninguna puerta por la que entrar: no habia ruta,
 * ni controller, ni pantalla. Este archivo afirma el efecto observable por
 * la interfaz publica: el codigo de respuesta (403 sin permiso, 200/302 con
 * permiso), las props de Inertia y el estado persistido; y cuando la
 * peticion se rechaza, que **el dato queda sin cambios**.
 */
class ApartmentTypeSurfaceTest extends CoreTestCase
{
    // ==================== S133: la superficie ====================

    public function test_the_listing_is_closed_without_the_view_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, []);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->makeType($complex, '2H', '2 Habitaciones');

        // Nunca una vista vacia: sin permiso la respuesta es 403.
        $this->actingAs($member)->get('/apartment-types')->assertForbidden();
    }

    public function test_the_creation_form_is_closed_without_the_create_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->actingAs($member)->get('/apartment-types/create')->assertForbidden();
    }

    public function test_a_member_without_the_create_permission_cannot_create_a_type(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->post('/apartment-types', [
            'code' => '2H',
            'name' => '2 Habitaciones',
            'area_m2' => 75.50,
            'coefficient' => 0.0125,
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('apartment_types', [
            'residential_complex_id' => $complex->id,
            'code' => '2H',
        ]);
    }

    public function test_the_complex_admin_can_create_a_type(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($admin)->post('/apartment-types', [
            'code' => '2H',
            'name' => '2 Habitaciones',
            'area_m2' => 75.50,
            'coefficient' => 0.0125,
            'features' => ['balcony', 'parking'],
        ]);

        $response->assertRedirect(route('apartment-types.index'));

        $this->assertDatabaseHas('apartment_types', [
            'residential_complex_id' => $complex->id,
            'code' => '2H',
            'name' => '2 Habitaciones',
            'status' => 'active',
        ]);
    }

    public function test_the_listing_shows_the_reference_data_and_the_status(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->makeType($complex, '2H', '2 Habitaciones', [
            'area_m2' => 75.50,
            'coefficient' => 0.0125,
            'features' => ['balcony'],
            'status' => 'active',
        ]);

        $response = $this->actingAs($admin)->get('/apartment-types');

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('ApartmentTypes/Index')
            ->has('apartmentTypes.data', 1)
            ->where('apartmentTypes.data.0.code', '2H')
            ->where('apartmentTypes.data.0.name', '2 Habitaciones')
            ->where('apartmentTypes.data.0.status', 'active')
            ->where('apartmentTypes.data.0.area_m2', '75.50')
            ->where('apartmentTypes.data.0.coefficient', '0.012500')
            ->where('apartmentTypes.data.0.features', ['balcony'])
        );
    }

    public function test_the_edit_form_is_closed_without_the_edit_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');

        $this->actingAs($member)->get("/apartment-types/{$type->uuid}/edit")->assertForbidden();
    }

    public function test_a_member_without_the_edit_permission_cannot_edit_a_type(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');

        $response = $this->actingAs($member)->put("/apartment-types/{$type->uuid}", [
            'code' => '3H',
            'name' => '3 Habitaciones',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('apartment_types', [
            'id' => $type->id,
            'code' => '2H',
            'name' => '2 Habitaciones',
        ]);
    }

    public function test_the_complex_admin_can_edit_a_type(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');

        $response = $this->actingAs($admin)->put("/apartment-types/{$type->uuid}", [
            'code' => '3H',
            'name' => '3 Habitaciones',
            'area_m2' => 96.25,
            'coefficient' => 0.02,
        ]);

        $response->assertRedirect();

        $this->assertDatabaseHas('apartment_types', [
            'id' => $type->id,
            'code' => '3H',
            'name' => '3 Habitaciones',
        ]);
    }

    public function test_the_deactivation_is_closed_without_the_delete_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit']);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');

        $response = $this->actingAs($member)->post("/apartment-types/{$type->uuid}/deactivate");

        $response->assertForbidden();

        $this->assertDatabaseHas('apartment_types', [
            'id' => $type->id,
            'status' => 'active',
        ]);
    }

    public function test_the_complex_admin_can_deactivate_a_type(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');

        $response = $this->actingAs($admin)->post("/apartment-types/{$type->uuid}/deactivate");

        $response->assertRedirect(route('apartment-types.index'));

        $this->assertDatabaseHas('apartment_types', [
            'id' => $type->id,
            'status' => 'inactive',
        ]);
    }

    // ==================== S134: el aislamiento ====================

    public function test_the_listing_only_shows_the_types_of_the_active_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->makeType($complex, '2H', '2 Habitaciones');
        $this->makeType($other, '3H', '3 Habitaciones');

        $response = $this->actingAs($admin)->get('/apartment-types');

        $response->assertOk();
        $response->assertSee('2H');
        $response->assertDontSee('3H');
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->has('apartmentTypes.data', 1)
            ->where('apartmentTypes.data.0.code', '2H')
        );
    }

    public function test_a_type_of_another_complex_is_not_found(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $foreign = $this->makeType($other, '3H', '3 Habitaciones');

        $this->actingAs($admin)->get("/apartment-types/{$foreign->uuid}/edit")->assertNotFound();
        $this->actingAs($admin)->put("/apartment-types/{$foreign->uuid}", [
            'code' => '4H',
            'name' => '4 Habitaciones',
        ])->assertNotFound();
        $this->actingAs($admin)->post("/apartment-types/{$foreign->uuid}/deactivate")->assertNotFound();

        // La tipologia ajena sigue como estaba.
        $this->assertDatabaseHas('apartment_types', [
            'id' => $foreign->id,
            'code' => '3H',
            'status' => 'active',
        ]);
    }

    public function test_the_policy_grants_nothing_for_a_type_of_another_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $foreign = $this->makeType($other, '3H', '3 Habitaciones');

        ComplexContext::setCurrentComplexId($complex->id);

        // El actor tiene el permiso en su conjunto, pero la tipologia es de
        // otro: la puerta no se abre.
        $this->assertFalse(app(ApartmentTypePolicy::class)->update($admin, $foreign));
        $this->assertFalse(app(ApartmentTypePolicy::class)->disable($admin, $foreign));
        $this->assertFalse(app(ApartmentTypePolicy::class)->view($admin, $foreign));
    }

    public function test_the_gate_grants_nothing_without_a_resolved_complex(): void
    {
        // Un actor sin membresia activa no resuelve conjunto: la puerta no
        // concede nada y la pantalla no se abre.
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->get('/apartment-types')->assertForbidden();
        $this->actingAs($outsider)->get('/apartment-types/create')->assertForbidden();
    }

    // ==================== S135: nada se borra ====================

    public function test_the_deactivation_keeps_the_type_and_its_history(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');

        $this->actingAs($admin)->post("/apartment-types/{$type->uuid}/deactivate")->assertRedirect();

        // La fila sigue viva: lo que tiene historial no se borra (RN-S02).
        $this->assertDatabaseHas('apartment_types', [
            'id' => $type->id,
            'status' => 'inactive',
        ]);
        $this->assertSame(1, ApartmentType::query()->whereKey($type->id)->count());
    }

    public function test_a_type_with_apartments_is_deactivated_and_not_deleted(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');
        $unit = PropertyUnit::factory()->create([
            'residential_complex_id' => $complex->id,
            'unit_type' => PropertyUnitType::APARTMENT,
        ]);

        $apartment = Apartment::factory()->create([
            'residential_complex_id' => $complex->id,
            'property_unit_id' => $unit->id,
            'apartment_type_id' => $type->id,
        ]);

        $this->actingAs($admin)->post("/apartment-types/{$type->uuid}/deactivate")->assertRedirect();

        // La tipologia se desactiva y el apartamento que la referencia sigue
        // ahi: no hay borrado duro.
        $this->assertDatabaseHas('apartment_types', [
            'id' => $type->id,
            'status' => 'inactive',
        ]);
        $this->assertDatabaseHas('apartments', [
            'id' => $apartment->id,
            'apartment_type_id' => $type->id,
        ]);
    }

    public function test_there_is_no_hard_delete_surface(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');

        // No existe superficie de borrado: el metodo no esta ni siquiera
        // registrado para el recurso.
        $this->actingAs($admin)->delete("/apartment-types/{$type->uuid}")->assertStatus(405);

        $this->assertDatabaseHas('apartment_types', [
            'id' => $type->id,
            'status' => 'active',
        ]);
    }

    // ==================== S129: la puerta va antes de la validacion ====================

    public function test_a_member_without_the_create_permission_gets_403_even_with_an_invalid_payload(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        // La puerta va antes que la validacion: decide el permiso, no la
        // forma del payload.
        $response = $this->actingAs($member)->post('/apartment-types', [
            'code' => '',
            'area_m2' => -5,
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('apartment_types', [
            'residential_complex_id' => $complex->id,
        ]);
    }

    public function test_a_member_without_the_edit_permission_gets_403_even_with_an_invalid_payload(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');

        $response = $this->actingAs($member)->put("/apartment-types/{$type->uuid}", [
            'code' => '',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('apartment_types', [
            'id' => $type->id,
            'code' => '2H',
            'name' => '2 Habitaciones',
        ]);
    }

    public function test_a_member_with_the_edit_permission_cannot_deactivate_a_type_by_editing_it(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit']);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');

        // La puerta de desactivar no se esquiva escribiendo el estado.
        $response = $this->actingAs($member)->put("/apartment-types/{$type->uuid}", [
            'code' => '2H',
            'name' => '2 Habitaciones',
            'status' => 'inactive',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('apartment_types', [
            'id' => $type->id,
            'status' => 'active',
        ]);
    }

    // ==================== la validacion inline y la traduccion del error de la base ====================

    public function test_the_validation_rejects_a_negative_area_and_coefficient(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($admin)->post('/apartment-types', [
            'code' => '2H',
            'name' => '2 Habitaciones',
            'area_m2' => -5,
            'coefficient' => -0.01,
        ]);

        $response->assertSessionHasErrors(['area_m2', 'coefficient']);

        $this->assertDatabaseMissing('apartment_types', [
            'residential_complex_id' => $complex->id,
            'code' => '2H',
        ]);
    }

    public function test_the_validation_requires_the_code_and_the_name(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($admin)->post('/apartment-types', [
            'area_m2' => 75,
        ]);

        $response->assertSessionHasErrors(['code', 'name']);

        $this->assertDatabaseMissing('apartment_types', [
            'residential_complex_id' => $complex->id,
        ]);
    }

    public function test_the_duplicate_code_is_translated_to_a_422_with_its_own_message(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->makeType($complex, '2H', '2 Habitaciones');

        $response = $this->actingAs($admin)->post('/apartment-types', [
            'code' => '2H',
            'name' => 'Dos habitaciones otra vez',
        ]);

        $response->assertStatus(422);

        $body = $response->getContent();
        $this->assertStringContainsString('ya existe en este conjunto', $body);
        // El error crudo de Postgres no se expone.
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('duplicate key', $body);
        $this->assertStringNotContainsString('apartment_types_residential_complex_id_code', $body);

        // Solo queda la primera tipologia.
        $this->assertSame(1, ApartmentType::query()->where('code', '2H')->count());
    }

    public function test_the_duplicate_code_is_translated_to_422_when_editing(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->makeType($complex, '2H', '2 Habitaciones');
        $type = $this->makeType($complex, '3H', '3 Habitaciones');

        $response = $this->actingAs($admin)->put("/apartment-types/{$type->uuid}", [
            'code' => '2H',
            'name' => '3 Habitaciones',
        ]);

        $response->assertStatus(422);
        $this->assertStringContainsString('ya existe en este conjunto', $response->getContent());

        // El dato rejected queda sin cambios.
        $this->assertDatabaseHas('apartment_types', [
            'id' => $type->id,
            'code' => '3H',
            'name' => '3 Habitaciones',
        ]);
    }

    public function test_a_member_with_the_delete_permission_can_deactivate_a_type_by_editing_it(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit', 'building.delete']);
        $type = $this->makeType($complex, '2H', '2 Habitaciones');
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->put("/apartment-types/{$type->uuid}", [
            'code' => '2H',
            'name' => '2 Habitaciones',
            'status' => 'inactive',
        ]);

        $response->assertRedirect();

        $this->assertSame('inactive', $type->fresh()->status);
    }

    public function test_the_features_are_stored_as_a_list(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->actingAs($admin)->post('/apartment-types', [
            'code' => '2H',
            'name' => '2 Habitaciones',
            'features' => "balcony\nparking",
        ])->assertRedirect();

        $type = ApartmentType::query()->where('code', '2H')->firstOrFail();

        $this->assertSame(['balcony', 'parking'], $type->features);
    }

    public function test_the_features_keep_their_shape_when_the_type_is_edited(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        // Una tipologia con las caracteristicas como mapa (la forma que usa
        // la fabrica) conserva esa forma cuando se edita.
        $type = $this->makeType($complex, '2H', '2 Habitaciones', [
            'features' => ['bedrooms' => 2, 'balcony' => true],
        ]);

        $this->actingAs($admin)->put("/apartment-types/{$type->uuid}", [
            'code' => '2H',
            'name' => '2 Habitaciones',
            'features' => "bedrooms: 2\nbalcony: true",
        ])->assertRedirect();

        $this->assertSame(['bedrooms' => 2, 'balcony' => true], $type->fresh()->features);
    }

    public function test_the_platform_admin_keeps_every_apartment_type_door(): void
    {
        $complex = $this->makeComplex('Torres');
        [$platform] = $this->makeMember($complex, SystemRole::PLATFORM_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');

        $this->actingAs($platform)->get('/apartment-types')->assertOk();
        $this->actingAs($platform)->get('/apartment-types/create')->assertOk();
        $this->actingAs($platform)->get("/apartment-types/{$type->uuid}/edit")->assertOk();
        $this->actingAs($platform)->post('/apartment-types', [
            'code' => '3H',
            'name' => '3 Habitaciones',
        ])->assertRedirect(route('apartment-types.index'));
        $this->actingAs($platform)->put("/apartment-types/{$type->uuid}", [
            'code' => '2HB',
            'name' => '2 Habitaciones B',
        ])->assertRedirect();
        $this->actingAs($platform)->post("/apartment-types/{$type->uuid}/deactivate")->assertRedirect(route('apartment-types.index'));
    }

    public function test_a_suspended_membership_loses_the_apartment_type_doors(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin, $membership] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $type = $this->makeType($complex, '2H', '2 Habitaciones');

        // El permiso sembrado sigue en el rol, pero la membresia ya no esta
        // vigente: la puerta se cierra.
        $membership->update(['status' => MembershipStatus::SUSPENDED]);

        $this->actingAs($admin)->get('/apartment-types')->assertForbidden();
        $this->actingAs($admin)->get("/apartment-types/{$type->uuid}/edit")->assertForbidden();
        $this->actingAs($admin)->post("/apartment-types/{$type->uuid}/deactivate")->assertForbidden();

        $this->assertDatabaseHas('apartment_types', [
            'id' => $type->id,
            'status' => 'active',
        ]);
    }

    public function test_the_gate_idiom_of_the_policy_fails_closed(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $this->actingAs($admin);

        // La forma estandar del Gate pasa la clase del modelo: la puerta no
        // puede reventar con un TypeError, y tampoco puede abrirse.
        $this->assertFalse(Gate::allows('viewAny', ApartmentType::class));
        $this->assertTrue(Gate::allows('viewAny', [ApartmentType::class, $complex->id]));
    }

    // ==================== helpers ====================

    /**
     * Miembro activo con un rol propio del conjunto que concede solo las
     * claves indicadas (ninguna, si la lista esta vacia).
     */
    // ==================== Los limites de la superficie ====================

    public function test_the_error_page_does_not_reflect_an_external_return_url(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.create']);
        ComplexContext::setCurrentComplexId($complex->id);

        // El `Referer` lo manda el cliente: si la pagina de error lo refleja
        // tal cual, convierte un enlace de la aplicacion en un redirect
        // abierto. La 422 sale de un codigo duplicado.
        $this->makeType($complex, 'T1', 'Tipologia');

        $response = $this->actingAs($member)
            ->withHeaders(['Referer' => 'https://otro-sitio.example/engano'])
            ->post('/apartment-types', [
                'code' => 'T1',
                'name' => 'Tipologia duplicada',
            ]);

        $response->assertStatus(422);

        $content = (string) $response->getContent();

        $this->assertStringNotContainsString('otro-sitio.example', $content);
        $this->assertStringContainsString('apartment-types', $content);
    }

    public function test_the_features_have_a_limit(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.create']);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->post('/apartment-types', [
            'code' => 'T1',
            'name' => 'Tipologia',
            'features' => str_repeat("clave: valor\n", 200),
        ]);

        $this->assertContains($response->status(), [302, 422]);

        $this->assertDatabaseMissing('apartment_types', [
            'residential_complex_id' => $complex->id,
            'code' => 'T1',
        ]);

        // El tope cuenta tambien para las **listas**: sin el, un actor con
        // permiso de escritura podria mandar un valor enorme dentro de un
        // solo elemento.
        $response = $this->actingAs($member)->post('/apartment-types', [
            'code' => 'T2',
            'name' => 'Tipologia',
            'features' => ['nota' => str_repeat('a', 5000)],
        ]);

        $this->assertContains($response->status(), [302, 422]);

        $this->assertDatabaseMissing('apartment_types', [
            'residential_complex_id' => $complex->id,
            'code' => 'T2',
        ]);

        // Y el tope del **texto** tambien cuenta: sin el, un texto enorme
        // entraria entero en una sola fila.
        $response = $this->actingAs($member)->post('/apartment-types', [
            'code' => 'T3',
            'name' => 'Tipologia',
            'features' => str_repeat('a', 5000),
        ]);

        $this->assertContains($response->status(), [302, 422]);

        $this->assertDatabaseMissing('apartment_types', [
            'residential_complex_id' => $complex->id,
            'code' => 'T3',
        ]);
    }

    public function test_editing_a_type_keeps_its_nested_features(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit']);
        $type = $this->makeType($complex, 'T1', 'Tipologia', [
            'features' => ['medidas' => ['largo' => 10, 'ancho' => 5]],
        ]);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->put("/apartment-types/{$type->uuid}", [
            'code' => 'T1',
            'name' => 'Tipologia renombrada',
            'features' => 'medidas: {"largo":10,"ancho":5}',
        ]);

        $response->assertRedirect();

        $features = $type->fresh()->features;

        $this->assertSame(['medidas' => ['largo' => 10, 'ancho' => 5]], $features);
        $this->assertSame('Tipologia renombrada', $type->fresh()->name);
    }

    public function test_the_listing_survives_a_malformed_filter(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        ComplexContext::setCurrentComplexId($complex->id);

        // Un filtro que llega como lista no es un filtro: no puede romper la
        // pagina con un error de base.
        $this->actingAs($member)->get('/apartment-types?search[]=x&status[]=y')->assertOk();
    }

    public function test_the_listing_searches_a_code_that_is_zero(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view']);
        $this->makeType($complex, '0', 'Tipologia cero');
        $this->makeType($complex, 'OTRA', 'Otra tipologia');
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($member)->get('/apartment-types?search=0');

        $response->assertOk();
        // El filtro se aplica de verdad: con dos tipologias en el conjunto, la
        // busqueda devuelve **solo** la que su codigo es "0" (un filtro
        // ignorado devolveria las dos).
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->has('apartmentTypes.data', 1)
            ->where('apartmentTypes.data.0.code', '0')
        );
    }

    public function test_a_feature_with_a_multiline_note_survives_an_edit(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit']);
        $type = $this->makeType($complex, 'T1', 'Tipologia', [
            'features' => ['nota' => "primera linea\nsegunda linea"],
        ]);
        ComplexContext::setCurrentComplexId($complex->id);

        // El texto de las caracteristicas se parte por lineas: un valor con
        // salto de linea tiene que viajar como JSON o la edicion partiria la
        // nota en dos caracteristicas y perderia la clave.
        $response = $this->actingAs($member)->put("/apartment-types/{$type->uuid}", [
            'code' => 'T1',
            'name' => 'Tipologia',
            'features' => 'nota: "primera linea\nsegunda linea"',
        ]);

        $response->assertRedirect();

        $this->assertSame(
            ['nota' => "primera linea\nsegunda linea"],
            $type->fresh()->features
        );
    }

    public function test_the_doors_of_the_state_come_before_the_validation(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit']);
        $type = $this->makeType($complex, 'T1', 'Tipologia');
        ComplexContext::setCurrentComplexId($complex->id);

        // Sin `building.delete` y con un payload invalido: la puerta
        // responde 403, no la validacion.
        $response = $this->actingAs($member)->put("/apartment-types/{$type->uuid}", [
            'status' => 'inactive',
        ]);

        $response->assertForbidden();

        $this->assertSame('active', $type->fresh()->status);

        // Y crear una tipologia desactivada es la misma puerta (en otro
        // conjunto: el rol de prueba tiene nombre unico por conjunto).
        $other = $this->makeComplex('Otro');
        $creator = $this->makeMemberWithPermissions($other, ['building.view', 'building.create']);
        ComplexContext::setCurrentComplexId($other->id);

        $response = $this->actingAs($creator)->post('/apartment-types', ['status' => 'inactive']);

        $response->assertForbidden();

        $this->assertDatabaseMissing('apartment_types', ['residential_complex_id' => $other->id]);
    }

    public function test_editing_a_type_keeps_the_type_of_its_features(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['building.view', 'building.edit']);
        $type = $this->makeType($complex, 'T1', 'Tipologia', [
            'features' => ['codigo' => '001', 'activo' => 'true', 'nulo' => null, 'numero' => 5, 'booleano' => true],
        ]);
        ComplexContext::setCurrentComplexId($complex->id);

        // La pantalla escribe cada valor como JSON: al guardar, el tipo se
        // conserva (el texto "001" no vuelve como numero 1, ni "true" como
        // booleano, ni el null como la palabra "null").
        $response = $this->actingAs($member)->put("/apartment-types/{$type->uuid}", [
            'code' => 'T1',
            'name' => 'Tipologia',
            'features' => "codigo: \"001\"\nactivo: \"true\"\nnulo: null\nnumero: 5\nbooleano: true",
        ]);

        $response->assertRedirect();

        $this->assertSame([
            'codigo' => '001',
            'activo' => 'true',
            'nulo' => null,
            'numero' => 5,
            'booleano' => true,
        ], $type->fresh()->features);
    }

    private function makeMemberWithPermissions(ResidentialComplex $complex, array $permissions): User
    {
        $user = User::factory()->create();

        $membership = ResidentialComplexMembership::factory()->create([
            'user_id' => $user->id,
            'residential_complex_id' => $complex->id,
            'status' => MembershipStatus::ACTIVE,
        ]);

        $role = Role::factory()->complexLevel($complex)->create([
            'key' => 'rol_'.uniqid(),
            'name' => 'Rol de prueba',
        ]);

        foreach ($permissions as $permission) {
            $role->grantPermission($permission);
        }

        $membership->roles()->attach($role->id);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeType(ResidentialComplex $complex, string $code, string $name, array $attributes = []): ApartmentType
    {
        return ApartmentType::factory()->create(array_merge([
            'residential_complex_id' => $complex->id,
            'code' => $code,
            'name' => $name,
        ], $attributes));
    }
}
