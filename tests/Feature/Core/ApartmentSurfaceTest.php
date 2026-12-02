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
use App\Services\ComplexContext;
use Inertia\Testing\AssertableInertia;

/**
 * La superficie de los apartamentos (`apartments`, specs S140-S143).
 *
 * Los apartamentos son una extension 1:1 de una unidad (`property_unit_id`
 * UNIQUE) y **no** tienen pantalla propia: viven en la ficha de la unidad.
 * Este archivo afirma el efecto observable por la interfaz publica: el
 * codigo de respuesta (403 sin permiso, 200/302 con permiso, 404 para lo
 * ajeno), las props de Inertia y el estado persistido; y cuando la peticion
 * se rechaza, que **el dato queda sin cambios**.
 *
 * La puerta es la de las unidades (spec S128): `unit.view` para leer y
 * `unit.edit` para escribir, con el **alcance de la unidad**
 * (`PropertyUnitPolicy`): el propietario o el residente con permiso
 * gestionan los de su unidad y el administrador del conjunto, todos.
 */
class ApartmentSurfaceTest extends CoreTestCase
{
    // ==================== S140: la superficie como sub-recurso ====================

    public function test_the_unit_page_shows_the_apartment_of_the_unit(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        $type = $this->makeApartmentType($complex, 'T1', 'Un dormitorio');
        $this->makeApartment($unit, $type, [
            'bedrooms' => 2,
            'bathrooms' => 1,
            'operational_status' => 'occupied',
        ]);

        // La ficha trae el apartamento en la **primera** respuesta: no hay
        // una segunda peticion para conocerlo.
        $response = $this->actingAs($admin)->get("/units/{$unit->uuid}");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Units/Show')
            ->has('unit')
            ->where('unit.number', $unit->number)
            ->has('apartment')
            ->where('apartment.bedrooms', 2)
            ->where('apartment.bathrooms', 1)
            ->where('apartment.operational_status', 'occupied')
            ->where('apartment.operational_status_label', 'Ocupado')
            ->where('apartment.apartment_type_id', $type->id)
            ->where('apartment.apartment_type.name', 'Un dormitorio')
            ->where('apartment.short_term_rental_enabled', false)
            ->has('apartmentTypes', 1)
            ->where('apartmentTypes.0.id', $type->id)
            ->has('operationalStatuses', 4)
            ->where('operationalStatuses.0.value', 'occupied')
            ->where('canEditApartment', true)
        );
    }

    public function test_the_unit_page_shows_that_the_unit_has_no_apartment(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);

        $response = $this->actingAs($admin)->get("/units/{$unit->uuid}");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Units/Show')
            ->where('apartment', null)
            ->where('canEditApartment', true)
        );
    }

    public function test_the_unit_page_with_the_apartment_is_not_readable_without_the_view_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        // `unit.manage` sin `unit.view`: la puerta de leer es `unit.view` y
        // el apartamento no sale de la ficha sin ella.
        $member = $this->makeMemberWithPermissions($complex, ['unit.manage']);
        $unit = $this->makeUnitOfType($complex);
        $this->makeApartment($unit);

        $this->actingAs($member)->get("/units/{$unit->uuid}")->assertForbidden();
    }

    public function test_the_unit_page_tells_the_actor_that_it_cannot_manage_the_apartment(): void
    {
        $complex = $this->makeComplex('Torres');
        // `unit.view` con alcance (titularidad) pero sin `unit.edit` ni
        // `unit.manage`: la ficha se abre y el sub-recurso se muestra en
        // solo lectura.
        $member = $this->makeMemberWithPermissions($complex, ['unit.view']);
        $unit = $this->makeUnitOfType($complex);
        $person = $this->makePerson($complex, $member);
        $this->giveOwnership($complex, $unit, $person);
        $this->makeApartment($unit);

        $response = $this->actingAs($member)->get("/units/{$unit->uuid}");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Units/Show')
            ->has('apartment')
            ->where('canEditApartment', false)
        );
    }

    public function test_the_apartment_has_no_read_route_of_its_own(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        $this->makeApartment($unit);

        // El apartamento no es una lectura aparte: lo entrega la ficha de la
        // unidad, en su primera respuesta. La uri del sub-recurso solo
        // admite la escritura.
        $this->actingAs($admin)->get("/units/{$unit->uuid}/apartment")->assertStatus(405);

        // Y la ficha, con el apartamento dentro, responde con el.
        $this->actingAs($admin)->get("/units/{$unit->uuid}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Units/Show')
                ->has('apartment')
            );
    }

    public function test_a_member_without_the_edit_permission_cannot_create_an_apartment(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['unit.view']);
        $unit = $this->makeUnitOfType($complex);

        $response = $this->actingAs($member)->post("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 2,
            'bathrooms' => 1,
            'operational_status' => 'vacant',
        ]);

        $response->assertForbidden();

        // El rechazo no escribe nada.
        $this->assertDatabaseMissing('apartments', [
            'property_unit_id' => $unit->id,
        ]);
    }

    public function test_the_complex_admin_can_create_the_apartment_of_a_unit(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        $type = $this->makeApartmentType($complex, 'T1', 'Un dormitorio');

        $response = $this->actingAs($admin)->post("/units/{$unit->uuid}/apartment", [
            'apartment_type_id' => $type->id,
            'bedrooms' => 2,
            'bathrooms' => 1,
            'operational_status' => 'vacant',
            'features' => ['balcony', 'parking'],
        ]);

        $response->assertRedirect(route('units.show', $unit->uuid));

        $this->assertDatabaseHas('apartments', [
            'property_unit_id' => $unit->id,
            'residential_complex_id' => $complex->id,
            'apartment_type_id' => $type->id,
            'bedrooms' => 2,
            'bathrooms' => 1,
            'operational_status' => 'vacant',
        ]);
    }

    public function test_the_owner_manages_the_apartment_of_their_own_unit(): void
    {
        $complex = $this->makeComplex('Torres');
        [$owner] = $this->makeMember($complex, SystemRole::OWNER);
        $unit = $this->makeUnitOfType($complex);
        $person = $this->makePerson($complex, $owner);
        $this->giveOwnership($complex, $unit, $person);

        // El propietario tiene `unit.manage` y la unidad le alcanza por
        // titularidad: gestiona el apartamento de su unidad.
        $response = $this->actingAs($owner)->post("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 3,
            'bathrooms' => 2,
            'operational_status' => 'occupied',
        ]);

        $response->assertRedirect(route('units.show', $unit->uuid));

        $this->assertDatabaseHas('apartments', [
            'property_unit_id' => $unit->id,
            'bedrooms' => 3,
            'bathrooms' => 2,
            'operational_status' => 'occupied',
        ]);
    }

    public function test_the_owner_cannot_manage_the_apartment_of_another_unit(): void
    {
        $complex = $this->makeComplex('Torres');
        [$owner] = $this->makeMember($complex, SystemRole::OWNER);
        $unit = $this->makeUnitOfType($complex);
        // El propietario no tiene titularidad sobre esta unidad: el alcance
        // lo deja fuera.

        $response = $this->actingAs($owner)->post("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 3,
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('apartments', [
            'property_unit_id' => $unit->id,
        ]);
    }

    public function test_the_complex_admin_can_edit_the_apartment_of_a_unit(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        $apartment = $this->makeApartment($unit, null, [
            'bedrooms' => 2,
            'bathrooms' => 1,
            'operational_status' => 'vacant',
        ]);

        $response = $this->actingAs($admin)->put("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 4,
            'bathrooms' => 3,
            'operational_status' => 'under_works',
        ]);

        $response->assertRedirect(route('units.show', $unit->uuid));

        $this->assertDatabaseHas('apartments', [
            'id' => $apartment->id,
            'bedrooms' => 4,
            'bathrooms' => 3,
            'operational_status' => 'under_works',
        ]);
    }

    public function test_a_member_without_the_edit_permission_cannot_edit_an_apartment(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['unit.view']);
        $unit = $this->makeUnitOfType($complex);
        $apartment = $this->makeApartment($unit, null, [
            'bedrooms' => 2,
            'operational_status' => 'vacant',
        ]);

        $response = $this->actingAs($member)->put("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 9,
            'operational_status' => 'occupied',
        ]);

        $response->assertForbidden();

        // El dato rechazado queda sin cambios.
        $this->assertDatabaseHas('apartments', [
            'id' => $apartment->id,
            'bedrooms' => 2,
            'operational_status' => 'vacant',
        ]);
    }

    public function test_the_apartment_types_of_the_selector_are_the_ones_of_the_complex(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        $own = $this->makeApartmentType($complex, 'T1', 'Uno');
        $foreign = $this->makeApartmentType($other, 'T9', 'Ajena');

        $response = $this->actingAs($admin)->get("/units/{$unit->uuid}");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Units/Show')
            ->has('apartmentTypes', 1)
            ->where('apartmentTypes.0.id', $own->id)
            ->where('apartmentTypes.0.name', 'Uno')
        );

        $response->assertDontSee('Ajena');
    }

    // ==================== S141: `short_term_rental_enabled` no se edita ====================

    public function test_the_core_does_not_write_the_short_term_rental_flag_on_creation(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);

        $this->actingAs($admin)->post("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 2,
            'short_term_rental_enabled' => true,
        ])->assertRedirect();

        // El campo lo opera el modulo de rentas cortas (A-4): el core no
        // lo escribe ni siquiera cuando el payload lo pide.
        $this->assertDatabaseHas('apartments', [
            'property_unit_id' => $unit->id,
            'short_term_rental_enabled' => false,
        ]);
    }

    public function test_the_core_does_not_write_the_short_term_rental_flag_on_edit(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        // El apartamento tiene la renta corta activa (la puso el modulo de
        // rentas cortas): el core no la cambia ni la reinicia.
        $apartment = $this->makeApartment($unit, null, [
            'bedrooms' => 2,
            'short_term_rental_enabled' => true,
        ]);

        $this->actingAs($admin)->put("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 5,
            'short_term_rental_enabled' => false,
        ])->assertRedirect();

        $this->assertDatabaseHas('apartments', [
            'id' => $apartment->id,
            'bedrooms' => 5,
            'short_term_rental_enabled' => true,
        ]);
    }

    public function test_the_core_shows_the_short_term_rental_flag_without_editing_it(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        // Un apartamento con la renta corta activa (la puso el modulo de
        // rentas cortas): el core lo muestra, no lo cambia.
        $this->makeApartment($unit, null, ['short_term_rental_enabled' => true]);

        $response = $this->actingAs($admin)->get("/units/{$unit->uuid}");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Units/Show')
            ->where('apartment.short_term_rental_enabled', true)
        );
    }

    // ==================== S142: los dos errores de la base traducidos ====================

    public function test_the_trigger_error_is_translated_to_a_422_with_its_own_message(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        // La unidad base no es de tipo apartamento: el trigger TEC-S01 de la
        // base lo rechaza.
        $unit = $this->makeUnitOfType($complex, PropertyUnitType::STORAGE);

        $response = $this->actingAs($admin)->post("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 2,
            'bathrooms' => 1,
            'operational_status' => 'vacant',
        ]);

        $response->assertStatus(422);

        $body = $response->getContent();
        $this->assertStringContainsString('tipo apartamento', $body);
        // El error crudo de Postgres no se expone.
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('TEC-S01', $body);
        $this->assertStringNotContainsString('apartments_tec_s01_trigger', $body);

        $this->assertDatabaseMissing('apartments', [
            'property_unit_id' => $unit->id,
        ]);
    }

    public function test_the_second_apartment_of_a_unit_is_translated_to_a_422_with_its_own_message(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);

        $this->actingAs($admin)->post("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 2,
        ])->assertRedirect();

        $response = $this->actingAs($admin)->post("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 5,
        ]);

        $response->assertStatus(422);

        $body = $response->getContent();
        $this->assertStringContainsString('ya tiene un apartamento', $body);
        $this->assertStringNotContainsString('SQLSTATE', $body);
        $this->assertStringNotContainsString('duplicate key', $body);
        $this->assertStringNotContainsString('apartments_property_unit_id_unique', $body);

        // Sigue habiendo un solo apartamento: el original, sin tocar.
        $this->assertSame(1, Apartment::query()->where('property_unit_id', $unit->id)->count());
        $this->assertDatabaseHas('apartments', [
            'property_unit_id' => $unit->id,
            'bedrooms' => 2,
        ]);
    }

    // ==================== S143: la puerta antes de validar ====================

    public function test_a_member_without_the_edit_permission_gets_403_even_with_an_invalid_payload(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['unit.view']);
        $unit = $this->makeUnitOfType($complex);

        // La puerta va antes que la validacion: decide el permiso, no la
        // forma del payload.
        $response = $this->actingAs($member)->post("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 'no-es-un-numero',
            'operational_status' => 'estado-inventado',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseMissing('apartments', [
            'property_unit_id' => $unit->id,
        ]);
    }

    public function test_a_member_without_the_edit_permission_gets_403_even_with_an_invalid_payload_when_editing(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['unit.view']);
        $unit = $this->makeUnitOfType($complex);
        $apartment = $this->makeApartment($unit, null, ['bedrooms' => 2]);

        $response = $this->actingAs($member)->put("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 'no-es-un-numero',
        ]);

        $response->assertForbidden();

        $this->assertDatabaseHas('apartments', [
            'id' => $apartment->id,
            'bedrooms' => 2,
        ]);
    }

    // ==================== S143: el aislamiento lo trae la unidad ====================

    public function test_the_unit_of_another_complex_is_not_found(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $own = $this->makeUnitOfType($complex);
        $foreign = $this->makeUnitOfType($other);
        $this->makeApartment($foreign);

        // La superficie existe (la unidad propia se abre): el 404 de la
        // unidad ajena no es un 404 de "no hay rutas".
        $this->actingAs($admin)->get("/units/{$own->uuid}")->assertOk();

        // 404 y no 403: el recurso no existe para este conjunto.
        $this->actingAs($admin)->get("/units/{$foreign->uuid}")->assertNotFound();
        $this->actingAs($admin)->post("/units/{$foreign->uuid}/apartment", [
            'bedrooms' => 2,
        ])->assertNotFound();
        $this->actingAs($admin)->put("/units/{$foreign->uuid}/apartment", [
            'bedrooms' => 2,
        ])->assertNotFound();
        $this->actingAs($admin)->post("/units/{$foreign->uuid}/apartment/deactivate")->assertNotFound();
    }

    // ==================== S143: nada se borra en caliente ====================

    public function test_the_deactivation_is_a_deactivation_and_never_a_delete(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        $apartment = $this->makeApartment($unit, null, ['operational_status' => 'occupied']);

        $response = $this->actingAs($admin)->post("/units/{$unit->uuid}/apartment/deactivate");

        $response->assertRedirect(route('units.show', $unit->uuid));

        // El apartamento se desactiva: la fila sigue ahi.
        $this->assertDatabaseHas('apartments', [
            'id' => $apartment->id,
            'operational_status' => 'inactive',
        ]);
        $this->assertSame(1, Apartment::query()->where('property_unit_id', $unit->id)->count());
    }

    public function test_the_deactivation_is_closed_without_the_edit_permission(): void
    {
        $complex = $this->makeComplex('Torres');
        $member = $this->makeMemberWithPermissions($complex, ['unit.view']);
        $unit = $this->makeUnitOfType($complex);
        $apartment = $this->makeApartment($unit, null, ['operational_status' => 'occupied']);

        $response = $this->actingAs($member)->post("/units/{$unit->uuid}/apartment/deactivate");

        $response->assertForbidden();

        // El rechazo no cambia nada.
        $this->assertDatabaseHas('apartments', [
            'id' => $apartment->id,
            'operational_status' => 'occupied',
        ]);
    }

    public function test_there_is_no_hard_delete_surface(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        $apartment = $this->makeApartment($unit, null, ['operational_status' => 'occupied']);

        // No existe superficie de borrado: el metodo no esta ni siquiera
        // registrado para el recurso.
        $this->actingAs($admin)->delete("/units/{$unit->uuid}/apartment")->assertStatus(405);

        $this->assertDatabaseHas('apartments', [
            'id' => $apartment->id,
            'operational_status' => 'occupied',
        ]);
    }

    // ==================== la validacion inline ====================

    public function test_the_validation_rejects_the_fields_outside_the_domain(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);

        $response = $this->actingAs($admin)->post("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 'no-es-un-numero',
            'bathrooms' => -2,
            'operational_status' => 'estado-inventado',
        ]);

        $response->assertSessionHasErrors(['bedrooms', 'bathrooms', 'operational_status']);

        $this->assertDatabaseMissing('apartments', [
            'property_unit_id' => $unit->id,
        ]);
    }

    public function test_the_apartment_type_of_another_complex_is_rejected(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        $foreign = $this->makeApartmentType($other, 'T9', 'Ajena');

        $response = $this->actingAs($admin)->post("/units/{$unit->uuid}/apartment", [
            'apartment_type_id' => $foreign->id,
            'bedrooms' => 2,
        ]);

        $response->assertSessionHasErrors(['apartment_type_id']);

        $this->assertDatabaseMissing('apartments', [
            'property_unit_id' => $unit->id,
        ]);
    }

    // ==================== la puerta y el alcance ====================

    public function test_a_suspended_membership_loses_the_apartment_doors(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin, $membership] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        $this->makeApartment($unit);

        // El permiso sembrado sigue en el rol, pero la membresia ya no esta
        // vigente: la puerta se cierra.
        $membership->update(['status' => MembershipStatus::SUSPENDED]);

        $this->actingAs($admin)->get("/units/{$unit->uuid}")->assertForbidden();
        $this->actingAs($admin)->post("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 2,
        ])->assertForbidden();
        $this->actingAs($admin)->post("/units/{$unit->uuid}/apartment/deactivate")->assertForbidden();
    }

    public function test_the_platform_admin_keeps_every_apartment_door(): void
    {
        $complex = $this->makeComplex('Torres');
        [$platform] = $this->makeMember($complex, SystemRole::PLATFORM_ADMIN);
        $unit = $this->makeUnitOfType($complex);

        $this->actingAs($platform)->get("/units/{$unit->uuid}")->assertOk();
        $this->actingAs($platform)->post("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 2,
        ])->assertRedirect(route('units.show', $unit->uuid));
        $this->actingAs($platform)->put("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 3,
        ])->assertRedirect(route('units.show', $unit->uuid));
        $this->actingAs($platform)->post("/units/{$unit->uuid}/apartment/deactivate")
            ->assertRedirect(route('units.show', $unit->uuid));
    }

    // ==================== helpers ====================

    /**
     * Miembro activo con un rol propio del conjunto que concede solo las
     * claves indicadas (ninguna, si la lista esta vacia).
     */
    public function test_an_update_without_features_keeps_the_existing_ones(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        $apartment = $this->makeApartment($unit, null, [
            'bedrooms' => 2,
            'features' => ['balcon', 'ascensor'],
        ]);
        ComplexContext::setCurrentComplexId($complex->id);

        // Una edicion parcial (sin `features`) **no** borra lo que ya estaba:
        // los campos que no llegan se quedan como estaban.
        $response = $this->actingAs($admin)->put("/units/{$unit->uuid}/apartment", [
            'bedrooms' => 4,
        ]);

        $response->assertRedirect(route('units.show', $unit->uuid));

        $this->assertSame(4, (int) $apartment->fresh()->bedrooms);
        $this->assertSame(['balcon', 'ascensor'], $apartment->fresh()->features);
    }

    public function test_an_update_with_features_replaces_them(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        $unit = $this->makeUnitOfType($complex);
        $apartment = $this->makeApartment($unit, null, [
            'features' => ['balcon', 'ascensor'],
        ]);
        ComplexContext::setCurrentComplexId($complex->id);

        $response = $this->actingAs($admin)->put("/units/{$unit->uuid}/apartment", [
            'features' => "terraza\njardin",
        ]);

        $response->assertRedirect(route('units.show', $unit->uuid));

        $this->assertSame(['terraza', 'jardin'], $apartment->fresh()->features);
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

    private function makeUnitOfType(
        ResidentialComplex $complex,
        PropertyUnitType $type = PropertyUnitType::APARTMENT
    ): PropertyUnit {
        return PropertyUnit::factory()->create([
            'residential_complex_id' => $complex->id,
            'unit_type' => $type,
            'number' => strtoupper(fake()->unique()->bothify('U-####')),
        ]);
    }

    private function makeApartmentType(
        ResidentialComplex $complex,
        string $code = 'T1',
        string $name = 'Tipo de prueba'
    ): ApartmentType {
        return ApartmentType::factory()->create([
            'residential_complex_id' => $complex->id,
            'code' => $code,
            'name' => $name,
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeApartment(
        PropertyUnit $unit,
        ?ApartmentType $type = null,
        array $attributes = []
    ): Apartment {
        return Apartment::factory()->create(array_merge([
            'residential_complex_id' => $unit->residential_complex_id,
            'property_unit_id' => $unit->id,
            'apartment_type_id' => $type?->id,
        ], $attributes));
    }
}
