<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SellerOrder;
use App\Models\ShopStaff;
use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * A shop's own tools on Telegram (ShopTools): /stock with a number as the reply or "Sold out", /holiday, the
 * tracking details after "Mark as sent", "Ready for pickup", and /preorders.
 */
class TelegramShopToolsTest extends TestCase
{
    use RefreshDatabase;

    protected int $update = 1;

    protected int $messageId = 100;

    protected User $shop;

    protected User $packer;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => $this->messageId++]]));
        $this->shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Reef Goods', 'name' => 'Owner Person']);
        $this->link($this->shop, TelegramLink::SHOP_OWNER, '500');
        $this->packer = User::factory()->create(['name' => 'Packer Person']);
        (new ShopStaff)->forceFill(['shop_id' => $this->shop->id, 'user_id' => $this->packer->id, 'role' => 'packer', 'invited_by' => $this->shop->id])->save();
        $this->link($this->packer, TelegramLink::SHOP_STAFF, '601');
    }

    protected function link(User $user, string $scope, string $chat, string $type = 'private'): void
    {
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'shop_id' => $this->shop->id, 'scope' => $scope, 'chat_id' => $chat, 'chat_type' => $type, 'active' => true])->save();
    }

    protected function says(string $text, string $chat, ?int $replyTo = null): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'message' => ['text' => $text, 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'from' => ['id' => (int) $chat]] + ($replyTo ? ['reply_to_message' => ['message_id' => $replyTo]] : [])]);
    }

    protected function press(string $data, string $from): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'callback_query' => ['id' => 'cb'.$this->update, 'from' => ['id' => (int) $from], 'data' => $data, 'message' => ['message_id' => 77, 'chat' => ['id' => (int) $from]]]]);
    }

    protected function told(string $chat, string $needle): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chat && str_contains((string) $r['text'], $needle))->isNotEmpty();
    }

    protected function order(string $number, array $part = []): SellerOrder
    {
        $order = Order::factory()->create(['order_number' => $number, 'payment_method' => 'bml', 'payment_status' => 'paid', 'paid_at' => now(), 'status' => 'pending', 'placed_notified_at' => now()]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 50])->id, 'quantity' => 1, 'price' => 50]);
        $sellerOrder = SellerOrder::where('order_id', $order->id)->sole();
        $sellerOrder->forceFill($part)->save();

        return $sellerOrder->fresh();
    }

    public function test_items_lists_business_stock_only_while_the_stock_feature_is_readable(): void
    {
        \App\Business\Support\BusinessContext::for($this->shop, function () {
            (new \App\Business\Models\Item)->forceFill(['name' => 'Block ice', 'unit' => 'kg', 'kind' => 'supply', 'reorder_level' => '10.000', 'stock_qty' => '4.000'])->save();
            (new \App\Business\Models\Item)->forceFill(['name' => 'Bait', 'unit' => 'kg', 'kind' => 'supply', 'stock_qty' => '40.000'])->save();
        });
        $this->says('/items', '500');
        $this->assertTrue($this->told('500', 'The bot does not know /items'));

        \App\Business\Billing\ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'stock', 'state' => 'read_only', 'billing_from' => now()->toDateString()]);
        $this->says('📋 Items', '500');
        $this->assertTrue($this->told('500', "⚠️ Block ice: 4 kg\n• Bait: 40 kg"));
        $this->says('/items bait', '500');
        $this->assertTrue($this->told('500', 'Items matching "bait"'));
        // A packer has no Business tools
        $this->says('/items', '601');
        $this->assertFalse($this->told('601', 'Block ice'));
    }

    public function test_owe_lists_what_the_shop_owes_its_suppliers_while_buying_is_readable(): void
    {
        $this->says('/owe', '500');
        $this->assertTrue($this->told('500', 'The bot does not know /owe'));
        \App\Business\Billing\ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'buying', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        $this->says('💸 What I owe', '500');
        $this->assertTrue($this->told('500', 'You owe no supplier anything.'));
        \App\Business\Support\BusinessContext::for($this->shop, function () {
            \App\Business\Models\Setting::query()->create(['kind' => 'fishing']);
            $party = \App\Business\Models\Party::query()->create(['name' => 'Ali Ice Plant', 'is_supplier' => true]);
            app(\App\Business\Services\DocService::class)->purchase($party, today()->subDays(20), [['description' => 'Ice', 'quantity' => 1000, 'unit_price' => 25000]], today()->subDays(5));
        });
        $this->says('/owe', '500');
        $this->assertTrue($this->told('500', "You owe MVR 250.00:\n⚠️ Ali Ice Plant: MVR 250.00 (5 days late)"));
        $this->says('/owe', '601');
        $this->assertFalse($this->told('601', 'Ali Ice Plant'));
    }

    public function test_owed_lists_who_owes_the_shop_while_selling_is_readable(): void
    {
        \App\Business\Billing\ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'selling', 'state' => 'read_only', 'billing_from' => now()->toDateString()]);
        $this->says('🧾 Who owes me', '500');
        $this->assertTrue($this->told('500', 'No customer owes you anything.'));
        \App\Business\Support\BusinessContext::for($this->shop, function () {
            \App\Business\Models\Setting::query()->create(['kind' => 'fishing']);
            $party = \App\Business\Models\Party::query()->create(['name' => 'Resort Kitchen', 'is_customer' => true]);
            app(\App\Business\Services\DocService::class)->sale($party, today()->subDays(20), [['description' => 'Tuna', 'quantity' => 1000, 'unit_price' => 30000]], today()->subDays(3));
        });
        $this->says('/owed', '500');
        $this->assertTrue($this->told('500', "Customers owe you MVR 300.00:\n⚠️ Resort Kitchen: MVR 300.00 (3 days late)"));
    }

    public function test_business_today_sums_the_day_while_money_is_readable(): void
    {
        \App\Business\Billing\ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'money', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        \App\Business\Support\BusinessContext::for($this->shop, function () {
            \App\Business\Models\Setting::query()->create(['kind' => 'shop']);
            $books = app(\App\Business\Services\Books::class);
            app(\App\Business\Services\DocService::class)->sale(null, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 20000]], null, null, ['paid' => 0, 'account' => $books->account('cash')]);
            app(\App\Business\Services\MoneyService::class)->expense($books->account('expense.fuel'), 5000, today(), $books->account('cash'));
        });
        $this->says('📒 Business today', '500');
        $this->assertTrue($this->told('500', "Sales: MVR 200.00\nMoney in: MVR 200.00 · out: MVR 50.00"));
    }

    public function test_trips_lists_open_trips_while_trips_is_readable(): void
    {
        \App\Business\Billing\ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'trips', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        \App\Business\Billing\ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'selling', 'state' => 'on', 'billing_from' => now()->toDateString()]); // a catch is sold on invoice
        \App\Business\Support\BusinessContext::for($this->shop, function () {
            \App\Business\Models\Setting::query()->create(['kind' => 'fishing']);
            app(\App\Business\Services\Books::class)->ensureAccounts();
            $boat = \App\Business\Models\Asset::query()->create(['name' => 'Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 1]]);
            $trip = app(\App\Business\Services\TripService::class)->start($boat, '12 Mar', today());
            $buyer = \App\Business\Models\Party::query()->create(['name' => 'Market', 'is_customer' => true]);
            app(\App\Business\Services\TripService::class)->output($trip, null, 'Tuna', 1000, 50000, 'sold', $buyer);
        });
        $this->says('⛵ Trips', '500');
        $this->assertTrue($this->told('500', "Open trips:\n• 12 Mar (Hiyala): in MVR 500.00, out MVR 0.00, profit MVR 500.00"));
    }

    public function test_stock_is_changed_by_replying_with_a_number_or_marked_sold_out(): void
    {
        $mug = Product::factory()->create(['seller_id' => $this->shop->id, 'is_active' => true, 'stock_quantity' => 2, 'name' => ['en' => 'Blue Mug']]);
        Product::factory()->create(['seller_id' => $this->shop->id, 'is_active' => true, 'stock_quantity' => 40, 'name' => ['en' => 'Red Plate']]);
        $other = Product::factory()->create(['is_active' => true, 'stock_quantity' => 1, 'name' => ['en' => 'Another shop\'s thing']]);

        $this->says('/stock', '500');
        $this->assertTrue($this->told('500', 'Blue Mug: 2 in stock.'));
        $this->assertFalse($this->told('500', 'Another shop'));
        $card = TelegramMessage::where('chat_id', '500')->where('card', 'stock:'.$mug->id)->sole();

        $this->says('twelve', '500', (int) $card->message_id);
        $this->assertTrue($this->told('500', 'Reply with the number in stock now, like 12.'));
        $this->says('12', '500', (int) $card->message_id);
        $this->assertSame(12, (int) $mug->fresh()->stock_quantity);
        $this->assertTrue($this->told('500', 'Blue Mug: stock is now 12 (was 2, by Owner Person).'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.stock', 'user_id' => $this->shop->id, 'user_agent' => 'Telegram']);

        // Sold out, after a yes
        $this->press('s0:'.$mug->id, '500');
        $this->assertSame(12, (int) $mug->fresh()->stock_quantity);
        $this->press('s0:'.$mug->id.':y', '500');
        $this->assertSame(0, (int) $mug->fresh()->stock_quantity);

        // Another shop's product is never touched, and /stock mug finds one by name
        $this->press('s0:'.$other->id.':y', '500');
        $this->assertSame(1, (int) $other->fresh()->stock_quantity);
        $this->says('/stock plate', '500');
        $this->assertTrue($this->told('500', 'Red Plate: 40 in stock.'));
    }

    public function test_holiday_mode_is_switched_by_the_owner_only(): void
    {
        $this->says('/holiday', '500');
        $this->assertTrue($this->told('500', 'Holiday mode is off: customers can order.'));
        $this->says('/holiday on', '601');
        $this->assertFalse($this->shop->fresh()->isOnHoliday(), 'a packer cannot');
        $this->says('/holiday on', '500');
        $this->assertTrue($this->shop->fresh()->isOnHoliday());
        $this->assertTrue($this->told('500', 'Holiday mode is on (by Owner Person).'));
        $this->says('/holiday off', '500');
        $this->assertFalse($this->shop->fresh()->isOnHoliday());
    }

    public function test_after_mark_as_sent_the_tracking_details_are_given_by_replying(): void
    {
        $part = $this->order('ORD-T1', ['status' => 'processing']);
        $this->press('ship:'.$part->id, '601');
        $this->assertSame('shipped', $part->fresh()->status);
        $prompt = TelegramMessage::where('chat_id', '601')->where('card', 'track:'.$part->id)->sole();
        $this->assertStringContainsString('Reply to this message with the tracking number', $prompt->text);

        $this->says('MV123456789', '601', (int) $prompt->message_id);
        $this->assertSame('MV123456789', $part->fresh()->tracking_number);
        $this->says('Dhoni Kalaafaanu, leaves Monday', '601', (int) $prompt->message_id);
        $this->assertSame('Dhoni Kalaafaanu, leaves Monday', $part->fresh()->vessel_or_flight);
        $this->assertTrue($this->told('601', 'Saved for ORD-T1 (boat or flight: Dhoni Kalaafaanu, leaves Monday).'));
    }

    public function test_a_pickup_order_is_marked_ready_from_the_button_after_start_preparing(): void
    {
        $part = $this->order('ORD-P1', ['delivery_method' => SellerOrder::METHOD_PICKUP]);
        $this->press('prep:'.$part->id, '601');
        $this->assertSame('processing', $part->fresh()->status);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/editMessageReplyMarkup') && ($r['reply_markup']['inline_keyboard'][0][0] ?? null) === ['text' => 'Ready for pickup', 'callback_data' => 'rdy:'.$part->id]);

        $this->press('rdy:'.$part->id, '601');
        $this->assertNotNull($part->fresh()->pickup_ready_at);
        $this->assertTrue($this->told('601', 'Order ORD-P1 is ready for pickup (by Packer Person).'));
        $this->press('rdy:'.$part->id, '601');
        $this->assertTrue(Http::recorded(fn ($r) => str_contains($r->url(), '/answerCallbackQuery') && str_contains((string) $r['text'], 'already marked ready'))->isNotEmpty());
    }

    public function test_preorders_waiting_for_the_shop_are_listed_and_confirmed_after_a_yes(): void
    {
        $this->says('/preorders', '500');
        $this->assertTrue($this->told('500', 'No pre-orders are waiting for you to confirm.'));

        $part = $this->order('ORD-C1');
        $part->order->forceFill(['confirm_first' => true, 'payment_status' => 'unpaid', 'paid_at' => null])->save();
        $this->says('/preorders', '500');
        $this->assertTrue(Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && str_contains((string) $r['text'], 'Pre-order ORD-C1 waits for your yes')
            && ($r['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '') === 'scf:'.$part->order_id)->isNotEmpty());

        $this->press('scf:'.$part->order_id, '500');
        $this->assertNull($part->order->fresh()->availability_confirmed_at, 'nothing before the yes');
        $this->press('scf:'.$part->order_id.':y', '500');
        $this->assertNotNull($part->order->fresh()->availability_confirmed_at);
        $this->assertTrue($this->told('500', 'Confirmed (by Owner Person).'));
    }

    public function test_a_listing_that_follows_business_tools_stock_is_not_changed_from_stock(): void
    {
        \App\Business\Billing\ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'stock', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        $linked = Product::factory()->create(['seller_id' => $this->shop->id, 'is_active' => true, 'stock_quantity' => 5, 'name' => ['en' => 'Tuna pack']]);
        $plain = Product::factory()->create(['seller_id' => $this->shop->id, 'is_active' => true, 'stock_quantity' => 7, 'name' => ['en' => 'Blue Mug']]);
        \App\Business\Support\BusinessContext::for($this->shop, function () use ($linked) {
            \App\Business\Models\Setting::query()->create(['kind' => 'fishing']);
            $item = \App\Business\Models\Item::query()->create(['name' => 'Tuna', 'unit' => 'kg', 'kind' => 'goods']);
            \App\Business\Models\ItemListing::query()->create(['item_id' => $item->id, 'product_id' => $linked->id, 'units' => '1.000']);
        });

        $this->says('/stock', '500');
        $this->assertTrue($this->told('500', 'Blue Mug: 7 in stock.'));
        $this->assertTrue($this->told('500', 'Tuna pack: 5 in stock. It follows your Business tools stock: change it there.'));
        $this->assertTrue(Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && str_contains((string) $r['text'], 'Tuna pack') && isset($r['reply_markup']['inline_keyboard'][0]))->isEmpty(), 'no Sold out button');

        // A reply, or an older Sold out button, changes nothing and says why
        $card = TelegramMessage::where('chat_id', '500')->where('card', 'stock:'.$linked->id)->sole();
        $this->says('12', '500', (int) $card->message_id);
        $this->assertTrue($this->told('500', 'Tuna pack follows your Business tools stock'));
        $this->assertFalse($this->told('500', 'Tuna pack: stock is now'));
        $this->press('s0:'.$linked->id.':y', '500');
        $this->assertSame(5, (int) $linked->fresh()->stock_quantity);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'product.stock']);

        // A listing that is not linked still changes here
        $this->says('3', '500', (int) TelegramMessage::where('chat_id', '500')->where('card', 'stock:'.$plain->id)->sole()->message_id);
        $this->assertSame(3, (int) $plain->fresh()->stock_quantity);
    }

    public function test_business_today_counts_only_real_money_in_and_out(): void
    {
        \App\Business\Billing\ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'money', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        \App\Business\Support\BusinessContext::for($this->shop, function () {
            \App\Business\Models\Setting::query()->create(['kind' => 'shop']);
            $books = app(\App\Business\Services\Books::class);
            $money = app(\App\Business\Services\MoneyService::class);
            $money->transfer('owner_in', null, $books->account('cash'), 100000, today());
            $money->transfer('transfer', $books->account('cash'), $books->account('bank'), 50000, today()); // the shop's own money, moved
            $money->voidExpense($money->expense($books->account('expense.fuel'), 5000, today(), $books->account('cash'))); // entered, then undone
            $this->assertSame([], app(\App\Business\Services\BooksCheck::class)->problems());
        });
        $this->says('📒 Business today', '500');
        $this->assertTrue($this->told('500', 'Money in: MVR 1,000.00 · out: MVR 0.00'));
    }

    public function test_items_finds_an_item_by_its_dhivehi_name(): void
    {
        \App\Business\Billing\ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'stock', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        \App\Business\Support\BusinessContext::for($this->shop, function () {
            (new \App\Business\Models\Item)->forceFill(['name' => 'Block ice', 'name_dv' => 'ގަނޑު އައިސް', 'unit' => 'kg', 'kind' => 'supply', 'stock_qty' => '4.000'])->save();
        });
        $this->says('/items ގަނޑު', '500');
        $this->assertTrue($this->told('500', '• Block ice: 4 kg'));
    }
}
