<?php

namespace App\Services\Esim;

use App\Models\Category;
use App\Models\EsimOrder;
use App\Models\EsimPackage;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Models\Voucher;
use App\Support\OwnShop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Buying a travel eSIM (docs/ESIM_PLAN.md, step 2). Like a gift card, it is bought as an order with
 * one line, paid by card through BML, or by bank transfer while the card gateway is off (payWith()); the
 * eSIM is bought from eSIM Access when that order is paid (EsimProvisioner): at once for a card, and when
 * an admin confirms the transfer otherwise. The order's seller is iruali's own shop (OwnShop).
 */
class EsimOrderService
{
    public function __construct(protected EsimPricing $pricing) {}

    /** eSIMs can be bought: switched on, the keys are there and iruali's own shop is chosen. */
    public static function selling(): bool
    {
        return (bool) Setting::get('esim_enabled') && EsimAccessClient::configured() && OwnShop::get() !== null;
    }

    /**
     * How an eSIM is paid for right now: by card when the card gateway (BML) is on, as the eSIM then
     * arrives within a minute; otherwise by bank transfer when that is on (the eSIM is issued as soon as an
     * admin confirms the transfer); null when neither is.
     */
    public static function payWith(): ?string
    {
        $methods = app(\App\Services\PaymentService::class)->methods();

        return match (true) {
            isset($methods['bml']) => 'bml',
            isset($methods[\App\Services\ManualPaymentService::TRANSFER]) => \App\Services\ManualPaymentService::TRANSFER,
            default => null,
        };
    }

    /**
     * A promo code on an eSIM of this price: the voucher (one marked "for travel eSIMs") and what it takes off.
     * At least MVR 1 is always left to pay by card.
     *
     * @return array{voucher: Voucher, amount: float}
     */
    public function promo(string $code, float $price, ?User $buyer): array
    {
        $voucher = Voucher::where('code', strtoupper(trim($code)))->where('is_active', true)->where('for_esim', true)->first()
            ?? Voucher::where('code', trim($code))->where('is_active', true)->where('for_esim', true)->first();
        $problem = match (true) {
            ! $voucher || ! $voucher->usableBy($buyer?->id) => __('This promo code is not valid for travel eSIMs.'),
            $voucher->valid_from && now()->lt($voucher->valid_from) => __('Voucher not yet valid.'),
            $voucher->valid_until && now()->gt($voucher->valid_until) => __('Voucher expired.'),
            $voucher->max_uses && $voucher->used_count >= $voucher->max_uses => __('Voucher usage limit reached.'),
            $voucher->min_order && $price < (float) $voucher->min_order => __('Order does not meet minimum amount for this voucher.'),
            default => null,
        };
        if ($problem !== null) {
            throw new RuntimeException($problem);
        }
        $amount = $voucher->type === 'percent' ? round($price * min(100, max(0, (float) $voucher->amount)) / 100, 2) : (float) $voucher->amount;
        $amount = round(max(0, min($amount, $price - 1)), 2);
        if ($amount <= 0) {
            throw new RuntimeException(__('This promo code is not valid for travel eSIMs.'));
        }

        return ['voucher' => $voucher, 'amount' => $amount];
    }

    /** The most days a day-pass plan is sold for (eSIM Access's own limit). */
    public const MAX_DAYS = 365;

    /** The numbers of days offered on a day-pass plan. */
    public const DAY_CHOICES = [1, 2, 3, 4, 5, 6, 7, 10, 14, 15, 20, 21, 25, 30, 45, 60, 90, 120, 180, 270, 365];

    /** Day-pass plans are on sale too (Admin → Travel eSIMs): off until the owner has bought one as a test. */
    public static function sellingDaily(): bool
    {
        return self::selling() && (bool) Setting::get('esim_daily_enabled');
    }

