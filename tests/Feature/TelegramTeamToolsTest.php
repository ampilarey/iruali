<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\SellerOrder;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What the team can ask the bot (TeamTools): /order, /customer, /shop, /week, /month, /late, /lowstock, /tell.
 * Only in a staff member's own chat, only for those who may open the same page on the website.
 */
class TelegramTeamToolsTest extends TestCase
{
    use RefreshDatabase;

    protected int $update = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 5]]));
    }

    protected function link(User $user, string $scope, string $chat, ?User $shop = null, string $type = 'private'): void
    {
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'shop_id' => $shop?->id, 'scope' => $scope, 'chat_id' => $chat, 'chat_type' => $type, 'active' => true])->save();
    }

    protected function staff(string $role, string $chat): User
    {
        $user = User::factory()->create(['two_factor_enabled' => true, 'name' => ucfirst($role).' Person']);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)])->id);
        $this->link($user, TelegramLink::TEAM, $chat);

        return $user;
    }

    protected function shop(string $name, string $chat): User
    {
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => $name]);
        $this->link($shop, TelegramLink::SHOP_OWNER, $chat, $shop);

        return $shop;
    }

    protected function says(string $text, string $chat, string $type = 'private'): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'message' => ['text' => $text, 'chat' => ['id' => (int) $chat, 'type' => $type], 'from' => ['id' => abs((int) $chat)]]]);
    }

    protected function told(string $chat, string $needle): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chat && str_contains((string) $r['text'], $needle))->isNotEmpty();
    }

    public function test_an_order_a_customer_and_a_shop_are_looked_up_by_staff_in_their_own_chat(): void
    {
        $this->staff('admin', '900');
        $this->staff('catalogue', '700');
        $shop = $this->shop('Reef Goods', '500');
        $customer = User::factory()->create(['name' => 'Aishath Ali', 'phone' => '+960 777-1234', 'email' => 'aishath@example.mv']);
        $order = Order::factory()->create(['user_id' => $customer->id, 'order_number' => 'ORD-AB12CD', 'payment_method' => 'bml', 'payment_status' => 'paid', 'paid_at' => now(), 'status' => 'pending', 'total_amount' => 250, 'shipping_city' => 'Hithadhoo', 'shipping_phone' => '7771234', 'placed_notified_at' => now()]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true, 'price' => 125])->id, 'quantity' => 2, 'price' => 125]);

        $this->says('/order ab12cd', '900');
        $this->assertTrue($this->told('900', 'Order ORD-AB12CD'));
        $this->assertTrue($this->told('900', 'Customer: Aishath Ali, 7771234, Hithadhoo'));
        $this->assertTrue($this->told('900', '• Reef Goods: pending'));
        $this->assertTrue($this->told('900', route('admin.orders.show', $order)));
        $this->says('/order zz99', '900');
        $this->assertTrue($this->told('900', 'No order ends with ZZ99.'));

        $this->says('/customer 7771234', '900');
        $this->assertTrue($this->told('900', 'Aishath Ali, +960 777-1234, aishath@example.mv'));
        $this->assertTrue($this->told('900', '1 orders, 1 paid, MVR 250.00 spent'));

        $this->says('/shop reef', '900');
        $this->assertTrue($this->told('900', 'Reef Goods (open)'));
        $this->assertTrue($this->told('900', 'Telegram: connected'));

        $this->says('/week', '900');
        $this->assertTrue($this->told('900', 'iruali, the last 7 days:'));
        $this->says('/month', '900');
        $this->assertTrue($this->told('900', 'so far:'));

        // Catalogue staff cannot look customers or orders up; a shop or customer chat gets no team tool at all
        $this->says('/customer 7771234', '700');
        $this->assertTrue($this->told('700', '/customer is for staff who can open that page on the website.'));
        $this->assertFalse($this->told('700', 'aishath@example.mv'));
        $this->says('/order ab12cd', '500');
        $this->assertFalse($this->told('500', 'Customer: Aishath Ali'));

        // Never in a group, even the team's own
        \App\Models\Setting::set(['telegram_chat_id' => '-555']);
        $this->says('/order ab12cd', '-555', 'group');
        $this->assertFalse($this->told('-555', 'Aishath'));
    }

    public function test_late_orders_and_best_sellers_running_out_are_listed(): void
    {
        $this->staff('admin', '900');
        $shop = $this->shop('Reef Goods', '500');
        $this->says('/late', '900');
        $this->assertTrue($this->told('900', 'No late orders. Well done.'));
        $this->says('/lowstock', '900');
        $this->assertTrue($this->told('900', 'None of the best sellers is running out.'));

        $product = Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true, 'stock_quantity' => 2, 'name' => ['en' => 'Blue Mug']]);
        $order = Order::factory()->create(['order_number' => 'ORD-LATE1', 'payment_method' => 'bml', 'payment_status' => 'paid', 'paid_at' => now()->subDays(5), 'status' => 'pending', 'placed_notified_at' => now()->subDays(5)]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 4, 'price' => 50]);
        $this->assertSame('pending', SellerOrder::where('order_id', $order->id)->sole()->status);

        $this->says('/late', '900');
        $this->assertTrue($this->told('900', 'Paid but not started (1):'));
        $this->assertTrue($this->told('900', '• Reef Goods: ORD-LATE1'));
        $this->says('/lowstock', '900');
        $this->assertTrue($this->told('900', '• Blue Mug (Reef Goods): 2 left, 4 sold in 30 days'));
    }

    public function test_tell_sends_a_note_from_iruali_to_every_shop_or_to_one(): void
    {
        $admin = $this->staff('admin', '900');
        $this->staff('support', '701');
        $reef = $this->shop('Reef Goods', '500');
        $this->shop('Island Crafts', '501');
        User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'No Telegram Shop']);
        $this->link($reef, TelegramLink::SHOP_GROUP, '-800', $reef, 'group');

        $this->says('/tell shops The site closes for an hour at 10 tonight.', '900');
        foreach (['500', '501', '-800'] as $chat) {
            $this->assertTrue($this->told($chat, "From iruali:\nThe site closes for an hour at 10 tonight."), $chat);
        }
        $this->assertTrue($this->told('900', 'Sent to 2 of 3 shops (the others have no Telegram connected).'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'telegram.told_shops', 'user_id' => $admin->id, 'user_agent' => 'Telegram']);

        $this->says('/tell Island Crafts Please answer your customer.', '900');
        $this->assertTrue($this->told('501', "From iruali:\nPlease answer your customer."));
        $this->assertFalse($this->told('500', 'Please answer your customer.'));
        $this->assertTrue($this->told('900', 'Sent to Island Crafts.'));

        $this->says('/tell', '900');
        $this->assertTrue($this->told('900', 'Write who and what:'));
        // Support staff cannot write to every shop
        $this->says('/tell shops Hello everyone out there', '701');
        $this->assertTrue($this->told('701', '/tell is for staff who can open that page on the website.'));
    }

    /** The panel of buttons Telegram was last given for this chat: its rows of words, [] when taken away, null when left alone. */
    protected function panel(string $chat): ?array
    {
        $last = Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chat)->last()[0];
        $markup = $last['reply_markup'] ?? null;

        return match (true) {
            isset($markup['keyboard']) => array_map(fn ($row) => array_column($row, 'text'), $markup['keyboard']),
            ($markup['remove_keyboard'] ?? false) === true => [],
            default => null,
        };
    }

    public function test_a_persons_own_chat_has_a_panel_of_buttons_for_what_it_is_connected_as(): void
    {
        $this->staff('admin', '900');
        $shop = $this->shop('Reef Goods', '500');
        $this->link(User::factory()->create(), TelegramLink::CUSTOMER, '300');
        $this->link($shop, TelegramLink::SHOP_GROUP, '-800', $shop, 'group');

        // The team: its own buttons, two to a row, and they stay (is_persistent)
        $this->says('/menu', '900');
        $this->assertSame([['📊 Today', '✅ Waiting'], ['📈 Week', '🗓 Month'], ['⏰ Late orders', '📉 Low stock'], ['🧾 Order', '🔎 Customer'], ['🏪 Shop', '📣 Tell shops'], ['❓ Help']], $this->panel('900'));
        $this->assertTrue($this->told('900', 'The buttons at the bottom of this chat'));
        Http::assertSent(fn ($r) => (string) ($r['chat_id'] ?? '') === '900' && ($r['reply_markup']['is_persistent'] ?? false) === true && ($r['reply_markup']['resize_keyboard'] ?? false) === true);

        // A button sends its words, which stand for the command
        $this->says('⏰ Late orders', '900');
        $this->assertTrue($this->told('900', 'No paid order is late.') || $this->told('900', 'late'));
        $this->says('🧾 Order', '900');
        $this->assertTrue($this->told('900', 'Send the order number'));

        // A shop and a customer get theirs; the team's buttons do nothing for them
        $this->says('/help', '500');
        $this->assertSame([['📦 Orders', '📊 Today'], ['🔢 Stock', '⏳ Pre-orders'], ['🏖 Holiday', '❓ Help']], $this->panel('500'));
        $this->says('📦 Orders', '500');
        $this->assertTrue($this->told('500', 'No orders waiting. Well done.'));
        $this->says('/help', '300');
        $this->assertSame([['🛍 My orders', '🚚 Track order'], ['❓ Help']], $this->panel('300'));
        $this->says('✅ Waiting', '300');
        $this->assertFalse($this->told('300', 'waiting for you'));

        // A group is left without a panel; a chat that stops loses it
        $this->says('/help', '-800', 'group');
        $this->assertNull($this->panel('-800'));
        $this->says('/stop', '300');
        $this->assertSame([], $this->panel('300'));
    }
}
