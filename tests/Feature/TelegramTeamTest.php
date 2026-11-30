<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\SellerOrder;
use App\Models\SellerPayout;
use App\Models\ShopStaff;
use App\Models\TelegramLink;
use App\Models\User;
use App\Notifications\LowStockDigest;
use App\Notifications\PayoutPaid;
use App\Support\TeamAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Telegram step 1b (docs/TELEGRAM_PLAN.md): the manager role, each staff member's own team alerts
 * by role, the rest of the shop events (money to the owner only) and the shop oversight alerts.
 */
class TelegramTeamTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(fn ($request) => str_contains($request->url(), '/getMe')
            ? Http::response(['ok' => true, 'result' => ['username' => 'iruali_bot']])
            : Http::response(['ok' => true, 'result' => []]));
    }

    protected function staff(string $role): User
    {
        $user = User::factory()->create(['two_factor_enabled' => true]);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)])->id);

        return $user;
    }

    protected function link(User $user, string $scope, string $chat, ?User $shop = null): TelegramLink
    {
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'shop_id' => $shop?->id, 'scope' => $scope, 'chat_id' => $chat, 'chat_type' => $scope === 'shop_group' ? 'group' : 'private', 'active' => true])->save();

        return $link;
    }

    protected function sentTo(string $chatId, string $needle): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chatId && str_contains((string) $r['text'], $needle))->isNotEmpty();
    }

    protected function shop(string $name = 'Island Crafts'): User
    {
        $user = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => $name]);
        $user->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);

        return $user;
    }

    public function test_a_manager_oversees_the_business_but_not_the_settings(): void
    {
        $manager = $this->staff('manager');
        $this->assertTrue($manager->isStaff());
        $this->actingAs($manager)->withSession(['2fa_passed' => true]);

        foreach (['admin.dashboard', 'admin.orders', 'admin.returns', 'admin.disputes', 'admin.payouts', 'admin.product-changes', 'admin.sellers', 'admin.telegram', 'admin.my-alerts', 'admin.audit'] as $route) {
            $this->get(route($route))->assertOk();
        }
        foreach (['admin.settings', 'admin.alerts', 'admin.sms.campaigns', 'admin.legal', 'admin.sample-data'] as $route) {
            $this->get(route($route))->assertForbidden();
        }
        // The bot's token and staff roles stay with admins
        $this->put(route('admin.telegram.bot'), ['bot_token' => '123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw_'])->assertForbidden();
        $this->post(route('admin.users.role', User::factory()->create()), ['role' => 'support'])->assertForbidden();

        // An admin gives the role in Admin → Users
        $someone = User::factory()->create();
        $this->actingAs($this->staff('admin'))->withSession(['2fa_passed' => true])->post(route('admin.users.role', $someone), ['role' => 'manager'])->assertSessionHas('success');
        $this->assertTrue($someone->fresh()->hasRole('manager'));
    }

    public function test_each_staff_member_gets_the_team_alerts_of_their_role_on_their_own_telegram(): void
    {
        $support = $this->staff('support');
        $finance = $this->staff('finance');
        $manager = $this->staff('manager');
        $admin = $this->staff('admin');
        foreach ([[$support, '11'], [$finance, '12'], [$manager, '13'], [$admin, '14']] as [$user, $chat]) {
            $this->link($user, TelegramLink::TEAM, $chat);
        }
        // A customer's chat never gets team alerts
        $this->link(User::factory()->create(), TelegramLink::CUSTOMER, '99');

        TeamAlerts::send('refund_due', 'iruali: refund due MVR 100.00 on ORD-9.', 'https://iruali.test/admin/orders/9');
        $this->assertFalse($this->sentTo('11', 'refund due'), 'support does not get money alerts');
        foreach (['12', '13', '14'] as $chat) {
            $this->assertTrue($this->sentTo($chat, "refund due MVR 100.00 on ORD-9.\nhttps://iruali.test/admin/orders/9"), $chat);
        }
        $this->assertFalse($this->sentTo('99', 'refund due'));

        TeamAlerts::send('complaint', 'iruali: new complaint.');
        $this->assertTrue($this->sentTo('11', 'new complaint'));
        $this->assertFalse($this->sentTo('12', 'new complaint'));

        // Site alerts are for admins only
        TeamAlerts::send('backup_failed', 'iruali: backup failed.');
        $this->assertTrue($this->sentTo('14', 'backup failed'));
        $this->assertFalse($this->sentTo('13', 'backup failed'));

        // Someone who is no longer staff gets nothing more
        $finance->roles()->detach();
        Http::fake();
        TeamAlerts::send('refund_due', 'iruali: refund due again.');
        $this->assertFalse($this->sentTo('12', 'refund due again'));

        // The summary is never a text message
        $admin->forceFill(['phone' => '7770001', 'team_alerts' => ['daily_summary']])->save();
        $this->assertTrue(TeamAlerts::smsRecipients('daily_summary')->isEmpty());
    }

    public function test_a_staff_member_connects_and_chooses_alerts_on_my_alerts(): void
    {
        $support = $this->staff('support');
        $this->actingAs($support)->withSession(['2fa_passed' => true]);
        $this->get(route('admin.my-alerts'))->assertOk()->assertSee('Connect my Telegram')->assertSee('complaint or low rating');
        $this->post(route('admin.my-alerts.connect'))->assertRedirect(route('admin.my-alerts'));
        $this->get(route('admin.my-alerts'))->assertSee('https://t.me/iruali_bot?start=', false);

        $link = $this->link($support, TelegramLink::TEAM, '11');
        $this->get(route('admin.my-alerts'))->assertSee('Disconnect')->assertSee('Dispute opened')->assertDontSee('Refund due');
        // Only what the role may get can be switched on
        $this->put(route('admin.my-alerts.update'), ['events' => ['complaint', 'refund_due']])->assertSessionHasErrors('events.1');
        $this->put(route('admin.my-alerts.update'), ['events' => ['complaint']])->assertRedirect();
        $this->assertSame(['complaint'], $link->fresh()->events);
        TeamAlerts::send('dispute_opened', 'iruali: dispute.');
        $this->assertFalse($this->sentTo('11', 'dispute'), 'switched off');
        $this->post(route('admin.my-alerts.test'))->assertSessionHas('success');
        $this->delete(route('admin.my-alerts.destroy'))->assertRedirect();
        $this->assertFalse($link->fresh()->active);
    }

    public function test_money_messages_go_to_the_shops_owner_only_and_low_stock_to_packers_too(): void
    {
        $shop = $this->shop();
        $packer = User::factory()->create();
        (new ShopStaff)->forceFill(['shop_id' => $shop->id, 'user_id' => $packer->id, 'role' => 'packer', 'invited_by' => $shop->id])->save();
        $this->link($shop, TelegramLink::SHOP_OWNER, '501', $shop);
        $this->link($shop, TelegramLink::SHOP_GROUP, '-800', $shop);
        $this->link($packer, TelegramLink::SHOP_STAFF, '601', $shop);

        $payout = SellerPayout::create(['seller_id' => $shop->id, 'amount' => 3200, 'status' => 'paid', 'paid_at' => now()]);
        $shop->notifyNow(new PayoutPaid($payout));
        $this->assertTrue($this->sentTo('501', 'Payout of MVR 3,200.00 sent'));
        $this->assertFalse($this->sentTo('-800', 'Payout'));
        $this->assertFalse($this->sentTo('601', 'Payout'));

        $shop->notifyNow(new LowStockDigest([['name' => 'Blue Mug', 'sku' => 'BM', 'stock' => 2, 'threshold' => 5, 'url' => 'x']]));
        foreach (['501', '-800', '601'] as $chat) {
            $this->assertTrue($this->sentTo($chat, 'Blue Mug: 2 left'), $chat);
        }
    }

    public function test_oversight_tells_management_about_shops_that_cancel_often_products_out_of_stock_and_the_day(): void
    {
        $manager = $this->staff('manager');
        $this->link($manager, TelegramLink::TEAM, '13');
        $shop = $this->shop('Reef Goods');
        $product = Product::factory()->create(['seller_id' => $shop->id, 'name' => 'Blue Mug', 'price' => 50, 'stock_quantity' => 0, 'is_active' => true]);

        for ($i = 0; $i < 3; $i++) {
            $order = Order::factory()->create(['payment_status' => 'paid', 'paid_at' => now(), 'status' => 'processing', 'total_amount' => 100, 'placed_notified_at' => now()]);
            OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'quantity' => 2, 'price' => 50]);
        }
        $this->assertStringContainsString('Paid orders: 3, MVR 300.00', app(\App\Console\Commands\Oversight::class)->summary());
        $this->assertStringContainsString('Reef Goods: 3 orders', app(\App\Console\Commands\Oversight::class)->summary());

        // The product sold 6 units in 30 days and has none left
        $this->artisan('iruali:oversight')->assertSuccessful();
        $this->assertTrue($this->sentTo('13', 'Blue Mug (Reef Goods): 6 sold in 30 days'));
        $this->assertFalse($this->sentTo('13', 'paid orders cancelled'));

        // Three of the shop's paid orders are cancelled
        SellerOrder::where('seller_id', $shop->id)->get()->each(fn (SellerOrder $part) => $part->forceFill(['status' => 'cancelled'])->save());
        Http::fake();
        $this->artisan('iruali:oversight')->assertSuccessful();
        $this->assertTrue($this->sentTo('13', 'Reef Goods had 3 paid orders cancelled in the last 7 days'));
        // Each is said once a week, not every morning
        Http::fake();
        $this->artisan('iruali:oversight')->assertSuccessful();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/sendMessage'));

        $this->artisan('iruali:oversight --summary')->assertSuccessful();
        $this->assertTrue($this->sentTo('13', 'iruali today'));
    }
}
