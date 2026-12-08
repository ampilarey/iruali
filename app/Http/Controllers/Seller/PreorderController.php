<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Services\PreorderConfirmService;
use App\Services\PreorderService;
use App\Support\Money;
use Illuminate\Http\Request;

/**
 * Seller Centre → Pre-orders: the shop's open pre-orders per product, "Stock arrived" (the units
 * that came go to the paid pre-orders, oldest first, and the rest go on sale; a booking-fee
 * pre-order with everything in is asked for its balance) and moving the expected date (the waiting
 * customers are emailed). On top, the pre-orders paid once the shop confirms that wait for it:
 * "I can get it" (the customer is sent a link to pay) or "I can't get it" (the order is cancelled;
 * PreorderConfirmService). A shop only ever sees its own.
 */
class PreorderController extends Controller
{
    public function index(PreorderService $preorders)
    {
        $shop = $this->shop();
        abort_unless($preorders->shopSees($shop), 404); // not allowed pre-orders, none to finish

        // Pre-orders paid once the shop confirms: waiting for it, then for the customer's payment
        $confirmFirst = Order::query()
            ->where('confirm_first', true)->whereNull('availability_declined_at')
            ->whereIn('status', ['pending', 'processing'])->where('payment_status', '!=', 'paid')
            ->whereHas('sellerOrders', fn ($q) => $q->where('seller_id', $shop->id))
            ->with(['user', 'items.product' => fn ($q) => $q->withTrashed()])
            ->orderBy('id')
            ->get();

        // Pre-order lines of the shop's products still waiting for stock, oldest first
        $waiting = OrderItem::query()
            ->whereIn('product_id', Product::where('seller_id', $shop->id)->select('id'))
            ->where('is_preorder', true)
            ->whereNull('preorder_allocated_at')
            ->whereHas('order', fn ($q) => $q->where('status', '!=', 'cancelled'))
            ->with(['order.user', 'variant'])
            ->orderBy('id')
            ->get();

        // Products with pre-orders waiting first (the longest waiting at the top), then those taking pre-orders
        $products = Product::where('seller_id', $shop->id)
            ->where(fn ($q) => $q->whereIn('id', $waiting->pluck('product_id')->unique())->orWhere('preorder_enabled', true))
            ->with(['variants' => fn ($q) => $q->ordered()])
            ->get()
            ->each(fn (Product $product) => $product->setRelation('seller', $shop)) // accepting() asks whether the shop may take pre-orders
            ->sortBy(fn (Product $product) => $waiting->firstWhere('product_id', $product->id)->id ?? PHP_INT_MAX)
            ->values();

        $rows = $products->map(fn (Product $product) => [
            'product' => $product,
            'items' => $waiting->where('product_id', $product->id)->values(),
            'left' => $preorders->unitsLeft($product),
            'accepting' => $preorders->accepting($product),
        ]);

        return view('seller.preorders.index', [
            'withWaiting' => $rows->filter(fn ($row) => $row['items']->isNotEmpty())->values(),
            'taking' => $rows->filter(fn ($row) => $row['items']->isEmpty())->values(),
            'toConfirm' => $confirmFirst->filter(fn (Order $order) => $order->availability_confirmed_at === null)->values(),
            'awaitingPay' => $confirmFirst->filter(fn (Order $order) => $order->availability_confirmed_at !== null)->sortBy('pay_due_on')->values(),
        ]);
    }

    /**
     * "I can get it", for a pre-order paid once the shop confirms: the customer is texted and emailed
     * a link to pay in full.
     */
    public function confirm(Request $request, Order $order, PreorderConfirmService $confirms)
    {
        abort_unless($confirms->isShopOf($order, $this->shop()), 403);
        if (! $confirms->confirm($order, $request->user())) {
            return back()->with('error', __('This order is no longer waiting for you to confirm it.'));
        }

        return back()->with('success', __('Confirmed. We have sent the customer a link to pay :amount by :date. We will tell you when it is paid: order the item then.', [
            'amount' => Money::format($order->cardAmount()), 'date' => $order->pay_due_on?->translatedFormat('j M'),
        ]));
    }

