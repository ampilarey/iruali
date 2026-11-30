<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A destination eSIM Access sells plans for: one country ("IN") or a region ("NA-3").
 */
class EsimLocation extends Model
{
    protected $casts = ['countries' => 'array', 'available' => 'boolean', 'type' => 'integer'];

    /** @return HasMany<EsimPackage, $this> */
    public function packages(): HasMany
    {
        return $this->hasMany(EsimPackage::class, 'location_code', 'code');
    }

    public function isRegion(): bool
    {
        return $this->type === 2;
    }
}
