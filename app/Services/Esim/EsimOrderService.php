<?php

namespace App\Services\Esim;

use App\Models\Category;
use App\Models\EsimOrder;
use App\Models\EsimPackage;
use App\Models\Order;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Support\OwnShop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Buying a travel eSIM (docs/ESIM_PLAN.md, step 2). Like a gift card, it is bought as an order with
 * one line, paid by card through BML; the eSIM is bought from eSIM Access when that order is paid
 * (EsimProvisioner). The order's seller is iruali's own shop (OwnShop).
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
     * Create the (unpaid) order for one eSIM of this plan. The caller sends the buyer to BML.
     *
     * @param  array{name?: ?string, email?: ?string, phone?: ?string}  $contact  a guest's details
     */
    public function purchase(?User $buyer, EsimPackage $package, array $contact = [], bool $preview = false): EsimOrder
    {
        // $preview: an admin's test purchase before selling is switched on
        if (! self::selling() && ! ($preview && EsimAccessClient::configured() && OwnShop::get() !== null)) {
            throw new RuntimeException(__('Travel eSIMs are not on sale right now.'));
        }
        if (! $package->available || ! $package->enabled || $package->isDaily()) {
            throw new RuntimeException(__('This plan is no longer available. Please choose another one.'));
        }
        $price = $this->pricing->price($package);
        if ($price <= 0) {
            throw new RuntimeException(__('This plan is no longer available. Please choose another one.'));
        }

        return DB::transaction(function () use ($buyer, $package, $contact, $price) {
            $order = Order::create([
                'user_id' => $buyer?->id,
                'guest_email' => $buyer ? null : mb_strtolower(trim((string) ($contact['email'] ?? ''))),
                'guest_name' => $buyer ? null : trim((string) ($contact['name'] ?? '')),
                'guest_token' => $buyer ? null : Str::random(40),
                'order_number' => $this->orderNumber(),
                'status' => 'pending',
                'total_amount' => $price,
                'shipping_amount' => 0,
                'delivery_zone' => null,
                'payment_method' => 'bml',
                'loyalty_points_earned' => 0,
                'points_redeemed' => 0,
                'points_redeemed_discount' => 0,
                'voucher_discount' => 0,
                'shipping_address' => __('Travel eSIM (sent by email)'),
                'shipping_city' => '-',
                'shipping_state' => '-',
                'shipping_zip' => null,
                'shipping_country' => 'Maldives',
                'shipping_phone' => $buyer?->phone ?: ($contact['phone'] ?? null),
            ]);
            $order->items()->create(['product_id' => $this->product()->id, 'quantity' => 1, 'price' => $price, 'variant_name' => mb_substr($package->name, 0, 190)]);

            $esim = new EsimOrder;
            $esim->forceFill([
                'order_id' => $order->id, 'user_id' => $buyer?->id,
                'package_code' => $package->package_code, 'slug' => $package->slug, 'package_name' => $package->name,
                'location_code' => $package->location_code, 'location_name' => $package->destination?->name,
                'volume' => $package->volume, 'duration' => $package->duration, 'data_type' => $package->data_type,
                'active_type' => $package->active_type, 'can_top_up' => $package->canTopUp(),
                'price' => $price, 'cost_units' => $package->price, 'usd_rate' => EsimPricing::usdRate(), 'cost' => $this->pricing->cost($package),
                'transaction_id' => 'IR'.$order->id.'-'.Str::upper(Str::random(10)),
                'status' => EsimOrder::AWAITING_PAYMENT,
            ])->save();

            return $esim;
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
