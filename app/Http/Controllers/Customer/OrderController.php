<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreOrderRequest;
use App\Models\Order;
use App\Services\NotificationService;
use App\Services\OrderService;
use Illuminate\Support\Facades\Auth;

class OrderController extends Controller
{
    protected $orderService;

    public function __construct(OrderService $orderService)
    {
        $this->orderService = $orderService;
    }

    public function index()
    {
        $this->authorize('viewAny', Order::class);

        $orders = $this->orderService->getUserOrders(Auth::user());

        return view('orders.index', compact('orders'));
    }

    public function show(Order $order)
    {
        $this->authorize('view', $order);

        $order->load(['items.product' => fn ($q) => $q->withTrashed()->with(['mainImage', 'seller']), 'sellerOrders.seller', 'sellerOrders.returnRequests.items.orderItem.product', 'sellerOrders.conversation.messages.sender', 'sellerOrders.disputes']);

        // Seeing the page counts as reading the shops' messages
        $messaging = app(\App\Services\MessagingService::class);
        $order->sellerOrders->each(fn ($part) => $part->conversation && $messaging->markRead($part->conversation, 'customer'));
        $messagingOpen = $messaging->isOpenFor($order);

        return view('orders.show', compact('order', 'messagingOpen'));
    }

    /**
     * The live order page asks this every few seconds and reloads when the state changes.
     */
    public function live(Order $order)
    {
        $this->authorize('view', $order);

        return response()->json(['state' => $order->liveState(), 'settled' => $order->isSettled()])->header('Cache-Control', 'no-store');
    }

    public function store(StoreOrderRequest $request)
    {
        // $this->authorize('create', Order::class); // Removed as StoreOrderRequest handles authorization

        $user = Auth::user();
        if (trim((string) $user->name) === '' && $request->filled('customer_name')) {
            $user->forceFill(['name' => trim((string) $request->input('customer_name'))])->save(); // the shop needs a name on the order
        }
        $buyer = app(\App\Services\GstService::class)->buyerFromRequest($request); // "Buying for a business?" details, checked before the order exists

        $shippingData = [
            'shipping_address' => $request->shipping_address,
            'shipping_city' => $request->shipping_city,
            'shipping_state' => $request->shipping_state,
            'shipping_zip' => $request->shipping_zip,
            'shipping_country' => $request->shipping_country,
            'shipping_phone' => $request->shipping_phone,
            'delivery_zone' => $request->delivery_zone,
            'island_id' => $request->filled('island_id') ? (int) $request->input('island_id') : null,
            'payment_method' => $request->payment_method,
            'use_wallet' => $request->boolean('use_wallet'),
            'agree_booking_fee' => $request->boolean('agree_booking_fee'), // pre-orders with a booking fee (BookingFeeService)
            'boat' => $request->boatDetails(), // "Send with a boat" (App\Support\BoatDelivery)
        ];
        // Deliver or pick up per shop, the Malé time slot and the gift details
        $shippingData += $request->deliveryChoices();

        $result = $this->orderService->createOrderFromCart($user, $shippingData);

        if (! $result['success']) {
            NotificationService::error($result['message']);

            return redirect()->route('cart');
        }

        $order = $result['order'];
        \App\Services\VisitorStats::recordOrder($order, $request); // Admin → Analytics: which sources and islands turn into orders
        app(\App\Services\GstService::class)->recordBuyer($order, $buyer); // printed on every shop's invoice

        // "Save this address for next time" (a new address typed at checkout; none when all is picked up)
        if ($request->boolean('save_address') && ! $request->filled('address_id') && ! $request->everythingPickedUp()) {
            $this->saveAddressFromOrder($user, $request, $order);
        }

        // Card payment: straight to BML's payment page. If BML can't be reached the order
        // stays unpaid and the order page offers "Pay now" to try again.
        // (An order the wallet covered in full, or whose booking fee it covered, is paid and skips the card step.)
        if ($order->payment_method === 'bml' && app(\App\Services\PaymentService::class)->canPayOnline($order->fresh())) {
            try {
                return redirect()->away(app(\App\Services\PaymentService::class)->startBmlPayment($order));
            } catch (\Throwable $e) {
                report($e);
                NotificationService::error(__('Your order is saved, but we could not reach the payment page. Please use "Pay now" to try again.'));

                return redirect()->route('orders.show', $order);
            }
        }

        NotificationService::orderPlaced();

        return redirect()->route('orders.show', $order);
    }

