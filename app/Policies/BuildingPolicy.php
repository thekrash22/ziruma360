<?php

namespace App\Policies;

use App\Enums\ComplexPermission;
use App\Models\Building;
use App\Models\User;
use App\Services\PermissionService;

/**
 * Puertas de la estructura fisica (specs S124-S127).
 *
 * La matriz §1.3 reserva la gestion de la estructura fisica ("Gestionar
 * torres, pisos, tipologias") al administrador del conjunto, y la regla
 * SEG-C02 exige que el backend valide membresia, permiso y alcance: sin
 * permiso la respuesta es 403, nunca una vista vacia ni una escritura.
 *
 * El permiso decide con `PermissionService::has()` sobre el conjunto del
 * recurso: el edificio pertenece al conjunto, asi que no hace falta alcance
 * por unidad (a diferencia de `PropertyUnitPolicy`). Sin conjunto resuelto
 * la puerta no concede nada.
 *
 * Las claves `floor.edit` y `floor.delete` siguen sin puerta: no hay
 * superficie de pisos todavia (trabajo de T24).
 */
class BuildingPolicy
{
    /**
     * Listado de edificios del conjunto.
     */
    public function viewAny(User $user, ?int $complexId = null): bool
    {
        return $this->allows($user, ComplexPermission::BUILDING_VIEW, $complexId);
    }

    /**
     * Ficha de un edificio.
     */
    public function view(User $user, Building $building): bool
    {
        return $this->viewAny($user, $this->complexIdOf($building));
    }

    /**
     * Alta de un edificio en el conjunto.
     */
    public function create(User $user, ?int $complexId): bool
    {
        return $this->allows($user, ComplexPermission::BUILDING_CREATE, $complexId);
    }

    /**
     * Edicion de un edificio.
     */
    public function update(User $user, Building $building): bool
    {
        return $this->allows($user, ComplexPermission::BUILDING_EDIT, $this->complexIdOf($building));
    }

    /**
     * Baja de un edificio: es una **desactivacion** (`status = inactive`),
     * nunca un borrado.
     */
    public function disable(User $user, Building $building): bool
    {
        return $this->allows($user, ComplexPermission::BUILDING_DELETE, $this->complexIdOf($building));
    }

    /**
     * Los pisos del edificio en su ficha.
     */
    public function viewFloors(User $user, Building $building): bool
    {
        return $this->allows($user, ComplexPermission::FLOOR_VIEW, $this->complexIdOf($building));
    }

    /**
     * Los pisos del conjunto (el conteo que publica el listado).
     */
    public function viewFloorsOf(User $user, ?int $complexId): bool
    {
        return $this->allows($user, ComplexPermission::FLOOR_VIEW, $complexId);
    }

    /**
     * Generacion asistida de pisos del edificio.
     */
    public function createFloors(User $user, Building $building): bool
    {
        return $this->allows($user, ComplexPermission::FLOOR_CREATE, $this->complexIdOf($building));
    }

    /**
     * El permiso del catalogo resuelto en el conjunto.
     *
     * Sin conjunto resuelto no hay nada que conceder (spec S126).
     */
    private function allows(User $user, ComplexPermission $permission, ?int $complexId): bool
    {
        if ($complexId === null) {
            return false;
        }

        return PermissionService::has($user, $permission, $complexId);
    }

    /**
     * El conjunto del edificio.
     */
    private function complexIdOf(Building $building): ?int
    {
        $complexId = $building->residential_complex_id;

        return $complexId === null ? null : (int) $complexId;
    }
}
