<?php

namespace App\Models;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'small_order_fee',
        'credit_due_on',
        'user_id',
        'order_number',
        'status',
        'subtotal',
        'tax_amount',
        'shipping_amount',
        'delivery_fee_shops',
        'discount_amount',
        'total_amount',
        'voucher_code',
        'voucher_discount',
        'loyalty_points_earned', 'loyalty_points_awarded_at', 'loyalty_points_taken_back',
        'points_redeemed',
        'points_redeemed_discount',
        'shipping_address',
        'shipping_city',
        'shipping_state',
        'shipping_zip',
        'shipping_country',
        'shipping_phone',
        'delivery_zone',
        'boat',
        'billing_address',
        'payment_method',
        'payment_status',
        'paid_at',
        'refund_status', 'refund_amount', 'refund_reason', 'refund_reference', 'refunded_at',
        'notes',
        'tracking_number',
        'guest_email', 'guest_name', 'guest_token',
        'wallet_amount', 'wallet_refunded_at',
    ];

    protected $casts = [
        'paid_at' => 'datetime',
        'placed_notified_at' => 'datetime',
        'boat' => 'array',
        'payment_link_sent_at' => 'datetime',
        'payment_slip_uploaded_at' => 'datetime',
        'refunded_at' => 'datetime',
        'refund_amount' => 'decimal:2',
        'refund_approved_at' => 'datetime',
        'credit_due_on' => 'date',
        'credit_reminded_at' => 'datetime',
        'credit_overdue_at' => 'datetime',
        'loyalty_points_awarded_at' => 'datetime',
        'subtotal' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'shipping_amount' => 'decimal:2',
        'delivery_fee_shops' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'total_amount' => 'decimal:2',
        'wallet_amount' => 'decimal:2',
        'wallet_refunded_at' => 'datetime',
        // Pre-orders with a booking fee (App\Services\BookingFeeService)
        'deposit_amount' => 'decimal:2',
        'deposit_paid_at' => 'datetime',
        'deposit_refundable_at' => 'datetime',
        'deposit_kept_amount' => 'decimal:2',
        'balance_requested_at' => 'datetime',
        'balance_due_on' => 'date',
        'balance_days' => 'integer',
        'balance_reminded_at' => 'datetime',
        'balance_overdue_at' => 'datetime',
        // Pre-orders paid once the shop confirms (App\Services\PreorderConfirmService)
        'confirm_first' => 'boolean',
        'availability_confirmed_at' => 'datetime',
        'availability_declined_at' => 'datetime',
        'pay_days' => 'integer',
        'pay_due_on' => 'date',
        'pay_reminded_at' => 'datetime',
        'shipping_address' => 'array',
        'billing_address' => 'array',
        'delivery_surcharge' => 'decimal:2',
        'delivery_slot_starts_at' => 'datetime',
        'delivery_slot_ends_at' => 'datetime',
        'is_gift' => 'boolean',
        'gift_hide_prices' => 'boolean',
        // iruali's GST as it was when the order was placed (App\Services\GstService)
        'gst_platform_registered' => 'boolean',
        'gst_rate' => 'decimal:2',
        'delivery_gst' => 'decimal:2',
        'gst_captured_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * One part per shop: its own fulfilment status and the shop's earnings.
     *
     * @return HasMany<SellerOrder, $this>
     */
    public function sellerOrders(): HasMany
    {
        return $this->hasMany(SellerOrder::class);
    }

    /** @return HasMany<PaymentTransaction, $this> */
    public function paymentTransactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class);
    }

    /**
     * Every refund owed on the order, one row each (the refund_* columns are the running summary).
     *
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /** @return HasMany<OrderItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function getFormattedOrderNumberAttribute()
    {
        return sprintf('ORD-%06d', $this->id);
    }

    public function getStatusBadgeAttribute(): string
    {
        return OrderStatus::badgeFor($this->status);
    }

    /** Sent with a boat from a jetty in Greater Malé (App\Support\BoatDelivery). */
    public function isByBoat(): bool
    {
        return ! empty($this->boat['name']);
    }

    /**
     * The status as the customer sees it. "Pending" means nothing to them, so a pending order says
     * whether it still waits for their card payment, or is paid (or placed, paid another way) and
     * waiting for the shop to start on it.
     */
    public function customerStatusLabel(): string
    {
        if ($this->status !== 'pending') {
            return __(\App\Support\OrderStatus::label($this->status));
        }
        if ($this->payment_method === 'bml' && $this->awaitingPayment()) {
            return __('Waiting for payment');
        }

        return in_array($this->payment_status, ['paid', 'deposit_paid'], true) ? __('Paid') : __('Order placed');
    }

    /** The badge colour for customerStatusLabel(): green once a pending order is paid. */
    public function customerStatusBadge(): string
    {
        return $this->status === 'pending' && in_array($this->payment_status, ['paid', 'deposit_paid'], true)
            ? 'bg-green-100 text-green-800'
            : $this->status_badge;
    }

    /**
     * The status as an enum case (null for a legacy value the enum does not know).
     */
    public function statusEnum(): ?OrderStatus
    {
        return OrderStatus::tryFrom((string) $this->status);
    }

    public function paymentStatusEnum(): ?PaymentStatus
    {
        return PaymentStatus::tryFrom((string) $this->payment_status);
    }

    public function scopeByUser($query, $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    /**
     * Scope to include only soft deleted orders
     */
    public function scopeOnlyTrashed($query)
    {
        return $query->onlyTrashed();
    }

    /**
     * Scope to include both active and soft deleted orders
     */
    public function scopeWithTrashed($query)
    {
        return $query->withTrashed();
    }

    /**
     * Check if order is soft deleted
     */
    public function isTrashed(): bool
    {
        return $this->trashed();
    }

    /**
     * Restore a soft deleted order
     */
    public function restoreOrder(): bool
    {
        return $this->restore();
    }

    /**
     * Message threads about this order (one per shop).
     *
     * @return HasMany<Conversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * Placed without an account (guest checkout). Guest orders keep their token even after
     * the guest signs up and the order is attached to the new account.
     */
    public function isGuest(): bool
    {
        return $this->user_id === null;
    }

    /**
     * Who the order is for: the account holder, or the guest who gave their details at checkout.
     */
    /** The customer's name, or their phone when they gave none (a pickup ordered with just an SMS code). */
    public function customerName(): ?string
    {
        $name = trim((string) ($this->user->name ?? $this->guest_name));

        return $name !== '' ? $name : ($this->shipping_phone ?: null);
    }

    public function customerEmail(): ?string
    {
        return $this->user->email ?? $this->guest_email;
    }

    /**
     * The guest's order page: a signed link that carries the order's token (only for orders that have one).
     */
    public function guestUrl(string $route = 'show'): ?string
    {
        if (! $this->guest_token) {
            return null;
        }

        return \Illuminate\Support\Facades\URL::signedRoute('guest.orders.'.$route, ['order' => $this->getKey(), 'token' => $this->guest_token]);
    }

    /**
     * The link put in an eSIM's emails and texts: its private page, which opens without signing in (a traveller
     * abroad may get no SMS code), for an account's eSIM as much as a guest's. Older eSIM orders of an account
     * have no private link and open under My Orders.
     */
    public function esimLink(): string
    {
        return $this->guestUrl() ?? route('orders.show', $this);
    }

    /** The top-up page of this eSIM order, through its private link when it has one. */
    public function esimTopUpLink(): string
    {
        return route('esim.topup', array_filter(['order' => $this->getKey(), 'token' => $this->guest_token]));
    }

    /**
     * Where the customer views this order: My Orders for accounts, the signed guest page otherwise.
     */
    public function customerUrl(): string
    {
        return $this->isGuest() && $this->guest_token ? $this->guestUrl() : route('orders.show', $this);
    }

    /**
     * A short fingerprint of what the customer sees change on the order page (status, payment,
     * each shop part, messages): the live order page reloads when it changes.
     */
    public function liveState(): string
    {
        $parts = $this->sellerOrders()->toBase()->orderBy('id')->get(['id', 'status', 'updated_at'])
            ->map(fn ($part) => $part->id.':'.$part->status.':'.$part->updated_at)->implode('|');
        $messages = \App\Models\Message::query()->whereIn('conversation_id', \App\Models\Conversation::where('order_id', $this->id)->select('id'))->max('id');

        return substr(sha1($this->status.'|'.$this->payment_status.'|'.$this->refund_status.'|'.$parts.'|'.$messages), 0, 16);
    }

    /**
     * May the shops prepare and send it? Paid (or its booking fee paid), or paid on delivery: cash on
     * delivery or pay later. A card or bank-transfer order still waiting for its money may not: moved on,
     * it could no longer be paid or cancelled, and the unpaid-order clean-up would skip it.
     */
    public function mayBeFulfilled(): bool
    {
        return in_array($this->payment_status, ['paid', 'deposit_paid'], true)
            || in_array($this->payment_method, [\App\Services\ManualPaymentService::COD, \App\Services\CreditService::METHOD], true);
    }

    /**
     * Orders a shop sees: not a card order still waiting for its payment (it is announced to nobody
     * until paid, OrderService::waitsForCardPayment(), and is cancelled if it never is).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Order>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Order>
     */
    public function scopeShownToShops($query)
    {
        return $query->where(fn ($q) => $q->where('payment_method', '!=', 'bml')->orWhere('confirm_first', true)->orWhereIn('payment_status', ['paid', 'deposit_paid']));
    }

    /** The same test as scopeShownToShops() for one order: a shop may open it (its page, slip, invoice, thread). */
    public function isShownToShops(): bool
    {
        return $this->payment_method !== 'bml' || (bool) $this->confirm_first || in_array($this->payment_status, ['paid', 'deposit_paid'], true);
    }

    /** Statuses after which nothing changes for the customer any more (the page stops checking). */
    public function isSettled(): bool
    {
        return in_array($this->status, ['delivered', 'cancelled', 'refunded'], true);
    }

    /**
     * The delivery charge without the small-order fee (both are in shipping_amount).
     */
    public function deliveryCharge(): float
    {
        return round(max(0, (float) $this->shipping_amount - (float) $this->small_order_fee), 2);
    }

    /**
     * The signed "rate your order" link (delivered email, order page); works without signing in.
     */
    public function feedbackUrl(): string
    {
        return \Illuminate\Support\Facades\URL::temporarySignedRoute('orders.feedback', now()->addDays(60), ['order' => $this->getKey()]);
    }

    /** @return \Illuminate\Database\Eloquent\Relations\HasOne<OrderFeedback, $this> */
    public function feedback(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(OrderFeedback::class);
    }

    public function customerReceiptUrl(): string
    {
        return $this->isGuest() && $this->guest_token ? $this->guestUrl('receipt') : route('orders.receipt', $this);
    }

    // ---- Wallet and gift cards ------------------------------------------------------------

    /**
     * What the card (or bank transfer) pays: the amount due while unpaid, the card's share once paid.
     * A booking-fee order is paid in two parts: first the booking fee less the wallet's share, then
     * the balance (App\Services\BookingFeeService).
     */
    public function cardAmount(): float
    {
        if ($this->hasBookingFee() && $this->payment_status !== 'paid') {
            return $this->payment_status === 'deposit_paid'
                ? $this->balanceAmount()
                : round(max(0, (float) $this->deposit_amount - (float) $this->wallet_amount), 2);
        }

        return round(max(0, (float) $this->total_amount - (float) $this->wallet_amount), 2);
    }

    /**
     * What has been paid by card or bank transfer so far (the wallet's share not counted).
     */
    public function cardPaid(): float
    {
        return match (true) {
            $this->payment_status === 'paid' => round(max(0, (float) $this->total_amount - (float) $this->wallet_amount), 2),
            $this->hasBookingFee() && $this->payment_status === 'deposit_paid' => round(max(0, (float) $this->deposit_amount - (float) $this->wallet_amount), 2),
            default => 0.0,
        };
    }

    /**
     * Still waiting for money from the customer: an unpaid order that is pending, or a booking-fee
     * order whose balance has been asked for (its stock arrived) and is not paid yet. A pre-order
     * paid once the shop confirms waits for money only once the shop has confirmed it.
     */
    public function awaitingPayment(): bool
    {
        if ($this->status === 'cancelled' || $this->payment_status === 'paid' || $this->awaitingConfirmation()) {
            return false;
        }

        return $this->payment_status === 'deposit_paid' ? $this->balanceDue() : $this->status === 'pending';
    }

    // ---- Pre-orders with a booking fee (App\Services\BookingFeeService) -------------------------

    /** Paid in two parts: the booking fee at checkout, the balance when the stock arrives. */
    public function hasBookingFee(): bool
    {
        return $this->deposit_amount !== null && (float) $this->deposit_amount > 0;
    }

    /** The booking fee has been paid (and maybe the balance too). */
    public function bookingFeePaid(): bool
    {
        return $this->hasBookingFee() && in_array($this->payment_status, ['deposit_paid', 'paid'], true);
    }

    /** The order total less the booking fee: paid before delivery. */
    public function balanceAmount(): float
    {
        return $this->hasBookingFee() ? round(max(0, (float) $this->total_amount - (float) $this->deposit_amount), 2) : 0.0;
    }

    /**
     * Days past the expected date after which the order's pre-order items are late (the booking
     * fee is then refunded in full if the customer cancels): as when the order was placed.
     */
    public function preorderLateDays(): int
    {
        $days = (int) $this->items()->where('is_preorder', true)->min('preorder_late_days');

        return $days > 0 ? $days : \App\Services\PreorderService::LATE_AFTER_DAYS;
    }

    /**
     * A pre-order paid once the shop confirms it can get the item, not confirmed (or declined) yet:
     * nothing can be paid meanwhile (App\Services\PreorderConfirmService).
     */
    public function awaitingConfirmation(): bool
    {
        return (bool) $this->confirm_first && $this->availability_confirmed_at === null
            && $this->availability_declined_at === null && $this->status !== 'cancelled';
    }

    /** The stock arrived and the customer has been asked for the balance, not paid yet. */
    public function balanceDue(): bool
    {
        return $this->hasBookingFee() && $this->payment_status === 'deposit_paid'
            && $this->balance_requested_at !== null && in_array($this->status, ['pending', 'processing'], true);
    }

    public function giftCard(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(GiftCard::class);
    }

    /**
     * The travel eSIM this order bought (EsimOrderService), if it is an eSIM order.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne<EsimOrder, $this>
     */
    public function esim(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(EsimOrder::class);
    }

    public function isEsimOrder(): bool
    {
        return $this->relationLoaded('esim') ? $this->esim !== null : $this->esim()->exists();
    }

    public function isGiftCardOrder(): bool
    {
        return $this->relationLoaded('giftCard') ? $this->giftCard !== null : $this->giftCard()->exists();
    }

    /**
     * Leave out orders placed by the smoke-test customer (php artisan iruali:smoke --place-order).
     */
    public function scopeWithoutSmokeTests($query)
    {
        // A guest order has no user: "NULL NOT IN (...)" would drop it, so it is kept by name
        return $query->where(fn ($q) => $q->whereNull('orders.user_id')
            ->orWhereNotIn('orders.user_id', User::query()->where('is_smoke_test', true)->select('id')));
    }

    // ---- Delivery options (areas, Malé time slots, gifts) ----------------------------------

    /**
     * The Malé delivery time slot the customer picked, e.g. "Sat 12 Oct, 09:00–12:00" (null = any time).
     */
    public function deliverySlotLabel(): ?string
    {
        if (! $this->delivery_slot_starts_at) {
            return null;
        }

        return \App\Services\DeliverySlotService::label($this->delivery_slot_starts_at, $this->delivery_slot_ends_at);
    }

    /**
     * Where the delivery fee was charged for: Greater Malé, an atoll or other islands (null when
     * everything was picked up). Orders from before areas existed fall back to their zone.
     */
    public function deliveryAreaLabel(): ?string
    {
        $area = $this->delivery_area ?? $this->delivery_zone;

        return $area ? app(\App\Services\DeliveryService::class)->areaLabel($area) : null;
    }

    public function isGift(): bool
    {
        return (bool) $this->is_gift;
    }
}
