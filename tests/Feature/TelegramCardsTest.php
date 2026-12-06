<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\SellerOrder;
use App\Models\Setting;
use App\Models\SmsMessage;
use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Notifications\NewSellerOrder;
use App\Services\FulfilmentService;
use App\Services\Telegram\TelegramCards;
use App\Support\TeamAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A shop's "New order" message on Telegram follows the order (TelegramCards): every copy is edited as the
 * shop's part is prepared, sent or cancelled, with the next button. And an urgent team alert Telegram could
 * not deliver is texted instead.
 */
class TelegramCardsTest extends TestCase
{
    use RefreshDatabase;

    protected bool $telegramDown = false;

    protected int $messageId = 100;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/sendMessage')) {
                return $this->telegramDown
                    ? Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was kicked'], 403)
                    : Http::response(['ok' => true, 'result' => ['message_id' => $this->messageId++]]);
            }

            return Http::response(['ok' => true, 'result' => []]);
        });
    }

    protected function link(User $user, string $scope, string $chat, ?User $shop = null): TelegramLink
    {
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'shop_id' => $shop?->id, 'scope' => $scope, 'chat_id' => $chat, 'chat_type' => $scope === TelegramLink::SHOP_GROUP ? 'group' : 'private', 'active' => true])->save();

        return $link;
    }

    /** @return array<int, \Illuminate\Http\Client\Request> */
    protected function edits(string $needle): array
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/editMessageText') && str_contains((string) $r['text'], $needle))->map(fn ($pair) => $pair[0])->values()->all();
    }

    public function test_the_shops_order_message_follows_the_order_in_every_chat(): void
    {
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Island Crafts']);
        $this->link($shop, TelegramLink::SHOP_OWNER, '501', $shop);
        $this->link($shop, TelegramLink::SHOP_GROUP, '-800', $shop);
        $order = Order::factory()->create(['order_number' => 'ORD-C1', 'payment_method' => 'bml', 'payment_status' => 'paid', 'paid_at' => now(), 'status' => 'pending', 'placed_notified_at' => now()]);
        $product = Product::factory()->create(['seller_id' => $shop->id, 'name' => 'Blue Mug', 'price' => 50]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 2, 'price' => 50]);
        $part = SellerOrder::where('order_id', $order->id)->sole();

        $shop->notifyNow(new NewSellerOrder($order, $order->items));
        $cards = TelegramMessage::where('card', 'part:'.$part->id)->get();
        $this->assertCount(2, $cards, 'the owner\'s chat and the group');
        $this->assertTrue($cards->every(fn ($c) => $c->message_id !== null));

        // Started (from the website): both copies say so, and offer "Mark as sent"
        app(FulfilmentService::class)->advance($part->fresh(), 'processing');
        $prepared = $this->edits('Now: being prepared.');
        $this->assertCount(2, $prepared);
        $this->assertEqualsCanonicalizing(['501', '-800'], array_map(fn ($r) => (string) $r['chat_id'], $prepared));
        $this->assertSame([[['text' => 'Mark as sent', 'callback_data' => 'ship:'.$part->id]]], $prepared[0]['reply_markup']['inline_keyboard']);
        $this->assertStringStartsWith('New order ORD-C1', (string) $prepared[0]['text']);
        $this->assertStringEndsWith(route('seller.orders.show', $order), (string) $prepared[0]['text'], 'the link stays last');

        // Sent: the button goes
        app(FulfilmentService::class)->advance($part->fresh(), 'shipped');
        $sent = $this->edits('Now: sent.');
        $this->assertCount(2, $sent);
        $this->assertSame([], $sent[0]['reply_markup']['inline_keyboard']);

        // A chat that stopped (or staff who left) hears no more of the order
        TelegramLink::where('chat_id', '-800')->sole()->stop('stopped');
        $this->assertSame(1, app(TelegramCards::class)->refresh($part->fresh()));

        // Old cards are left alone
        TelegramMessage::query()->update(['created_at' => now()->subDays(TelegramCards::DAYS + 1)]);
        $this->assertSame(0, app(TelegramCards::class)->refresh($part->fresh()));
    }

    public function test_a_cancelled_order_says_do_not_send(): void
    {
        $part = new SellerOrder(['status' => 'cancelled']);
        $this->assertSame('Now: CANCELLED. Do not send it.', TelegramCards::statusLine($part));
    }

    public function test_an_urgent_alert_telegram_could_not_deliver_is_texted_instead_once(): void
    {
        $admin = User::factory()->create(['phone' => '+9607771111', 'two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->link($admin, TelegramLink::TEAM, '900');
        Setting::set(['telegram_chat_id' => '-777', 'telegram_events' => 'payment_error,new_order']);

        // Telegram works: no text
        TeamAlerts::sendNow('payment_error', 'iruali: payment error: Timeout');
        $this->assertSame(0, SmsMessage::count());

        // Telegram refuses: the admin is texted, once, even though both the group and their chat failed
        $this->telegramDown = true;
        TeamAlerts::sendNow('payment_error', 'iruali: payment error: Timeout');
        $text = SmsMessage::where('type', 'team_alert')->sole();
        $this->assertSame('+9607771111', $text->to);
        $this->assertStringContainsString('Telegram did not deliver this', $text->message);

        // A non-urgent alert waits for Telegram (no text)
        TeamAlerts::sendNow('new_order', 'iruali: new order ORD-1');
        $this->assertSame(1, SmsMessage::count());

        // Someone already texted about the event is not texted twice
        $admin->forceFill(['team_alerts' => ['payment_error']])->save();
        TeamAlerts::sendNow('payment_error', 'iruali: payment error again');
        $this->assertSame(1, SmsMessage::where('message', 'like', '%payment error again%')->count());
    }
}