    /**
     * Keep the address typed at checkout in the customer's address book. Never breaks the order.
     */
    protected function saveAddressFromOrder($user, StoreOrderRequest $request, Order $order): void
    {
        try {
            $address = new \App\Models\Address([
                'label' => $request->input('address_label') ?: null,
                'recipient_name' => $user->name,
                'phone' => $order->shipping_phone,
                'island_id' => $request->filled('island_id') ? (int) $request->input('island_id') : null,
                'island' => $order->shipping_city,
                'atoll' => $order->shipping_state,
                'house_name_or_street' => $order->shipping_address,
                'postal_code' => $order->shipping_zip,
                'country' => $order->shipping_country ?: 'Maldives',
            ]);
            $address->user_id = $user->id;
            $address->syncIsland()->save();
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function cancel(Order $order)
    {
        $this->authorize('cancel', $order);

        // A booking fee paid is kept when the customer cancels, unless it became refundable (BookingFeeService)
        $bookingFees = app(\App\Services\BookingFeeService::class);
        $refund = $bookingFees->customerCancelPreview($order);
        if (! $this->orderService->updateOrderStatus($order, 'cancelled', $bookingFees->keepable($order))) {
            NotificationService::error(__('This order can no longer be cancelled.'));

            return redirect()->route('orders.show', $order);
        }

        NotificationService::success($refund['kept'] > 0
            ? __('Your order has been cancelled. The booking fee of :fee is not refunded, as agreed at checkout.', ['fee' => \App\Support\Money::format($refund['kept'])])
            : __('Your order has been cancelled.'));

        return redirect()->route('orders.show', $order);
    }

    /**
     * Printable receipt / order summary (keep for your records).
     */
    public function receipt(Order $order)
    {
        $user = Auth::user();
        abort_unless($order->user_id === $user->id || $user->isAdmin(), 403);

        $order->load(['user', 'items.product.seller', 'paymentTransactions']);

        return view('orders.receipt', ['order' => $order, 'pdfUrl' => route('orders.receipt.pdf', $order), 'emailUrl' => route('orders.receipt.email', $order)]);
    }

    public function receiptPdf(Order $order)
    {
        $user = Auth::user();
        abort_unless($order->user_id === $user->id || $user->isAdmin(), 403);

        return response(\App\Support\ReceiptPdf::make($order), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.\App\Support\ReceiptPdf::filename($order).'"',
        ]);
    }

    public function emailReceipt(Order $order)
    {
        abort_unless($order->user_id === Auth::id(), 403);
        Auth::user()->notify(new \App\Notifications\OrderReceipt($order));

        return back()->with('success', __('We have emailed the receipt to you.'));
    }

    /**
     * Put the products from a past order back in the cart (whatever is still available).
     */
    public function buyAgain(Order $order, \App\Services\CartService $cart)
    {
        abort_unless($order->user_id === Auth::id(), 403);

        // A travel eSIM is not a cart product: "Buy again" opens that destination's plans (the top-up page for a
        // top-up of an eSIM that can still take one), or the eSIM page when the destination is no longer sold
        if ($order->isEsimOrder()) {
            $esim = $order->esim;
            if ($esim?->isTopUp() && $esim->parent?->order && $esim->parent->canBeToppedUp()) {
                return redirect()->to($esim->parent->order->esimTopUpLink());
            }
            if (! \App\Services\Esim\EsimOrderService::selling()) {
                \App\Services\NotificationService::error(__('Travel eSIMs are not on sale right now.'));

                return back();
            }
            $code = (string) $esim?->location_code;
            $sold = $code !== '' && \App\Models\EsimLocation::where('code', $code)->where('available', true)->exists()
                && \App\Models\EsimPackage::sellable()->where('location_code', $code)->where('data_type', 1)->exists();

            return $sold ? redirect()->route('esim.show', strtolower($code)) : redirect()->route('esim');
        }

        $added = 0;
        foreach ($order->items()->with('product')->get() as $item) {
            $product = $item->product;
            if ($product && $product->is_active && $product->stock_quantity > 0 && ! $product->seller?->isOnHoliday()) {
                $cart->addToCart($product->id, min($item->quantity, $product->stock_quantity));
                $added++;
            }
        }

        $added
            ? \App\Services\NotificationService::success(trans_choice(':count item added to your cart.|:count items added to your cart.', $added, ['count' => $added]))
            : \App\Services\NotificationService::error(__('None of these products are available right now.'));

        return redirect()->route('cart');
    }

    /**
     * "Change my order": a card order not paid yet goes back to the cart, as on Bake & Grill, where the cart stays
     * until the payment succeeds. The order is cancelled (its stock released) and its items, with their size or
     * colour, are put back in the cart to change and check out again.
     */
    public function backToCart(Order $order, \App\Services\CartService $cart)
    {
        $this->authorize('cancel', $order);
        abort_unless($order->user_id === Auth::id() && $order->payment_method === 'bml' && $order->payment_status === 'unpaid' && $order->status === 'pending', 403);

        $items = $order->items()->with('product')->get();
        if (! $this->orderService->updateOrderStatus($order, 'cancelled')) {
            NotificationService::error(__('This order can no longer be changed.'));

            return redirect()->route('orders.show', $order);
        }

        $left = [];
        foreach ($items as $item) {
            try {
                if ($item->quote_request_id && ($quote = \App\Models\QuoteRequest::find($item->quote_request_id))) {
                    // A bulk-quote line goes back at its quoted price (the cancellation gave the quote back)
                    app(\App\Services\QuoteService::class)->addToCartAgain($quote, Auth::user());
                } elseif ($item->product?->item_request_id && ($request = \App\Models\ItemRequest::find($item->product->item_request_id))) {
                    // An item we found on request: its accepted price again (its product is never listed)
                    app(\App\Services\ItemRequestService::class)->accept($request->fresh(), Auth::user());
                } elseif ($item->product && $item->product->is_active) {
                    $cart->addToCart($item->product->id, (int) $item->quantity, $item->product_variant_id ? (int) $item->product_variant_id : null);
                } else {
                    $left[] = $item->displayName();
                }
            } catch (\Throwable $e) {
                // A product that can't go back (sold out, shop on holiday, a price that expired) is left out
                report($e);
                $left[] = $item->displayName();
            }
        }
        if ($left === []) {
            NotificationService::success(__('Your items are back in your cart. Change what you like and check out again.'));
        } else {
            NotificationService::error(__('Your other items are back in your cart, but these could not go back: :items.', ['items' => implode(', ', $left)]));
        }

        return redirect()->route('cart');
    }
}
