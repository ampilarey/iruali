<?php

namespace Tests\Feature;

use App\Models\EsimLocation;
use App\Models\EsimOrder;
use App\Models\EsimPackage;
use App\Models\Order;
use App\Models\Role;
use App\Models\SellerOrder;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\EsimRunningLow;
use App\Notifications\EsimToppedUp;
use App\Services\Esim\EsimCare;
use App\Services\PaymentService;
use App\Support\OwnShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Travel eSIMs, step 3 (docs/ESIM_PLAN.md): how an eSIM is doing (My eSIMs), reminders when it runs
 * low, eSIM Access's notifications, cancelling an unused eSIM for a refund, top-ups, and iruali's
 * balance at eSIM Access.
 */
class EsimCareTest extends TestCase
{
    use RefreshDatabase;

    protected User $shop;

    protected EsimPackage $plan;

    /** The eSIM as eSIM Access reports it */
    protected array $profile = ['esimStatus' => 'GOT_RESOURCE', 'smdpStatus' => 'RELEASED', 'orderUsage' => 0, 'totalVolume' => 1073741824, 'expiredTime' => '2027-05-29T18:34:17+0000'];

    protected int $balance = 500000;

    protected bool $cancelRefused = false;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->enableBml();
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'api.telegram.org')) {
                return Http::response(['ok' => true, 'result' => []]);
            }
            if (! str_contains($url, 'api.esimaccess.com')) {
                return null;
            }
            $ok = fn (array $obj = []) => Http::response(['success' => true, 'errorCode' => '0', 'obj' => $obj]);
            $esim = ['esimTranNo' => '26120100009', 'orderNo' => 'B26120100001', 'iccid' => '8943108170000775671', 'ac' => 'LPA:1$rsp-eu.redteamobile.com$43DE23C67EE747BCAD6B63E8B67B261F'] + $this->profile;

            return match (true) {
                str_contains($url, '/balance/query') => $ok(['balance' => $this->balance]),
                str_contains($url, '/esim/order') => $ok(['orderNo' => 'B26120100001']),
                str_contains($url, '/esim/query') => $ok(['esimList' => [$esim]]),
                str_contains($url, '/esim/cancel') => $this->cancelRefused ? Http::response(['success' => false, 'errorCode' => '200002', 'errorMsg' => 'This operation is not allowed due to the order status.']) : $ok(),
                str_contains($url, '/esim/topup') => $ok(['transactionId' => $request['transactionId'], 'iccid' => '8943108170000775671', 'expiredTime' => '2027-01-20T10:00:00+0000', 'totalVolume' => 3221225472, 'totalDuration' => 14, 'orderUsage' => 1000000000]),
                str_contains($url, '/package/list') => $ok(['packageList' => [
                    ['packageCode' => 'TOPUP_IN1', 'slug' => 'IN_1_7', 'name' => 'India 1GB 7Days', 'price' => 20000, 'currencyCode' => 'USD', 'volume' => 1073741824, 'duration' => 7, 'dataType' => 1],
                    ['packageCode' => 'TOPUP_IN2', 'slug' => 'IN_2_7', 'name' => 'India 2GB 7Days', 'price' => 35000, 'currencyCode' => 'USD', 'volume' => 2147483648, 'duration' => 7, 'dataType' => 1],
                ]]),
                str_contains($url, '/webhook/save') => $ok(),
                default => Http::response(['success' => false, 'errorCode' => '000001', 'errorMsg' => 'Server error']),
            };
        });

        $this->shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'iruali Direct']);
        $this->shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        Setting::set([
            'own_shop_id' => $this->shop->id, 'esim_enabled' => 1, 'esim_usd_rate' => 16, 'esim_margin_percent' => 25, 'esim_round_to' => 1,
            'esim_access_code' => Crypt::encryptString('ACCESS-CODE-1'), 'esim_secret_key' => Crypt::encryptString('SECRET-KEY-1'),
        ]);
        OwnShop::flush();
        (new EsimLocation)->forceFill(['code' => 'IN', 'name' => 'India', 'type' => 1])->save();
        $this->plan = new EsimPackage;
        $this->plan->forceFill(['package_code' => 'IN1', 'slug' => 'IN_1_7', 'name' => 'India 1GB 7Days', 'location_code' => 'IN', 'price' => 20000, 'volume' => 1073741824, 'duration' => 7, 'data_type' => 1, 'active_type' => 2, 'support_topup_type' => 2])->save();
    }

    /** The customer (or a guest) buys the plan and it is issued. */
    protected function issued(?User $buyer = null): EsimOrder
    {
        ($buyer ? $this->actingAs($buyer) : $this)->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1'])
            ->assertRedirect('https://pay.bml.test/txn_test');
        $esim = EsimOrder::where('kind', 'new')->latest('id')->first();
        app(PaymentService::class)->confirm($esim->order);
        $this->assertSame('ready', $esim->fresh()->status);

        return $esim->fresh();
    }

    public function test_an_esim_bought_without_signing_in_by_someone_who_has_an_account_joins_it_when_they_sign_in(): void
    {
        // The buyer already has an account with this proven mobile: no second account is made for them
        $owner = User::factory()->create(['name' => '', 'email' => null, 'phone' => '+960 777 1234', 'phone_verified_at' => now()]);
        $esim = $this->issued(); // not signed in: Hawwa Ali, hawwa@example.mv, 7771234
        $this->assertNull($esim->fresh()->user_id);
        $this->assertSame(0, User::whereNotNull('provisional_at')->count());

        // Another number: not theirs
        $this->actingAs(User::factory()->create(['phone' => '+9607779999', 'phone_verified_at' => now()]))->get(route('account.esims'))->assertOk()->assertSee('You have no eSIMs yet.');
        $this->assertNull($esim->fresh()->user_id);

        // The proven mobile, however it is written: the eSIM and its order come to the account, with the name and email typed
        $this->actingAs($owner)->get(route('account.esims'))->assertOk()->assertSee('India')->assertSee('QR code and install steps');
        $this->assertSame([$owner->id, $owner->id], [$esim->fresh()->user_id, $esim->order->fresh()->user_id]);
        $this->get(route('orders.show', $esim->order_id))->assertOk()->assertSee('data-esim-qr', false);
        $owner->refresh();
        $this->assertSame(['Hawwa Ali', 'hawwa@example.mv', null], [$owner->name, $owner->email, $owner->email_verified_at]); // the email is not proven by this

        // A name and email already on an account stay; an email another account has is not taken
        $named = User::factory()->create(['name' => 'Someone Else', 'email' => 'else@example.mv']);
        $named->fillMissingContact('Hawwa Ali', 'new@example.mv');
        $this->assertSame(['Someone Else', 'else@example.mv'], [$named->fresh()->name, $named->fresh()->email]);
        $bare = User::factory()->create(['name' => '', 'email' => null]);
        $bare->fillMissingContact('Bare', 'else@example.mv');
        $this->assertSame(['Bare', null], [$bare->fresh()->name, $bare->fresh()->email]);
    }

    public function test_signing_in_with_the_proven_email_brings_the_esim_and_leaves_ordinary_orders_by_mobile_alone(): void
    {
        $owner = User::factory()->create(['email' => 'hawwa@example.mv', 'email_verified_at' => now(), 'phone' => '7779999', 'phone_verified_at' => now()]);
        $parcel = \App\Models\Order::factory()->create(['user_id' => null, 'guest_email' => 'someone@example.mv', 'shipping_phone' => '7779999']);
        $esim = $this->issued();
        $this->assertNull($esim->fresh()->user_id); // the email has an account: none is made

        event(new \Illuminate\Auth\Events\Login('web', $owner, false));

        $this->assertSame([$owner->id, $owner->id], [$esim->fresh()->user_id, $esim->order->fresh()->user_id]);
        $this->assertNull($parcel->fresh()->user_id); // the mobile on a parcel may be the receiver's
    }

    public function test_a_new_buyer_gets_an_account_that_opens_by_proving_the_email_or_the_mobile(): void
    {
        $esim = $this->issued(); // not signed in, and neither the email nor the mobile has an account
        $account = User::where('email', 'hawwa@example.mv')->sole();
        $this->assertSame([$account->id, true, false, false], [$esim->fresh()->user_id, $account->provisional_at !== null, $account->isPhoneVerified(), $account->isEmailVerified()]);
        $this->assertFalse($account->hasPassword());

        // Signing in (a code that reached the email) makes it an ordinary account, and the eSIM is under My eSIMs
        $account->claimByEmailProof();
        event(new \Illuminate\Auth\Events\Login('web', $account, false));
        $this->assertSame([false, true], [$account->fresh()->provisional_at !== null, $account->fresh()->isEmailVerified()]);
        $this->actingAs($account->fresh())->get(route('account.esims'))->assertOk()->assertSee('India');
    }

    public function test_with_a_mistyped_email_proving_the_mobile_brings_the_esim_and_closes_the_empty_account(): void
    {
        $esim = $this->issued();
        $shell = User::where('email', 'hawwa@example.mv')->sole();

        // "Not you?" at sign-in: a new account from the SMS code, which takes the number off the unproven one
        $shell->forceFill(['phone' => null])->save();
        $buyer = User::factory()->create(['name' => '', 'email' => null, 'phone' => '+9607771234', 'phone_verified_at' => now()]);
        event(new \Illuminate\Auth\Events\Login('web', $buyer, false));

        $this->assertSame([$buyer->id, $buyer->id], [$esim->fresh()->user_id, $esim->order->fresh()->user_id]);
        // The name and the email typed come along, the email still unproven (as for any eSIM joining by the mobile)
        $this->assertSame(['Hawwa Ali', 'hawwa@example.mv', null], [$buyer->fresh()->name, $buyer->fresh()->email, $buyer->fresh()->email_verified_at]);
        $this->assertSoftDeleted($shell);
        $this->assertNull(User::withTrashed()->find($shell->id)->email);

        // Someone with another number gets nothing from it
        $other = User::factory()->create(['phone' => '+9607770000', 'phone_verified_at' => now()]);
        event(new \Illuminate\Auth\Events\Login('web', $other, false));
        $this->assertSame($buyer->id, $esim->fresh()->user_id);
    }

    public function test_my_esims_shows_how_each_esim_is_doing_and_only_the_customers_own(): void
    {
        $customer = User::factory()->create(['email' => 'ali@example.mv']);
        $this->actingAs($customer)->get(route('account.esims'))->assertOk()->assertSee('You have no eSIMs yet.');
        $esim = $this->issued($customer);

        // Not on a phone yet
        $this->get(route('account.esims'))->assertOk()->assertSee('India')->assertSee('data-esim-stage="not_installed"', false)->assertSee('QR code and install steps');
        $this->assertTrue($esim->fresh()->looksUnused());

        // In use, 400 MB of 1 GB gone, ends on 20 January: read again once the figures are 15 minutes old
        $this->profile = ['esimStatus' => 'IN_USE', 'smdpStatus' => 'ENABLED', 'orderUsage' => 419430400, 'totalVolume' => 1073741824, 'expiredTime' => '2027-01-20T10:00:00+0000'];
        $this->get(route('account.esims'))->assertSee('data-esim-stage="not_installed"', false);
        $this->travel(16)->minutes();
        $this->get(route('account.esims'))->assertOk()->assertSee('data-esim-stage="in_use"', false)->assertSee('624 MB left of 1 GB')->assertSee('Top up');
        $esim->refresh();
        $this->assertSame(['IN_USE', 'ENABLED', 419430400, '2027-01-20'], [$esim->esim_status, $esim->smdp_status, $esim->data_used, $esim->plan_expires_at->toDateString()]);
        $this->assertFalse($esim->looksUnused());
        $this->get(route('orders.show', $esim->order))->assertOk()->assertSee('624 MB left of 1 GB')->assertDontSee('Cancel this eSIM');

        // Someone else sees nothing of it
        $this->actingAs(User::factory()->create())->get(route('account.esims'))->assertOk()->assertDontSee('India');
        $this->get(route('esim.topup', $esim->order))->assertNotFound();
        auth()->logout();
        $this->get(route('account.esims'))->assertRedirect(route('login'));
    }

    public function test_the_customer_is_reminded_once_when_data_or_days_run_low(): void
    {
        $customer = User::factory()->create(['email' => 'ali@example.mv']);
        $esim = $this->issued($customer);
        $care = app(EsimCare::class);

        // Plenty left: no reminder
        $this->profile = ['esimStatus' => 'IN_USE', 'smdpStatus' => 'ENABLED', 'orderUsage' => 100000000, 'totalVolume' => 1073741824, 'expiredTime' => now()->addDays(5)->toIso8601String()];
        $care->refresh($esim, 0);
        Notification::assertNotSentTo($customer, EsimRunningLow::class);

        // 50 MB left: told once, however often it is checked
        $this->profile['orderUsage'] = 1073741824 - 52428800;
        $care->refresh($esim, 0);
        $care->refresh($esim, 0);
        Notification::assertSentToTimes($customer, EsimRunningLow::class, 1);
        Notification::assertSentTo($customer, EsimRunningLow::class, fn (EsimRunningLow $n) => $n->what === 'data' && str_contains($n->toMail($customer)->actionUrl, '/esim/topup/'));

        // A day left: one more, about the days
        $this->profile['expiredTime'] = now()->addHours(20)->toIso8601String();
        $care->refresh($esim, 0);
        $care->refresh($esim, 0);
        Notification::assertSentToTimes($customer, EsimRunningLow::class, 2);
        Notification::assertSentTo($customer, EsimRunningLow::class, fn (EsimRunningLow $n) => $n->what === 'days');
    }

    public function test_esim_access_notifications_are_only_a_hint_and_need_the_key_in_the_address(): void
    {
        $customer = User::factory()->create(['email' => 'ali@example.mv']);
        $esim = $this->issued($customer);
        $notice = ['notifyType' => 'DATA_USAGE', 'notifyId' => 'n1', 'content' => ['esimTranNo' => '26120100009', 'totalVolume' => 1, 'orderUsage' => 1, 'remain' => 0]];

        // Not switched on, or the wrong key: nobody home
        $this->postJson('/api/esim/webhook/'.str_repeat('a', 56), $notice)->assertNotFound();
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->withSession(['2fa_passed' => true])->post(route('admin.esim.notifications'))->assertSessionHas('success');
        $key = (string) Setting::get('esim_webhook_key');
        $this->assertSame(56, strlen($key));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/webhook/save') && $r['webhook'] === route('esim.webhook', $key));
        $this->postJson('/api/esim/webhook/'.str_repeat('a', 56), $notice)->assertNotFound();

        // The notice claims the data is gone; eSIM Access itself says 50 MB are left: that is what is kept and said
        $this->profile = ['esimStatus' => 'IN_USE', 'smdpStatus' => 'ENABLED', 'orderUsage' => 1073741824 - 52428800, 'totalVolume' => 1073741824, 'expiredTime' => now()->addDays(5)->toIso8601String()];
        $this->postJson(route('esim.webhook', $key), $notice)->assertOk();
        $this->assertSame(52428800, $esim->fresh()->remainingBytes());
        Notification::assertSentToTimes($customer, EsimRunningLow::class, 1);
        // The same notice again does nothing
        $before = Http::recorded(fn ($r) => str_contains($r->url(), '/esim/query'))->count();
        $this->postJson(route('esim.webhook', $key), $notice)->assertOk();
        $this->assertSame($before, Http::recorded(fn ($r) => str_contains($r->url(), '/esim/query'))->count());
        // A notice about an eSIM that is not ours is ignored
        $this->postJson(route('esim.webhook', $key), ['notifyType' => 'ESIM_STATUS', 'notifyId' => 'n2', 'content' => ['esimTranNo' => '999']])->assertOk();
    }

    public function test_an_esim_never_installed_is_cancelled_and_refunded_but_an_installed_one_is_not(): void
    {
        $esim = $this->issued(); // a guest
        $order = $esim->order;
        $link = ['order' => $order->id, 'token' => $order->guest_token];
        $this->get($order->guestUrl())->assertOk()->assertSee('Cancel this eSIM');

        // The box must be ticked; a wrong token gets nowhere
        $this->post(route('esim.cancel', $link))->assertSessionHasErrors('confirm');
        $this->post(route('esim.cancel', ['order' => $order->id, 'token' => 'wrong']), ['confirm' => '1'])->assertNotFound();
        $this->assertSame('ready', $esim->fresh()->status);

        $this->post(route('esim.cancel', $link), ['confirm' => '1'])->assertRedirect();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/esim/cancel') && $r['esimTranNo'] === '26120100009');
        $esim->refresh();
        $order->refresh();
        $this->assertSame(['cancelled', null], [$esim->status, $esim->activation_code]);
        $this->assertSame(['cancelled', 'due', 40.0, 'cancelled'], [$order->status, $order->refund_status, (float) $order->refund_amount, SellerOrder::where('order_id', $order->id)->sole()->status]);
        $this->get($order->guestUrl())->assertOk()->assertDontSee('data-esim-qr', false)->assertSee('This eSIM was cancelled.');
        // Twice is once
        $this->post(route('esim.cancel', $link), ['confirm' => '1'])->assertRedirect();
        $this->assertSame(1, Http::recorded(fn ($r) => str_contains($r->url(), '/esim/cancel'))->count());
    }

    public function test_an_installed_esim_cannot_be_cancelled(): void
    {
        $esim = $this->issued();
        // It was put on a phone since the page was loaded: eSIM Access is asked first, and says so
        $this->profile = ['esimStatus' => 'GOT_RESOURCE', 'smdpStatus' => 'ENABLED', 'orderUsage' => 0, 'totalVolume' => 1073741824, 'expiredTime' => '2027-05-29T18:34:17+0000'];
        $this->post(route('esim.cancel', ['order' => $esim->order_id, 'token' => $esim->order->guest_token]), ['confirm' => '1'])->assertRedirect();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/esim/cancel'));
        $this->assertSame(['ready', 'pending'], [$esim->fresh()->status, $esim->order->fresh()->refund_status ?? 'pending']);
        $this->assertSame('delivered', $esim->order->fresh()->status);
    }

    public function test_a_top_up_is_bought_and_added_to_the_same_esim(): void
    {
        $customer = User::factory()->create(['email' => 'ali@example.mv']);
        $esim = $this->issued($customer);
        $this->profile = ['esimStatus' => 'IN_USE', 'smdpStatus' => 'ENABLED', 'orderUsage' => 1000000000, 'totalVolume' => 1073741824, 'expiredTime' => now()->addDays(2)->toIso8601String()];
        app(EsimCare::class)->refresh($esim, 0);
        $esim->forceFill(['low_data_notified_at' => now()])->save();

        // USD 2.00 → MVR 40, USD 3.50 → MVR 70 (rate 16, margin 25%)
        $this->get(route('esim.topup', $esim->order))->assertOk()->assertSee('Choose a top-up')->assertSee('MVR 40.00')->assertSee('MVR 70.00');
        // A plan that is not one of this eSIM's top-ups cannot be slipped in, whatever the form says
        $this->post(route('esim.topup.buy', $esim->order), ['plan' => 'TOPUP_EVERYTHING_FREE', 'agree' => '1'])->assertSessionHasErrors('plan');
        $this->post(route('esim.topup.buy', $esim->order), ['plan' => 'TOPUP_IN2'])->assertSessionHasErrors('agree');
        $this->assertSame(0, EsimOrder::where('kind', 'topup')->count());

        Setting::set(['bml_test_txn' => 'txn_topup']);
        \App\Models\PaymentTransaction::query()->update(['transaction_id' => 'txn_first']); // the test gateway hands out one id
        $this->post(route('esim.topup.buy', $esim->order), ['plan' => 'TOPUP_IN2', 'agree' => '1'])->assertRedirect('https://pay.bml.test/txn_test');
        $topUp = EsimOrder::where('kind', 'topup')->sole();
        $this->assertSame([$esim->id, 'TOPUP_IN2', '70.00', 35000, '56.00', 'awaiting_payment', $customer->id], [$topUp->parent_id, $topUp->package_code, (string) $topUp->price, $topUp->cost_units, (string) $topUp->cost, $topUp->status, $topUp->order->user_id]);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/esim/topup'));

        app(PaymentService::class)->confirm($topUp->order);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/esim/topup') && $r['esimTranNo'] === '26120100009' && $r['packageCode'] === 'TOPUP_IN2' && $r['transactionId'] === $topUp->transaction_id && $r['amount'] === '35000');
        $topUp->refresh();
        $esim->refresh();
        $this->assertSame(['ready', 'delivered'], [$topUp->status, $topUp->order->fresh()->status]);
        // The eSIM now has 3 GB until 20 January, and may be reminded about again
        $this->assertSame([3221225472, '2027-01-20', null], [$esim->total_volume, $esim->plan_expires_at->toDateString(), $esim->low_data_notified_at]);
        Notification::assertSentTo($customer, EsimToppedUp::class);
        $this->get(route('orders.show', $topUp->order))->assertOk()->assertSee('data-esim-topup="ready"', false)->assertDontSee('data-esim-qr', false);
        // A top-up was added: the eSIM can no longer be cancelled as unused
        $this->assertFalse($esim->looksUnused());

        // An eSIM whose plan is over takes no top-up
        $esim->forceFill(['esim_status' => 'USED_EXPIRED'])->save();
        $this->get(route('esim.topup', $esim->order))->assertOk()->assertSee('cannot be topped up')->assertDontSee('Choose a top-up');
    }

    public function test_nothing_is_sold_that_the_balance_cannot_pay_for_and_a_low_balance_raises_an_alert(): void
    {
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $link = new \App\Models\TelegramLink;
        $link->forceFill(['user_id' => $admin->id, 'scope' => 'team', 'chat_id' => '14', 'chat_type' => 'private', 'active' => true])->save();
        config(['services.telegram.bot_token' => '123:abc']);
        $alerts = fn () => Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && str_contains((string) $r['text'], 'eSIM Access balance is low'))->count();

        // USD 1.50 in the balance, the plan costs USD 2.00: not sold, no order, the team is told
        $this->balance = 15000;
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1'])->assertSessionHasErrors('package');
        $this->assertSame(0, Order::count());
        $this->assertSame(1, $alerts());

        // Topped up to USD 9: it sells, and the team is not told again within 12 hours although it is under USD 10
        $this->balance = 90000;
        $this->travel(2)->minutes();
        $this->issued();
        $this->assertSame(1, $alerts());
        $this->travel(13)->hours();
        $this->artisan('esim:sync');
        $this->assertSame(2, $alerts());

        // The admin's list shows what was sold, the month's figures, and offers the refund of an unused one
        $esim = EsimOrder::sole();
        $this->actingAs($admin)->withSession(['2fa_passed' => true])->get(route('admin.esim'))->assertOk()
            ->assertSee('data-esim-sold="'.$esim->id.'"', false)->assertSee('India 1GB 7Days')->assertSee('Cancel and refund')->assertSee('MVR 8.00 profit');
        $this->post(route('admin.esim.orders.cancel', $esim))->assertSessionHas('success');
        $this->assertSame(['cancelled', 'due'], [$esim->fresh()->status, $esim->order->fresh()->refund_status]);
        // Not for support staff
        $support = User::factory()->create(['two_factor_enabled' => true]);
        $support->roles()->attach(Role::firstOrCreate(['name' => 'support'], ['display_name' => 'Support'])->id);
        $this->actingAs($support)->withSession(['2fa_passed' => true])->post(route('admin.esim.orders.cancel', $esim))->assertForbidden();
    }

    public function test_the_order_page_offers_to_install_on_the_phone_it_is_read_on_and_shows_days_left(): void
    {
        $customer = User::factory()->create(['email' => 'ali@example.mv']);
        $esim = $this->issued($customer);

        // Apple's and Google's own "add eSIM" addresses, carrying the activation code; the codes can be copied
        $links = $esim->installLinks();
        $this->assertStringStartsWith('https://esimsetup.apple.com/esim_qrcode_provisioning?carddata=LPA%3A1%24', $links['ios']);
        $this->assertStringStartsWith('https://esimsetup.android.com/esim_qrcode_provisioning?carddata=LPA%3A1%24', $links['android']);
        $this->get(route('orders.show', $esim->order_id))->assertOk()->assertSee('data-esim-qr', false)->assertSee($links['ios'], false)->assertSee($links['android'], false)
            ->assertSee('data-esim-copy', false)->assertSee('When you land')->assertSee("\u{1F1EE}\u{1F1F3}");

        $this->profile = ['esimStatus' => 'IN_USE', 'smdpStatus' => 'ENABLED', 'orderUsage' => 100000000, 'totalVolume' => 1073741824, 'expiredTime' => now()->addDays(5)->addHours(3)->toIso8601String()];
        $this->travel(16)->minutes();
        // 100 MB of 1 GB used: the bar shows the 91% that is left, matching the figure beside it
        $this->get(route('account.esims'))->assertOk()->assertSee('data-esim-left-bar style="width: 91%"', false);
        $this->get(route('account.esims'))->assertOk()->assertSee('5 days left')->assertSee("\u{1F1EE}\u{1F1F3}");
    }

    public function test_every_esim_has_a_private_link_that_opens_without_signing_in_and_is_texted_too(): void
    {
        config(['sms.driver' => 'log']);
        app(\App\Services\Sms\SmsManager::class)->using(null);
        $customer = User::factory()->create(['email' => 'ali@example.mv', 'phone' => '7775555', 'phone_verified_at' => now()]);
        $esim = $this->issued($customer); // bought signed in
        $order = $esim->order;
        $this->assertNotNull($order->guest_token);

        // The email's button and the text message carry the private link
        $link = $order->esimLink();
        $this->assertStringContainsString('/orders/guest/'.$order->id.'/'.$order->guest_token, $link);
        $this->assertSame($link, (new \App\Notifications\EsimReady($esim))->toMail($customer)->actionUrl);
        $text = \App\Models\SmsMessage::where('type', 'esim_ready')->sole();
        $this->assertStringContainsString($link, (string) $text->message);

        // Abroad, signed out, no SMS code: the link opens the eSIM, its top-up page and nothing else's
        auth()->logout();
        $this->get($link)->assertOk()->assertSee('data-esim-qr', false)->assertSee('data-esim-keep-link', false);
        $this->get(route('esim.topup', ['order' => $order->id, 'token' => $order->guest_token]))->assertOk();
        $this->get(route('esim.topup', ['order' => $order->id, 'token' => 'wrong']))->assertNotFound();
        $this->get(route('orders.show', $order))->assertRedirect(); // My Orders itself still needs the sign-in
    }

    /** A guest's eSIM, with the account made for them at payment, over and old enough to clear. */
    protected function oldProvisional(): array
    {
        $esim = $this->issued(); // not signed in: an account is made with hawwa@example.mv and 7771234
        $account = User::where('email', 'hawwa@example.mv')->sole();
        $esim->forceFill(['esim_status' => 'USED_EXPIRED', 'plan_expires_at' => now()->addDays(7)])->save();
        $this->travel(200)->days();

        return [$esim->fresh(), $account->fresh()];
    }

    public function test_an_old_account_made_at_an_esim_purchase_and_never_used_is_cleared_and_its_order_kept(): void
    {
        [$esim, $account] = $this->oldProvisional();
        $order = $esim->order;
        $link = $order->esimLink();

        $this->artisan('accounts:purge-provisional')->expectsOutputToContain('Cleared 1 account(s)')->assertSuccessful();

        $account->refresh();
        $this->assertNotNull($account->erased_at);
        $this->assertSame([null, null], [$account->phone, User::where('email', 'hawwa@example.mv')->first()]);
        // The order is a guest order again, with what was typed at checkout, and its private link still opens it
        $order->refresh();
        $this->assertSame([null, null, 'hawwa@example.mv', 'Hawwa Ali'], [$order->user_id, $esim->fresh()->user_id, $order->guest_email, $order->guest_name]);
        $this->get($link)->assertOk()->assertSee('India');
        // The audit row has a count and nothing personal
        $audit = \App\Models\AuditLog::where('action', 'accounts.provisional_purged')->sole();
        $this->assertSame(['count' => 1, 'days' => 180], $audit->changes);
        $this->assertStringNotContainsString('hawwa', json_encode($audit->toArray()));
    }

    public function test_accounts_that_are_still_needed_are_kept(): void
    {
        // A running eSIM
        [$esim, $account] = $this->oldProvisional();
        $esim->forceFill(['esim_status' => 'IN_USE', 'plan_expires_at' => now()->addDays(5)])->save();
        $this->artisan('accounts:purge-provisional')->expectsOutputToContain('an eSIM still running')->assertSuccessful();
        $this->assertNull($account->fresh()->erased_at);
        $esim->forceFill(['esim_status' => 'USED_EXPIRED', 'plan_expires_at' => now()->subDay()])->save();

        // An order that is not an eSIM
        $other = Order::factory()->create(['user_id' => $account->id]);
        $this->artisan('accounts:purge-provisional')->expectsOutputToContain('an order that is not an eSIM')->assertSuccessful();
        $this->assertNull($account->fresh()->erased_at);
        $other->delete();

        // Signed in once: an ordinary account from then on
        $account->forceFill(['provisional_at' => null])->save();
        $this->artisan('accounts:purge-provisional')->expectsOutputToContain('Cleared 0 account(s)')->assertSuccessful();
        $this->assertNull($account->fresh()->erased_at);

        // Not old enough
        $account->forceFill(['provisional_at' => now()->subDays(10)])->save();
        $this->artisan('accounts:purge-provisional')->expectsOutputToContain('Cleared 0 account(s)')->assertSuccessful();
        $this->assertNull($account->fresh()->erased_at);
        $this->assertSame($account->id, $esim->fresh()->user_id);
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        [$esim, $account] = $this->oldProvisional();

        $this->artisan('accounts:purge-provisional --dry-run')->expectsOutputToContain('Would clear #'.$account->id)->expectsOutputToContain('Would clear 1 account(s)')->assertSuccessful();

        $this->assertNull($account->fresh()->erased_at);
        $this->assertSame([$account->id, $account->id], [$esim->fresh()->user_id, $esim->order->fresh()->user_id]);
        $this->assertSame(0, \App\Models\AuditLog::where('action', 'accounts.provisional_purged')->count());
    }

    public function test_texts_to_a_number_someone_else_has_proven_since_are_left_alone(): void
    {
        config(['sms.driver' => 'log']);
        app(\App\Services\Sms\SmsManager::class)->using(null);
        [$esim, $account] = $this->oldProvisional();
        // The number turns out to be someone else's, proven by them (the eSIM stayed with the shell meanwhile)
        $account->forceFill(['phone' => '+9607771234'])->save();
        $esim->order->forceFill(['shipping_phone' => null])->save();
        User::factory()->create(['phone' => '+9607771234', 'phone_verified_at' => now()]);
        \App\Models\SmsMessage::create(['type' => 'login_code', 'to' => '+9607771234', 'message' => 'their code', 'status' => 'sent']);

        $this->artisan('accounts:purge-provisional')->expectsOutputToContain('Cleared 1 account(s)')->assertSuccessful();

        $this->assertNotNull($account->fresh()->erased_at);
        $this->assertSame(1, \App\Models\SmsMessage::where('to', '+9607771234')->where('message', 'their code')->count());
    }

    public function test_my_esims_and_the_order_page_count_days_in_dhivehi(): void
    {
        $customer = User::factory()->create(['email' => 'ali@example.mv', 'preferred_language' => 'dv']);
        $esim = $this->issued($customer);
        $this->profile = ['esimStatus' => 'IN_USE', 'smdpStatus' => 'ENABLED', 'orderUsage' => 100000000, 'totalVolume' => 1073741824, 'expiredTime' => now()->addDays(5)->addHours(3)->toIso8601String()];
        $this->travel(16)->minutes();

        $dv = $this->withSession(['locale' => 'dv']);
        $dv->get(route('account.esims'))->assertOk()->assertSee('7 ދުވަސް')->assertSee('5 ދުވަސް ބާކީ')->assertDontSee('7 days');
        $dv->get(route('orders.show', $esim->order_id))->assertOk()->assertSee('7 ދުވަސް')->assertDontSee('7 days');
    }
}
