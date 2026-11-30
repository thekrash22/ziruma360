<?php

namespace App\Models;

use App\Enums\ComplexModule;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A module of the complex (its catalog and its configuration).
 *
 * It is an audited domain (spec S117): changing its state (`enabled`) or
 * its settings leaves a trail with the actor, the instant, the complex and
 * the previous and the new value. The complex of the trail is the one of
 * the module itself (`residential_complex_id`).
 */
class ResidentialComplexModule extends Model
{
    use Auditable;
    use HasFactory;

    protected $fillable = [
        'residential_complex_id',
        'module_key',
        'enabled',
        'settings',
    ];

    protected $casts = [
        'module_key' => ComplexModule::class,
        'enabled' => 'boolean',
        'settings' => 'array',
    ];

    /**
     * Get the parent residential complex.
     */
    public function residentialComplex(): BelongsTo
    {
        return $this->belongsTo(ResidentialComplex::class);
    }

    /**
     * Check if the module is enabled.
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Enable the module.
     */
    public function enable(): void
    {
        $this->update(['enabled' => true]);
    }

    /**
     * Disable the module.
     */
    public function disable(): void
    {
        if ($this->module_key->isCore()) {
            throw new \LogicException('A core module is always enabled: it cannot be disabled.');
        }

        $this->update(['enabled' => false]);
    }

    /**
     * Get a setting value.
     */
    public function getSetting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings, $key, $default);
    }

    /**
     * Update a specific setting.
     */
    public function setSetting(string $key, mixed $value): void
    {
        $settings = $this->settings ?? [];
        data_set($settings, $key, $value);
        $this->update(['settings' => $settings]);
    }

    /**
     * Scope: only enabled modules.
     */
    public function scopeEnabled($query)
    {
        return $query->where('enabled', true);
    }

    /**
     * Scope: by module key.
     */
    public function scopeByModule($query, ComplexModule|string $module)
    {
        $key = $module instanceof ComplexModule ? $module->value : $module;

        return $query->where('module_key', $key);
    }
}
