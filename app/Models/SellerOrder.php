<?php

namespace App\Models;

use App\Enums\SellerOrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One shop's part of a customer order: its fulfilment status and tracking, and what the shop earns.
 */
class SellerOrder extends Model
{
    /** Delivery details a shop (or admin) can record on a part. */
    public const TRACKING_FIELDS = ['courier', 'tracking_number', 'tracking_url', 'vessel_or_flight', 'expected_delivery_date'];

    protected static function booted(): void
    {
        // Moved on: the shop's Telegram "New order" messages say so (TelegramCards), after the commit
        static::updated(function (SellerOrder $part) {
            if ($part->wasChanged('status') && \App\Services\Telegram::configured()
                && \App\Models\TelegramMessage::where('card', \App\Services\Telegram\TelegramCards::partKey($part))->exists()) {
                \App\Jobs\RefreshTelegramCard::dispatch($part->id)->afterCommit();
            }
        });
    }

    protected $fillable = [
        'order_id', 'seller_id', 'status', 'tracking_note', 'shipped_at', 'out_for_delivery_at', 'delivered_at',
        'courier', 'tracking_number', 'tracking_url', 'vessel_or_flight', 'expected_delivery_date',
        'subtotal', 'commission_rate', 'commission_amount', 'seller_earnings', 'payout_id',
    ];

    protected $casts = [
        'shipped_at' => 'datetime',
        'out_for_delivery_at' => 'datetime',
        'delivered_at' => 'datetime',
        'cancelled_alone_at' => 'datetime', // this part alone was cancelled (FulfilmentService::cancelPart())
        'cancelled_refund' => 'decimal:2',
        'expected_delivery_date' => 'date',
        'subtotal' => 'decimal:2',
        'commission_rate' => 'decimal:2',
        'commission_amount' => 'decimal:2',
        'seller_earnings' => 'decimal:2',
        'delivery_surcharge' => 'decimal:2',
        'delivery_fee' => 'decimal:2',
        'delivery_fee_to_shop' => 'boolean',
        'pickup_code_attempts' => 'integer',
        'pickup_ready_at' => 'datetime',
        'pickup_collected_at' => 'datetime',
        // GST as it was when the order was placed (App\Services\GstService)
        'gst_registered' => 'boolean',
        'gst_rate' => 'decimal:2',
        'gst_taxable' => 'decimal:2',
        'gst_amount' => 'decimal:2',
        'commission_gst' => 'decimal:2',
        'gst_captured_at' => 'datetime',
        'invoice_sequence' => 'integer',
        'invoiced_at' => 'datetime',
        'gst_reversed_at' => 'datetime',
        // The booking fee of a pre-order paid in two parts: its own invoice (App\Services\GstService)
        'deposit_amount' => 'decimal:2',
        'deposit_gst' => 'decimal:2',
        'deposit_invoice_sequence' => 'integer',
        'deposit_invoiced_at' => 'datetime',
        'deposit_reversed_at' => 'datetime',
        'deposit_kept_at' => 'datetime',
        'deposit_commission' => 'decimal:2',
        'deposit_commission_gst' => 'decimal:2',
        // Pre-order items waiting for their stock (App\Services\PreorderService)
        'awaiting_stock' => 'boolean',
        'preorder_ship_date' => 'date',
        'late_start_alerted_at' => 'datetime',
        'overdue_alerted_at' => 'datetime',
        'stock_arrived_at' => 'datetime',
    ];

