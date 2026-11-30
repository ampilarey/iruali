<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\ShopStaff;
use App\Models\TelegramConnectCode;
use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Notifications\DisputeOpened;
use App\Notifications\NewSellerOrder;
use App\Notifications\OrderPlaced;
use App\Notifications\TelegramStopped;
use App\Services\Telegram\TelegramConnect;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Telegram for shops and customers (docs/TELEGRAM_PLAN.md, step 1a): connecting a chat with a
 * one-time code, a shop's messages reaching only its own chats and the roles they are for, a
 * customer's order updates, stopping, and the pages.
 */
class TelegramConnectTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array<string, mixed>> what the bot "received" and has not been read yet */
    protected array $updates = [];

    protected int $nextUpdate = 1;

    /** @var array<string, int> chat id => the HTTP status Telegram answers a message to it with */
    protected array $sendStatus = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        $this->fakeTelegram();
    }

    protected function fakeTelegram(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/getMe')) {
                return Http::response(['ok' => true, 'result' => ['username' => 'iruali_bot']]);
            }
            if (str_contains($request->url(), '/getUpdates')) {
                $offset = (int) ($request['offset'] ?? 0);

                return Http::response(['ok' => true, 'result' => array_values(array_filter($this->updates, fn ($u) => $u['update_id'] >= $offset))]);
            }
            $status = $this->sendStatus[(string) ($request->data()['chat_id'] ?? '')] ?? 200;

            return Http::response($status === 200 ? ['ok' => true] : ['ok' => false, 'description' => 'Forbidden: bot was blocked by the user'], $status);
        });
    }

    /** @param  array<string, mixed>  $chat */
    protected function botReceives(string $text, array $chat): void
    {
        $this->updates[] = ['update_id' => $this->nextUpdate++, 'message' => ['text' => $text, 'chat' => $chat]];
    }

    protected function shop(string $name = 'Island Crafts'): User
    {
        $user = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => $name]);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);

        return $user;
    }

    protected function staffOf(User $shop, string $role): User
    {
        $user = User::factory()->create();
        (new ShopStaff)->forceFill(['shop_id' => $shop->id, 'user_id' => $user->id, 'role' => $role, 'invited_by' => $shop->id])->save();

        return $user;
    }

    /** Connects a chat the way a person does: a code from the site, /start in Telegram, the site reads it. */
    protected function connect(User $user, string $scope, ?User $shop, array $chat): TelegramLink
    {
        $started = app(TelegramConnect::class)->start($user, $scope, $shop);
        parse_str((string) parse_url((string) $started['url'], PHP_URL_QUERY), $query);
        $this->botReceives('/start '.($query['start'] ?? $query['startgroup']), $chat);
        app(TelegramInbox::class)->poll();

        return TelegramLink::where('chat_id', (string) $chat['id'])->where('scope', $scope)->sole();
    }

    protected function sentTo(string $chatId, string $needle): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chatId && str_contains((string) $r['text'], $needle))->isNotEmpty();
    }

    public function test_a_shop_owner_connects_with_a_one_time_code_that_works_once(): void
    {
        $shop = $this->shop();
        $this->actingAs($shop)->post(route('seller.settings.telegram.connect'), ['to' => 'me'])->assertRedirect(route('seller.settings.telegram'));
        $page = $this->get(route('seller.settings.telegram'))->assertOk()->assertSee('https://t.me/iruali_bot?start=', false)->assertSee('data-telegram-pending', false);
        preg_match('/t\.me\/iruali_bot\?start=([A-Za-z0-9_-]+)/', $page->getContent(), $m);
        // Only the hash of the code is kept
        $this->assertDatabaseMissing('telegram_connect_codes', ['code_hash' => $m[1]]);

        // Not connected until Start is pressed in Telegram
        $this->postJson(route('seller.settings.telegram.status'))->assertJson(['connected' => false]);
        $this->botReceives('/start '.$m[1], ['id' => 501, 'type' => 'private', 'first_name' => 'Ali']);
        $this->postJson(route('seller.settings.telegram.status'))->assertJson(['connected' => true]);

        $link = TelegramLink::sole();
        $this->assertSame([$shop->id, $shop->id, 'shop_owner', '501', 'Ali', true], [$link->user_id, $link->shop_id, $link->scope, $link->chat_id, $link->chat_title, $link->active]);
        $this->assertTrue($this->sentTo('501', 'Connected to Island Crafts'));

        // The same code from someone else's chat: refused
        $this->botReceives('/start '.$m[1], ['id' => 999, 'type' => 'private', 'first_name' => 'Eve']);
        app(TelegramInbox::class)->poll();
        $this->assertSame(1, TelegramLink::count());
        $this->assertTrue($this->sentTo('999', 'expired or was already used'));
        // ...and each update is read once (the offset moves on)
        Http::fake();
        $this->fakeTelegram();
        app(TelegramInbox::class)->poll();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/sendMessage'));
    }

    public function test_an_expired_code_and_a_code_in_the_wrong_kind_of_chat_connect_nothing(): void
    {
        $shop = $this->shop();
        $started = app(TelegramConnect::class)->start($shop, TelegramLink::SHOP_OWNER, $shop);
        parse_str((string) parse_url((string) $started['url'], PHP_URL_QUERY), $query);
        TelegramConnectCode::query()->update(['expires_at' => now()->subMinute()]);
        $this->botReceives('/start '.$query['start'], ['id' => 501, 'type' => 'private']);
        app(TelegramInbox::class)->poll();

        // A group link used in a private chat, and a personal link used in a group
        $group = app(TelegramConnect::class)->start($shop, TelegramLink::SHOP_GROUP, $shop);
        $this->assertStringContainsString('?startgroup=', (string) $group['url']);
        parse_str((string) parse_url((string) $group['url'], PHP_URL_QUERY), $query);
        $this->botReceives('/start '.$query['startgroup'], ['id' => 502, 'type' => 'private']);
        $mine = app(TelegramConnect::class)->start($shop, TelegramLink::SHOP_OWNER, $shop);
        parse_str((string) parse_url((string) $mine['url'], PHP_URL_QUERY), $query);
        $this->botReceives('/start@iruali_bot '.$query['start'], ['id' => -700, 'type' => 'group', 'title' => 'Friends']);
        app(TelegramInbox::class)->poll();

        $this->assertSame(0, TelegramLink::count());
    }

    public function test_a_new_order_reaches_the_shops_own_chats_by_role_and_no_other_shop(): void
    {
        $shop = $this->shop();
        $other = $this->shop('Reef Goods');
        $packer = $this->staffOf($shop, 'packer');
        $this->connect($shop, TelegramLink::SHOP_OWNER, $shop, ['id' => 501, 'type' => 'private', 'first_name' => 'Ali']);
        $this->connect($shop, TelegramLink::SHOP_GROUP, $shop, ['id' => -800, 'type' => 'supergroup', 'title' => 'Crafts team']);
        $this->connect($packer, TelegramLink::SHOP_STAFF, $shop, ['id' => 601, 'type' => 'private', 'first_name' => 'Packer']);
        $this->connect($other, TelegramLink::SHOP_OWNER, $other, ['id' => 701, 'type' => 'private', 'first_name' => 'Other']);

        $customer = User::factory()->create(['name' => 'Aishath Secret', 'phone' => '7771234']);
        $order = Order::factory()->create(['user_id' => $customer->id, 'order_number' => 'ORD-TG1', 'shipping_city' => 'Hithadhoo', 'shipping_address' => 'Secret House', 'payment_method' => 'bml', 'payment_status' => 'paid']);
        $product = Product::factory()->create(['seller_id' => $shop->id, 'name' => 'Blue Mug', 'price' => 50]);
        $item = OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 2, 'price' => 50]);

        // The owner switched the new-order email off: Telegram still comes
        $shop->forceFill(['notification_preferences' => ['new_order' => false]])->save();
        $this->assertSame(['telegram'], (new NewSellerOrder($order, collect([$item])))->via($shop->fresh()));
        $shop->fresh()->notify(new NewSellerOrder($order, collect([$item->load('product')])));

        foreach (['501', '-800', '601'] as $chat) {
            $this->assertTrue($this->sentTo($chat, 'New order ORD-TG1: 2 items, MVR 100.00, to Hithadhoo'), $chat);
        }
        $this->assertFalse($this->sentTo('701', 'ORD-TG1'), 'another shop is told nothing');
        // Never the customer's name, phone or address
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/sendMessage') && preg_match('/Aishath|7771234|Secret House/', (string) $r['text']) === 1);
        $this->assertSame(3, TelegramMessage::where('event', 'new_order')->where('status', 'sent')->count());

        // A dispute is for the owner, the group and managers: not the packer
        $dispute = new \App\Models\Dispute;
        $dispute->forceFill(['order_id' => $order->id, 'seller_id' => $shop->id, 'user_id' => $customer->id, 'type' => 'not_received', 'status' => 'open', 'amount_claimed' => 100]);
        $dispute->setRelation('order', $order);
        Http::fake();
        $this->fakeTelegram();
        $shop->fresh()->notifyNow(new DisputeOpened($dispute));
        $this->assertTrue($this->sentTo('501', 'dispute'));
        $this->assertFalse($this->sentTo('601', 'ORD-TG1'));

        // A staff member removed from the shop gets nothing more
        ShopStaff::where('user_id', $packer->id)->delete();
        // ...and a chat that switched new orders off is left out
        TelegramLink::where('chat_id', '-800')->sole()->forceFill(['events' => ['return']])->save();
        Http::fake();
        $this->fakeTelegram();
        $shop->fresh()->notify(new NewSellerOrder($order, collect([$item])));
        $this->assertTrue($this->sentTo('501', 'ORD-TG1'));
        $this->assertFalse($this->sentTo('601', 'ORD-TG1'));
        $this->assertFalse($this->sentTo('-800', 'ORD-TG1'));
    }

    public function test_a_customer_connects_and_gets_order_updates_on_telegram(): void
    {
        $customer = User::factory()->create();
        $this->actingAs($customer)->get(route('account.notifications'))->assertOk()->assertSee('Connect Telegram');
        $this->post(route('account.telegram.connect'))->assertRedirect(route('account.notifications'));
        $page = $this->get(route('account.notifications'))->assertSee('https://t.me/iruali_bot?start=', false);
        preg_match('/t\.me\/iruali_bot\?start=([A-Za-z0-9_-]+)/', $page->getContent(), $m);
        $this->botReceives('/start '.$m[1], ['id' => 900, 'type' => 'private', 'first_name' => 'Hawwa']);
        $this->postJson(route('account.telegram.status'))->assertJson(['connected' => true]);
        $this->get(route('account.notifications'))->assertSee('Disconnect Telegram')->assertDontSee('t.me/iruali_bot');

        $order = Order::factory()->create(['user_id' => $customer->id, 'order_number' => 'ORD-TG2', 'total_amount' => 10, 'payment_status' => 'paid']);
        $this->assertContains('telegram', (new OrderPlaced($order))->via($customer));
        $customer->notify(new OrderPlaced($order));
        $this->assertTrue($this->sentTo('900', 'payment of MVR 10.00 received. Your order ORD-TG2 is confirmed.'));
        $this->assertTrue($this->sentTo('900', route('orders.show', $order)));

        // Someone who did not connect is not sent to Telegram
        $this->assertNotContains('telegram', (new OrderPlaced($order))->via(User::factory()->create()));

        $this->delete(route('account.telegram.destroy'))->assertRedirect(route('account.notifications'));
        $this->assertNotContains('telegram', (new OrderPlaced($order))->via($customer));
    }

    public function test_stop_a_blocked_bot_and_a_removed_group_switch_the_chat_off(): void
    {
        Notification::fake();
        $shop = $this->shop();
        $owner = $this->connect($shop, TelegramLink::SHOP_OWNER, $shop, ['id' => 501, 'type' => 'private', 'first_name' => 'Ali']);
        $group = $this->connect($shop, TelegramLink::SHOP_GROUP, $shop, ['id' => -800, 'type' => 'group', 'title' => 'Crafts team']);

        // The group becomes a supergroup (a new id), then the bot is removed from it
        $this->updates[] = ['update_id' => $this->nextUpdate++, 'message' => ['chat' => ['id' => -800, 'type' => 'group', 'title' => 'Crafts team'], 'migrate_to_chat_id' => -100800]];
        app(TelegramInbox::class)->poll();
        $this->assertSame('-100800', $group->fresh()->chat_id);
        $this->updates[] = ['update_id' => $this->nextUpdate++, 'my_chat_member' => ['chat' => ['id' => -100800, 'type' => 'supergroup', 'title' => 'Crafts team'], 'new_chat_member' => ['status' => 'left']]];
        app(TelegramInbox::class)->poll();
        $this->assertFalse($group->fresh()->active);
        Notification::assertSentTo($shop, TelegramStopped::class);

        // The owner blocked the bot: the next message fails, the chat is switched off
        $this->sendStatus = ['501' => 403];
        $this->assertFalse(app(\App\Services\Telegram\TelegramSender::class)->deliver($owner, 'test', 'hello'));
        $this->assertFalse($owner->fresh()->active);
        $this->assertSame('failed', TelegramMessage::latest('id')->first()->status);

        // /stop from a chat
        $this->sendStatus = [];
        $again = $this->connect($shop, TelegramLink::SHOP_OWNER, $shop, ['id' => 502, 'type' => 'private', 'first_name' => 'Ali']);
        $this->botReceives('/stop', ['id' => 502, 'type' => 'private']);
        app(TelegramInbox::class)->poll();
        $this->assertFalse($again->fresh()->active);
        $this->assertSame('stopped', $again->fresh()->stopped_reason);
    }

    public function test_staff_see_and_change_only_their_own_chat_and_cannot_add_a_group(): void
    {
        $shop = $this->shop();
        $packer = $this->staffOf($shop, 'packer');
        $ownerLink = $this->connect($shop, TelegramLink::SHOP_OWNER, $shop, ['id' => 501, 'type' => 'private', 'first_name' => 'Owner Chat']);
        $packerLink = $this->connect($packer, TelegramLink::SHOP_STAFF, $shop, ['id' => 601, 'type' => 'private', 'first_name' => 'Packer Chat']);
        $this->assertSame(['new_order', 'order_cancelled', 'late_order', 'low_stock'], array_keys($packerLink->allowedEvents()));

        $this->actingAs($packer)->get(route('seller.settings.telegram'))->assertOk()->assertSee('Packer Chat')->assertDontSee('Owner Chat')->assertDontSee('Add to a group');
        $this->post(route('seller.settings.telegram.connect'), ['to' => 'group'])->assertForbidden();
        $this->delete(route('seller.settings.telegram.destroy', $ownerLink))->assertNotFound();
        // A role cannot switch on an event it may not get
        $this->put(route('seller.settings.telegram.update', $packerLink), ['events' => ['new_order', 'dispute']])->assertSessionHasErrors('events.1');
        $this->put(route('seller.settings.telegram.update', $packerLink), ['events' => ['new_order']])->assertRedirect();
        $this->assertSame(['new_order'], $packerLink->fresh()->events);

        // Another shop's owner cannot touch this shop's chats
        $this->actingAs($this->shop('Reef Goods'))->delete(route('seller.settings.telegram.destroy', $ownerLink))->assertNotFound();

        $this->actingAs($shop)->get(route('seller.settings.telegram'))->assertSee('Owner Chat')->assertSee('Packer Chat')->assertSee('Add to a group');
        $this->post(route('seller.settings.telegram.test', $ownerLink))->assertSessionHas('success');
        $this->delete(route('seller.settings.telegram.destroy', $packerLink))->assertRedirect();
        $this->assertFalse($packerLink->fresh()->active);
    }

    public function test_admin_sees_which_shops_are_connected_and_the_log_and_nothing_is_offered_without_a_bot(): void
    {
        $shop = $this->shop();
        $link = $this->connect($shop, TelegramLink::SHOP_OWNER, $shop, ['id' => 501, 'type' => 'private', 'first_name' => 'Ali']);
        app(\App\Services\Telegram\TelegramSender::class)->deliver($link, 'test', 'hello shop');
        $this->shop('Reef Goods');

        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->withSession(['2fa_passed' => true])->get(route('admin.telegram'))->assertOk()
            ->assertSee('Island Crafts')->assertSee('Owner: Ali')->assertSee('Not connected')->assertSee('hello shop');

        // The log is pruned
        TelegramMessage::query()->update(['created_at' => now()->subDays(91)]);
        $this->artisan('telegram:poll --prune')->assertSuccessful();
        $this->assertSame(0, TelegramMessage::count());

        // No bot token: the pages say so and offer nothing
        config(['services.telegram.bot_token' => null]);
        $this->actingAs($shop)->get(route('seller.settings.telegram'))->assertOk()->assertSee('not switched on')->assertDontSee('Connect my Telegram');
        $this->actingAs(User::factory()->create())->get(route('account.notifications'))->assertOk()->assertDontSee('Connect Telegram');
    }

    public function test_an_admin_saves_the_bot_token_in_admin_and_it_is_kept_encrypted_and_never_shown(): void
    {
        config(['services.telegram.bot_token' => null]);
        $this->assertFalse(\App\Services\Telegram::configured());
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->withSession(['2fa_passed' => true]);
        $token = '123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw_';

        $this->get(route('admin.telegram'))->assertOk()->assertSee('Not set up')->assertSee('BotFather');
        // Not a token at all: refused before Telegram is asked
        $this->put(route('admin.telegram.bot'), ['bot_token' => 'hello'])->assertSessionHasErrors('bot_token');
        Http::assertNothingSent();

        $this->put(route('admin.telegram.bot'), ['bot_token' => $token])->assertRedirect(route('admin.telegram'))->assertSessionHas('success');
        $stored = (string) \App\Models\Setting::get('telegram_bot_token');
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('AAHdqTcv', $stored, 'kept encrypted');
        $this->assertSame($token, \App\Services\Telegram::token());
        $this->assertTrue(\App\Services\Telegram::configured());
        // Shown as set, with the bot's name; the token itself never comes back, nor is it in the audit log
        $this->get(route('admin.telegram'))->assertOk()->assertSee('@iruali_bot')->assertDontSee('AAHdqTcv');
        $this->assertStringNotContainsString('AAHdqTcv', (string) json_encode(\Illuminate\Support\Facades\DB::table('audit_logs')->get()));
        // Messages now go out with it
        Http::assertSent(fn ($r) => str_contains($r->url(), '/bot'.$token.'/getMe'));

        // Support staff cannot open or change it
        $support = User::factory()->create(['two_factor_enabled' => true]);
        $support->roles()->attach(Role::firstOrCreate(['name' => 'support'], ['display_name' => 'Support'])->id);
        $this->actingAs($support)->withSession(['2fa_passed' => true])->put(route('admin.telegram.bot'), ['bot_token' => $token])->assertForbidden();

        $this->actingAs($admin)->withSession(['2fa_passed' => true])->delete(route('admin.telegram.bot.remove'))->assertRedirect(route('admin.telegram'));
        $this->assertFalse(\App\Services\Telegram::configured());
    }
}
