<?php

namespace App\Business\Billing;

use App\Business\Support\Num;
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

    /**
     * Features that are never charged for: `people` has no price of its own, and `connections` stays free
     * (docs/BUSINESS_TOOLS_PLAN.md: every connected business brings another business onto iruali).
     */
    public const FREE = ['people', 'connections'];

    protected $fillable = ['shop_id', 'feature', 'state', 'billing', 'price', 'trial_until', 'billing_from', 'billed_until', 'held_at', 'grace_until', 'asked_at', 'note', 'changed_by'];

    protected $casts = [
        'turned_off_at' => 'datetime',
        'price' => 'decimal:2',
        'trial_until' => 'date',
        'billing_from' => 'date',
        'billed_until' => 'date',
        'held_at' => 'datetime',
        'grace_until' => 'date',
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

    /** It has a price (whether or not it is charged now) */
    public function charged(): bool
    {
        return $this->billing !== null && Num::toInt((string) $this->price, Num::MONEY) > 0 && ! in_array($this->feature, self::FREE, true);
    }

    /**
     * Whether fees run for it now: it has a price and is on. One that is off, set read-only by an admin,
     * or read-only because a fee went unpaid is not charged for that time.
     */
    public function chargeable(): bool
    {
        return $this->charged() && $this->state === self::ON;
    }

    /** Switched off, but still readable and downloadable until this moment (BusinessAccess::KEEP_DAYS); null otherwise */
    public function readableUntil(): ?\Carbon\CarbonInterface
    {
        $until = $this->state === self::OFF ? $this->turned_off_at?->copy()->addDays(BusinessAccess::KEEP_DAYS) : null;

        return $until !== null && $until->isFuture() ? $until : null;
    }

    /** On a trial now: nothing is charged up to and including trial_until */
    public function onTrial(): bool
    {
        return $this->trial_until !== null && $this->trial_until->copy()->endOfDay()->isFuture();
    }

    /**
     * The first day it is charged for (BusinessBilling): the day it started to be charged for, or the day
     * after its trial, whichever is later; null when it has never started to be charged for.
     */
    public function firstChargeDay(): ?\Carbon\CarbonInterface
    {
        $start = $this->billing_from?->copy()->startOfDay();
        if ($start === null) {
            return null;
        }
        $afterTrial = $this->trial_until?->copy()->addDay()->startOfDay();

        return $afterTrial !== null && $afterTrial->gt($start) ? $afterTrial : $start;
    }

    /**
     * The first day of the next month a monthly feature is charged for: the day after the months already
     * charged, but never before firstChargeDay() (a trial given, or on again after being read-only or off).
     */
    public function nextChargeOn(): ?\Carbon\CarbonInterface
    {
        $start = $this->firstChargeDay();
        if ($start === null || $this->billed_until === null) {
            return $start;
        }
        $next = $this->billed_until->copy()->addDay()->startOfDay();

        return $next->lt($start) ? $start : $next;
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
