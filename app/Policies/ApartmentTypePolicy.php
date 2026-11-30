<?php

namespace App\Policies;

use App\Enums\ComplexPermission;
use App\Models\ApartmentType;
use App\Models\User;
use App\Services\ComplexContext;
use App\Services\PermissionService;

/**
 * Puertas de las tipologias de apartamentos (specs S128-S129, S133-S134).
 *
 * Las tipologias son valores de referencia de la estructura fisica: la
 * matriz §1.3 reserva la gestion de la estructura fisica ("Gestionar
 * torres, pisos, tipologias") al administrador del conjunto, asi que la
 * puerta se reparte con las claves que ya existen (spec S128):
 * `building.view` para leer, `building.create` para el alta,
 * `building.edit` para editar y `building.delete` para desactivar. No hay
 * claves nuevas en el catalogo.
 *
 * El permiso decide con `PermissionService::has()` sobre el conjunto del
 * recurso: la tipologia tiene su propio modelo con `BelongsToComplex`, asi
 * que su conjunto sale de `residential_complex_id`. Sin conjunto resuelto la
 * puerta no concede nada, y un recurso de otro conjunto no se opera ni se
 * ve (spec S134).
 */
class ApartmentTypePolicy
{
    /**
     * Listado de tipologias del conjunto.
     *
     * El conjunto es un argumento opcional para que el idioma del Gate
     * (`Gate::allows('viewAny', ApartmentType::class)`) no rompa con un
     * `TypeError`: un argumento que no sea un conjunto **falla cerrado**.
     */
    public function viewAny(User $user, int|string|null $complexId = null): bool
    {
        return $this->allows($user, ComplexPermission::BUILDING_VIEW, $complexId);
    }

    /**
     * Ficha de una tipologia.
     */
    public function view(User $user, ApartmentType $apartmentType): bool
    {
        return $this->allowsForApartmentType($user, ComplexPermission::BUILDING_VIEW, $apartmentType);
    }

    /**
     * Alta de una tipologia en el conjunto.
     */
    public function create(User $user, int|string|null $complexId = null): bool
    {
        return $this->allows($user, ComplexPermission::BUILDING_CREATE, $complexId);
    }

    /**
     * Edicion de una tipologia.
     */
    public function update(User $user, ApartmentType $apartmentType): bool
    {
        return $this->allowsForApartmentType($user, ComplexPermission::BUILDING_EDIT, $apartmentType);
    }

    /**
     * Baja de una tipologia: es una **desactivacion** (`status = inactive`),
     * nunca un borrado (spec S130, S135).
     */
    public function disable(User $user, ApartmentType $apartmentType): bool
    {
        return $this->allowsForApartmentType($user, ComplexPermission::BUILDING_DELETE, $apartmentType);
    }

    /**
     * Edicion de una tipologia del conjunto (la consulta de la pantalla:
     * "este actor puede editar alguna tipologia de este conjunto").
     */
    public function edit(User $user, int|string|null $complexId = null): bool
    {
        return $this->allows($user, ComplexPermission::BUILDING_EDIT, $complexId);
    }

    /**
     * Desactivar una tipologia del conjunto (tambien al crearla desactivada).
     */
    public function deactivate(User $user, int|string|null $complexId = null): bool
    {
        return $this->allows($user, ComplexPermission::BUILDING_DELETE, $complexId);
    }

    /**
     * El permiso del catalogo resuelto en el conjunto.
     *
     * Sin conjunto resuelto no hay nada que conceder (spec S126), y un
     * argumento que no sea un conjunto tampoco: falla cerrado.
     */
    private function allows(User $user, ComplexPermission $permission, int|string|null $complexId): bool
    {
        if (! is_int($complexId)) {
            return false;
        }

        return PermissionService::has($user, $permission, $complexId);
    }

    /**
     * El permiso sobre una tipologia del conjunto.
     *
     * El recurso tiene que ser del **conjunto activo**: el ambito global ya
     * lo limita, pero la puerta no descansa solo en el (defensa en
     * profundidad): una tipologia de otro conjunto no se opera ni se ve.
     */
    private function allowsForApartmentType(User $user, ComplexPermission $permission, ApartmentType $apartmentType): bool
    {
        $complexId = $this->complexIdOf($apartmentType);

        if ($complexId === null) {
            return false;
        }

        $active = ComplexContext::getCurrentComplexId();

        if ($active === null || (int) $active !== $complexId) {
            return false;
        }

        return $this->allows($user, $permission, $complexId);
    }

    /**
     * El conjunto de la tipologia.
     */
    private function complexIdOf(ApartmentType $apartmentType): ?int
    {
        $complexId = $apartmentType->residential_complex_id;

        return $complexId === null ? null : (int) $complexId;
    }
}
