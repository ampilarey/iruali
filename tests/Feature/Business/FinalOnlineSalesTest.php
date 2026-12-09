<?php

namespace Tests\Feature\Business;

use App\Business\Billing\BusinessBilling;
use App\Business\Billing\ShopFeature;
use App\Business\Billing\ShopFeatureCharge;
use App\Business\Models\Doc;
use App\Business\Models\Entry;
use App\Business\Models\Item;
use App\Business\Models\ItemListing;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Models\Setting;
use App\Business\Models\StockMove;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\StockService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Events\PayoutPaid;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\SellerOrder;
use App\Models\SellerPayout;
use App\Models\ShopTaxProfile;
use App\Models\TelegramFlow;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PayoutService;
use App\Services\ReturnService;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Online sales of linked listings (docs/BUSINESS_TOOLS_BUILD.md, part 10), from the final review:
 *
 *  - final-10: with the books closed through today, an order, a cancel and a payout still reach the
 *    books, on the first open day, so the listing never offers again what was sold;
 *  - final-11: a payout's bank figure is what the payout paid: iruali's fees and the refunds taken
 *    from it are booked, and "owed by iruali" clears;
 *  - final-15: iruali's payouts clear what it owes, so no payment from (or to) iruali is entered by hand.
 *
 * Catch N Go: 10.001 kg of reef fish at 40.00 a kg, sold online in 2 kg packs at 120.00 (5 packs fit),
 * 10% commission.
 */
