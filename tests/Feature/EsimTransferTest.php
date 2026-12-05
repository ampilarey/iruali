<?php

namespace Tests\Feature;

use App\Models\EsimOrder;
use App\Models\Order;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\EsimAwaitingTransfer;
use App\Notifications\EsimReady;
use App\Notifications\ShopOrderPaid;
use App\Services\Esim\EsimOrderService;
use App\Services\ManualPaymentService;
use App\Support\HomeLayout;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Travel eSIMs while the card gateway is off: bought by bank transfer, and issued only once an admin
 * confirms the transfer. Also the home page's eSIM section. eSIM Access is never called (Http::fake).
 */
class EsimTransferTest extends EsimPurchaseTest
{
    protected function transferOnly(): void
    {
        Setting::set([
            'payment_card_enabled' => 0, 'payment_transfer_enabled' => 1,
            'transfer_bank_name' => 'Bank of Maldives', 'transfer_account_name' => 'Iruali Pvt Ltd', 'transfer_account_number' => '7730000123456',
        ]);
    }

    protected function orderedCalls(): int
    {
        return collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/esim/order'))->count();
    }

    public function test_with_the_card_gateway_on_an_esim_is_still_paid_by_card(): void
    {
        Setting::set(['payment_transfer_enabled' => 1, 'transfer_account_number' => '7730000123456']);
        $this->assertSame('bml', EsimOrderService::payWith());
        $this->get(route('esim.show', 'in'))->assertOk()->assertSee('data-esim-pay="card"', false)->assertDontSee('data-esim-pay="transfer"', false);
        $this->assertSame('bml', $this->paidEsim()->order->payment_method);
    }

    public function test_with_no_way_to_pay_an_esim_cannot_be_bought(): void
    {
        Setting::set(['payment_card_enabled' => 0]);
        $this->assertNull(EsimOrderService::payWith());
        $this->get(route('esim.show', 'in'))->assertOk()->assertDontSee('data-esim-pay', false)->assertSee('Payment is not available right now');
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1']);
        $this->assertSame(0, EsimOrder::count());
    }

    public function test_an_esim_bought_by_bank_transfer_is_issued_only_when_an_admin_confirms_the_transfer(): void
    {
        Storage::fake('local');
        $this->transferOnly();
        $this->assertSame('transfer', EsimOrderService::payWith());
        $this->get(route('esim'))->assertOk()->assertSee('By bank transfer: upload the slip on your order page.');
        $this->get(route('esim.show', 'in'))->assertOk()->assertSee('data-esim-pay="transfer"', false)->assertSee('data-esim-transfer-note', false)->assertDontSee('Pay by card');

        $response = $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1']);
        $esim = EsimOrder::sole();
        $order = $esim->order;
        $response->assertRedirect($order->customerUrl());
        $this->assertSame('transfer', $order->payment_method);
        $this->assertSame(EsimOrder::AWAITING_PAYMENT, $esim->status);
        $this->assertNotNull($order->fresh()->placed_notified_at);
        $this->assertSame(0, $this->orderedCalls(), 'nothing is bought from eSIM Access before the money is confirmed');
        Notification::assertSentOnDemand(EsimAwaitingTransfer::class, fn ($n, $channels, $to) => $to->routes['mail'] === 'hawwa@example.mv');
        Notification::assertNotSentTo($this->shop, \App\Notifications\NewSellerOrder::class);
        $mail = (new EsimAwaitingTransfer($order))->toMail(new \Illuminate\Notifications\AnonymousNotifiable)->render();
        $this->assertStringContainsString('7730000123456', (string) $mail);
        $this->assertStringContainsString($order->order_number, (string) $mail);

        // The order page: the account, the amount, the slip form, and no QR code yet
        $this->get($order->customerUrl())->assertOk()->assertSee('data-transfer-box', false)->assertSee('7730000123456')->assertSee('MVR 40.00')
            ->assertSee('Your eSIM is sent by email, and shown on this page, as soon as the payment is confirmed.')->assertDontSee('data-esim=', false)
            // one press copies the account number, the amount (as typed into a bank app) and the reference
            ->assertSee('data-copy-value="7730000123456"', false)->assertSee('data-copy-value="40.00"', false)->assertSee('data-copy-value="'.$order->order_number.'"', false);
        Setting::set(['transfer_pay_within_hours' => 1]);
        $this->get($order->customerUrl())->assertSee('within 1 hour,')->assertDontSee('1 hours');
        Setting::set(['transfer_pay_within_hours' => 24]);
        $this->post(URL::signedRoute('guest.orders.payment-slip', ['order' => $order->id, 'token' => $order->guest_token]), ['slip' => UploadedFile::fake()->image('slip.jpg', 600, 800)])->assertRedirect();
        $this->assertNotNull($order->fresh()->payment_slip_uploaded_at);
        $this->assertSame(EsimOrder::AWAITING_PAYMENT, $esim->fresh()->status, 'a slip alone does not issue the eSIM');
        $this->assertSame(0, $this->orderedCalls());

        // An admin confirms the transfer: the eSIM is bought and sent, as after a card payment
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->withSession(['2fa_passed' => true])->post(route('admin.orders.confirm-payment', $order), ['reference' => 'BML-REF-1'])->assertRedirect();
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame(EsimOrder::READY, $esim->fresh()->status);
        $this->assertSame(1, $this->orderedCalls());
        Notification::assertSentTo(User::where('email', 'hawwa@example.mv')->sole(), EsimReady::class);
        Notification::assertNotSentTo($this->shop, ShopOrderPaid::class); // nobody packs an eSIM
        auth()->logout();
        $this->get($order->fresh()->esimLink())->assertOk()->assertSee('data-esim="ready"', false)->assertDontSee('data-transfer-box', false);
    }

