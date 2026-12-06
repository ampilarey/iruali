<?php

namespace Tests\Feature;

use App\Jobs\RetryTelegramMessage;
use App\Models\Role;
use App\Models\Setting;
use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Models\User;
use App\Notifications\TelegramStopped;
use App\Services\Telegram;
use App\Services\Telegram\TelegramInbox;
use App\Services\Telegram\TelegramSender;
use App\Support\TeamAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Telegram that keeps working: messages Telegram refuses for now are tried again, the token never reaches
 * a log, groups that change id or disappear are followed or reported, the team group is sent like every
 * other chat, a group's /stop needs its admins, a deploy never moves the bot for good, and the same bot on
 * two sites (or a new bot) is handled without breaking anything quietly.
 */
class TelegramReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected const TOKEN = '123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw_';

    /** @var array<int, mixed> what sendMessage answers, in turn (the last one repeats) */
    protected array $answers = [];

    protected array $webhookInfo = ['url' => '', 'pending_update_count' => 0];

    protected string $memberStatus = 'member';

    protected function setUp(): void
    {
        parent::setUp();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => self::TOKEN]);
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, '/sendMessage') && $this->answers !== []) {
                $answer = count($this->answers) > 1 ? array_shift($this->answers) : $this->answers[0];
                if ($answer instanceof \Throwable) {
                    throw $answer;
                }

                return $answer;
            }

            return match (true) {
                str_contains($url, '/getWebhookInfo') => Http::response(['ok' => true, 'result' => $this->webhookInfo]),
                str_contains($url, '/getChatMember') => Http::response(['ok' => true, 'result' => ['status' => $this->memberStatus]]),
                str_contains($url, '/getMe') => Http::response(['ok' => true, 'result' => ['username' => 'iruali_bot']]),
                str_contains($url, '/sendMessage') => Http::response(['ok' => true, 'result' => ['message_id' => 77]]),
                default => Http::response(['ok' => true, 'result' => []]),
            };
        });
    }

    protected function link(User $user, string $scope, string $chat, ?User $shop = null, string $type = 'private'): TelegramLink
    {
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'shop_id' => $shop?->id, 'scope' => $scope, 'chat_id' => $chat, 'chat_type' => $type, 'active' => true])->save();

        return $link;
    }

    protected function shop(): User
    {
        return User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Island Crafts', 'email' => 'owner@crafts.mv']);
    }

    protected function admin(): User
    {
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);

        return $admin;
    }

    public function test_a_busy_or_unreachable_telegram_is_tried_again_and_the_token_never_reaches_the_log(): void
    {
        Queue::fake();
        $shop = $this->shop();
        $link = $this->link($shop, TelegramLink::SHOP_OWNER, '500', $shop);
        $this->answers = [Http::response(['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry after 7', 'parameters' => ['retry_after' => 7]], 429)];

        $this->assertFalse(app(TelegramSender::class)->deliver($link, 'new_order', 'New order ORD-1'));
        $this->assertSame('retrying', TelegramMessage::sole()->status);
        Queue::assertPushed(RetryTelegramMessage::class, fn ($job) => $job->attempt === 2 && $job->linkId === $link->id && $job->text === 'New order ORD-1');

        // The next try goes through; the email that went with it is never sent again (only this job runs)
        $this->answers = [];
        (new RetryTelegramMessage('500', $link->id, 'new_order', 'New order ORD-1', [], true, 2))->handle(app(TelegramSender::class));
        $this->assertSame(['retrying', 'sent'], TelegramMessage::orderBy('id')->pluck('status')->all());
        $this->assertSame(77, TelegramMessage::latest('id')->first()->message_id);

        // Not reached at all: the error kept has no token in it
        $this->answers = [new ConnectionException('cURL error 28: Operation timed out for https://api.telegram.org/bot'.self::TOKEN.'/sendMessage')];
        app(TelegramSender::class)->deliver($link, 'new_order', 'New order ORD-2');
        $error = (string) TelegramMessage::latest('id')->first()->error;
        $this->assertStringNotContainsString(self::TOKEN, $error);
        $this->assertStringContainsString('bot***', $error);
        $this->assertSame('retrying', TelegramMessage::latest('id')->first()->status);

        // The fifth try is the last: failed, nothing more queued
        Queue::fake();
        (new RetryTelegramMessage('500', $link->id, 'new_order', 'New order ORD-2', [], true, TelegramSender::TRIES))->handle(app(TelegramSender::class));
        $this->assertSame('failed', TelegramMessage::latest('id')->first()->status);
        Queue::assertNotPushed(RetryTelegramMessage::class);

        // A chat switched off meanwhile is not tried again
        $link->stop('stopped');
        $before = TelegramMessage::count();
        (new RetryTelegramMessage('500', $link->id, 'new_order', 'x', [], true, 2))->handle(app(TelegramSender::class));
        $this->assertSame($before, TelegramMessage::count());
    }

    public function test_a_group_that_got_a_new_id_is_followed_when_a_send_says_so_and_a_long_message_keeps_its_link(): void
    {
        $shop = $this->shop();
        $group = $this->link($shop, TelegramLink::SHOP_GROUP, '-100', $shop, 'group');
        $this->answers = [Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: group chat was upgraded to a supergroup chat', 'parameters' => ['migrate_to_chat_id' => -1009999]], 400), Http::response(['ok' => true, 'result' => ['message_id' => 5]])];

        $this->assertTrue(app(TelegramSender::class)->deliver($group, 'new_order', 'New order ORD-3'));
        $this->assertSame('-1009999', $group->fresh()->chat_id);
        $this->assertSame('supergroup', $group->fresh()->chat_type);
        $this->assertTrue($group->fresh()->active);

        $long = str_repeat('Item line that goes on. ', 300)."\nhttps://iruali.mv/seller/orders/42";
        $fitted = Telegram::fit($long);
        $this->assertLessThanOrEqual(4000, mb_strlen($fitted));
        $this->assertStringEndsWith("\nhttps://iruali.mv/seller/orders/42", $fitted);
        $this->assertSame('short', Telegram::fit('short'));
    }

    public function test_the_team_group_is_sent_like_every_other_chat_and_a_gone_group_is_reported(): void
    {
        Setting::set(['telegram_chat_id' => '-777', 'telegram_events' => 'new_order,payment_error', 'sms_quiet_from' => '00:00', 'sms_quiet_until' => '23:59']);

        TeamAlerts::sendNow('new_order', 'iruali: new order ORD-9', 'https://iruali.mv/admin/orders/9');
        $log = TelegramMessage::where('chat_id', '-777')->sole();
        $this->assertSame('sent', $log->status);
        $this->assertTrue(Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === '-777' && $r['disable_notification'] === true)->isNotEmpty(), 'quiet at night');

        TeamAlerts::sendNow('payment_error', 'iruali: payment error');
        $this->assertTrue(Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && str_contains((string) $r['text'], 'payment error') && $r['disable_notification'] === false)->isNotEmpty(), 'urgent rings');

        // The bot was removed from the group: said on Team alerts and in the inbox
        $this->answers = [Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was kicked from the group chat'], 403)];
        TeamAlerts::sendNow('new_order', 'iruali: new order ORD-10');
        $this->assertStringContainsString('bot was kicked', (string) Setting::get('telegram_group_problem'));
        \App\Support\AdminInbox::reset();
        $this->assertSame(1, collect(\App\Support\AdminInbox::all())->firstWhere('key', 'telegram_problem')['count']);
        $this->actingAs($this->admin())->withSession(['2fa_passed' => true])->get(route('admin.alerts'))->assertOk()->assertSee('data-telegram-group-problem', false);

        // Back in the group: the test message clears it
        $this->answers = [];
        $this->post(route('admin.alerts.test'), ['to' => 'telegram'])->assertSessionHas('success');
        $this->assertSame('', (string) Setting::get('telegram_group_problem'));
    }

    public function test_only_a_groups_admins_or_the_shops_owner_can_stop_it(): void
    {
        $shop = $this->shop();
        $this->link($shop, TelegramLink::SHOP_GROUP, '-300', $shop, 'group');
        $update = fn (int $id, string $from) => ['update_id' => $id, 'message' => ['message_id' => $id, 'chat' => ['id' => -300, 'type' => 'group', 'title' => 'Crafts'], 'from' => ['id' => (int) $from], 'text' => '/stop']];

        app(TelegramInbox::class)->receive($update(1, '4242'));
        $this->assertTrue(TelegramLink::where('chat_id', '-300')->sole()->active, 'any member: refused');
        $this->assertTrue(Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && str_contains((string) $r['text'], 'Only the group\'s admins'))->isNotEmpty());

        // The shop's owner, connected in their own chat
        $this->link($shop, TelegramLink::SHOP_OWNER, '600', $shop);
        app(TelegramInbox::class)->receive($update(2, '600'));
        $this->assertFalse(TelegramLink::where('chat_id', '-300')->sole()->active);

        // A group admin may too
        $group = TelegramLink::where('chat_id', '-300')->sole();
        $group->forceFill(['active' => true, 'stopped_reason' => null])->save();
        $this->memberStatus = 'administrator';
        app(TelegramInbox::class)->receive($update(3, '9999'));
        $this->assertFalse($group->fresh()->active);

        // A private chat stops itself, as before
        $customer = User::factory()->create();
        $this->link($customer, TelegramLink::CUSTOMER, '700');
        app(TelegramInbox::class)->receive(['update_id' => 4, 'message' => ['message_id' => 4, 'chat' => ['id' => 700, 'type' => 'private'], 'from' => ['id' => 700], 'text' => '/stop']]);
        $this->assertFalse(TelegramLink::where('chat_id', '700')->sole()->active);
    }

    public function test_a_flood_from_one_chat_gets_twenty_answers_at_most_and_a_failed_update_is_read_again(): void
    {
        foreach (range(1, 25) as $n) {
            app(TelegramInbox::class)->receive(['update_id' => 100 + $n, 'message' => ['message_id' => $n, 'chat' => ['id' => 811, 'type' => 'private'], 'from' => ['id' => 811], 'text' => 'hello '.$n]]);
        }
        $this->assertSame(20, Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === '811')->count());

        // An update that fails is let go only after three tries (read again meanwhile); counted on the
        // database cache store, as on the live site
        config(['cache.default' => 'database']);
        $inbox = new class(app(Telegram::class), app(\App\Services\Telegram\TelegramConnect::class), app(TelegramSender::class), app(\App\Services\Telegram\TelegramActions::class)) extends TelegramInbox
        {
            protected function handle(array $update): void
            {
                throw new \RuntimeException('database went away');
            }
        };
        $update = ['update_id' => 900, 'message' => ['chat' => ['id' => 1]]];
        $this->assertFalse($inbox->receive($update));
        $this->assertFalse($inbox->receive($update));
        $this->assertTrue($inbox->receive($update), 'third failure: let go');
        $this->assertTrue($inbox->receive($update), 'and not handled again');
    }

    public function test_a_deploys_minute_offline_never_moves_the_bot_and_after_a_real_fallback_it_goes_back_to_instant(): void
    {
        $telegram = app(Telegram::class);
        $this->webhookInfo = ['url' => route('telegram.webhook'), 'pending_update_count' => 0];
        $this->assertTrue($telegram->useWebhook());

        // Telegram's calls failed during a deploy, then work again: nothing changes
        $this->webhookInfo = ['url' => route('telegram.webhook'), 'pending_update_count' => 2, 'last_error_date' => now()->subMinute()->getTimestamp()];
        app(TelegramInbox::class)->poll();
        Cache::forget('telegram.webhook_checked');
        $this->webhookInfo = ['url' => route('telegram.webhook'), 'pending_update_count' => 0];
        app(TelegramInbox::class)->poll();
        $this->assertSame('webhook', Telegram::mode());

        // Failing on two looks in a row: every minute, and noted
        foreach ([1, 2] as $look) {
            Cache::forget('telegram.webhook_checked');
            $this->webhookInfo = ['url' => route('telegram.webhook'), 'pending_update_count' => 2, 'last_error_date' => now()->subMinute()->getTimestamp()];
            app(TelegramInbox::class)->poll();
        }
        $this->assertSame('poll', Telegram::mode());
        $this->assertNotSame('', (string) Setting::get('telegram_webhook_fallback_at'));

        // Not at once: half an hour later it goes back to instant by itself
        $this->webhookInfo = ['url' => '', 'pending_update_count' => 0];
        app(TelegramInbox::class)->poll();
        $this->assertSame('poll', Telegram::mode());
        $this->travel(31)->minutes();
        app(TelegramInbox::class)->poll();
        $this->assertSame('webhook', Telegram::mode());
        $this->assertSame('', (string) Setting::get('telegram_webhook_fallback_at'));

        // Failing again: the next wait is twice as long, so a host that never lets Telegram in settles on "every minute"
        foreach ([1, 2] as $look) {
            $this->travel(11)->minutes();
            $this->webhookInfo = ['url' => route('telegram.webhook'), 'pending_update_count' => 2, 'last_error_date' => now()->subMinute()->getTimestamp()];
            app(TelegramInbox::class)->poll();
        }
        $this->assertSame('poll', Telegram::mode());
        $this->webhookInfo = ['url' => '', 'pending_update_count' => 0];
        $this->travel(31)->minutes();
        app(TelegramInbox::class)->poll();
        $this->assertSame('poll', Telegram::mode(), 'an hour this time');
        $this->travel(31)->minutes();
        app(TelegramInbox::class)->poll();
        $this->assertSame('webhook', Telegram::mode());
    }

    public function test_the_same_bot_on_another_site_is_never_taken_quietly(): void
    {
        $this->actingAs($this->admin())->withSession(['2fa_passed' => true]);
        $this->webhookInfo = ['url' => 'https://test.iruali.mv/api/telegram/webhook', 'pending_update_count' => 0];

        $this->put(route('admin.telegram.bot'), ['bot_token' => self::TOKEN])
            ->assertSessionHasErrors(['bot_token' => 'This bot is already used by test.iruali.mv. Each site needs its own bot: make a new one with @BotFather for this site. To move this bot here anyway (it stops working there), tick "Move it here" and save again.']);
        $this->assertSame('', (string) Setting::get('telegram_bot_token'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/setWebhook') || str_contains($r->url(), '/deleteWebhook'));

        // Already saved (from .env) and asking every minute: the warning shows, and the bot is left alone
        app(TelegramInbox::class)->poll();
        $this->assertSame('test.iruali.mv', (string) Setting::get('telegram_taken_by'));
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/getUpdates') || str_contains($r->url(), '/deleteWebhook'));
        $this->get(route('admin.telegram'))->assertOk()->assertSee('data-telegram-taken-by', false)->assertSee('This bot is being used by test.iruali.mv.')->assertSee('data-take-over', false);

        // The admin moves it here on purpose
        $this->put(route('admin.telegram.bot'), ['bot_token' => self::TOKEN, 'take_over' => 1])->assertRedirect(route('admin.telegram'));
        $this->assertSame('webhook', Telegram::mode());
        $this->assertSame('', (string) Setting::get('telegram_taken_by'));
    }

    public function test_a_new_bot_disconnects_the_old_bots_chats_quietly_and_says_how_many(): void
    {
        Notification::fake();
        $shop = $this->shop();
        $this->link($shop, TelegramLink::SHOP_OWNER, '500', $shop);
        $this->link(User::factory()->create(), TelegramLink::CUSTOMER, '501');
        Setting::set(['telegram_chat_id' => '-777']);
        $this->actingAs($this->admin())->withSession(['2fa_passed' => true]);

        // The same bot again: nothing changes
        $this->put(route('admin.telegram.bot'), ['bot_token' => self::TOKEN])->assertRedirect();
        $this->assertSame(2, TelegramLink::active()->count());

        $this->put(route('admin.telegram.bot'), ['bot_token' => '987654321:BBHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw_'])
            ->assertSessionHas('success', 'Connected to @iruali_bot. Shops and customers can now connect their Telegram. 2 chats were connected to the old bot: they need to connect again (a new bot cannot write to them).');
        $this->assertSame(0, TelegramLink::active()->count());
        $this->assertSame('bot_changed', TelegramLink::first()->stopped_reason);
        $this->assertSame('', (string) Setting::get('telegram_chat_id'));
        Notification::assertNotSentTo($shop, TelegramStopped::class);
    }

    public function test_the_check_command_reports_the_setup(): void
    {
        $shop = $this->shop();
        $this->link($shop, TelegramLink::SHOP_OWNER, '500', $shop);
        Setting::set(['telegram_chat_id' => '-777', 'telegram_events' => 'new_order']);

        $this->artisan('telegram:check')->expectsOutputToContain('Bot: @iruali_bot (from .env)')->expectsOutputToContain('1 shop owners')
            ->expectsOutputToContain('Telegram looks fine.')->assertExitCode(0);

        $this->webhookInfo = ['url' => 'https://test.iruali.mv/api/telegram/webhook'];
        $this->artisan('telegram:check')->expectsOutputToContain('another site has this bot: test.iruali.mv')->assertExitCode(1);
    }
}
