<?php

namespace Tests\Feature;

use App\Models\AiListing;
use App\Models\Order;
use App\Models\Role;
use App\Models\TelegramLink;
use App\Models\User;
use App\Notifications\CreditInvoice;
use App\Notifications\ListingDraftReady;
use App\Support\TeamAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What reaches Telegram besides email: the listing helper's draft (to whoever started it, in their own
 * chat), customers' order-related updates that had email only, and the team alerts for a shop ready to
 * sell and the listing helper's budget.
 */
class TelegramCoverageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => []]));
    }

    protected function link(User $user, string $scope, string $chat, ?User $shop = null, string $type = 'private'): TelegramLink
    {
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'shop_id' => $shop?->id, 'scope' => $scope, 'chat_id' => $chat, 'chat_type' => $type, 'active' => true])->save();

        return $link;
    }

    protected function sentTo(string $chat, string $needle): bool
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chat && str_contains((string) $r['text'], $needle))->isNotEmpty();
    }

    protected function admin(): User
    {
        $admin = User::factory()->create(['email' => 'boss@example.mv']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);

        return $admin;
    }

    public function test_a_draft_reaches_whoever_started_it_in_their_own_chat_and_never_a_shops_group(): void
    {
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'iruali Direct']);
        $admin = $this->admin();
        // The admin connected as iruali staff (team) and as a customer: one chat, so one message
        $this->link($admin, TelegramLink::TEAM, '700');
        $this->link($admin, TelegramLink::CUSTOMER, '700');
        $this->link($shop, TelegramLink::SHOP_GROUP, '-900', $shop, 'group');

        $listing = AiListing::create(['seller_id' => $shop->id, 'user_id' => $admin->id, 'status' => AiListing::READY, 'photos' => [], 'read' => ['name' => 'Borges Apple Cider Vinegar 250 ml'], 'draft' => ['fields' => ['name_en' => 'Borges Apple Cider Vinegar 250 ml']]]);
        $admin->notify(new ListingDraftReady($listing));

        $this->assertTrue($this->sentTo('700', 'Your product draft is ready'));
        $this->assertTrue($this->sentTo('700', route('seller.products.from-photos.show', $listing)));
        $this->assertSame(1, Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === '700')->count(), 'one message per chat');
        $this->assertFalse($this->sentTo('-900', 'draft'), 'not the shop\'s group');

        // A failure says why
        $failed = AiListing::create(['seller_id' => $shop->id, 'user_id' => $admin->id, 'status' => AiListing::FAILED, 'photos' => [], 'failure' => 'The photos are too dark to read.']);
        $admin->notify(new ListingDraftReady($failed));
        $this->assertTrue($this->sentTo('700', 'Your photos could not be read: The photos are too dark to read.'));

        // Someone with no chat gets the email alone
        $other = User::factory()->create();
        $this->assertSame(['mail'], (new ListingDraftReady($listing))->via($other));
    }

    public function test_a_connected_customer_gets_order_updates_that_had_email_only(): void
    {
        $customer = User::factory()->create();
        $this->link($customer, TelegramLink::CUSTOMER, '801');
        $order = Order::factory()->create(['user_id' => $customer->id, 'order_number' => 'ORD-77', 'total_amount' => 250]);

        $notification = new CreditInvoice($order, 'due');
        $this->assertContains('telegram', $notification->via($customer));
        $customer->notify($notification);
        $this->assertTrue($this->sentTo('801', 'ORD-77'));

        // Without a chat, the channels are what they were
        $plain = User::factory()->create();
        $this->assertSame(['mail'], (new CreditInvoice($order, 'due'))->via($plain));

        // Every one of them can be sent on Telegram
        foreach ([\App\Notifications\DisputeResolved::class, \App\Notifications\ReturnUpdated::class, \App\Notifications\QuoteReceived::class, \App\Notifications\QuoteDeclined::class,
            \App\Notifications\ItemRequestQuoted::class, \App\Notifications\ItemRequestDeclined::class, \App\Notifications\PreorderDateChanged::class, \App\Notifications\PreorderArrived::class,
            \App\Notifications\EsimFailed::class, \App\Notifications\EsimAwaitingTransfer::class, CreditInvoice::class, \App\Notifications\BookingBalanceDue::class] as $class) {
            $this->assertTrue(method_exists($class, 'toTelegram'), $class);
        }
    }

    public function test_the_team_hears_of_a_shop_ready_to_sell_and_of_the_listing_helpers_budget(): void
    {
        $admin = $this->admin();
        $this->link($admin, TelegramLink::TEAM, '900');
        $this->assertArrayHasKey('shop_onboarded', TelegramLink::teamEventsFor($admin));
        $this->assertArrayHasKey('ai_budget', TelegramLink::teamEventsFor($admin));

        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Reef Goods']);
        TeamAlerts::send('shop_onboarded', 'iruali: '.$shop->shopName().' finished its setup and is ready to sell.', route('admin.sellers'));
        $this->assertTrue($this->sentTo('900', 'Reef Goods finished its setup'));

        TeamAlerts::send('ai_budget', 'iruali: the listing helper reached its monthly limit (USD 20.00).', route('admin.listing-helper'));
        $this->assertTrue($this->sentTo('900', 'listing helper reached its monthly limit'));
    }
}