    public function test_the_order_page_shows_the_qr_only_when_one_is_saved(): void
    {
        $this->transferOnly();
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1']);
        $order = EsimOrder::sole()->order;
        $this->get($order->customerUrl())->assertOk()->assertSee('data-transfer-box', false)->assertDontSee('data-paymv-qr', false);

        Setting::set(['transfer_qr_payload' => PayMvQrTest::TEXT]);
        $this->get($order->customerUrl())->assertOk()->assertSee('data-paymv-qr', false)
            ->assertSee('src="'.\App\Support\PayMvQr::image(PayMvQrTest::WITH_40).'"', false) // MVR 40.00, this order's amount
            ->assertSee('data-paymv-save', false)->assertSee('MVR 40.00');
    }

    public function test_buy_again_on_an_esim_order_opens_that_destinations_plans_not_the_cart(): void
    {
        $buyer = User::factory()->create(['email' => 'buyer@example.mv']);
        $esim = $this->paidEsim($buyer);
        $this->actingAs($buyer)->post(route('orders.buyAgain', $esim->order))->assertRedirect(route('esim.show', 'in'));
        $this->assertSame(0, \App\Models\CartItem::count());

        // The destination is no longer sold: the eSIM page; eSIMs switched off: a message, and still no cart
        \App\Models\EsimPackage::query()->update(['enabled' => false]);
        $this->post(route('orders.buyAgain', $esim->order))->assertRedirect(route('esim'));
        Setting::set(['esim_enabled' => 0]);
        $this->from(route('orders.show', $esim->order))->post(route('orders.buyAgain', $esim->order))->assertRedirect(route('orders.show', $esim->order));
        $this->assertSame(0, \App\Models\CartItem::count());
    }

    protected function fullAdmin(): User
    {
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);

