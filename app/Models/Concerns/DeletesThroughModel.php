<?php

namespace App\Models\Concerns;

use App\Models\Builders\AuditableDeleteBuilder;

/**
 * Deletes the rows of a model through the model.
 *
 * A mass delete (`Model::query()->delete()`, `$relation->delete()`) goes
 * straight to the database and does not fire the model events, so the rows
 * and everything the database removes with them disappear without leaving
 * their trail (spec §1.6, spec S105). This builder removes every row
 * through the model, so the promise of the trail does not depend on how the
 * delete was written.
 *
 * The trait is shared: a model that is not audited itself can still need
 * the deletion through the model, because the rows it owns are audited.
 */
trait DeletesThroughModel
{
    /**
     * The builder of the model.
     */
    public function newEloquentBuilder($query): AuditableDeleteBuilder
    {
        return new AuditableDeleteBuilder($query);
    }

    /**
     * Delete the row of the model.
     *
     * The deletion of a single row goes straight to the database: the mass
     * delete of the builder removes the rows one by one through the model (so
     * each one leaves its trail), and this method is what keeps that promise
     * from calling itself again.
     */
    protected function performDeleteOnModel()
    {
        $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->delete();

        $this->exists = false;
    }
}
