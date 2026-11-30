<?php

namespace App\Policies;

use App\Enums\ComplexPermission;
use App\Models\BuildingFloor;
use App\Models\User;
use App\Services\ComplexContext;
use App\Services\PermissionService;

/**
 * Puertas de los pisos (specs S128-S129, S136-S137).
 *
 * Los pisos son la estructura fisica del conjunto (spec §3.3): edificio,
 * numero de piso (los negativos son sotanos), tipo, nombre y estado. La
 * puerta se reparte con las claves que ya existen (spec S128): `floor.view`
 * para leer, `floor.create` para el alta y la generacion asistida,
 * `floor.edit` para editar y `floor.delete` para desactivar.
 *
 * **El aislamiento es explicito** (spec S137): `building_floors` NO usa el
 * trait `BelongsToComplex`, asi que el conjunto de un piso se resuelve
 * leyendo el edificio del piso (`BuildingFloor::resolveComplexId()`), y la
 * puerta exige ademas que ese conjunto sea **el conjunto activo**: un piso de
 * otro conjunto no se opera ni se ve. Sin conjunto resuelto la puerta no
 * concede nada.
 */
class BuildingFloorPolicy
{
    /**
     * Listado de pisos del conjunto.
     *
     * El conjunto es un argumento opcional para que el idioma del Gate
     * (`Gate::allows('viewAny', BuildingFloor::class)`) no rompa con un
     * `TypeError`: un argumento que no sea un conjunto **falla cerrado**.
     */
    public function viewAny(User $user, int|string|null $complexId = null): bool
    {
        return $this->allows($user, ComplexPermission::FLOOR_VIEW, $complexId);
    }

    /**
     * Ficha de un piso.
     */
    public function view(User $user, BuildingFloor $floor): bool
    {
        return $this->allowsForFloor($user, ComplexPermission::FLOOR_VIEW, $floor);
    }

    /**
     * Alta de un piso en el conjunto.
     */
    public function create(User $user, int|string|null $complexId = null): bool
    {
        return $this->allows($user, ComplexPermission::FLOOR_CREATE, $complexId);
    }

    /**
     * Edicion de un piso.
     */
    public function update(User $user, BuildingFloor $floor): bool
    {
        return $this->allowsForFloor($user, ComplexPermission::FLOOR_EDIT, $floor);
    }

    /**
     * Baja de un piso: es una **desactivacion** (`status = inactive`), nunca
     * un borrado (spec S130, S138).
     */
    public function disable(User $user, BuildingFloor $floor): bool
    {
        return $this->allowsForFloor($user, ComplexPermission::FLOOR_DELETE, $floor);
    }

    /**
     * Edicion de un piso del conjunto (la consulta de la pantalla: "este
     * actor puede editar algun piso de este conjunto").
     */
    public function edit(User $user, int|string|null $complexId = null): bool
    {
        return $this->allows($user, ComplexPermission::FLOOR_EDIT, $complexId);
    }

    /**
     * Desactivar un piso del conjunto (tambien al crearlo desactivado).
     */
    public function deactivate(User $user, int|string|null $complexId = null): bool
    {
        return $this->allows($user, ComplexPermission::FLOOR_DELETE, $complexId);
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
     * El permiso sobre un piso del conjunto.
     *
     * El recurso tiene que ser del **conjunto activo**: el aislamiento de
     * los pisos es explicito (spec S137), asi que la puerta no descansa
     * solo en el ambito global: un piso de otro conjunto no se opera ni se
     * ve.
     */
    private function allowsForFloor(User $user, ComplexPermission $permission, BuildingFloor $floor): bool
    {
        $complexId = $this->complexIdOf($floor);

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
     * El conjunto del piso.
     *
     * Se resuelve **leyendo el edificio del piso** (spec S137): la tabla de
     * pisos no lleva el ambito global de `BelongsToComplex`.
     */
    private function complexIdOf(BuildingFloor $floor): ?int
    {
        $complexId = $floor->resolveComplexId();

        return $complexId === null ? null : (int) $complexId;
    }
}
