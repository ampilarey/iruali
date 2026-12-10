<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Item;
use App\Business\Models\ItemListing;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Models\StockMove;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\StockService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use App\Services\OrderService;
use App\Services\StockEdits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Business tools → listings follow real stock (docs/BUSINESS_TOOLS_BUILD.md, part 10): an order, a
 * cancel, a return-style put-back, two orders for the last units, a listing unlinked with orders open,
 * a variant listing, and a failure inside Business tools leaving the order untouched. Business tools is
 * the master: the stock page cannot change a linked listing.
 */
class ListingsFollowStockTest extends TestCase
{
    use RefreshDatabase;

    protected User $shop;

    protected User $customer;

    protected Item $fish;

    protected Product $pack;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        Notification::fake();
        $this->customer = User::factory()->create();
        $this->shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Catch N Go']);
        $this->shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'stock', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        $this->pack = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 120, 'stock_quantity' => 50]);
        BusinessContext::for($this->shop, function () {
            Setting::query()->create(['kind' => 'fishing']);
            app(Books::class)->ensureAccounts();
            $this->fish = Item::query()->create(['name' => 'Reef fish', 'unit' => 'kg', 'kind' => 'goods']);
            app(StockService::class)->opening($this->fish, 10000, 400000, today()); // 10 kg at 40.00
            // A 2 kg pack: 5 packs fit
            ItemListing::query()->create(['item_id' => $this->fish->id, 'product_id' => $this->pack->id, 'units' => '2.000']);
            app(StockService::class)->adjust($this->fish, 1, 'Sync', today()); // any move sets the listing
        });
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function order(int $quantity, ?ProductVariant $variant = null, ?Product $product = null): Order
    {
        return $this->checkout($quantity, $variant, $product)['order'];
    }

    /** @return array<string, mixed> what checkout answers */
    protected function checkout(int $quantity, ?ProductVariant $variant = null, ?Product $product = null): array
    {
        $cart = Cart::factory()->create(['user_id' => $this->customer->id, 'status' => 'active']);
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => ($product ?? $this->pack)->id, 'product_variant_id' => $variant?->id, 'quantity' => $quantity, 'price' => 120]);

        return app(OrderService::class)->createOrderFromCart($this->customer, [
            'shipping_address' => 'M. Blue House', 'shipping_city' => 'Hithadhoo', 'shipping_state' => 'Addu',
            'shipping_zip' => '19020', 'shipping_country' => 'Maldives', 'shipping_phone' => '7771234', 'payment_method' => 'bml',
        ], $cart);
    }

    protected function level(): int
    {
        return BusinessContext::for($this->shop, fn () => Num::toInt((string) $this->fish->refresh()->stock_qty, Num::QUANTITY));
    }

    public function test_the_listing_shows_what_the_item_allows_and_an_order_and_a_cancel_follow(): void
    {
        $this->assertSame(5, $this->pack->fresh()->stock_quantity); // 10.001 kg / 2 kg
        $this->shop->forceFill(['commission_rate' => 10])->save();
        $order = $this->order(2);
        // The stock leaves the item at once (the listing drops), as cost of goods sold
        $this->assertSame(10001 - 4000, $this->level());
        $this->assertSame(3, $this->pack->fresh()->stock_quantity);
        $this->assertSame(16000, $this->balanceOf('cogs')); // 4 kg at 40.00
        $this->assertSame(0, $this->balanceOf('sales'), 'not a sale until it is paid');
        $this->booksAreRight();

        // Paid: a sale owed by iruali, 2 × 120.00 less its 10% commission (the shop's expense)
        $this->pay($order);
        $this->assertSame(24000, -$this->balanceOf('sales'));
        $this->assertSame(2400, $this->balanceOf('expense.iruali'));
        $this->assertSame(21600, $this->iruailOwes());
        $this->booksAreRight();

        $this->assertTrue(app(OrderService::class)->updateOrderStatus($order->fresh(), 'cancelled'));
        $this->assertSame(10001, $this->level());
        $this->assertSame(5, $this->pack->fresh()->stock_quantity);
        $this->assertSame(0, $this->balanceOf('cogs'));
        $this->assertSame(0, $this->balanceOf('sales'));
        $this->assertSame(0, $this->balanceOf('expense.iruali'));
        $this->assertSame(0, $this->iruailOwes());
        BusinessContext::for($this->shop, fn () => $this->assertSame(['void'], \App\Business\Models\Doc::query()->pluck('status')->all()));
        $this->booksAreRight();
        // A repeat of the same line changes nothing
        \App\Events\OrderStockPutBack::dispatch((int) $order->items()->firstOrFail()->id, 2, 'cancel');
        $this->assertSame(10001, $this->level());
        $this->booksAreRight();
    }

    public function test_two_orders_for_the_last_units_and_the_stock_page_cannot_change_a_linked_listing(): void
    {
        $this->order(4);
        $this->assertSame(1, $this->pack->fresh()->stock_quantity);
        $this->order(1);
        $this->assertArrayNotHasKey('order', $this->checkout(1)); // sold out: checkout refuses it
        $this->assertSame(0, $this->pack->fresh()->stock_quantity);
        $this->assertSame(10001 - 10000, $this->level());

        app(StockEdits::class)->apply([$this->pack->id => 40], [], ['products' => [$this->pack->id => 0]], 'stock_page');
        $this->assertSame(0, $this->pack->fresh()->stock_quantity);
        $this->assertTrue(StockEdits::linked($this->pack->id));
        $this->booksAreRight();
    }

    public function test_a_listing_unlinked_with_orders_open_and_a_return_put_back(): void
    {
        $order = $this->order(1);
        $line = $order->items()->firstOrFail();
        // A unit put back: received at the cost it left at, once however often it is heard
        \App\Events\OrderStockPutBack::dispatch((int) $line->id, 1, 'return:1');
        \App\Events\OrderStockPutBack::dispatch((int) $line->id, 1, 'return:1');
        $this->assertSame(10001, $this->level());
        BusinessContext::for($this->shop, fn () => $this->assertSame(1, StockMove::query()->where('key', 'order-item:'.$line->id.':return:1')->count()));

        // Unlinked while an order is open: what went out still comes back to the item when it is cancelled
        $second = $this->order(1);
        BusinessContext::for($this->shop, fn () => ItemListing::query()->delete());
        $this->assertTrue(app(OrderService::class)->updateOrderStatus($second->fresh(), 'cancelled'));
        $this->assertSame(10001, $this->level());
        $this->assertSame(0, $this->balanceOf('cogs'));
        $this->booksAreRight();
    }

    public function test_a_variant_listing_follows_the_item(): void
    {
        $boxed = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 300, 'stock_quantity' => 0, 'has_variants' => true]);
        $box = ProductVariant::create(['product_id' => $boxed->id, 'type' => 'Size', 'name' => ['en' => '5 kg'], 'sku' => 'BOX-5', 'price' => 300, 'stock_quantity' => 9, 'attributes' => ['Size' => '5 kg'], 'is_active' => true]);
        BusinessContext::for($this->shop, function () use ($boxed, $box) {
            ItemListing::query()->create(['item_id' => $this->fish->id, 'product_id' => $boxed->id, 'product_variant_id' => $box->id, 'units' => '5.000']);
            app(StockService::class)->adjust($this->fish, -1, 'Sync', today());
        });
        $this->assertSame(2, $box->fresh()->stock_quantity); // 10 kg / 5 kg
        $this->order(1, $box, $boxed);
        $this->assertSame(5000, $this->level());
        $this->assertSame(1, $box->fresh()->stock_quantity);
        $this->assertSame(2, $this->pack->fresh()->stock_quantity); // the 2 kg pack follows the same item
        $this->booksAreRight();
    }

    public function test_a_failure_inside_business_tools_leaves_the_order_untouched(): void
    {
        // The item's stock is short (5 packs shown, but only 1 kg left): the issue is refused inside Business tools
        BusinessContext::for($this->shop, fn () => app(StockService::class)->adjust($this->fish, -9001, 'Spoiled', today()));
        $this->pack->forceFill(['stock_quantity' => 5])->save(); // as if the listing had not caught up yet
        $order = $this->order(2);
        $this->assertSame('pending', $order->fresh()->status);
        $this->assertSame(3, $this->pack->fresh()->stock_quantity);
        $this->assertSame(1000, $this->level());
        BusinessContext::for($this->shop, fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
        // The nightly comparison reports it, never fixes it
        $this->artisan('business:listings-check')->assertFailed();
        $this->assertSame(3, $this->pack->fresh()->stock_quantity);
    }

    public function test_linking_on_the_item_page(): void
    {
        $other = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 60, 'stock_quantity' => 0]);
        $stranger = Product::factory()->create(['price' => 60, 'stock_quantity' => 7]);
        $this->actingAs($this->shop)->get(route('seller.business.items.show', $this->fish->id))->assertOk()->assertSee('Listed on iruali');
        $this->actingAs($this->shop)->post(route('seller.business.items.listings.store', $this->fish->id), ['listing' => 'p:'.$stranger->id, 'units' => '1'])->assertNotFound();
        $this->actingAs($this->shop)->post(route('seller.business.items.listings.store', $this->fish->id), ['listing' => 'p:'.$other->id, 'units' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(10, $other->fresh()->stock_quantity);
        $this->assertSame(7, $stranger->fresh()->stock_quantity);
        $this->artisan('business:listings-check')->assertSuccessful();
        $this->actingAs($this->shop)->get(route('seller.stock'))->assertOk()->assertSee('data-follows-item', false)->assertSee('Set by Business tools stock');
        $this->booksAreRight();
    }

    public function test_commission_is_an_expense_and_a_paid_payout_clears_what_iruali_owes(): void
    {
        $this->shop->forceFill(['commission_rate' => 10])->save();
        $order = $this->pay($this->order(1));
        $part = \App\Models\SellerOrder::query()->where('order_id', $order->id)->sole();
        $commission = Num::toInt((string) $part->commission_amount, Num::MONEY);
        $this->assertSame(1200, $commission);
        $this->assertSame($commission, $this->balanceOf('expense.iruali'));
        $this->assertSame(12000 - $commission, $this->iruailOwes());

        // A renamed person is still the same one (found by its key, not its name)
        BusinessContext::for($this->shop, fn () => $this->iruali()?->forceFill(['name' => 'iruali payouts'])->save());
        $payout = \App\Models\SellerPayout::create(['seller_id' => $this->shop->id, 'amount' => 108, 'status' => 'paid', 'paid_at' => now()]);
        $part->forceFill(['payout_id' => $payout->id])->save();
        \App\Events\PayoutPaid::dispatch((int) $payout->id);
        \App\Events\PayoutPaid::dispatch((int) $payout->id); // once only
        BusinessContext::for($this->shop, function () {
            $iruali = Party::query()->where('system_key', Party::ONLINE_SALES)->sole();
            $this->assertSame(0, app(Books::class)->partyBalance($iruali));
            $this->assertSame(1, \App\Business\Models\Payment::query()->where('reference', 'like', 'Payout #%')->count());
            $this->assertSame('108.00', (string) \App\Business\Models\Doc::query()->sole()->paid);
        });
        $this->assertSame(10800, $this->balanceOf('bank'));
        $this->booksAreRight();
    }

    public function test_pre_order_stock_follows_and_bulk_edit_and_csv_leave_a_linked_listing_alone(): void
    {
        $order = $this->order(1);
        $line = $order->items()->firstOrFail();
        $line->forceFill(['is_preorder' => true, 'preorder_allocated_quantity' => 1])->save();
        \App\Events\PreorderStockAllocated::dispatch((int) $line->id, 1, 1);
        $this->assertSame(10001 - 4000, $this->level()); // 2 kg at checkout, 2 kg for the pre-order units
        // Back for all of it: at the cost it left at, and never more than went out
        \App\Events\OrderStockPutBack::dispatch((int) $line->id, 2, 'cancel');
        \App\Events\OrderStockPutBack::dispatch((int) $line->id, 1, 'return:9');
        $this->assertSame(10001, $this->level());
        $this->booksAreRight();

        $before = $this->pack->fresh()->stock_quantity;
        app(\App\Services\BulkProductService::class)->apply(collect([$this->pack->fresh()]), 'stock_set', 99);
        $this->assertSame($before, $this->pack->fresh()->stock_quantity);
    }

    // ---- Audit: these failed before the fixes ---------------------------------------------------

    protected function pay(Order $order): Order
    {
        app(\App\Services\PaymentService::class)->confirm($order->fresh());

        return $order->fresh();
    }

    protected function deliver(Order $order): Order
    {
        foreach (['processing', 'shipped', 'delivered'] as $status) {
            $this->assertTrue(app(OrderService::class)->updateOrderStatus($order->fresh(), $status), $status);
        }

        return $order->fresh();
    }

    protected function iruali(): ?Party
    {
        return BusinessContext::for($this->shop, fn () => Party::query()->where('system_key', Party::ONLINE_SALES)->first());
    }

    protected function balanceOf(string $account): int
    {
        return BusinessContext::for($this->shop, fn () => app(Books::class)->balance($account));
    }

    protected function iruailOwes(): int
    {
        $party = $this->iruali();

        return $party === null ? 0 : BusinessContext::for($this->shop, fn () => app(Books::class)->partyBalance($party));
    }

    protected function booksAreRight(): void
    {
        BusinessContext::for($this->shop, fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_audit_a_cancel_of_an_order_placed_before_the_link_changes_nothing(): void
    {
        BusinessContext::for($this->shop, fn () => ItemListing::query()->delete());
        $order = $this->order(2);
        BusinessContext::for($this->shop, fn () => ItemListing::query()->create(['item_id' => $this->fish->id, 'product_id' => $this->pack->id, 'units' => '2.000']));
        $this->assertTrue(app(OrderService::class)->updateOrderStatus($order->fresh(), 'cancelled'));
        $this->assertSame(10001, $this->level(), 'nothing went out, so nothing comes back');
        $this->assertSame(0, $this->balanceOf('sales'));
        $this->booksAreRight();
    }

    public function test_audit_a_cancel_after_the_issue_was_refused_receives_nothing(): void
    {
        BusinessContext::for($this->shop, fn () => app(StockService::class)->adjust($this->fish, -9001, 'Spoiled', today()));
        $this->pack->forceFill(['stock_quantity' => 5])->save();
        $order = $this->order(2); // the issue is refused inside Business tools
        $this->assertSame(1000, $this->level());
        $this->assertTrue(app(OrderService::class)->updateOrderStatus($order->fresh(), 'cancelled'));
        $this->assertSame(1000, $this->level());
        $this->booksAreRight();
    }

    public function test_audit_read_only_or_off_stock_frees_the_listing_and_the_check_reports_it_when_back_on(): void
    {
        $feature = ShopFeature::query()->where('shop_id', $this->shop->id)->where('feature', 'stock')->firstOrFail();
        $feature->forceFill(['state' => 'read_only'])->save();
        $this->assertFalse(StockEdits::linked($this->pack->id));
        app(StockEdits::class)->apply([$this->pack->id => 40], [], ['products' => [$this->pack->id => 5]], 'stock_page');
        $this->assertSame(40, $this->pack->fresh()->stock_quantity);
        $this->order(1);
        $this->assertSame(10001, $this->level(), 'Business tools cannot act while read-only');
        $this->artisan('business:listings-check')->assertSuccessful();

        $feature->forceFill(['state' => 'off'])->save();
        $feature->forceFill(['turned_off_at' => now()->subDays(100)])->save();
        app(StockEdits::class)->apply([$this->pack->id => 30], [], ['products' => [$this->pack->id => 39]], 'stock_page');
        $this->assertSame(30, $this->pack->fresh()->stock_quantity);

        $feature->forceFill(['state' => 'on'])->save();
        $this->assertTrue(StockEdits::linked($this->pack->id));
        $this->artisan('business:listings-check')->assertFailed(); // 30 shown, the item allows 5
        $this->booksAreRight();
    }

    public function test_audit_unlinked_with_an_order_open_then_cancelled_gives_the_units_back(): void
    {
        $order = $this->pay($this->order(1));
        BusinessContext::for($this->shop, fn () => ItemListing::query()->delete());
        $this->assertTrue(app(OrderService::class)->updateOrderStatus($order->fresh(), 'cancelled'));
        $this->assertSame(10001, $this->level());
        $this->assertSame(0, $this->iruailOwes());
        $this->assertSame(0, $this->balanceOf('sales'));
        $this->assertSame(0, $this->balanceOf('cogs'));
        $this->booksAreRight();
    }

    public function test_audit_a_payout_clears_online_sales_after_the_listing_is_unlinked(): void
    {
        $this->shop->bankAccount()->create(['bank' => 'bml', 'account_name' => 'Catch N Go', 'account_number' => '7730000123456']);
        $this->shop->forceFill(['commission_rate' => 10])->save();
        $this->deliver($this->pay($this->order(1)));
        $this->assertSame(12000 - 1200, $this->iruailOwes());
        BusinessContext::for($this->shop, fn () => ItemListing::query()->delete());
        $payout = app(\App\Services\PayoutService::class)->createPayout($this->shop->fresh(), null, 'T1', null, null);
        $this->assertNotNull($payout);
        $this->assertSame(0, $this->iruailOwes());
        $this->assertSame(10800, $this->balanceOf('bank'));
        $this->booksAreRight();
    }

    public function test_audit_shop_discounts_come_off_the_online_sale(): void
    {
        $this->shop->forceFill(['commission_rate' => 10])->save();
        $order = $this->order(2);
        $line = $order->items()->firstOrFail();
        $line->forceFill(['multibuy_discount' => 40])->save();
        $part = app(\App\Services\FulfilmentService::class)->refreshPart($order->fresh(), $this->shop->id);
        $this->assertSame('180.00', (string) $part->seller_earnings);
        $this->pay($order);
        $this->assertSame(20000, -$this->balanceOf('sales'));
        $this->assertSame(18000, $this->iruailOwes());
        $this->assertSame(2000, $this->balanceOf('expense.iruali'));
        $this->booksAreRight();
    }

    public function test_audit_a_gst_registered_shop_books_gst_on_its_online_sales(): void
    {
        \App\Models\ShopTaxProfile::create(['user_id' => $this->shop->id, 'gst_registered' => true, 'tin' => '1000002GST501', 'registered_name' => 'Catch N Go Pvt Ltd', 'business_address' => 'Malé']);
        \App\Models\Setting::set(['gst_rate' => 8]);
        $this->pay($this->order(1));
        $this->assertSame(889, -$this->balanceOf('gst_sales'));
        $this->assertSame(11111, -$this->balanceOf('sales'));
        $this->booksAreRight();
    }

    public function test_audit_stock_arrived_for_a_linked_pre_order_listing_is_refused(): void
    {
        $this->shop->forceFill(['preorders_allowed' => true])->save();
        $this->pack->forceFill(['preorder_enabled' => true, 'preorder_ship_date' => now()->addWeeks(2)->toDateString()])->save();
        // A customer waiting for the next delivery (its line's stock was counted already)
        BusinessContext::for($this->shop, fn () => ItemListing::query()->delete());
        $this->order(1)->items()->firstOrFail()->forceFill(['is_preorder' => true, 'preorder_allocated_quantity' => 0, 'preorder_ship_date' => now()->addWeeks(2)->toDateString()])->save();
        BusinessContext::for($this->shop, fn () => ItemListing::query()->create(['item_id' => $this->fish->id, 'product_id' => $this->pack->id, 'units' => '2.000']));
        $this->pack->forceFill(['stock_quantity' => 5])->save();
        $this->actingAs($this->shop)->get(route('seller.preorders'))->assertOk()->assertSee('data-follows-item', false)
            ->assertSee(route('seller.business.items.show', $this->fish->id), false);
        $this->actingAs($this->shop)->post(route('seller.preorders.arrived', $this->pack), ['received' => [0 => 10]])->assertSessionHasErrors('received');
        $this->assertSame(5, $this->pack->fresh()->stock_quantity);
        $this->assertSame(10001, $this->level());
        $this->booksAreRight();
    }

    public function test_audit_a_duplicate_follow_job_running_at_the_same_moment_books_once(): void
    {
        BusinessContext::for($this->shop, fn () => ItemListing::query()->delete());
        $order = $this->order(1);
        BusinessContext::for($this->shop, fn () => ItemListing::query()->create(['item_id' => $this->fish->id, 'product_id' => $this->pack->id, 'units' => '2.000']));
        $line = $order->items()->firstOrFail();
        $job = fn () => app()->call([new \App\Business\Jobs\FollowListingStock((int) $line->id, 'out', 1, 'order-item:'.$line->id.':out'), 'handle']);
        // A second copy runs right after the first one has looked for its key
        $fired = false;
        \Illuminate\Support\Facades\DB::listen(function ($query) use (&$fired, $job) {
            if (! $fired && str_contains($query->sql, 'biz_stock_moves') && str_contains($query->sql, '`key`')) {
                $fired = true;
                $job();
            }
        });
        try {
            $job();
        } catch (\Throwable $e) {
            // the slower copy may fail on the key; it is retried
        }
        $job();
        BusinessContext::for($this->shop, function () use ($line) {
            $this->assertSame(1, StockMove::query()->where('source_type', 'order_item')->where('source_id', $line->id)->count());
            $this->assertSame(1, \App\Business\Models\Entry::query()->where('source_type', 'order_item')->where('source_id', $line->id)->count());
        });
        $this->booksAreRight();
    }

    public function test_audit_a_free_listing_cancelled_keeps_stock_and_books_in_step(): void
    {
        $free = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 0, 'stock_quantity' => 0]);
        BusinessContext::for($this->shop, function () use ($free) {
            ItemListing::query()->create(['item_id' => $this->fish->id, 'product_id' => $free->id, 'units' => '1.000']);
            app(StockService::class)->adjust($this->fish, -1, 'Sync', today());
        });
        $cart = Cart::factory()->create(['user_id' => $this->customer->id, 'status' => 'active']);
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $free->id, 'quantity' => 1, 'price' => 0]);
        $order = app(OrderService::class)->createOrderFromCart($this->customer, ['shipping_address' => 'M. Blue House', 'shipping_city' => 'Hithadhoo', 'shipping_state' => 'Addu', 'shipping_zip' => '19020', 'shipping_country' => 'Maldives', 'shipping_phone' => '7771234', 'payment_method' => 'bml'], $cart)['order'];
        $this->assertSame(9000, $this->level());
        $this->assertTrue(app(OrderService::class)->updateOrderStatus($order->fresh(), 'cancelled'));
        $this->assertSame(10000, $this->level());
        $this->booksAreRight();
    }

    public function test_audit_a_paid_order_is_an_online_sale_under_selling(): void
    {
        $this->shop->forceFill(['commission_rate' => 10])->save();
        ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'selling', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        $order = $this->pay($this->order(2));
        $doc = BusinessContext::for($this->shop, fn () => \App\Business\Models\Doc::query()->where('kind', 'sale')->where('source_type', 'seller_order')->sole());
        $this->assertSame($this->iruali()?->id, $doc->party_id);
        $this->assertSame('216.00', (string) $doc->total); // 240 less 24 commission, owed by iruali
        $this->actingAs($this->shop)->get(route('seller.business.invoices.index'))->assertOk()->assertSee('Online');
        $this->actingAs($this->shop)->get(route('seller.business.invoices.show', $doc->id))->assertOk()
            ->assertSee($this->customer->name)->assertSee($order->order_number)->assertDontSee('Void this invoice');
        $this->actingAs($this->shop)->post(route('seller.business.invoices.void', $doc->id), ['reason' => 'Try'])->assertSessionHasErrors('void');
        $this->booksAreRight();
    }

    public function test_audit_the_product_form_shows_a_linked_listings_stock_read_only(): void
    {
        $this->actingAs($this->shop)->get(route('seller.products.edit', $this->pack))->assertOk()
            ->assertSee('data-follows-item', false)->assertSee(route('seller.business.items.show', $this->fish->id), false);
        $this->booksAreRight();
    }

    public function test_audit_the_nightly_check_skips_a_deleted_product(): void
    {
        $this->pack->delete();
        $this->artisan('business:listings-check')->assertSuccessful();
        $this->booksAreRight();
    }

    public function test_audit_the_marketplace_reaches_business_tools_only_through_events(): void
    {
        foreach (['OrderService', 'FulfilmentService', 'ReturnService', 'PreorderService', 'PayoutService', 'ShopApprovalService', 'PaymentService'] as $service) {
            $this->assertStringNotContainsString('App\\Business', (string) file_get_contents(app_path('Services/'.$service.'.php')), $service);
        }
        $this->booksAreRight();
    }

    public function test_audit_the_link_shape_is_checked(): void
    {
        $sized = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 60, 'stock_quantity' => 0, 'has_variants' => true]);
        $small = ProductVariant::create(['product_id' => $sized->id, 'type' => 'Size', 'name' => ['en' => 'S'], 'sku' => 'SZ-S', 'price' => 60, 'stock_quantity' => 3, 'attributes' => ['Size' => 'S'], 'is_active' => true]);
        $plain = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 60, 'stock_quantity' => 0]);
        $store = fn (string $listing, string $units = '1') => $this->actingAs($this->shop)->post(route('seller.business.items.listings.store', $this->fish->id), ['listing' => $listing, 'units' => $units]);
        $store('p:'.$sized->id)->assertSessionHasErrors('stock'); // options with their own stock: link each option
        $store('p:'.$plain->id, '0.0004')->assertSessionHasErrors('units');
        BusinessContext::for($this->shop, fn () => $this->assertSame(0, ItemListing::query()->whereIn('product_id', [$sized->id, $plain->id])->count()));
        $store('v:'.$small->id)->assertSessionHasNoErrors();
        $this->assertSame(10, $small->fresh()->stock_quantity);
        $this->booksAreRight();
    }

    // ---- Through the marketplace's own paths ---------------------------------------------------

    protected function admin(): User
    {
        return User::factory()->create();
    }

    public function test_a_return_restocked_through_returns_gives_back_its_units_and_the_payout_matches_the_bank(): void
    {
        $this->shop->bankAccount()->create(['bank' => 'bml', 'account_name' => 'Catch N Go', 'account_number' => '7730000123456']);
        $this->shop->forceFill(['commission_rate' => 10])->save();
        $order = $this->deliver($this->pay($this->order(2)));
        $this->assertSame(21600, $this->iruailOwes());
        $part = \App\Models\SellerOrder::query()->where('order_id', $order->id)->sole();
        $line = $order->items()->firstOrFail();

        // One of the two packs comes back and goes on sale again
        $return = app(\App\Services\ReturnService::class)->request($part, $this->customer, [$line->id => 1], 'changed_mind', 'Too much fish.', null);
        $this->assertNotNull($return);
        $this->assertTrue(app(\App\Services\ReturnService::class)->approve($return, 120, true, null, $this->admin()));
        $this->assertSame(10001 - 2000, $this->level());
        $this->assertSame(4, $this->pack->fresh()->stock_quantity); // follows the item: 8.001 kg / 2 kg
        $this->assertSame(8000, $this->balanceOf('cogs'));
        $this->assertSame(12000, -$this->balanceOf('sales'));
        $this->assertSame(10800, $this->iruailOwes()); // one pack less its commission
        BusinessContext::for($this->shop, function () {
            $docs = \App\Business\Models\Doc::query()->orderBy('id')->get();
            $this->assertSame(['void', 'posted'], $docs->pluck('status')->all()); // voided and made again for what is left
            $this->assertSame('108.00', (string) $docs->last()->total);
        });
        $this->booksAreRight();

        // The payout takes the return's deduction: what reaches the bank is what iruali still owed
        $payout = app(\App\Services\PayoutService::class)->createPayout($this->shop->fresh(), null, 'T1', null, null);
        $this->assertNotNull($payout);
        $this->assertSame(Num::toInt((string) $payout->amount, Num::MONEY), $this->balanceOf('bank'));
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }

    public function test_a_return_after_the_payout_is_set_against_the_next_payout(): void
    {
        $this->shop->bankAccount()->create(['bank' => 'bml', 'account_name' => 'Catch N Go', 'account_number' => '7730000123456']);
        $this->shop->forceFill(['commission_rate' => 10])->save();
        $order = $this->deliver($this->pay($this->order(2)));
        app(\App\Services\PayoutService::class)->createPayout($this->shop->fresh(), null, 'T1', null, null);
        $this->assertSame(0, $this->iruailOwes());
        $this->assertSame(21600, $this->balanceOf('bank'));

        $part = \App\Models\SellerOrder::query()->where('order_id', $order->id)->sole();
        $return = app(\App\Services\ReturnService::class)->request($part, $this->customer, [$order->items()->firstOrFail()->id => 1], 'changed_mind', 'Too much fish.', null);
        $this->assertTrue(app(\App\Services\ReturnService::class)->approve($return, 120, true, null, $this->admin()));
        $this->assertSame(-10800, $this->iruailOwes(), 'the shop owes iruali the returned pack until the next payout takes it');
        $this->booksAreRight();

        // The next order's payout has the return taken off: the books follow the bank
        $this->deliver($this->pay($this->order(2)));
        $payout = app(\App\Services\PayoutService::class)->createPayout($this->shop->fresh(), null, 'T2', null, null);
        $this->assertSame('108.00', (string) $payout?->amount); // 216.00 earned less the 108.00 returned
        $this->assertSame(21600 + 10800, $this->balanceOf('bank'));
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }

    public function test_a_shop_part_cancelled_on_its_own_gives_back_its_units_and_its_sale(): void
    {
        $other = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Reefline']);
        $cart = Cart::factory()->create(['user_id' => $this->customer->id, 'status' => 'active']);
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $this->pack->id, 'quantity' => 2, 'price' => 120]);
        $theirs = Product::factory()->create(['seller_id' => $other->id, 'price' => 50, 'stock_quantity' => 10]);
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $theirs->id, 'quantity' => 1, 'price' => 50]);
        $order = $this->pay(app(OrderService::class)->createOrderFromCart($this->customer, ['shipping_address' => 'M. Blue House', 'shipping_city' => 'Hithadhoo', 'shipping_state' => 'Addu', 'shipping_zip' => '19020', 'shipping_country' => 'Maldives', 'shipping_phone' => '7771234', 'payment_method' => 'bml'], $cart)['order']);
        $this->assertSame(10001 - 4000, $this->level());
        $this->assertSame(21600, $this->iruailOwes()); // 2 × 120.00 less the 10% commission

        $fulfil = app(\App\Services\FulfilmentService::class);
        $theirPart = $order->sellerOrders()->where('seller_id', $other->id)->sole();
        $this->assertTrue($fulfil->advance($theirPart, 'processing'));
        $this->assertTrue($fulfil->advance($theirPart->fresh(), 'shipped'));
        $this->assertNull($fulfil->cancelPart($order->sellerOrders()->where('seller_id', $this->shop->id)->sole(), $this->admin()));

        $this->assertSame(10001, $this->level());
        $this->assertSame(5, $this->pack->fresh()->stock_quantity);
        $this->assertSame(0, $this->balanceOf('sales'));
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }

    public function test_csv_and_bulk_edit_leave_a_linked_listing_alone_and_set_it_when_stock_is_read_only(): void
    {
        $this->pack->forceFill(['sku' => 'FISH-2KG'])->save();
        $csv = function (int $stock): void {
            $service = app(\App\Services\ProductCsvService::class);
            $row = array_fill_keys(\App\Services\ProductCsvService::COLUMNS, '');
            $row['sku'] = 'FISH-2KG';
            $row['stock'] = (string) $stock;
            $text = implode(',', \App\Services\ProductCsvService::COLUMNS)."\n".implode(',', array_map(fn ($v) => '"'.$v.'"', $row))."\n";
            $service->apply($this->shop, $service->parse($text)['rows'] ?? $service->parse($text));
        };
        $this->actingAs($this->shop);
        $csv(40);
        $this->assertSame(5, $this->pack->fresh()->stock_quantity);
        app(\App\Services\BulkProductService::class)->apply(collect([$this->pack->fresh()]), 'stock_set', 99);
        $this->assertSame(5, $this->pack->fresh()->stock_quantity);

        ShopFeature::query()->where('shop_id', $this->shop->id)->where('feature', 'stock')->update(['state' => 'read_only']);
        $csv(40);
        $this->assertSame(40, $this->pack->fresh()->stock_quantity);
        app(\App\Services\BulkProductService::class)->apply(collect([$this->pack->fresh()]), 'stock_set', 12);
        $this->assertSame(12, $this->pack->fresh()->stock_quantity);
        $this->booksAreRight();
    }

    public function test_while_stock_is_read_only_orders_and_other_moves_leave_the_item_and_the_listing_apart_and_a_payout_still_clears(): void
    {
        $this->shop->bankAccount()->create(['bank' => 'bml', 'account_name' => 'Catch N Go', 'account_number' => '7730000123456']);
        $order = $this->deliver($this->pay($this->order(1)));
        $this->assertSame(10800, $this->iruailOwes());
        ShopFeature::query()->where('shop_id', $this->shop->id)->where('feature', 'stock')->update(['state' => 'read_only']);

        // A purchase, a batch or a trip's catch moving the item no longer sets the listing (it never saw these orders)
        BusinessContext::for($this->shop, fn () => app(StockService::class)->adjust($this->fish, 6000, 'Bought', today()));
        $this->assertSame(4, $this->pack->fresh()->stock_quantity, 'the shop set nothing, so the listing keeps its own number');
        // A cancel does not move the item either
        $second = $this->order(1);
        $this->assertTrue(app(OrderService::class)->updateOrderStatus($second->fresh(), 'cancelled'));
        $this->assertSame(10001 - 2000 + 6000, $this->level());

        // What iruali owed for the sale made while stock was on is still cleared by the payout
        app(\App\Services\PayoutService::class)->createPayout($this->shop->fresh(), null, 'T1', null, null);
        $this->assertSame(0, $this->iruailOwes());
        $this->assertSame(10800, $this->balanceOf('bank'));
        $this->booksAreRight();
    }

    public function test_cash_on_delivery_and_bank_transfer_are_sales_once_the_money_is_confirmed(): void
    {
        foreach ([\App\Services\ManualPaymentService::COD, \App\Services\ManualPaymentService::TRANSFER] as $method) {
            $cart = Cart::factory()->create(['user_id' => $this->customer->id, 'status' => 'active']);
            CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $this->pack->id, 'quantity' => 1, 'price' => 120]);
            $result = app(OrderService::class)->createOrderFromCart($this->customer, ['shipping_address' => 'M. Blue House', 'shipping_city' => 'Hithadhoo', 'shipping_state' => 'Addu', 'shipping_zip' => '19020', 'shipping_country' => 'Maldives', 'shipping_phone' => '7771234', 'payment_method' => $method, 'delivery_area' => \App\Services\DeliveryService::AREA_GREATER_MALE], $cart);
            $this->assertTrue($result['success'], $method.': '.($result['message'] ?? ''));
            $sales = $this->balanceOf('sales');
            $this->assertSame(0, $this->iruailOwes(), $method.': not a sale before the money is in');
            $this->assertTrue(app(\App\Services\ManualPaymentService::class)->confirm($result['order']->fresh(), $this->admin(), 'REF-'.$method));
            $this->assertSame($sales - 12000, $this->balanceOf('sales'), $method);
            $this->assertSame(10800, $this->iruailOwes(), $method);
            // Set aside for the next method: cleared as a payout would
            BusinessContext::for($this->shop, fn () => app(\App\Business\Services\PaymentService::class)->record($this->iruali(), 'in', 10800, today(), app(Books::class)->account('bank')));
        }
        $this->assertSame(10001 - 4000, $this->level());
        $this->booksAreRight();
    }

    public function test_a_failure_booking_the_sale_never_stops_the_payment(): void
    {
        $order = $this->order(1);
        // Booking the sale fails inside Business tools (books closed through today no longer do: the sale goes on the first open day)
        $this->partialMock(\App\Business\Listings\OnlineSales::class, fn ($mock) => $mock->shouldReceive('sync')->andThrow(new \App\Business\Services\BooksException('Down.')));
        $paid = $this->pay($order);
        $this->assertSame('paid', $paid->payment_status);
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }
}