    /**
     * "I can't get it": the order is cancelled and the customer told (they have not paid anything).
     */
    public function decline(Request $request, Order $order, PreorderConfirmService $confirms)
    {
        abort_unless($confirms->isShopOf($order, $this->shop()), 403);
        if (! $confirms->decline($order, $request->user())) {
            return back()->with('error', __('This order is no longer waiting for you to confirm it.'));
        }

        return back()->with('success', __('Order :number is cancelled. We have told the customer you can\'t get the item.', ['number' => $order->order_number]));
    }

    /**
     * "Stock arrived": the units received (per option for a product with options).
     */
    public function stockArrived(Request $request, Product $product, PreorderService $preorders)
    {
        $this->authorizeProduct($product);
        $data = $request->validate([
            'received' => 'required|array|max:200',
            'received.*' => 'nullable|integer|min:0|max:'.PreorderService::MAX_LIMIT,
            'submission' => 'nullable|uuid',
        ]);
        // The same form sent twice (a double tap, a slow connection retried): the delivery is recorded once
        if (! empty($data['submission']) && ! \Illuminate\Support\Facades\Cache::add('preorders.arrived.'.$data['submission'], true, now()->addDay())) {
            return back()->with('success', __('This delivery is already recorded.'));
        }

        // Keys are the product's own variant ids, or 0 for a product without variants
        $allowed = $product->has_variants ? $product->variants()->pluck('id')->map(fn ($id) => (int) $id)->all() : [0];
        $received = [];
        foreach ($data['received'] as $key => $units) {
            abort_unless(in_array((int) $key, $allowed, true), 404);
            if ((int) $units > 0) {
                $received[(int) $key] = (int) $units;
            }
        }

        // A listing that follows a Business tools stock item gets its stock there (part 10): the delivery
        // is received on the item, the listing follows it and waiting pre-orders get their units first
        foreach (array_keys($received) as $key) {
            if (\App\Services\StockEdits::linked((int) $product->id, $key ?: null)) {
                if (! empty($data['submission'])) {
                    \Illuminate\Support\Facades\Cache::forget('preorders.arrived.'.$data['submission']);
                }

                return back()->withErrors(['received' => __('This listing\'s stock is set by Business tools: record the delivery on its stock item there.')]);
            }
        }

        if ($received === [] && $product->effectiveStock() <= 0) {
            return back()->withErrors(['received' => __('Enter how many units arrived.')]);
        }

        try {
            $result = $preorders->receiveStock($product, $received);
        } catch (\Throwable $e) {
            // Nothing was recorded: the same form may be sent again
            if (! empty($data['submission'])) {
                \Illuminate\Support\Facades\Cache::forget('preorders.arrived.'.$data['submission']);
            }
            throw $e;
        }

        return back()->with('success', __('Stock recorded: :allocated went to waiting pre-orders and :stock are on sale. Customers whose pre-orders are complete have been emailed.', [
            'allocated' => $result['allocated'], 'stock' => $result['to_stock'],
        ]));
    }

    /**
     * Move the expected date: the pre-orders still waiting take it and their customers are emailed.
     * A product that ships some days after each order keeps doing so; only its waiting orders move.
     */
    public function moveDate(Request $request, Product $product, PreorderService $preorders)
    {
        $this->authorizeProduct($product);
        $data = $request->validate([
            'preorder_ship_date' => ['required', 'date', 'after:today', 'before_or_equal:'.today()->addYear()->toDateString()],
        ], PreorderService::formMessages());

        if ((int) $product->preorder_lead_days > 0) {
            $date = \Illuminate\Support\Carbon::parse($data['preorder_ship_date'])->startOfDay();
            $preorders->dateMoved($product, null, $date);

            return back()->with('success', __('The waiting pre-orders now ship around :date. Their customers have been emailed.', ['date' => $date->translatedFormat('j M Y')]));
        }

        $product->forceFill(['preorder_ship_date' => $data['preorder_ship_date']])->save();
        if (! $product->wasChanged('preorder_ship_date')) {
            return back()->with('success', __('That is already the expected date.'));
        }

        return back()->with('success', __('The expected date is now :date. Customers waiting for this product have been emailed.', [
            'date' => $product->preorder_ship_date?->translatedFormat('j M Y'),
        ]));
    }

    protected function authorizeProduct(Product $product): void
    {
        abort_unless((int) $product->seller_id === (int) $this->shop()->id, 403);
    }

    /**
     * The shop whose pre-orders these are: the owner signed in, or a member of its staff.
     */
    protected function shop(): User
    {
        return \App\Support\CurrentShop::get();
    }
}