    /** The customer's pickup code is never serialised (the shop must ask the customer for it). */
    protected $hidden = ['pickup_code'];

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<User, $this> */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    /** @return BelongsTo<SellerPayout, $this> */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(SellerPayout::class, 'payout_id');
    }

    /** @return HasMany<ReturnRequest, $this> */
    public function returnRequests(): HasMany
    {
        return $this->hasMany(ReturnRequest::class);
    }

    /**
     * The order's items that belong to this shop.
     */
    public function items()
    {
        return $this->order->items()->whereHas('product', fn ($q) => $q->withTrashed()->where('seller_id', $this->seller_id));
    }

    public function shopName(): string
    {
        return $this->seller ? ($this->seller->business_name ?: $this->seller->name) : 'iruali';
    }

    /**
     * Where the shop's money for this part stands:
     * cancelled → none; paid_out → in a payout; processing → in a payout batch not yet paid;
     * available → delivered and the customer has paid; pending → not yet.
     */
    public function earningsState(): string
    {
        if ($this->status === 'cancelled') {
            return 'cancelled';
        }
        if ($this->payout_id) {
            return $this->payout && ! $this->payout->isPaid() ? 'processing' : 'paid_out';
        }

        return $this->status === 'delivered' && $this->order?->payment_status === 'paid' ? 'available' : 'pending';
    }

    /**
     * Parts whose earnings can go into a payout now.
     */
    public function scopePayable($query)
    {
        return $query->whereNull('payout_id')
            ->where('status', 'delivered')
            ->where('seller_earnings', '>', 0)
            ->whereHas('order', fn ($o) => $o->where('payment_status', 'paid'));
    }

    public function getStatusBadgeAttribute(): string
    {
        return SellerOrderStatus::badgeFor($this->status);
    }

    public function statusEnum(): ?SellerOrderStatus
    {
        return SellerOrderStatus::tryFrom((string) $this->status);
    }

    public function hasTrackingDetails(): bool
    {
        return filled($this->courier) || filled($this->tracking_number) || filled($this->tracking_url)
            || filled($this->vessel_or_flight) || $this->expected_delivery_date !== null;
    }

    /**
     * The delivery details in one line, for texts and emails: courier and number, boat or flight,
     * expected date, link; or the free-text note from before these fields existed.
     */
    public function trackingSummary(): string
    {
        $bits = [];
        if ($this->courier || $this->tracking_number) {
            $bits[] = trim($this->courier.' '.$this->tracking_number);
        }
        if ($this->vessel_or_flight) {
            $bits[] = $this->vessel_or_flight;
        }
        if ($this->expected_delivery_date) {
            $bits[] = __('expected :date', ['date' => $this->expected_delivery_date->translatedFormat('j M')]);
        }
        if ($this->tracking_url) {
            $bits[] = $this->tracking_url;
        }
        if (! $bits && $this->tracking_note) {
            $bits[] = $this->tracking_note;
        }

        return implode(' · ', $bits);
    }

    /**
     * The message thread between the customer, this shop and iruali support about this part.
     *
     * @return HasOne<Conversation, $this>
     */
    public function conversation(): HasOne
    {
        return $this->hasOne(Conversation::class, 'seller_order_id');
    }

    /** @return HasMany<Dispute, $this> */
    public function disputes(): HasMany
    {
        return $this->hasMany(Dispute::class);
    }

    /**
     * The shop's items as the customer paid for them: subtotal less what the shop funded
     * (multi-buy offers, its discount code). Commission and earnings are worked out on this.
     */
    /**
     * Parts a shop sees (Order::scopeShownToShops()).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<SellerOrder>  $query
     * @return \Illuminate\Database\Eloquent\Builder<SellerOrder>
     */
    public function scopeShownToShop($query)
    {
        return $query->whereHas('order', fn ($q) => $q->shownToShops());
    }

    public function netSubtotal(): float
    {
        return round((float) $this->subtotal - (float) $this->shop_discount, 2);
    }

    /**
     * What the customer actually paid for this shop's items: after the shop's discounts and the
     * items' share of the iruali voucher and points (OrderItem::paidTotal()).
     */
    public function paidSubtotal(): float
    {
        return round($this->items()->get()->sum(fn (OrderItem $item) => $item->paidTotal()), 2);
    }

    // ---- Pick up from the shop ------------------------------------------------------------

    public const METHOD_DELIVER = 'deliver';

    public const METHOD_PICKUP = 'pickup';

    /** Wrong pickup codes a shop may enter before only iruali can confirm the collection. */
    public const MAX_PICKUP_ATTEMPTS = 5;

    /**
     * The customer collects this part from the shop instead of having it delivered.
     */
    public function isPickup(): bool
    {
        return $this->delivery_method === self::METHOD_PICKUP;
    }

    /**
     * Waiting at the shop: marked ready, not yet collected (or cancelled).
     */
    public function isReadyForPickup(): bool
    {
        return $this->isPickup() && $this->pickup_ready_at !== null && ! in_array($this->status, ['delivered', 'cancelled'], true);
    }

    public function isCollected(): bool
    {
        return $this->isPickup() && $this->pickup_collected_at !== null;
    }

    /**
     * Too many wrong codes: the shop can no longer confirm the collection itself.
     */
    public function pickupLocked(): bool
    {
        return (int) $this->pickup_code_attempts >= self::MAX_PICKUP_ATTEMPTS;
    }

    /**
     * The shop's goods total after any shop-level discount: what its GST is worked out on (prices
     * include GST). The one place for it; take the shop discount (shop_discount) off here.
     */
    public function taxableGoodsTotal(): float
    {
        return $this->netSubtotal();
    }

    /**
     * What the shop charged for delivering this part itself (its own fee and its bulky-item
     * charges), paid to it with its earnings. 0 when iruali's delivery fee applied (iruali keeps it).
     */
    public function shopDeliveryCharge(): float
    {
        return $this->delivery_fee_to_shop ? round((float) $this->delivery_fee + (float) $this->delivery_surcharge, 2) : 0.0;
    }

    /**
     * The shop's own delivery in a refund of $refund on this part, where up to $goodsCap of it is
     * for the items: what is left over, up to the shop's delivery charge (the rest is iruali's).
     */
    public function deliveryRefundShare(float $refund, float $goodsCap): float
    {
        return round(min(max(0, $refund - $goodsCap), $this->shopDeliveryCharge()), 2);
    }

    /**
     * What the shop's GST is worked out on: its goods after its discounts, plus its own delivery
     * charge. The shop's invoice total.
     */
    public function taxableTotal(): float
    {
        return round($this->taxableGoodsTotal() + $this->shopDeliveryCharge(), 2);
    }

    // ---- Pre-orders -----------------------------------------------------------------------

    /**
     * "Awaiting stock": some of its pre-order items are still waiting for their stock, so the shop
     * can prepare the part but not send it (App\Services\PreorderService).
     */
    public function isAwaitingStock(): bool
    {
        return (bool) $this->awaiting_stock && $this->status !== 'cancelled';
    }
}
