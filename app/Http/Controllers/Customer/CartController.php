<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\CartResource;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\SavedItem;
use App\Models\Setting;
use App\Services\CartService;
use App\Services\DiscountService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CartController extends Controller
{
    protected $cartService;

    protected $discountService;

    public function __construct(CartService $cartService, DiscountService $discountService)
    {
        $this->cartService = $cartService;
        $this->discountService = $discountService;
    }

    public function index()
    {
        $cart = $this->cartService->getOrCreateCart();
        app(\App\Services\QuoteService::class)->pruneCart($cart); // expired bulk quotes come out, with a notice
        $cart->load(['items.product.mainImage', 'items.product.seller', 'items.variant']);
        $cart->items->each(fn ($item) => $item->variant?->setRelation('product', $item->product));

        $cartSummary = $this->cartService->getCartSummary($cart);
        // The total the customer sees here counts as seen (a higher one at "Place order" is shown first: OrderService)
        session([\App\Services\OrderService::SESSION_GOODS_SHOWN => (float) $cartSummary['total']]);

        $saved = Auth::check()
            ? SavedItem::where('user_id', Auth::id())->with(['product.mainImage', 'variant'])->latest()->get()->whereNotNull('product')
            : collect();

        // Bought with what is in the cart (SuggestionService), counted for Admin → Analytics
        $suggestions = app(\App\Services\SuggestionService::class)->forCart($cart);
        if ($suggestions->isNotEmpty()) {
            app(\App\Services\SuggestionService::class)->record('cart', 'shown');
        }

        return view('cart.index', [
            'cart' => $cart,
            'voucher' => $cartSummary['voucher'],
            'discount' => $cartSummary['voucher_discount'],
            'shopDeals' => $cartSummary['shop_deals'] + ['voucher_error' => $cartSummary['voucher_error']],
            'saved' => $saved,
            'freeOver' => (float) Setting::get('free_delivery_over'),
            // Items whose shop doesn't deliver to the shopper's island are flagged before checkout
            'deliveryIsland' => $island = app(\App\Services\ShoppingIsland::class)->island(),
            'blockedSellers' => $island ? app(\App\Services\ShopCoverage::class)->blockedSellerIds($island) : [],
            'suggestions' => $suggestions,
        ]);
    }

    public function add(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'quantity' => 'required|integer|min:1',
            'product_variant_id' => 'nullable|integer',
        ]);

        // "exists" also matches a product in the bin: one deleted since the page was loaded
        $product = Product::find($request->product_id);

        if (! $product || ! $product->is_active) {
            NotificationService::error(__('This product is not available.'));

            return back();
        }

        // A product sold in variants needs one chosen; its stock is the variant's
        [$variant, $error] = $this->cartService->resolveVariant($product, $request->integer('product_variant_id') ?: null);
        if ($error) {
            NotificationService::error($error);

            return back();
        }

        $available = $this->cartService->availableStock($product, $variant);
        $inCart = (int) ($this->cartService->getOrCreateCart()->items()->where('product_id', $product->id)->where('product_variant_id', $variant?->id)->sum('quantity'));
        if ($available < $inCart + (int) $request->quantity) {
            NotificationService::error(__('Only :count left in stock.', ['count' => max(0, $available - $inCart)]));

            return back();
        }

        // An option with a smallest amount (App\Support\StockUnits): the line must hold at least that
        if ($variant && $inCart + (int) $request->quantity < $variant->minimumQuantity()) {
            NotificationService::error($variant->isTypedAmount()
                ? __('The smallest amount of this option is :amount.', ['amount' => \App\Support\StockUnits::amount($variant->minimumQuantity() * max(1, (int) $variant->units), $product->stock_unit)])
                : __('This is sold from :count.', ['count' => $variant->minimumQuantity()]));

            return back();
        }
        if (! $variant && $inCart + (int) $request->quantity < $product->minimumQuantity()) {
            NotificationService::error(__('This is sold from :count.', ['count' => $product->minimumQuantity()]));

            return back();
        }

        $this->cartService->addToCart(
            $request->product_id,
            $request->quantity,
            $variant?->id
        );

        NotificationService::addedToCart($product->name);
        \App\Services\FunnelService::record('add_to_cart', $product->id);
        if ($request->input('suggested') === 'cart') {
            app(\App\Services\SuggestionService::class)->record('cart', 'added');
        }

        return redirect()->route('cart');
    }

    /**
     * "Add all to cart" (frequently bought together): one of each product that is available.
     */
    public function addMany(Request $request)
    {
        $data = $request->validate(['product_ids' => 'required|array|max:10', 'product_ids.*' => 'integer|exists:products,id']);

        $cart = $this->cartService->getOrCreateCart();
        $added = 0;
        foreach (Product::whereIn('id', $data['product_ids'])->get() as $product) {
            $inCart = (int) $cart->items()->where('product_id', $product->id)->sum('quantity');
            // Products sold in variants need an option picked on their own page
            if ($product->is_active && ! $product->has_variants && $product->minimumQuantity() <= 1 && $product->stock_quantity > $inCart && ! $product->seller?->isOnHoliday()) {
                $this->cartService->addToCart($product->id, 1);
                $added++;
            }
        }

        if ($added > 1) {
            app(\App\Services\SuggestionService::class)->record('product', 'added', $added - 1); // the bundle's extra items
        }
        $added
            ? NotificationService::success(trans_choice(':count item added to your cart.|:count items added to your cart.', $added, ['count' => $added]))
            : NotificationService::error(__('This product is not available.'));

        return redirect()->route('cart');
    }

    public function update(Request $request, CartItem $item)
    {
        $this->authorizeItem($item);

        $request->validate([
            'quantity' => 'required_without:amount|integer|min:1|max:999',
            // A typed amount (grams, millilitres) of a line whose amount the shopper types: turned into steps
            'amount' => 'nullable|integer|min:1|max:'.\App\Support\StockUnits::MAX_UNITS,
        ]);

        $asked = $request->filled('amount') && $item->isTypedAmount()
            ? (int) max(1, round((int) $request->amount / max(1, (int) $item->variant->units)))
            : (int) $request->input('quantity', $item->quantity);
        $quantity = min($asked, max(1, $item->availableStock()));
        if (! $item->quote_request_id) {
            // Never under the smallest amount of the option, or of a product without options
            $quantity = max($quantity, $item->variant ? $item->variant->minimumQuantity() : (int) $item->product?->minimumQuantity());
        }
        $this->cartService->updateCartItem($item, $quantity);

        if (! $request->expectsJson()) {
            return redirect()->route('cart');
        }

        return response()->json([
            'success' => true,
            'message' => 'Cart updated successfully',
            'cart' => new CartResource($item->cart),
        ]);
    }

    /**
     * Move a cart line to "Saved for later" (kept on the account, out of the order total).
     */
    public function saveForLater(CartItem $item)
    {
        $this->authorizeItem($item);

        SavedItem::updateOrCreate(
            ['user_id' => Auth::id(), 'product_id' => $item->product_id],
            ['quantity' => $item->quantity, 'product_variant_id' => $item->product_variant_id]
        );
        $this->cartService->removeFromCart($item);

        NotificationService::success(__('Saved for later.'));

        return redirect()->route('cart');
    }

    public function moveToCart(SavedItem $saved)
    {
        abort_unless($saved->user_id === Auth::id(), 403);

        $product = $saved->product;
        [$variant, $error] = $product ? $this->cartService->resolveVariant($product, $saved->product_variant_id) : [null, null];
        $available = $product ? $this->cartService->availableStock($product, $variant) : 0;
        if (! $product || ! $product->is_active || $error || $available < 1) {
            NotificationService::error($error ?: __('This product is not available.'));

            return redirect()->route('cart');
        }

        $this->cartService->addToCart($product->id, min($saved->quantity, $available), $variant?->id);
        $saved->delete();

        NotificationService::addedToCart($product->name);

        return redirect()->route('cart');
    }

    public function removeSaved(SavedItem $saved)
    {
        abort_unless($saved->user_id === Auth::id(), 403);
        $saved->delete();

        return redirect()->route('cart');
    }

    public function remove(CartItem $item)
    {
        $this->authorizeItem($item);

        $productName = $item->product->name ?? __('Product');
        $this->cartService->removeFromCart($item);

        NotificationService::removedFromCart($productName);

        return redirect()->route('cart');
    }

    public function clear()
    {
        $this->cartService->clearCart();

        NotificationService::success(__('Cart cleared successfully!'));

        return redirect()->route('cart');
    }

    public function applyVoucher(Request $request)
    {
        $request->validate(['voucher_code' => 'required|string']);

        $cart = $this->cartService->getOrCreateCart();
        $result = $this->discountService->validateVoucher($request->voucher_code, $cart);

        if (! $result['valid']) {
            return back()->withErrors(['voucher_code' => $result['message']]);
        }

        $this->discountService->applyVoucher($request->voucher_code);
        NotificationService::voucherApplied($request->voucher_code);

        return back();
    }

    public function removeVoucher()
    {
        $this->discountService->removeVoucher();
        NotificationService::voucherRemoved();

        return back();
    }

    /**
     * A cart item may only be changed by the owner of the (active) cart it is in.
     */
    protected function authorizeItem(CartItem $item): void
    {
        $cart = $item->cart;
        abort_unless($cart && $cart->status === 'active' && $cart->id === $this->cartService->currentCart()?->id, 403);
    }
}
