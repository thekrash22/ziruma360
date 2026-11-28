<?php

namespace Tests\Feature\Web;

use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\ResidentialComplex;
use App\Services\ComplexContext;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Core\CoreTestCase;

/**
 * The actions of a building must act on the building of the route.
 *
 * The routes of the buildings declared the parameter as `{uuid}` while the
 * controller asks for a `Building $building`: Laravel binds a model only when
 * the name of the route parameter matches the name of the argument, so the
 * actions received an empty model and acted on nothing. The detail showed an
 * empty building, the update wrote nothing and the deactivation never
 * reached the row of the route.
 *
 * These tests pin the public behaviour of the surface: the status code and
 * the props of Inertia, plus the state the user can observe in the database.
 */
class BuildingRouteActionsTest extends CoreTestCase
{
    public function test_the_building_detail_shows_the_building_of_the_route(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $response = $this->actingAs($admin)->get("/buildings/{$building->uuid}");

        $response->assertOk();
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Buildings/Show')
            ->where('building.uuid', $building->uuid)
            ->where('building.name', 'Torre A')
            ->where('building.code', 'A')
        );
    }

    public function test_the_building_of_the_route_can_be_renamed(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $response = $this->actingAs($admin)->put("/buildings/{$building->uuid}", [
            'name' => 'Torre B',
            'code' => $building->code,
            'building_type' => $building->building_type->value,
            'floor_count' => $building->floor_count,
            'apartments_per_floor_reference' => $building->apartments_per_floor_reference,
            // The payload is coherent on purpose: the controller requires
            // `elevator_count` when the building has elevators, and the
            // factory leaves the count empty on a random share of the
            // buildings. A payload built from the raw factory attributes
            // would make this test fail or pass by chance.
            'has_elevators' => false,
            'elevator_count' => null,
            'status' => $building->status->value,
        ]);

        $response->assertRedirect("/buildings/{$building->uuid}");

        $this->assertDatabaseHas('buildings', [
            'id' => $building->id,
            'name' => 'Torre B',
        ]);
    }

    public function test_the_building_of_the_route_can_be_deactivated(): void
    {
        $complex = $this->makeComplex('Torres');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $building = $this->makeBuilding($complex, 'Torre A');

        $response = $this->actingAs($admin)->delete("/buildings/{$building->uuid}");

        $response->assertRedirect(route('buildings.index'));

        $this->assertDatabaseHas('buildings', [
            'id' => $building->id,
            'status' => 'inactive',
        ]);
    }

    public function test_the_building_of_another_complex_is_not_reachable(): void
    {
        $complex = $this->makeComplex('Torres');
        $other = $this->makeComplex('Altos');
        [$admin] = $this->makeMember($complex, SystemRole::COMPLEX_ADMIN);
        ComplexContext::setCurrentComplexId($complex->id);

        $foreign = $this->makeBuilding($other, 'Torre C');

        $this->actingAs($admin)->get("/buildings/{$foreign->uuid}")->assertNotFound();
    }

    private function makeBuilding(ResidentialComplex $complex, string $name): Building
    {
        return Building::factory()->create([
            'residential_complex_id' => $complex->id,
            'name' => $name,
            'code' => 'A',
        ]);
    }
}
