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
        $order = $this->order(2);
        $this->assertSame(10001 - 4000, $this->level());
        $this->assertSame(3, $this->pack->fresh()->stock_quantity);
        BusinessContext::for($this->shop, function () {
            $iruali = Party::query()->where('name', 'iruali (online sales)')->firstOrFail();
            // 2 × 120.00 less iruali's commission, owed by iruali until the payout; the commission is the shop's expense
            $this->assertSame(24000 - app(Books::class)->balance('expense.iruali'), app(Books::class)->partyBalance($iruali));
            $this->assertSame(16000, app(Books::class)->balance('cogs')); // 4 kg at 40.00
            $this->assertSame([], app(BooksCheck::class)->problems());
        });

        $this->assertTrue(app(OrderService::class)->updateOrderStatus($order->fresh(), 'cancelled'));
        $this->assertSame(10001, $this->level());
        $this->assertSame(5, $this->pack->fresh()->stock_quantity);
        BusinessContext::for($this->shop, function () {
            $this->assertSame(0, app(Books::class)->balance('cogs'));
            $this->assertSame(0, app(Books::class)->balance('sales'));
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
        // A repeat of the same line changes nothing
        \App\Business\Listings\ListingFollower::putBack($order->items()->firstOrFail(), 2, 'cancel');
        $this->assertSame(10001, $this->level());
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
    }

    public function test_a_listing_unlinked_with_orders_open_and_a_return_put_back(): void
    {
        $order = $this->order(1);
        $line = $order->items()->firstOrFail();
        // A return of the unit: received back at the cost it left at
        \App\Business\Listings\ListingFollower::putBack($line, 1, 'return:1');
        $this->assertSame(10001, $this->level());
        BusinessContext::for($this->shop, fn () => $this->assertSame(1, StockMove::query()->where('key', 'order-item:'.$line->id.':return:1')->count()));

        $second = $this->order(1);
        BusinessContext::for($this->shop, fn () => ItemListing::query()->delete());
        $this->assertTrue(app(OrderService::class)->updateOrderStatus($second->fresh(), 'cancelled'));
        $this->assertSame(10001 - 2000, $this->level()); // unlinked: the item is left as it was
        BusinessContext::for($this->shop, fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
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
    }

    public function test_commission_is_an_expense_and_a_paid_payout_clears_what_iruali_owes(): void
    {
        $this->shop->forceFill(['commission_rate' => 10])->save();
        $order = $this->order(1);
        $part = \App\Models\SellerOrder::query()->where('order_id', $order->id)->sole();
        $commission = Num::toInt((string) $part->commission_amount, Num::MONEY);
        $this->assertGreaterThan(0, $commission);
        $iruali = BusinessContext::for($this->shop, fn () => Party::query()->where('name', 'iruali (online sales)')->firstOrFail());
        BusinessContext::for($this->shop, function () use ($iruali, $commission) {
            $this->assertSame($commission, app(Books::class)->balance('expense.iruali'));
            $this->assertSame(12000 - $commission, app(Books::class)->partyBalance($iruali));
        });

        $payout = \App\Models\SellerPayout::create(['seller_id' => $this->shop->id, 'amount' => 100, 'status' => 'paid', 'paid_at' => now()]);
        $part->forceFill(['payout_id' => $payout->id])->save();
        \App\Business\Listings\ListingFollower::payoutPaid($payout);
        \App\Business\Listings\ListingFollower::payoutPaid($payout); // once only
        BusinessContext::for($this->shop, function () use ($iruali) {
            $this->assertSame(0, app(Books::class)->partyBalance($iruali));
            $this->assertSame(1, \App\Business\Models\Payment::query()->where('reference', 'like', 'Payout #%')->count());
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
    }

    public function test_pre_order_stock_follows_and_bulk_edit_and_csv_leave_a_linked_listing_alone(): void
    {
        $order = $this->order(1);
        $line = $order->items()->firstOrFail();
        $line->forceFill(['is_preorder' => true, 'preorder_allocated_quantity' => 1])->save();
        \App\Business\Listings\ListingFollower::preorderAllocated($line, 1);
        $this->assertSame(10001 - 4000, $this->level()); // 2 kg at checkout, 2 kg for the pre-order units
        // Back for all of it: at the cost it left at
        \App\Business\Listings\ListingFollower::putBack($line, 2, 'cancel');
        $this->assertSame(10001, $this->level());
        BusinessContext::for($this->shop, fn () => $this->assertSame([], app(BooksCheck::class)->problems()));

        $before = $this->pack->fresh()->stock_quantity;
        app(\App\Services\BulkProductService::class)->apply(collect([$this->pack->fresh()]), 'stock_set', 99);
        $this->assertSame($before, $this->pack->fresh()->stock_quantity);
    }
}