    /**
     * Create the (unpaid) order for one eSIM of this plan. The caller sends the buyer to BML.
     *
     * @param  array{name?: ?string, email?: ?string, phone?: ?string}  $contact  a guest's details
     */
    public function purchase(?User $buyer, EsimPackage $package, array $contact = [], bool $preview = false, ?string $promoCode = null, int $days = 1): EsimOrder
    {
        // A day-pass plan is bought for a number of days; a fixed plan has its own
        $days = $package->isDaily() ? $days : 1;
        if ($package->isDaily() && ($days < 1 || $days > self::MAX_DAYS || ! (self::sellingDaily() || $preview))) {
            throw new RuntimeException(__('This plan is no longer available. Please choose another one.'));
        }
        // $preview: an admin's test purchase before selling is switched on
        if (! self::selling() && ! ($preview && EsimAccessClient::configured() && OwnShop::get() !== null)) {
            throw new RuntimeException(__('Travel eSIMs are not on sale right now.'));
        }
        if (! $package->available || ! $package->enabled) {
            throw new RuntimeException(__('This plan is no longer available. Please choose another one.'));
        }
        // iruali's balance at eSIM Access cannot pay for it: not sold (and the team is told), rather than
        // taking the customer's money and refunding it
        $balance = app(EsimCare::class)->balance();
        if ($balance !== null && $balance < $package->costUsd() * $days) {
            app(EsimCare::class)->watchBalance();
            throw new RuntimeException(__('Travel eSIMs are not available right now. Please try again later.'));
        }
        $price = $this->pricing->price($package, $days);
        if ($price <= 0) {
            throw new RuntimeException(__('This plan is no longer available. Please choose another one.'));
        }

        $list = $price;
        $promo = filled($promoCode) ? $this->promo((string) $promoCode, $price, $buyer) : null;

        return DB::transaction(function () use ($buyer, $package, $contact, $list, $promo, $days) {
            $discount = 0.0;
            if ($promo) {
                // Used up with the row locked, so the last use can't be taken twice
                $voucher = Voucher::whereKey($promo['voucher']->id)->lockForUpdate()->first();
                if (! $voucher || ! $voucher->is_active || ($voucher->max_uses && $voucher->used_count >= $voucher->max_uses)) {
                    throw new RuntimeException(__('Voucher usage limit reached.'));
                }
                $voucher->increment('used_count');
                $discount = $promo['amount'];
            }
            $price = round($list - $discount, 2);
            $order = Order::create([
                'user_id' => $buyer?->id,
                'guest_email' => $buyer ? null : mb_strtolower(trim((string) ($contact['email'] ?? ''))),
                'guest_name' => $buyer ? null : trim((string) ($contact['name'] ?? '')),
                'guest_token' => Str::random(40), // every eSIM has a private link: abroad, a sign-in code by SMS may never arrive
                'order_number' => $this->orderNumber(),
                'status' => 'pending',
                'total_amount' => $price,
                'shipping_amount' => 0,
                'delivery_zone' => null,
                'payment_method' => self::payWith() ?? 'bml',
                'loyalty_points_earned' => 0,
                'points_redeemed' => 0,
                'points_redeemed_discount' => 0,
                'voucher_code' => $promo ? $promo['voucher']->code : null,
                'voucher_discount' => $discount,
                'shipping_address' => __('Travel eSIM (sent by email)'),
                'shipping_city' => '-',
                'shipping_state' => '-',
                'shipping_zip' => null,
                'shipping_country' => 'Maldives',
                'shipping_phone' => $buyer?->phone ?: ($contact['phone'] ?? null),
            ]);
            $order->items()->create(['product_id' => $this->product()->id, 'quantity' => 1, 'price' => $list, 'variant_name' => mb_substr($package->name.($package->isDaily() ? ' × '.trans_choice(':count day|:count days', $days, ['count' => $days]) : ''), 0, 190)]);

            $esim = new EsimOrder;
            $esim->forceFill([
                'order_id' => $order->id, 'user_id' => $buyer?->id,
                'package_code' => $package->package_code, 'slug' => $package->slug, 'package_name' => $package->name,
                'location_code' => $package->location_code, 'location_name' => $package->destination?->name,
                'volume' => $package->volume, 'duration' => $package->isDaily() ? $days : $package->duration, 'data_type' => $package->data_type,
                'period_num' => $package->isDaily() ? $days : null,
                'active_type' => $package->active_type, 'can_top_up' => $package->canTopUp(),
                'price' => $price, 'cost_units' => $package->price * $days, 'usd_rate' => EsimPricing::usdRate(), 'cost' => $this->pricing->cost($package, $days),
                'transaction_id' => 'IR'.$order->id.'-'.Str::upper(Str::random(10)),
                'status' => EsimOrder::AWAITING_PAYMENT,
            ])->save();

            return $esim;
        });
    }

