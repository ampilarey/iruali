<?php

namespace App\Business\Billing;

use App\Models\SellerAdjustment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A charge for a Business tools feature (docs/BUSINESS_TOOLS_BUILD.md, part 1): one month of a monthly
 * feature, or a one-time feature's fee. Taken from the shop's next payout through its
 * SellerAdjustment, or paid by transfer and recorded by an admin; waived or void otherwise.
 */
class ShopFeatureCharge extends Model
{
    public const DUE = 'due';

    public const PAID = 'paid';

    public const WAIVED = 'waived';

    public const VOID = 'void';

    protected $fillable = ['shop_id', 'shop_feature_id', 'feature', 'period_from', 'period_to', 'amount', 'gst_amount', 'status', 'due_on', 'paid_on', 'paid_by', 'seller_adjustment_id', 'reference', 'receipt_sequence', 'receipt_number', 'receipt_details', 'warned_at', 'recorded_by'];

    protected $casts = [
        'period_from' => 'date',
        'period_to' => 'date',
        'amount' => 'decimal:2',
        'gst_amount' => 'decimal:2',
        'due_on' => 'date',
        'paid_on' => 'date',
        'warned_at' => 'datetime',
        'receipt_details' => 'array',
    ];

    /** @return BelongsTo<User, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(User::class, 'shop_id');
    }

    /** @return BelongsTo<ShopFeature, $this> */
    public function shopFeature(): BelongsTo
    {
        return $this->belongsTo(ShopFeature::class);
    }

    /** @return BelongsTo<SellerAdjustment, $this> */
    public function adjustment(): BelongsTo
    {
        return $this->belongsTo(SellerAdjustment::class, 'seller_adjustment_id');
    }

    public function name(): string
    {
        return (string) (config('business.features.'.$this->feature.'.name') ?? $this->feature);
    }

    /** "1 Jan – 31 Jan 2027", or "one-time" */
    public function periodLabel(): string
    {
        if ($this->period_to === null) {
            return __('one-time');
        }

        return $this->period_from->format('j M').' – '.$this->period_to->format('j M Y');
    }

    /**
     * The last day it may stay unpaid before its feature turns read-only: the grace days after its due
     * day, or later while its feature has more time (ShopFeature::$grace_until: an admin switched it on
     * while a fee was unpaid, or the shop was suspended).
     */
    public function lastDay(): \Carbon\CarbonInterface
    {
        $last = $this->due_on->copy()->addDays((int) config('business.grace_days', 14));
        $grace = $this->shopFeature?->grace_until;

        return $grace !== null && $grace->gt($last) ? $grace->copy()->startOfDay() : $last;
    }

    /** The day "turns read-only in three days" is sent: three days before the day it would turn read-only */
    public function warnFrom(): \Carbon\CarbonInterface
    {
        return $this->lastDay()->copy()->addDay()->subDays(3);
    }
}