class FinalOnlineSalesTest extends TestCase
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
        $this->shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Catch N Go', 'commission_rate' => 10]);
        $this->shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        $this->shop->bankAccount()->create(['bank' => 'bml', 'account_name' => 'Catch N Go', 'account_number' => '7730000123456']);
        foreach (['stock', 'selling', 'buying', 'money'] as $feature) {
            ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => $feature, 'state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        $this->pack = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 120, 'stock_quantity' => 50]);
        BusinessContext::for($this->shop, function () {
            Setting::query()->create(['kind' => 'fishing']);
            app(Books::class)->ensureAccounts();
            $this->fish = Item::query()->create(['name' => 'Reef fish', 'unit' => 'kg', 'kind' => 'goods']);
            app(StockService::class)->opening($this->fish, 10000, 400000, today()); // 10 kg at 40.00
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

    /** An order through checkout: packs, and any other products of the shop's as [product, quantity]. */
    protected function order(int $packs, array $others = []): Order
    {
        $cart = Cart::factory()->create(['user_id' => $this->customer->id, 'status' => 'active']);
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $this->pack->id, 'quantity' => $packs, 'price' => 120]);
        foreach ($others as [$product, $quantity]) {
            CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $product->id, 'quantity' => $quantity, 'price' => $product->price]);
        }

        return app(OrderService::class)->createOrderFromCart($this->customer, [
            'shipping_address' => 'M. Blue House', 'shipping_city' => 'Hithadhoo', 'shipping_state' => 'Addu',
            'shipping_zip' => '19020', 'shipping_country' => 'Maldives', 'shipping_phone' => '7771234', 'payment_method' => 'bml',
        ], $cart)['order'];
    }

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

    protected function payout(): SellerPayout
    {
        $payout = app(PayoutService::class)->createPayout($this->shop->fresh(), null, 'T1', null, null);
        $this->assertNotNull($payout);

        return $payout;
    }

    /** The stock feature with a monthly price: one charge made now, taken from the next payout. */
    protected function fee(string $price): ShopFeatureCharge
    {
        $feature = ShopFeature::query()->where('shop_id', $this->shop->id)->where('feature', 'stock')->firstOrFail();
        $feature->forceFill(['billing' => ShopFeature::MONTHLY, 'price' => $price, 'billing_from' => today()->toDateString()])->save();
        $this->assertSame(1, app(BusinessBilling::class)->charge($feature->fresh(), today()));

        return ShopFeatureCharge::query()->where('shop_id', $this->shop->id)->sole();
    }

    protected function level(): int
    {
        return BusinessContext::for($this->shop, fn () => Num::toInt((string) $this->fish->refresh()->stock_qty, Num::QUANTITY));
    }

    protected function iruali(): ?Party
    {
        return BusinessContext::for($this->shop, fn () => Party::query()->where('system_key', Party::ONLINE_SALES)->first());
    }

    protected function balanceOf(string $account, ?Carbon $to = null): int
    {
        return BusinessContext::for($this->shop, fn () => app(Books::class)->balance($account, null, $to));
    }

    protected function iruailOwes(): int
    {
        $party = $this->iruali();

        return $party === null ? 0 : BusinessContext::for($this->shop, fn () => app(Books::class)->partyBalance($party));
    }

    protected function laari(SellerPayout $payout): int
    {
        return Num::toInt((string) $payout->amount, Num::MONEY);
    }

    protected function booksAreRight(): void
    {
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    // ---- final-10: the books closed through today ------------------------------------------------

    public function test_closed_through_today_an_order_follows_the_item_on_the_first_open_day_and_nothing_is_offered_twice(): void
    {
        $this->actingAs($this->shop)->post(route('seller.business.books.close'), ['closed_through' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->pay($this->order(2));

        // The item follows the order and the paid sale is booked, both on the first open day
        $this->assertSame(10001 - 4000, $this->level());
        $this->assertSame(3, $this->pack->fresh()->stock_quantity);
        $this->assertSame(16000, $this->balanceOf('cogs')); // 4 kg at 40.00
        $this->assertSame(24000, -$this->balanceOf('sales'));
        $this->assertSame(21600, $this->iruailOwes()); // 2 × 120.00 less the 10% commission
        $tomorrow = today()->addDay()->toDateString();
        BusinessContext::for($this->shop, function () use ($tomorrow) {
            $this->assertSame([$tomorrow], StockMove::query()->where('source_type', 'order_item')->get()->map(fn (StockMove $m) => $m->date->toDateString())->unique()->values()->all());
            $this->assertSame($tomorrow, Doc::query()->where('source_type', 'seller_order')->sole()->date->toDateString());
            $this->assertSame(0, Entry::query()->whereIn('source_type', ['order_item', 'doc'])->whereDate('date', '<=', today()->toDateString())->count(), 'nothing on a closed day');
        });
        $this->assertSame(0, $this->balanceOf('cogs', today()), 'the closed day keeps its figures');

        // The next day a purchase moves the item: the listing is what the real stock allows (7.001 kg = 3 packs)
        Carbon::setTestNow('2027-03-16 09:00:00');
        BusinessContext::for($this->shop, fn () => app(StockService::class)->adjust($this->fish, 1000, 'Bought', today()));
        $this->assertSame(10001 - 4000 + 1000, $this->level());
        $this->assertSame(3, $this->pack->fresh()->stock_quantity);
        $this->artisan('business:listings-check')->assertSuccessful();
        $this->booksAreRight();
    }

    public function test_closed_through_today_a_cancel_gives_the_units_and_the_sale_back(): void
    {
        $order = $this->pay($this->order(2));
        $this->assertSame(21600, $this->iruailOwes());
        BusinessContext::for($this->shop, fn () => app(Books::class)->closeThrough(today()));

        $this->assertTrue(app(OrderService::class)->updateOrderStatus($order->fresh(), 'cancelled'));
        $this->assertSame(10001, $this->level());
        $this->assertSame(5, $this->pack->fresh()->stock_quantity);
        $this->assertSame(0, $this->balanceOf('cogs'));
        $this->assertSame(0, $this->balanceOf('sales'));
        $this->assertSame(0, $this->balanceOf('expense.iruali'));
        $this->assertSame(0, $this->iruailOwes());
        // Today stays as it was closed; the cancel is on the first open day
        $this->assertSame(16000, $this->balanceOf('cogs', today()));
        $this->assertSame(24000, -$this->balanceOf('sales', today()));
        $this->booksAreRight();
    }

    public function test_closed_through_today_a_payout_is_received_on_the_first_open_day(): void
    {
        $this->deliver($this->pay($this->order(2)));
        BusinessContext::for($this->shop, fn () => app(Books::class)->closeThrough(today()));

        $payout = $this->payout();
        $this->assertSame(21600, $this->laari($payout));
        $this->assertSame(21600, $this->balanceOf('bank'));
        $this->assertSame(0, $this->iruailOwes());
        BusinessContext::for($this->shop, fn () => $this->assertSame(today()->addDay()->toDateString(), Payment::query()->where('reference', 'Payout #'.$payout->id)->sole()->date->toDateString()));
        $this->booksAreRight();
    }

    // ---- final-11: what the payout really paid ----------------------------------------------------

    public function test_a_business_tools_fee_taken_from_the_payout_is_an_iruali_fee_and_the_bank_gets_the_payout(): void
    {
        $this->fee('50.00');
        $this->deliver($this->pay($this->order(2)));
        $this->assertSame(21600, $this->iruailOwes());
        $this->assertSame(2400, $this->balanceOf('expense.iruali')); // the commission

        // By hand: 216.00 earned (2 × 120.00 less 24.00 commission) less the 50.00 fee
        $payout = $this->payout();
        $this->assertSame(16600, $this->laari($payout));
        $this->assertSame(16600, $this->balanceOf('bank'), 'the bank gets what the payout paid');
        $this->assertSame(2400 + 5000, $this->balanceOf('expense.iruali'), 'the fee is one of iruali\'s fees');
        $this->assertSame(0, $this->balanceOf('gst_purchases'), 'neither is registered for GST');
        $this->assertSame(0, $this->iruailOwes());
        BusinessContext::for($this->shop, function () use ($payout) {
            $this->assertSame('216.00', (string) Doc::query()->where('source_type', 'seller_order')->sole()->paid);
            $this->assertSame(['166.00'], Payment::query()->where('reference', 'Payout #'.$payout->id)->whereHas('account', fn ($q) => $q->where('key', 'bank'))->pluck('amount')->map(fn ($a) => (string) $a)->all());
        });

        // Once only
        PayoutPaid::dispatch((int) $payout->id);
        $this->assertSame(16600, $this->balanceOf('bank'));
        $this->assertSame(7400, $this->balanceOf('expense.iruali'));
        $this->booksAreRight();
    }

    public function test_a_listing_helper_fee_taken_from_the_payout_is_an_iruali_fee_too(): void
    {
        $listing = \App\Models\AiListing::create(['seller_id' => $this->shop->id, 'status' => \App\Models\AiListing::READY, 'photos' => []]);
        // As AiFees::charge() takes it
        \App\Models\SellerAdjustment::create(['seller_id' => $this->shop->id, 'amount' => -15, 'reason' => 'Listing helper: Reef fish 2 kg', 'ai_listing_id' => $listing->id]);
        $this->fee('50.00');
        $this->deliver($this->pay($this->order(2)));

        // By hand: 216.00 less the 15.00 helper fee and the 50.00 Business tools fee
        $payout = $this->payout();
        $this->assertSame(15100, $this->laari($payout));
        $this->assertSame(15100, $this->balanceOf('bank'));
        $this->assertSame(2400 + 1500 + 5000, $this->balanceOf('expense.iruali'));
        $this->assertSame(0, $this->iruailOwes());
        // Each fee says what it was, as the payout statement does
        $reasons = \App\Models\SellerAdjustment::query()->where('payout_id', $payout->id)->orderBy('id')->pluck('reason')->map(fn ($reason) => $reason.', taken from payout #'.$payout->id)->all();
        $this->assertSame('Listing helper: Reef fish 2 kg, taken from payout #'.$payout->id, $reasons[0]);
        BusinessContext::for($this->shop, fn () => $this->assertSame($reasons,
            Payment::query()->where('reference', 'Payout #'.$payout->id)->whereHas('account', fn ($q) => $q->where('key', 'expense.iruali'))->orderBy('id')->pluck('note')->all()));
        $this->booksAreRight();
    }

    public function test_a_refund_beyond_what_iruali_owes_on_the_books_comes_out_of_the_bank(): void
    {
        $first = $this->deliver($this->pay($this->order(2)));
        $this->payout();
        $part = SellerOrder::query()->where('order_id', $first->id)->sole();
        $return = app(ReturnService::class)->request($part, $this->customer, [$first->items()->firstOrFail()->id => 1], 'changed_mind', 'Not needed.', null);
        $this->assertTrue(app(ReturnService::class)->approve($return, 120, false, null, User::factory()->create()));

        // The next payout is for a product not linked to an item (not in the books): 200.00 less 20.00 commission, less the 108.00 refunded
        $loose = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 200, 'stock_quantity' => 10]);
        $cart = Cart::factory()->create(['user_id' => $this->customer->id, 'status' => 'active']);
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $loose->id, 'quantity' => 1, 'price' => 200]);
        $this->deliver($this->pay(app(OrderService::class)->createOrderFromCart($this->customer, ['shipping_address' => 'M. Blue House', 'shipping_city' => 'Hithadhoo', 'shipping_state' => 'Addu', 'shipping_zip' => '19020', 'shipping_country' => 'Maldives', 'shipping_phone' => '7771234', 'payment_method' => 'bml'], $cart)['order']));
        $payout = app(PayoutService::class)->createPayout($this->shop->fresh(), null, 'T2', null, null);
        $this->assertSame(7200, $this->laari($payout));

        // The refund comes off the sales and out of the bank; nothing is left owed either way
        $this->assertSame(21600 - 10800, $this->balanceOf('bank'));
        $this->assertSame(24000 - 10800, -$this->balanceOf('sales'));
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }

    public function test_the_fees_gst_is_claimed_when_iruali_and_the_shop_are_both_registered(): void
    {
        \App\Models\Setting::set(['gst_registered' => 1, 'gst_tin' => '1000001GST501', 'gst_rate' => 8]);
        ShopTaxProfile::create(['user_id' => $this->shop->id, 'gst_registered' => true, 'tin' => '1012345GST501', 'registered_name' => 'Catch N Go Pvt Ltd', 'business_address' => 'Malé']);
        $charge = $this->fee('50.00');
        $this->assertSame('3.70', (string) $charge->gst_amount); // 50.00 × 8/108
        $this->deliver($this->pay($this->order(2)));
        $this->assertSame(21600, $this->iruailOwes());
        $expense = $this->balanceOf('expense.iruali');
        $gst = $this->balanceOf('gst_purchases');

        $payout = $this->payout();
        $this->assertSame(16600, $this->laari($payout));
        $this->assertSame(16600, $this->balanceOf('bank'));
        $this->assertSame($expense + 4630, $this->balanceOf('expense.iruali'), 'the fee less its GST');
        $this->assertSame($gst + 370, $this->balanceOf('gst_purchases'), 'the GST in the fee is claimed');
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }

    public function test_a_refund_without_a_restock_is_taken_off_the_sale_when_the_payout_takes_it(): void
    {
        $order = $this->deliver($this->pay($this->order(2)));
        $part = SellerOrder::query()->where('order_id', $order->id)->sole();
        $return = app(ReturnService::class)->request($part, $this->customer, [$order->items()->firstOrFail()->id => 1], 'changed_mind', 'Not needed.', null);
        $this->assertNotNull($return);
        $this->assertTrue(app(ReturnService::class)->approve($return, 120, false, null, User::factory()->create()));
        $this->assertSame(10001 - 4000, $this->level(), 'nothing came back to stock');
        $this->assertSame(21600, $this->iruailOwes(), 'the books hear of the refund with the payout');

        // By hand: 216.00 earned less the pack refunded (120.00 less its 12.00 commission)
        $payout = $this->payout();
        $this->assertSame(10800, $this->laari($payout));
        $this->assertSame(10800, $this->balanceOf('bank'));
        $this->assertSame(0, $this->iruailOwes());
        $this->assertSame(24000 - 10800, -$this->balanceOf('sales'), 'what the shop gave back comes off its sales');
        $this->assertSame(16000, $this->balanceOf('cogs'), 'the pack did not come back');
        $this->booksAreRight();
    }

    public function test_a_return_after_the_payout_with_no_restock_comes_off_the_next_payout(): void
    {
        $first = $this->deliver($this->pay($this->order(2)));
        $this->payout();
        $this->assertSame(21600, $this->balanceOf('bank'));
        $part = SellerOrder::query()->where('order_id', $first->id)->sole();
        $return = app(ReturnService::class)->request($part, $this->customer, [$first->items()->firstOrFail()->id => 1], 'changed_mind', 'Not needed.', null);
        $this->assertTrue(app(ReturnService::class)->approve($return, 120, false, null, User::factory()->create()));

        $this->deliver($this->pay($this->order(2)));
        $payout = app(PayoutService::class)->createPayout($this->shop->fresh(), null, 'T2', null, null);
        $this->assertSame(10800, $this->laari($payout)); // 216.00 less the 108.00 refunded
        $this->assertSame(21600 + 10800, $this->balanceOf('bank'));
        $this->assertSame(0, $this->iruailOwes());
        $this->assertSame(48000 - 10800, -$this->balanceOf('sales'));
        $this->booksAreRight();
    }

    public function test_earnings_of_listings_not_linked_stay_out_of_the_books_and_the_fee_still_clears(): void
    {
        $this->fee('50.00');
        $loose = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 60, 'stock_quantity' => 10]); // not linked to an item
        $this->deliver($this->pay($this->order(2, [[$loose, 1]])));
        $this->assertSame(21600, $this->iruailOwes(), 'only the linked packs are an online sale');

        // By hand: (240.00 + 60.00) less 30.00 commission, less the 50.00 fee = 220.00; the loose line's 54.00 is not in the books
        $payout = $this->payout();
        $this->assertSame(22000, $this->laari($payout));
        $this->assertSame(22000 - 5400, $this->balanceOf('bank'));
        $this->assertSame(2400 + 5000, $this->balanceOf('expense.iruali'));
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }

    public function test_a_return_restocked_before_the_payout_is_not_taken_off_twice(): void
    {
        $this->fee('20.00');
        $order = $this->deliver($this->pay($this->order(2)));
        $part = SellerOrder::query()->where('order_id', $order->id)->sole();
        $return = app(ReturnService::class)->request($part, $this->customer, [$order->items()->firstOrFail()->id => 1], 'changed_mind', 'Not needed.', null);
        $this->assertTrue(app(ReturnService::class)->approve($return, 120, true, null, User::factory()->create()));
        $this->assertSame(10800, $this->iruailOwes(), 'the sale was made again for one pack');

        // By hand: 216.00 less the 108.00 returned less the 20.00 fee
        $payout = $this->payout();
        $this->assertSame(8800, $this->laari($payout));
        $this->assertSame(8800, $this->balanceOf('bank'));
        $this->assertSame(12000, -$this->balanceOf('sales'));
        $this->assertSame(1200 + 2000, $this->balanceOf('expense.iruali'));
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }

    /**
     * 2 packs and a loose product (60.00, not linked) on one order; one return of a pack and the loose
     * product, 180.00 refunded. The shop gives back 162.00: 108.00 for the pack (in the books) and 54.00
     * for the loose product (never in them, like its earnings).
     */
    protected function mixedReturn(bool $restock): SellerPayout
    {
        $loose = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 60, 'stock_quantity' => 10]);
        $order = $this->deliver($this->pay($this->order(2, [[$loose, 1]])));
        $part = SellerOrder::query()->where('order_id', $order->id)->sole();
        $lines = $order->items()->get()->keyBy('product_id');
        $return = app(ReturnService::class)->request($part, $this->customer, [$lines[$this->pack->id]->id => 1, $lines[$loose->id]->id => 1], 'changed_mind', 'Not needed.', null);
        $this->assertNotNull($return);
        $this->assertTrue(app(ReturnService::class)->approve($return, 180, $restock, null, User::factory()->create()));
        $this->assertSame(-16200, Num::toInt((string) \App\Models\SellerAdjustment::query()->where('return_request_id', $return->id)->sole()->amount, Num::MONEY));

        // By hand: (240.00 + 60.00) less 30.00 commission, less the 162.00 given back
        $payout = $this->payout();
        $this->assertSame(10800, $this->laari($payout));

        return $payout;
    }

    public function test_a_return_of_a_linked_and_a_loose_line_restocked_takes_only_the_linked_share_off(): void
    {
        $this->mixedReturn(true);

        // The pack still sold: 120.00 of sales, 108.00 after commission in the bank
        $this->assertSame(10800, $this->balanceOf('bank'));
        $this->assertSame(12000, -$this->balanceOf('sales'));
        $this->assertSame(1200, $this->balanceOf('expense.iruali'));
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }

    public function test_a_return_of_a_linked_and_a_loose_line_not_restocked_takes_only_the_linked_share_off(): void
    {
        $this->mixedReturn(false);

        // The pack given back without coming back: its 108.00 comes off the sales
        $this->assertSame(10800, $this->balanceOf('bank'));
        $this->assertSame(24000 - 10800, -$this->balanceOf('sales'));
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }

    public function test_the_shops_own_delivery_charge_refunded_with_a_return_stays_out_of_the_books_like_the_charge(): void
    {
        $order = $this->deliver($this->pay($this->order(2)));
        $part = SellerOrder::query()->where('order_id', $order->id)->sole();
        // The shop delivered the part itself: its 30.00 charge is paid to it with its earnings, never booked
        $part->forceFill(['delivery_fee_to_shop' => true, 'delivery_fee' => 30, 'seller_earnings' => 246])->save();
        $return = app(ReturnService::class)->request($part, $this->customer, [$order->items()->firstOrFail()->id => 1], 'faulty', 'Broken seal.', null);
        $this->assertNotNull($return);
        $this->assertTrue(app(ReturnService::class)->approve($return, 150, true, null, User::factory()->create()));
        $this->assertSame(-13800, Num::toInt((string) \App\Models\SellerAdjustment::query()->where('return_request_id', $return->id)->sole()->amount, Num::MONEY));

        // By hand: 216.00 + 30.00 earned, less the pack (108.00) and the delivery (30.00) given back
        $payout = $this->payout();
        $this->assertSame(10800, $this->laari($payout));
        $this->assertSame(10800, $this->balanceOf('bank'));
        $this->assertSame(12000, -$this->balanceOf('sales'));
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }

    public function test_a_dispute_on_a_part_with_a_loose_line_takes_only_the_booked_share_off(): void
    {
        $loose = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 60, 'stock_quantity' => 10]);
        $order = $this->deliver($this->pay($this->order(2, [[$loose, 1]])));
        $part = SellerOrder::query()->where('order_id', $order->id)->sole();
        $disputes = app(\App\Services\DisputeService::class);
        $dispute = $disputes->open($part, $this->customer, 'item_not_as_described', 100, 'Not as shown.');
        $this->assertNotNull($dispute);
        $this->assertTrue($disputes->resolve($dispute, User::factory()->create(), 'full', null, null));
        $this->assertSame(-9000, Num::toInt((string) \App\Models\SellerAdjustment::query()->where('dispute_id', $dispute->id)->sole()->amount, Num::MONEY));

        // By hand: 270.00 earned less the 90.00 given back; the packs are 240.00 of the part's 300.00,
        // so 72.00 of it is on the online sale and the loose product's 18.00 stays out with its earnings
        $payout = $this->payout();
        $this->assertSame(18000, $this->laari($payout));
        $this->assertSame(21600 - 7200, $this->balanceOf('bank'));
        $this->assertSame(24000 - 7200, -$this->balanceOf('sales'));
        $this->assertSame(0, $this->iruailOwes());
        $this->booksAreRight();
    }

    // ---- final-15: no payment from iruali by hand ----------------------------------------------------

    public function test_who_owes_me_offers_no_payment_for_iruali_and_one_entered_by_hand_is_refused(): void
    {
        $this->pay($this->order(2));
        $iruali = $this->iruali();
        $this->assertNotNull($iruali);
        $cash = BusinessContext::for($this->shop, fn () => app(Books::class)->account('cash'));
        $receive = route('seller.business.customer-payments.create', ['party' => $iruali->id]);

        $this->actingAs($this->shop)->get(route('seller.business.owed'))->assertOk()
            ->assertSee('iruali (online sales)')
            ->assertDontSee($receive, false)
            ->assertSee('MVR 216.00 owed by iruali until your payout');
        $this->actingAs($this->shop)->get($receive)->assertNotFound();
        $this->actingAs($this->shop)->from(route('seller.business.owed'))->post(route('seller.business.customer-payments.store'), [
            'party_id' => $iruali->id, 'amount' => '1000.00', 'date' => today()->toDateString(), 'account_id' => $cash->id, 'method' => 'cash',
        ])->assertSessionHasErrors('amount');
        // Nor paid as a supplier
        $this->actingAs($this->shop)->get(route('seller.business.supplier-payments.create', ['party' => $iruali->id]))->assertNotFound();
        $this->actingAs($this->shop)->from(route('seller.business.purchases.index'))->post(route('seller.business.supplier-payments.store'), [
            'party_id' => $iruali->id, 'amount' => '10.00', 'date' => today()->toDateString(), 'account_id' => $cash->id, 'method' => 'cash',
        ])->assertSessionHasErrors('amount');
        $this->assertSame(0, BusinessContext::for($this->shop, fn () => Payment::query()->count()));

        // Not a customer to pick for an invoice either
        $this->actingAs($this->shop)->get(route('seller.business.invoices.create'))->assertOk()->assertDontSee('iruali (online sales)');
        $this->actingAs($this->shop)->get(route('seller.business.invoices.create', ['party' => $iruali->id]))->assertOk()->assertDontSee('iruali (online sales)');
        $this->actingAs($this->shop)->post(route('seller.business.invoices.store'), [
            'party_id' => $iruali->id, 'date' => today()->toDateString(), 'lines' => [['description' => 'Fish', 'quantity' => '1', 'unit_price' => '10']],
        ])->assertNotFound();
        $this->assertSame(1, BusinessContext::for($this->shop, fn () => Doc::query()->count()), 'only the online sale');

        $this->assertSame(21600, $this->iruailOwes());
        $this->booksAreRight();
    }

    public function test_telegram_never_offers_iruali_to_get_paid_from_or_sell_to(): void
    {
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 1]]));
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $this->shop->id, 'shop_id' => $this->shop->id, 'scope' => TelegramLink::SHOP_OWNER, 'chat_id' => '500', 'chat_type' => 'private', 'active' => true])->save();
        $this->pay($this->order(2));
        $iruali = $this->iruali();
        $this->assertNotNull($iruali);
        $update = 1;
        $says = fn (string $text) => app(TelegramInbox::class)->receive(['update_id' => $update++, 'message' => ['text' => $text, 'chat' => ['id' => 500, 'type' => 'private'], 'from' => ['id' => 500]]]);
        $offered = fn () => Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage'))->contains(fn ($pair) => preg_match('/bf:p'.$iruali->id.'\b/', (string) $pair[0]->body()) === 1);

        foreach (['💰 Got paid', '➕ Sold'] as $flow) {
            $says($flow);
            $this->assertTrue(Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage'))->isNotEmpty());
            $this->assertFalse($offered(), $flow.': iruali is not a button');
            // Typed or pressed all the same: not taken
            $says('iruali');
            app(TelegramInbox::class)->receive(['update_id' => $update++, 'callback_query' => ['id' => 'cb'.$update, 'from' => ['id' => 500], 'data' => 'bf:p'.$iruali->id, 'message' => ['message_id' => 77, 'chat' => ['id' => 500]]]]);
            $this->assertFalse($offered(), $flow.': iruali is not offered for the words typed');
            $this->assertNotSame($iruali->id, (int) (TelegramFlow::query()->latest('id')->first()?->data['party'] ?? 0), $flow);
            $says('/cancel');
        }
        $this->assertSame(0, BusinessContext::for($this->shop, fn () => Payment::query()->count()));
    }
}