        return $admin;
    }

    public function test_an_admin_deletes_ticked_test_orders_for_good_and_nothing_else(): void
    {
        Storage::fake('local');
        $paid = $this->paidEsim(); // paid by card, eSIM issued
        $this->transferOnly();
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Second Buyer', 'email' => 'second@example.mv', 'phone' => '7771235', 'confirm_contact' => '1', 'agree' => '1']);
        $waiting = EsimOrder::latest('id')->first()->order;
        $this->post(URL::signedRoute('guest.orders.payment-slip', ['order' => $waiting->id, 'token' => $waiting->guest_token]), ['slip' => UploadedFile::fake()->image('slip.jpg', 600, 800)]);
        $slip = $waiting->fresh()->payment_slip_path;
        Storage::disk('local')->assertExists($slip);
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Real Customer', 'email' => 'real@example.mv', 'phone' => '7771236', 'confirm_contact' => '1', 'agree' => '1']);
        $real = EsimOrder::latest('id')->first()->order;

        $this->actingAs($this->fullAdmin())->withSession(['2fa_passed' => true]);
        $this->get(route('admin.sample-data'))->assertOk()->assertSee('data-test-orders-link', false);
        $this->get(route('admin.test-orders'))->assertOk()->assertSee($paid->order->order_number)->assertSee($waiting->order_number)->assertSee($real->order_number)
            ->assertSee('eSIM issued')->assertSee('Paid');

        // Not without the word, and a paid order not without the extra tick: nothing is deleted
        $this->post(route('admin.test-orders.remove'), ['orders' => [$waiting->id], 'confirm' => 'delete it'])->assertSessionHasErrors('confirm');
        $this->post(route('admin.test-orders.remove'), ['orders' => [$paid->order_id, $waiting->id], 'confirm' => 'DELETE'])->assertSessionHasErrors('include_paid');
        $this->post(route('admin.test-orders.remove'), ['confirm' => 'DELETE'])->assertSessionHasErrors('orders');
        $this->assertSame(3, Order::count());

        $this->post(route('admin.test-orders.remove'), ['orders' => [$paid->order_id, $waiting->id], 'confirm' => 'DELETE', 'include_paid' => '1'])
            ->assertRedirect(route('admin.test-orders'))->assertSessionHas('success', '2 orders deleted.');

        $this->assertSame([$real->id], Order::withTrashed()->pluck('id')->all());
        foreach (['order_items', 'seller_orders', 'esim_orders', 'payment_transactions'] as $table) {
            $this->assertSame(0, \Illuminate\Support\Facades\DB::table($table)->whereIn('order_id', [$paid->order_id, $waiting->id])->count(), $table);
        }
        $this->assertSame(1, \Illuminate\Support\Facades\DB::table('order_items')->where('order_id', $real->id)->count(), 'the order not ticked is untouched');
        $this->assertSame(EsimOrder::AWAITING_PAYMENT, EsimOrder::where('order_id', $real->id)->value('status'));
        Storage::disk('local')->assertMissing($slip);
        $this->assertSame(2, \App\Models\AuditLog::where('action', 'order.test_removed')->count());
        $this->assertSame($waiting->order_number, \App\Models\AuditLog::where('action', 'order.test_removed')->latest('id')->first()->changes['order_number']);
        // The pages that listed them still open
        $this->get(route('admin.dashboard'))->assertOk();
        $this->get(route('admin.orders'))->assertOk()->assertDontSee($waiting->order_number);
    }

    public function test_an_order_in_a_shop_payout_is_never_deleted_and_only_full_admins_reach_the_page(): void
    {
        $esim = $this->paidEsim();
        $payout = \Illuminate\Support\Facades\DB::table('seller_payouts')->insertGetId(['seller_id' => $this->shop->id, 'amount' => 30, 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
        \Illuminate\Support\Facades\DB::table('seller_orders')->where('order_id', $esim->order_id)->update(['payout_id' => $payout]);

        $this->actingAs($this->fullAdmin())->withSession(['2fa_passed' => true]);
        $this->get(route('admin.test-orders'))->assertOk()->assertSee('data-blocked', false)->assertSee('In a shop payout: cannot be deleted');
        $this->post(route('admin.test-orders.remove'), ['orders' => [$esim->order_id], 'confirm' => 'DELETE', 'include_paid' => '1'])
            ->assertSessionHas('success', '0 orders deleted. Not deleted (in a shop payout): '.$esim->order->order_number.'.');
        $this->assertSame(1, Order::count());

        $support = User::factory()->create(['two_factor_enabled' => true]);
        $support->roles()->attach(Role::firstOrCreate(['name' => 'support'], ['display_name' => 'Support'])->id);
        $this->actingAs($support)->withSession(['2fa_passed' => true]);
        $this->get(route('admin.test-orders'))->assertForbidden();
        $this->post(route('admin.test-orders.remove'), ['orders' => [$esim->order_id], 'confirm' => 'DELETE', 'include_paid' => '1'])->assertForbidden();
        $this->assertSame(1, Order::count());
    }

    public function test_an_esim_order_with_no_slip_is_cancelled_and_never_issued(): void
    {
        $this->transferOnly();
        $this->post(route('esim.buy', 'in'), ['package' => $this->plan->id, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1']);
        $esim = EsimOrder::sole();
        Order::whereKey($esim->order_id)->update(['created_at' => now()->subHours(ManualPaymentService::payWithinHours() + 1)]);

        $this->assertSame(1, app(ManualPaymentService::class)->cancelUnpaidTransfers());
        $this->assertSame('cancelled', $esim->order->fresh()->status);
        $this->assertSame(EsimOrder::CANCELLED, $esim->fresh()->status);
        $this->assertSame(0, $this->orderedCalls());
    }

    public function test_the_home_page_shows_travel_esims_only_while_they_are_on_sale_even_in_a_layout_saved_before(): void
    {
        // A layout published before the section existed gets it after the sections that come before it
        Setting::set(['home_layout_published' => json_encode([
            ['id' => 'hero', 'type' => 'hero', 'visible' => true],
            ['id' => 'featured', 'type' => 'featured', 'visible' => true],
        ])]);
        $this->assertSame(['hero', 'esim', 'featured'], array_column(HomeLayout::published(), 'type'));

        $this->get(route('home'))->assertOk()->assertSee('data-home-esim', false)->assertSee('India')->assertSee(route('esim.show', 'in'), false)->assertSee('See eSIM plans');
        app()->setLocale('en');
        Setting::set(['esim_enabled' => 0]);
        $this->get(route('home'))->assertOk()->assertDontSee('data-home-esim', false);

        // Hidden by staff: it stays hidden
        Setting::set(['esim_enabled' => 1, 'home_layout_published' => json_encode([
            ['id' => 'hero', 'type' => 'hero', 'visible' => true],
            ['id' => 'esim', 'type' => 'esim', 'visible' => false],
        ])]);
        $this->get(route('home'))->assertOk()->assertDontSee('data-home-esim', false);
    }
}
