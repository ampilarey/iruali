<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductChangeRequest;
use App\Models\Role;
use App\Models\Setting;
use App\Models\TelegramLink;
use App\Models\User;
use App\Notifications\ProductChangeReviewed;
use App\Services\ProductReviewService;
use App\Services\Telegram\TeamActions;
use App\Services\Telegram\TelegramInbox;
use App\Support\TeamAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * The team's buttons under Telegram alerts (TeamActions): approve a new product, approve a shop's edit or
 * pick why not, approve or decline a shop's application, mark a bank transfer paid. Only staff who
 * connected their own Telegram and may do the same on the website; "Yes?" before declining or money.
 */
class TelegramTeamButtonsTest extends TestCase
{
    use RefreshDatabase;

    protected int $update = 1;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(fn ($request) => str_contains($request->url(), '/sendMessage')
            ? Http::response(['ok' => true, 'result' => ['message_id' => 77]])
            : Http::response(['ok' => true, 'result' => []]));
    }

    protected function staff(string $role, string $chat): User
    {
        $user = User::factory()->create(['two_factor_enabled' => true, 'name' => ucfirst($role).' Person']);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)])->id);
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'scope' => TelegramLink::TEAM, 'chat_id' => $chat, 'chat_type' => 'private', 'active' => true])->save();

        return $user;
    }

    protected function shop(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Reef Goods', 'onboarding_completed_at' => now()]);
    }

    protected function press(string $data, string $from, string $chat = '-555'): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'callback_query' => ['id' => 'cb'.$this->update, 'from' => ['id' => (int) $from], 'data' => $data, 'message' => ['message_id' => 77, 'chat' => ['id' => (int) $chat]]]]);
    }

    protected function answered(string $needle): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/answerCallbackQuery') && str_contains((string) $r['text'], $needle))->isNotEmpty();
    }

    protected function keyboardHas(string $data): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/editMessageReplyMarkup')
            && collect($r['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->contains(fn ($b) => ($b['callback_data'] ?? null) === $data))->isNotEmpty();
    }

    protected function sent(string $needle): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && str_contains((string) $r['text'], $needle))->isNotEmpty();
    }

    public function test_a_new_product_is_approved_from_the_alert_by_staff_allowed_to(): void
    {
        $catalogue = $this->staff('catalogue', '700');
        $support = $this->staff('support', '701');
        Setting::set(['telegram_chat_id' => '-555', 'telegram_events' => 'product_review']);
        $product = Product::factory()->create(['seller_id' => $this->shop()->id, 'is_active' => false, 'approved_at' => null, 'name' => ['en' => 'Borges Vinegar'], 'price' => 175]);

        TeamAlerts::send('product_review', 'iruali: new product to review: Borges Vinegar (Reef Goods).', route('admin.products'), TeamActions::newProductButtons($product));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === '-555'
            && ($r['reply_markup']['inline_keyboard'][0][0] ?? null) === ['text' => 'Approve', 'callback_data' => 'pa:'.$product->id]);

        // Someone in the group who never connected their own Telegram, then support (not their page)
        $this->press('pa:'.$product->id, '999');
        $this->press('pa:'.$product->id, '701');
        $this->assertFalse((bool) $product->fresh()->is_active);
        $this->assertTrue($this->answered('Only iruali staff who may do this'));

        $this->press('pa:'.$product->id, '700');
        $this->assertTrue((bool) $product->fresh()->is_active);
        $this->assertTrue($this->sent('Borges Vinegar is live now (approved by Catalogue Person).'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.approved', 'user_id' => $catalogue->id, 'user_agent' => 'Telegram']);

        $this->press('pa:'.$product->id, '700');
        $this->assertTrue($this->answered('Borges Vinegar is already live.'));

        $product->fresh()->forceFill(['is_active' => false])->save();
        $product->forceFill(['is_active' => false])->save();
        $this->press('pa:'.$product->id, '700');
        $this->assertFalse((bool) $product->fresh()->is_active);
        $this->assertTrue($this->answered('was approved before and is switched off now'));
        $suspended = $this->shop();
        $suspended->forceFill(['status' => 'suspended'])->save();
        $theirs = Product::factory()->create(['seller_id' => $suspended->id, 'is_active' => false, 'approved_at' => null]);
        $this->press('pa:'.$theirs->id, '700');
        $this->assertFalse((bool) $theirs->fresh()->is_active);

        // A shop that has not finished its checklist: refused, as on the website
        $new = Product::factory()->create(['seller_id' => $this->shop(['onboarding_completed_at' => null])->id, 'is_active' => false, 'approved_at' => null]);
        $this->press('pa:'.$new->id, '700');
        $this->assertFalse((bool) $new->fresh()->is_active);
        $this->assertTrue($this->answered('has not completed its checklist'));
    }

    public function test_a_shops_edit_is_approved_or_turned_down_with_a_reason_from_the_alert(): void
    {
        Notification::fake();
        $this->staff('catalogue', '700');
        $shop = $this->shop();
        $product = Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true, 'approved_at' => now(), 'price' => 150, 'name' => ['en' => 'Reef Tee']]);
        $stage = fn (float $price) => app(ProductReviewService::class)->stage($product->fresh(), function (array $payload) use ($price) {
            $payload['product']['price'] = number_format($price, 2, '.', '');

            return $payload;
        }, $shop);

        $change = $stage(175);
        $this->assertNotNull($change);
        $this->assertSame(TeamActions::editButtons($change), [[['text' => 'Approve', 'data' => 'pc:'.$change->id], ['text' => 'Do not approve…', 'data' => 'pcr:'.$change->id]], [['text' => 'See the changes', 'url' => route('admin.product-changes.show', $change)]]]);

        // "Do not approve…" offers the reasons, and Cancel puts the buttons back
        $this->press('pcr:'.$change->id, '700');
        $this->assertTrue($this->keyboardHas('pcr:'.$change->id.':3'));
        $this->assertSame(ProductChangeRequest::PENDING, $change->fresh()->status);
        $this->press('tback:pc:'.$change->id, '700');
        $this->assertTrue($this->keyboardHas('pc:'.$change->id));

        $this->press('pcr:'.$change->id.':3', '700');
        $this->assertSame(ProductChangeRequest::REJECTED, $change->fresh()->status);
        $this->assertSame(TeamActions::EDIT_REASONS[3], $change->fresh()->rejection_reason);
        $this->assertSame(150.0, (float) $product->fresh()->price);
        Notification::assertSentTo($shop, ProductChangeReviewed::class);
        $this->assertTrue($this->sent('were not approved (Catalogue Person): The price looks wrong.'));

        // Another edit, approved
        $second = $stage(160);
        $this->press('pc:'.$second->id, '700');
        $this->assertSame(160.0, (float) $product->fresh()->price);
        $this->assertTrue($this->sent('The changes to Reef Tee are live (approved by Catalogue Person).'));
        $this->assertSame('Telegram', DB::table('audit_logs')->where('action', 'product.change_approved')->value('user_agent'));
        $this->press('pc:'.$second->id, '700');
        $this->assertTrue($this->answered('already approved'));
    }

    public function test_a_shop_application_is_approved_or_declined_after_a_yes(): void
    {
        $this->staff('manager', '702');
        $this->staff('catalogue', '700');
        $applicant = User::factory()->create(['is_seller' => true, 'seller_approved' => false, 'business_name' => 'Atoll Spices']);
        $applicant->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);

        // Catalogue staff may not decide on shops
        $this->press('sa:'.$applicant->id, '700');
        $this->assertFalse((bool) $applicant->fresh()->seller_approved);

        $this->press('sr:'.$applicant->id, '702');
        $this->assertTrue($this->keyboardHas('sr:'.$applicant->id.':y'));
        $this->assertTrue((bool) $applicant->fresh()->is_seller, 'nothing happens before "Yes"');
        $this->press('tback:sa:'.$applicant->id, '702');
        $this->assertTrue($this->keyboardHas('sa:'.$applicant->id));

        $this->press('sa:'.$applicant->id, '702');
        $this->assertTrue((bool) $applicant->fresh()->seller_approved);
        $this->assertTrue($this->sent('Atoll Spices is approved (by Manager Person).'));

        // An old "Decline" under the message of a shop that is approved now never takes it off the site
        $live = Product::factory()->create(['seller_id' => $applicant->id, 'is_active' => true]);
        $this->press('sr:'.$applicant->id.':y', '702');
        $this->assertTrue((bool) $applicant->fresh()->seller_approved);
        $this->assertTrue((bool) $live->fresh()->is_active);
        $this->assertTrue($this->answered('is already approved. To stop a shop, suspend it on the website.'));

        $other = User::factory()->create(['is_seller' => true, 'seller_approved' => false, 'business_name' => 'Lagoon Fish']);
        $this->press('sr:'.$other->id.':y', '702');
        $this->assertFalse((bool) $other->fresh()->is_seller);
        $this->assertTrue($this->sent('Lagoon Fish\'s application was declined (by Manager Person).'));
        // And a declined one is not approved from the old message
        $this->press('sa:'.$other->id, '702');
        $this->assertFalse((bool) $other->fresh()->seller_approved);
    }

    public function test_a_bank_transfer_is_marked_paid_after_a_yes_by_finance(): void
    {
        $finance = $this->staff('finance', '703');
        $this->staff('catalogue', '700');
        $order = Order::factory()->create(['order_number' => 'ORD-T1', 'payment_method' => 'transfer', 'payment_status' => 'unpaid', 'status' => 'pending', 'total_amount' => 300, 'payment_slip_uploaded_at' => now()]);

        $this->assertSame('bp:'.$order->id.':full', TeamActions::slipButtons($order)[0][0]['data']);
        $this->press('bp:'.$order->id.':full', '700');
        $this->assertTrue($this->answered('Only iruali staff who may do this'));

        $this->press('bp:'.$order->id.':full', '703');
        $this->assertTrue($this->keyboardHas('bp:'.$order->id.':full:y'));
        $this->assertTrue($this->answered('for ORD-T1 in the bank?'));
        $this->assertNotSame('paid', $order->fresh()->payment_status);

        // A button for another part of the payment (an old message) does nothing
        $this->press('bp:'.$order->id.':balance:y', '703');
        $this->assertNotSame('paid', $order->fresh()->payment_status);
        $this->assertTrue($this->answered('not waiting for this payment any more'));

        $this->press('bp:'.$order->id.':full:y', '703');
        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame($finance->id, (int) $order->fresh()->payment_confirmed_by);
        $this->assertTrue($this->sent('Order ORD-T1 is paid (confirmed by Finance Person).'));
        $this->assertSame('Telegram', DB::table('audit_logs')->where('action', 'payment.confirmed_manually')->value('user_agent'));

        $this->press('bp:'.$order->id.':full:y', '703');
        $this->assertSame(2, Http::recorded(fn ($r) => str_contains($r->url(), '/answerCallbackQuery') && str_contains((string) $r['text'], 'not waiting for this payment any more'))->count());

        // A transfer with no slip is never marked paid from Telegram
        $bare = Order::factory()->create(['order_number' => 'ORD-T2', 'payment_method' => 'transfer', 'payment_status' => 'unpaid', 'status' => 'pending', 'total_amount' => 300]);
        $this->press('bp:'.$bare->id.':full:y', '703');
        $this->assertNotSame('paid', $bare->fresh()->payment_status);
        $this->assertTrue($this->answered('There is no slip for ORD-T2 yet'));
    }
}
