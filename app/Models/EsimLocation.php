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

    /** The country's flag as an emoji (two regional-indicator letters); a globe for a region or anything else. */
    public function flag(): string
    {
        $code = strtoupper((string) $this->code);
        if ($this->isRegion() || ! preg_match('/^[A-Z]{2}$/', $code)) {
            return "\u{1F30D}";
        }

        return mb_chr(0x1F1E6 + ord($code[0]) - 65).mb_chr(0x1F1E6 + ord($code[1]) - 65);
    }

    public function isRegion(): bool
    {
        return $this->type === 2;
    }
}
