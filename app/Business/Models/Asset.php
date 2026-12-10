<?php

namespace App\Business\Models;

use Illuminate\Database\Eloquent\Builder;

/** A boat, a field or other asset: it goes on trips (harvests) and takes shares like a member. */
class Asset extends BusinessModel
{
    public const KINDS = ['boat', 'field', 'other'];

    protected $table = 'biz_assets';

    protected $fillable = ['name', 'kind', 'share_plan', 'archived'];

    protected $casts = ['share_plan' => 'array', 'archived' => 'boolean'];

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('archived', false);
    }

    /** Share units for a role from the usual plan (the asset's own under "asset"). */
    public function unitsFor(string $role): string
    {
        $plan = (array) $this->share_plan;

        return (string) ($plan[$role] ?? ($role === 'asset' ? 0 : ($plan['crew'] ?? 1)));
    }
}
