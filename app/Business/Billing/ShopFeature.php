<?php

namespace App\Business\Billing;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One Business tools feature for one shop: on, read-only or off, its price and how it is charged
 * (docs/BUSINESS_TOOLS_BUILD.md, part 1). iruali's own record about the shop, set by an admin: not a
 * shop's own Business tools record, so it is not kept to a shop by OfShop and lives outside
 * app/Business/Models.
 */
class ShopFeature extends Model
{
    public const ON = 'on';

    public const READ_ONLY = 'read_only';

    public const OFF = 'off';

    public const STATES = [self::ON, self::READ_ONLY, self::OFF];

    public const ONE_TIME = 'one_time';

    public const MONTHLY = 'monthly';

    protected $fillable = ['shop_id', 'feature', 'state', 'billing', 'price', 'trial_until', 'billing_from', 'billed_until', 'held_at', 'asked_at', 'note', 'changed_by'];

    protected $casts = [
        'turned_off_at' => 'datetime',
        'price' => 'decimal:2',
        'trial_until' => 'date',
        'billing_from' => 'date',
        'billed_until' => 'date',
        'held_at' => 'datetime',
        'asked_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shop_id');
    }

    /** @return HasMany<ShopFeatureCharge, $this> */
    public function charges(): HasMany
    {
        return $this->hasMany(ShopFeatureCharge::class);
    }

    public function name(): string
    {
        return (string) (config('business.features.'.$this->feature.'.name') ?? $this->feature);
    }

    public function charged(): bool
    {
        return $this->billing !== null && (float) $this->price > 0;
    }

    /**
     * Whether fees run for it now: it has a price, and is on, or read-only only because a fee went
     * unpaid (it is still the shop's). One an admin set to read-only, or off, is not charged.
     */
    public function chargeable(): bool
    {
        return $this->charged() && ($this->state === self::ON || ($this->state === self::READ_ONLY && $this->held_at !== null));
    }

    protected static function booted(): void
    {
        // Switched off: kept readable for BusinessAccess::KEEP_DAYS from now; switched on again: no longer leaving
        static::saving(function (self $row) {
            if ($row->isDirty('state')) {
                $row->turned_off_at = $row->state === self::OFF && $row->getOriginal('state') !== null && $row->getOriginal('state') !== self::OFF ? now() : ($row->state === self::OFF ? $row->turned_off_at : null);
            }
        });
    }
}
