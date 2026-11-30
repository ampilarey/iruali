<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One plan eSIM Access offers (kept by EsimCatalogue::sync()): data, days, where it works and its
 * wholesale price in 1/10,000 of a US dollar. What customers pay is worked out by EsimPricing.
 */
class EsimPackage extends Model
{
    protected $casts = [
        'price' => 'integer', 'retail_price' => 'integer', 'volume' => 'integer', 'duration' => 'integer',
        'data_type' => 'integer', 'active_type' => 'integer', 'sms_status' => 'integer', 'support_topup_type' => 'integer',
        'networks' => 'array', 'enabled' => 'boolean', 'available' => 'boolean', 'synced_at' => 'datetime',
    ];

    /** @return BelongsTo<EsimLocation, $this> */
    public function destination(): BelongsTo
    {
        return $this->belongsTo(EsimLocation::class, 'location_code', 'code');
    }

    /**
     * Plans that can be sold: still offered by eSIM Access and not switched off by the admin.
     *
     * @param  Builder<EsimPackage>  $query
     * @return Builder<EsimPackage>
     */
    public function scopeSellable(Builder $query): Builder
    {
        return $query->where('available', true)->where('enabled', true);
    }

    /** Wholesale price in US dollars. */
    public function costUsd(): float
    {
        return round($this->price / 10000, 4);
    }

    /** A daily amount (for as many days as the customer picks) rather than one total. */
    public function isDaily(): bool
    {
        return $this->data_type !== 1;
    }

    public function canTopUp(): bool
    {
        return in_array($this->support_topup_type, [2, 3], true);
    }

    /** "1 GB", "500 MB". */
    public function dataLabel(): string
    {
        $gb = $this->volume / 1073741824;
        if ($gb >= 1) {
            return rtrim(rtrim(number_format($gb, 1), '0'), '.').' GB';
        }

        return (int) round($this->volume / 1048576).' MB';
    }
}
