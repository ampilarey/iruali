<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\SellerOrder;
use App\Models\Setting;
use App\Models\ShopStaff;
use App\Models\TelegramLink;
use App\Models\User;
use App\Notifications\NewSellerOrder;
use App\Services\Telegram;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Telegram phase 2 (docs/TELEGRAM_PLAN.md): the "Start preparing" button, the /orders, /today and
 * /help commands, and instant delivery (Telegram calls the site) with its fallback.
 */
class TelegramActionsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed> what getWebhookInfo answers */
    protected array $webhookInfo = ['url' => '', 'pending_update_count' => 0];

    protected int $update = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(fn ($request) => match (true) {
            str_contains($request->url(), '/getMe') => Http::response(['ok' => true, 'result' => ['username' => 'iruali_bot']]),
            str_contains($request->url(), '/getWebhookInfo') => Http::response(['ok' => true, 'result' => $this->webhookInfo]),
            default => Http::response(['ok' => true, 'result' => []]),
        });
    }

    protected function shop(string $name = 'Island Crafts'): User
    {
        $user = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => $name]);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);

        return $user;
    }

    protected function link(User $user, string $scope, string $chat, ?User $shop = null): TelegramLink
    {
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'shop_id' => $shop?->id, 'scope' => $scope, 'chat_id' => $chat, 'chat_type' => $scope === 'shop_group' ? 'group' : 'private', 'active' => true])->save();

        return $link;
    }

    /** A paid order with one item of the shop; returns the shop's part. */
    protected function paidOrder(User $shop, string $number, array $attributes = []): SellerOrder
    {
        $order = Order::factory()->create($attributes + ['order_number' => $number, 'payment_method' => 'bml', 'payment_status' => 'paid', 'paid_at' => now(), 'status' => 'pending', 'shipping_city' => 'Hithadhoo', 'placed_notified_at' => now()]);
        $product = Product::factory()->create(['seller_id' => $shop->id, 'name' => 'Blue Mug', 'price' => 50]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 2, 'price' => 50]);

        return SellerOrder::where('order_id', $order->id)->where('seller_id', $shop->id)->sole();
    }

    protected function press(string $data, string $from, ?string $chat = null): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'callback_query' => ['id' => 'cb'.$this->update, 'from' => ['id' => (int) $from], 'data' => $data, 'message' => ['message_id' => 77, 'chat' => ['id' => (int) ($chat ?? $from)]]]]);
    }

    protected function says(string $text, string $chat, string $type = 'private'): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'message' => ['text' => $text, 'chat' => ['id' => (int) $chat, 'type' => $type]]]);
    }

    protected function sentTo(string $chatId, string $needle): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chatId && str_contains((string) $r['text'], $needle))->isNotEmpty();
    }

    protected function answered(string $needle): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/answerCallbackQuery') && str_contains((string) $r['text'], $needle))->isNotEmpty();
    }

    public function test_start_preparing_under_a_new_order_moves_the_shops_part_for_someone_allowed_to(): void
    {
        $shop = $this->shop();
        $packer = User::factory()->create();
        (new ShopStaff)->forceFill(['shop_id' => $shop->id, 'user_id' => $packer->id, 'role' => 'packer', 'invited_by' => $shop->id])->save();
        $this->link($shop, TelegramLink::SHOP_OWNER, '501', $shop);
        $this->link($shop, TelegramLink::SHOP_GROUP, '-800', $shop);
        $this->link($packer, TelegramLink::SHOP_STAFF, '601', $shop);
        $part = $this->paidOrder($shop, 'ORD-B1');

        // The message carries the button
        $shop->notifyNow(new NewSellerOrder($part->order, $part->order->items));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === '501'
            && ($r['reply_markup']['inline_keyboard'][0][0] ?? null) === ['text' => 'Start preparing', 'callback_data' => 'prep:'.$part->id]);

        // A stranger in the group (never connected their own Telegram) cannot use it
        $this->press('prep:'.$part->id, '999', '-800');
        $this->assertSame('pending', $part->fresh()->status);
        $this->assertTrue($this->answered('Connect your own Telegram'));
        // Another shop's owner cannot either
        $other = $this->shop('Reef Goods');
        $this->link($other, TelegramLink::SHOP_OWNER, '701', $other);
        $this->press('prep:'.$part->id, '701');
        $this->assertSame('pending', $part->fresh()->status);

        // The packer presses it in the group: done as the packer, the button goes, the group is told
        $this->press('prep:'.$part->id, '601', '-800');
        $this->assertSame('processing', $part->fresh()->status);
        $this->assertSame('processing', $part->order->fresh()->status);
        // The next step takes the button's place: "Mark as sent"
        Http::assertSent(fn ($r) => str_contains($r->url(), '/editMessageReplyMarkup') && (string) $r['chat_id'] === '-800' && $r['message_id'] === 77
            && ($r['reply_markup']['inline_keyboard'][0][0] ?? null) === ['text' => 'Mark as sent', 'callback_data' => 'ship:'.$part->id]);
        $this->assertTrue($this->sentTo('-800', 'Order ORD-B1 is now being prepared (by '.$packer->name.').'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.part_status', 'user_id' => $packer->id, 'user_agent' => 'Telegram']);
        $this->assertStringContainsString('telegram', (string) \Illuminate\Support\Facades\DB::table('audit_logs')->where('action', 'order.part_status')->value('changes'));

        // Pressed again (the owner's copy of the message): nothing changes, they are told why
        $this->press('prep:'.$part->id, '501');
        $this->assertTrue($this->answered('already processing'));

        // "Mark as sent": the part is shipped, the buttons go
        $this->press('ship:'.$part->id, '601', '-800');
        $this->assertSame('shipped', $part->fresh()->status);
        $this->assertTrue($this->sentTo('-800', 'Order ORD-B1 is marked as sent (by '.$packer->name.').'));
        $this->press('ship:'.$part->id, '501');
        $this->assertTrue($this->answered('already shipped'));

        // A removed packer's button does nothing
        $second = $this->paidOrder($shop, 'ORD-B2');
        ShopStaff::where('user_id', $packer->id)->delete();
        $this->press('prep:'.$second->id, '601');
        $this->assertSame('pending', $second->fresh()->status);
        // An order that is not paid yet shows no button and cannot be started
        $unpaid = $this->paidOrder($shop, 'ORD-B3', ['payment_method' => 'bank_transfer', 'payment_status' => 'unpaid', 'paid_at' => null]);
        $this->assertSame([], (new NewSellerOrder($unpaid->order, $unpaid->order->items))->toTelegram($shop)->buttons);
        $this->press('prep:'.$unpaid->id, '501');
        $this->assertSame('pending', $unpaid->fresh()->status);
        // Nonsense in the button data is ignored
        $this->press('drop table', '501');
        $this->assertTrue($this->answered('no longer works'));
    }

    public function test_orders_today_and_help_answer_a_connected_chat_only_with_its_own_shop(): void
    {
        $shop = $this->shop();
        $packer = User::factory()->create();
        (new ShopStaff)->forceFill(['shop_id' => $shop->id, 'user_id' => $packer->id, 'role' => 'packer', 'invited_by' => $shop->id])->save();
        $this->link($shop, TelegramLink::SHOP_OWNER, '501', $shop);
        $this->link($packer, TelegramLink::SHOP_STAFF, '601', $shop);
        $this->paidOrder($shop, 'ORD-C1');
        $this->paidOrder($this->shop('Reef Goods'), 'ORD-OTHER');

        $this->says('/orders', '501');
        $this->assertTrue($this->sentTo('501', 'ORD-C1: new, to Hithadhoo'));
        $this->assertFalse($this->sentTo('501', 'ORD-OTHER'));

        $this->says('/today', '501');
        $this->assertTrue($this->sentTo('501', 'Island Crafts today'));
        $this->assertTrue($this->sentTo('501', '1 paid order, MVR 100.00. Waiting to start: 1.'));
        // Sales figures are not for packers
        $this->says('/today', '601');
        $this->assertTrue($this->sentTo('601', 'for the shop\'s owner and managers'));
        $this->assertFalse($this->sentTo('601', 'MVR 100.00'));

        $this->says('/help@iruali_bot', '501');
        $this->assertTrue($this->sentTo('501', '/orders - orders waiting'));

        // A chat that is not connected learns nothing
        $this->says('/orders', '999');
        $this->assertFalse($this->sentTo('999', 'ORD-'));

        // A manager of iruali's team gets the whole day with /today; support does not
        $manager = User::factory()->create();
        $manager->roles()->attach(Role::firstOrCreate(['name' => 'manager'], ['display_name' => 'Manager'])->id);
        $this->link($manager, TelegramLink::TEAM, '13');
        $this->says('/today', '13');
        $this->assertTrue($this->sentTo('13', 'iruali today'));
        $support = User::factory()->create();
        $support->roles()->attach(Role::firstOrCreate(['name' => 'support'], ['display_name' => 'Support'])->id);
        $this->link($support, TelegramLink::TEAM, '11');
        $this->says('/today', '11');
        $this->assertFalse($this->sentTo('11', 'iruali today'));

        // A connected chat is never told to connect: a command that is not for it says so, with what it can do
        $this->says('/orders', '13');
        $this->assertTrue($this->sentTo('13', '/orders is for shops'));
        $this->assertTrue($this->sentTo('13', '/today - the day so far across all shops'));
        $this->assertFalse($this->sentTo('13', 'Connect it from your account'));
        $customer = User::factory()->create();
        $this->link($customer, TelegramLink::CUSTOMER, '21');
        $this->says('/today', '21');
        $this->assertTrue($this->sentTo('21', '/today is for shops and for iruali'));
        $this->assertTrue($this->sentTo('21', 'Your order and delivery updates come here'));
        $this->assertTrue($this->sentTo('21', '/myorders - your latest orders'));
        $this->says('hello', '21');
        $this->assertTrue($this->sentTo('21', 'replies here are not read'));
        $this->assertFalse($this->sentTo('21', 'Connect it from your account'));
        // A chat that is not connected is still told how to connect
        $this->says('hello', '999');
        $this->assertTrue($this->sentTo('999', 'Connect it from your account'));
    }

    public function test_instant_delivery_reads_only_calls_with_the_secret_and_falls_back_when_they_stop_arriving(): void
    {
        $shop = $this->shop();
        $this->link($shop, TelegramLink::SHOP_OWNER, '501', $shop);
        $part = $this->paidOrder($shop, 'ORD-W1');
        $update = ['update_id' => 900, 'callback_query' => ['id' => 'x', 'from' => ['id' => 501], 'data' => 'prep:'.$part->id, 'message' => ['message_id' => 5, 'chat' => ['id' => 501]]]];

        // Off: the address answers nobody
        $this->postJson(route('telegram.webhook'), $update)->assertNotFound();

        $this->assertTrue(app(Telegram::class)->useWebhook());
        $this->assertSame('webhook', Telegram::mode());
        Http::assertSent(fn ($r) => str_contains($r->url(), '/setWebhook') && $r['url'] === route('telegram.webhook') && strlen((string) $r['secret_token']) >= 40 && in_array('callback_query', $r['allowed_updates'], true));
        $secret = (string) Telegram::webhookSecret();
        $this->assertStringNotContainsString($secret, (string) Setting::get('telegram_webhook_secret'), 'kept encrypted');

        $this->postJson(route('telegram.webhook'), $update)->assertNotFound();
        $this->postJson(route('telegram.webhook'), $update, ['X-Telegram-Bot-Api-Secret-Token' => 'wrong'])->assertNotFound();
        $this->assertSame('pending', $part->fresh()->status);
        $this->postJson(route('telegram.webhook'), $update, ['X-Telegram-Bot-Api-Secret-Token' => $secret])->assertOk();
        $this->assertSame('processing', $part->fresh()->status);
        // Telegram sending the same update again changes nothing more
        Http::fake();
        $this->postJson(route('telegram.webhook'), $update, ['X-Telegram-Bot-Api-Secret-Token' => $secret])->assertOk();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/answerCallbackQuery'));

        // While instant delivery works the site does not ask for updates
        $this->webhookInfo = ['url' => route('telegram.webhook'), 'pending_update_count' => 0];
        app(TelegramInbox::class)->poll();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/getUpdates'));
        $this->assertSame('webhook', Telegram::mode());

        // Telegram reports its calls are failing: back to asking every minute, by itself
        \Illuminate\Support\Facades\Cache::forget('telegram.webhook_checked');
        $this->webhookInfo = ['url' => route('telegram.webhook'), 'pending_update_count' => 3, 'last_error_date' => now()->subMinute()->getTimestamp(), 'last_error_message' => 'Wrong response from the webhook: 403 Forbidden'];
        app(TelegramInbox::class)->poll();
        $this->assertSame('webhook', Telegram::mode(), 'one bad look (a deploy\'s minute offline) moves nothing');
        \Illuminate\Support\Facades\Cache::forget('telegram.webhook_checked');
        app(TelegramInbox::class)->poll();
        $this->assertSame('poll', Telegram::mode(), 'still failing ten minutes later: asking every minute');
        Http::assertSent(fn ($r) => str_contains($r->url(), '/deleteWebhook'));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/getUpdates'));
        $this->postJson(route('telegram.webhook'), $update, ['X-Telegram-Bot-Api-Secret-Token' => $secret])->assertNotFound();
    }

    public function test_an_admin_switches_delivery_and_saving_a_token_turns_instant_delivery_on(): void
    {
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->withSession(['2fa_passed' => true]);

        $this->get(route('admin.telegram'))->assertOk()->assertSee('checks Telegram every minute')->assertSee('Switch on instant delivery');
        $this->put(route('admin.telegram.bot'), ['bot_token' => '123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw_'])->assertRedirect(route('admin.telegram'));
        $this->assertSame('webhook', Telegram::mode());
        Http::assertSent(fn ($r) => str_contains($r->url(), '/setMyCommands'));
        $this->get(route('admin.telegram'))->assertSee('Instant delivery is on.');

        $this->put(route('admin.telegram.delivery'), ['mode' => 'poll'])->assertRedirect(route('admin.telegram'));
        $this->assertSame('poll', Telegram::mode());
        $this->put(route('admin.telegram.delivery'), ['mode' => 'webhook'])->assertSessionHas('success');
        $this->assertSame('webhook', Telegram::mode());

        // Removing the token stops Telegram calling the site
        $this->delete(route('admin.telegram.bot.remove'))->assertRedirect();
        $this->assertSame('poll', Telegram::mode());
    }
}
