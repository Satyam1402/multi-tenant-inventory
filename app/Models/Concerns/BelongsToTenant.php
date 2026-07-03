<?php

namespace App\Models\Concerns;

use App\Models\Scopes\TenantScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Attach to any model that has a `tenant_id` column to make every query
 * (all/find/where/paginate/...) automatically scoped to the current tenant,
 * and to auto-fill tenant_id on create.
 */
trait BelongsToTenant
{
    protected static function bootBelongsToTenant(): void
    {
        static::addGlobalScope(new TenantScope());

        static::creating(function ($model) {
            if (empty($model->tenant_id) && app()->bound('tenant_id') && app('tenant_id')) {
                $model->tenant_id = app('tenant_id');
            }
        });
    }

    /**
     * Escape hatch for cross-tenant queries (e.g. super-admin reporting).
     */
    public function scopeWithoutTenant(Builder $query): Builder
    {
        return $query->withoutGlobalScope(TenantScope::class);
    }
}
