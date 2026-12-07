<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderFeedback;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockAlert;
use App\Models\TelegramLink;
use App\Models\User;
use App\Notifications\WishlistPriceDrop;
use App\Services\StockAlertService;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A customer's own tools on Telegram (CustomerTools): /myorders, /track, the stars under a delivered order, and
 * wishlist news (a price drop, back in stock).
 */
class TelegramCustomerToolsTest extends TestCase
{
    use RefreshDatabase;

    protected int $update = 1;

    protected User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 5]]));
        $this->customer = User::factory()->create(['name' => 'Aishath Ali']);
        $this->link($this->customer, '801');
    }

    protected function link(User $user, string $chat): void
    {
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'scope' => TelegramLink::CUSTOMER, 'chat_id' => $chat, 'chat_type' => 'private', 'active' => true])->save();
    }

    protected function says(string $text, string $chat): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'message' => ['text' => $text, 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'from' => ['id' => (int) $chat]]]);
    }

    protected function press(string $data, string $from): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'callback_query' => ['id' => 'cb'.$this->update, 'from' => ['id' => (int) $from], 'data' => $data, 'message' => ['message_id' => 77, 'chat' => ['id' => (int) $from]]]]);
    }

    protected function told(string $chat, string $needle): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chat && str_contains((string) $r['text'], $needle))->isNotEmpty();
    }

    protected function order(User $customer, string $number, array $attributes = []): Order
    {
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Reef Goods']);
        $order = Order::factory()->create($attributes + ['user_id' => $customer->id, 'order_number' => $number, 'payment_method' => 'bml', 'payment_status' => 'paid', 'paid_at' => now(), 'status' => 'processing', 'total_amount' => 250, 'placed_notified_at' => now()]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => Product::factory()->create(['seller_id' => $shop->id, 'price' => 125])->id, 'quantity' => 2, 'price' => 125]);

        return $order;
    }

    public function test_a_customer_sees_and_tracks_only_their_own_orders(): void
    {
        $this->says('/myorders', '801');
        $this->assertTrue($this->told('801', 'You have no orders yet.'));

        $order = $this->order($this->customer, 'ORD-MINE01');
        $order->sellerOrders()->first()->forceFill(['status' => 'shipped', 'tracking_number' => 'MV123', 'expected_delivery_date' => now()->addDays(2)])->save();
        $stranger = User::factory()->create();
        $this->link($stranger, '802');
        $this->order($stranger, 'ORD-OTHER1');

        $this->says('/myorders', '801');
        $this->assertTrue($this->told('801', '• ORD-MINE01'));
        $this->assertFalse($this->told('801', 'ORD-OTHER1'));

        $this->says('/track mine01', '801');
        $this->assertTrue($this->told('801', 'Order ORD-MINE01'));
        $this->assertTrue($this->told('801', '• Reef Goods: shipped, tracking MV123, expected '.now()->addDays(2)->format('j M')));
        // Someone else's order number tells nothing
        $this->says('/track ORD-OTHER1', '801');
        $this->assertTrue($this->told('801', 'You have no order ORD-OTHER1.'));

        // A chat that is not a customer's gets no order list
        $this->says('/myorders', '999');
        $this->assertFalse($this->told('999', 'Your latest orders'));
    }

    public function test_a_delivered_order_is_rated_with_the_stars_once_and_a_low_one_reaches_the_team(): void
    {
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $team = new TelegramLink;
        $team->forceFill(['user_id' => $admin->id, 'scope' => TelegramLink::TEAM, 'chat_id' => '900', 'chat_type' => 'private', 'active' => true])->save();
        $order = $this->order($this->customer, 'ORD-RATE01');

        // The "delivered" message carries the stars
        $order->forceFill(['status' => 'delivered'])->save();
        $message = (new \App\Notifications\OrderStatusChanged($order->fresh(), 'delivered'))->toTelegram($this->customer);
        $this->assertSame('rate:'.$order->id.':5', $message->buttons[0][4]['data']);
        $this->assertStringContainsString('Tap to rate your order', $message->text);

        // Not theirs: refused
        $this->link(User::factory()->create(), '802');
        $this->press('rate:'.$order->id.':5', '802');
        $this->assertSame(0, OrderFeedback::count());

        $this->press('rate:'.$order->id.':2', '801');
        $this->assertSame(2, OrderFeedback::sole()->rating);
        $this->assertTrue($this->told('801', 'Thank you for rating order ORD-RATE01 2 out of 5. We are sorry'));
        $this->assertTrue($this->told('900', 'order ORD-RATE01 was rated 2/5'));

        $this->press('rate:'.$order->id.':5', '801');
        $this->assertSame(2, OrderFeedback::sole()->rating);
        $this->assertTrue($this->told('801', 'You already rated this order 2 out of 5.'));
        // Rated: the next "delivered" message has no stars
        $this->assertSame([], (new \App\Notifications\OrderStatusChanged($order->fresh(), 'delivered'))->toTelegram($this->customer)->buttons);
    }

    public function test_wishlist_price_drops_and_back_in_stock_news_reach_the_customers_telegram(): void
    {
        $product = Product::factory()->create(['is_active' => true, 'name' => ['en' => 'Blue Mug'], 'price' => 80, 'stock_quantity' => 0]);

        $drop = new WishlistPriceDrop([['wishlist' => 1, 'product' => $product->id, 'variant' => null, 'was' => 100.0, 'now' => 80.0]]);
        $this->assertContains('telegram', $drop->via($this->customer));
        $this->assertStringContainsString('• Blue Mug: MVR 80.00 (was MVR 100.00)', $drop->toTelegram($this->customer)->text);
        $this->assertNotContains('telegram', $drop->via(User::factory()->create()), 'only for a connected customer');

        StockAlert::create(['product_id' => $product->id, 'user_id' => $this->customer->id, 'email' => $this->customer->email, 'locale' => 'en']);
        $product->forceFill(['stock_quantity' => 5])->saveQuietly();
        \Illuminate\Support\Facades\Notification::fake();
        app(StockAlertService::class)->productRestocked($product->fresh());
        $this->assertTrue($this->told('801', 'Blue Mug is back in stock.'));
    }
}