    /**
     * Create the (unpaid) order for a top-up of an eSIM bought earlier. $plan is one of the top-up
     * plans eSIM Access offers for that eSIM (EsimAccessClient::topUpPackages()).
     *
     * @param  array<string, mixed>  $plan
     */
    public function purchaseTopUp(EsimOrder $esim, array $plan): EsimOrder
    {
        $units = (int) ($plan['price'] ?? 0);
        $code = trim((string) ($plan['packageCode'] ?? ''));
        if (! $esim->canBeToppedUp() || $units <= 0 || $code === '' || ! $esim->order) {
            throw new RuntimeException(__('This eSIM cannot be topped up.'));
        }
        if (! EsimAccessClient::configured() || OwnShop::get() === null) {
            throw new RuntimeException(__('Travel eSIMs are not on sale right now.'));
        }
        $price = $this->pricing->priceOf($units, $esim->location_code);
        $parentOrder = $esim->order;
        $name = mb_substr((string) ($plan['name'] ?? $code), 0, 190);

        return DB::transaction(function () use ($esim, $parentOrder, $units, $code, $price, $name, $plan) {
            $order = Order::create([
                'user_id' => $parentOrder->user_id,
                'guest_email' => $parentOrder->guest_email,
                'guest_name' => $parentOrder->guest_name,
                'guest_token' => Str::random(40),
                'order_number' => $this->orderNumber(),
                'status' => 'pending',
                'total_amount' => $price,
                'shipping_amount' => 0,
                'delivery_zone' => null,
                'payment_method' => self::payWith() ?? 'bml',
                'loyalty_points_earned' => 0,
                'points_redeemed' => 0,
                'points_redeemed_discount' => 0,
                'voucher_discount' => 0,
                'shipping_address' => __('eSIM top-up'),
                'shipping_city' => '-',
                'shipping_state' => '-',
                'shipping_zip' => null,
                'shipping_country' => 'Maldives',
                'shipping_phone' => $parentOrder->shipping_phone,
            ]);
            $order->items()->create(['product_id' => $this->product()->id, 'quantity' => 1, 'price' => $price, 'variant_name' => mb_substr(__('Top-up').': '.$name, 0, 190)]);

            $topUp = new EsimOrder;
            $topUp->forceFill([
                'order_id' => $order->id, 'user_id' => $parentOrder->user_id, 'kind' => EsimOrder::TOPUP, 'parent_id' => $esim->id,
                'package_code' => $code, 'slug' => filled($plan['slug'] ?? null) ? mb_substr((string) $plan['slug'], 0, 80) : null, 'package_name' => $name,
                'location_code' => $esim->location_code, 'location_name' => $esim->location_name,
                'volume' => max(0, (int) ($plan['volume'] ?? 0)), 'duration' => max(1, (int) ($plan['duration'] ?? 1)), 'data_type' => (int) ($plan['dataType'] ?? 1) ?: 1,
                'active_type' => $esim->active_type, 'can_top_up' => false,
                'price' => $price, 'cost_units' => $units, 'usd_rate' => EsimPricing::usdRate(), 'cost' => $this->pricing->costOf($units),
                'transaction_id' => 'IT'.$order->id.'-'.Str::upper(Str::random(10)),
                'status' => EsimOrder::AWAITING_PAYMENT,
            ])->save();

            return $topUp;
        });
    }

    /** The order was cancelled before it was paid (left at the card page): the eSIM never goes out. */
    public function orderCancelled(Order $order): void
    {
        EsimOrder::where('order_id', $order->id)->whereIn('status', [EsimOrder::AWAITING_PAYMENT, EsimOrder::ORDERING])->update(['status' => EsimOrder::CANCELLED]);
    }

    /** The hidden product every eSIM order line points at: it gives the order its seller (iruali's own shop). */
    public function product(): Product
    {
        $shop = OwnShop::get();
        $product = Product::withTrashed()->where('slug', 'travel-esim')->first();
        if ($product) {
            if ($shop && (int) $product->seller_id !== $shop->id) {
                $product->forceFill(['seller_id' => $shop->id])->save();
            }

            return $product;
        }
        if (! $shop) {
            throw new RuntimeException('Choose iruali\'s own shop first (Admin → Settings → Payments).');
        }
        $category = Category::firstOrCreate(['slug' => 'travel-esims'], ['name' => ['en' => 'Travel eSIMs', 'dv' => 'ޓްރެވަލް އީސިމް'], 'status' => 'inactive']);

        return Product::create([
            'name' => ['en' => 'Travel eSIM', 'dv' => 'ޓްރެވަލް އީސިމް'],
            'description' => ['en' => 'A travel eSIM, delivered by email.', 'dv' => 'އީމެއިލުން ފޮނުވޭ ޓްރެވަލް އީސިމެއް.'],
            'slug' => 'travel-esim',
            'sku' => 'TRAVEL-ESIM',
            'category_id' => $category->id,
            'seller_id' => $shop->id,
            'price' => 0,
            'stock_quantity' => 0,
            'is_active' => false,
            'is_digital' => true,
            'requires_shipping' => false,
        ]);
    }

    protected function orderNumber(): string
    {
        do {
            $number = 'ORD-'.strtoupper(Str::random(10));
        } while (Order::where('order_number', $number)->exists());

        return $number;
    }
}
