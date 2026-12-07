<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\CampaignProduct;
use App\Models\ItemRequest;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\Role;
use App\Models\SellerBankAccount;
use App\Models\Setting;
use App\Models\SocialPost;
use App\Models\TelegramLink;
use App\Models\User;
use App\Notifications\ProductNotApproved;
use App\Services\Telegram\TeamActions;
use App\Services\Telegram\TeamDecisions;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * More of the team's decisions by Telegram button (TeamDecisions), a new product that is not approved, and
 * /waiting. Returns and business documents are covered in ReturnsTest and BusinessVerificationTest.
 */
class TelegramDecisionsTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->admin = $this->staff('admin', '900');
    }

    protected function staff(string $role, string $chat): User
    {
        $user = User::factory()->create(['two_factor_enabled' => true, 'name' => ucfirst($role).' Person']);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)])->id);
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'scope' => TelegramLink::TEAM, 'chat_id' => $chat, 'chat_type' => 'private', 'active' => true])->save();

        return $user;
    }

    protected function shop(string $name = 'Reef Goods'): User
    {
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => $name, 'onboarding_completed_at' => now()]);
        $shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);

        return $shop;
    }

    /** @return array{0: string, 1: bool, 2?: mixed} */
    protected function press(string $data, string $from = '900'): array
    {
        return app(\App\Services\Telegram\TelegramActions::class)->press($data, $from);
    }

    public function test_a_new_product_is_not_approved_with_a_reason_and_comes_back_when_the_shop_changes_it(): void
    {
        $shop = $this->shop();
        $product = Product::factory()->create(['seller_id' => $shop->id, 'is_active' => false, 'approved_at' => null, 'name' => ['en' => 'Blurry Mug'], 'sku' => 'MUG-1']);
        $this->assertSame('prj:'.$product->id, TeamActions::newProductButtons($product)[0][1]['data']);

        // The reasons, then one picked: the shop is told, and the product is no longer waiting
        $this->assertSame('prj:'.$product->id.':1', $this->press('prj:'.$product->id)[2][0][0]['data']);
        [$answer, $done] = $this->press('prj:'.$product->id.':1');
        $this->assertTrue($done);
        $this->assertStringContainsString('Blurry Mug was not approved (by Admin Person)', $answer);
        $this->assertSame(TeamDecisions::EDIT_REASONS[1], $product->fresh()->rejection_reason);
        Notification::assertSentTo($shop, ProductNotApproved::class);
        $this->assertDatabaseHas('audit_logs', ['action' => 'product.rejected', 'user_id' => $this->admin->id, 'user_agent' => 'Telegram']);
        $this->assertStringContainsString('The shop was told', $this->press('pa:'.$product->id)[0]);
        $this->assertFalse((bool) $product->fresh()->is_active);

        // The shop sees why, on its list and on the product
        $this->actingAs($shop)->get(route('seller.products.index'))->assertOk()->assertSee('data-product-rejected', false);
        $this->get(route('seller.products.edit', $product))->assertOk()->assertSee('iruali did not approve this product yet')->assertSee(TeamDecisions::EDIT_REASONS[1]);

        // Saved again: it waits for iruali again, and can be approved
        $this->put(route('seller.products.update', $product), ['name_en' => 'Clear Mug', 'sku' => 'MUG-1', 'category_id' => $product->category_id, 'price' => 60, 'stock_quantity' => 3])->assertSessionHasNoErrors();
        $this->assertNull($product->fresh()->rejected_at);
        $this->press('pa:'.$product->id);
        $this->assertTrue((bool) $product->fresh()->is_active);

        // The website has the same "Do not approve" with a typed reason; a live product cannot be turned down
        $new = Product::factory()->create(['seller_id' => $shop->id, 'is_active' => false, 'approved_at' => null]);
        $this->actingAs($this->admin)->withSession(['2fa_passed' => true])->get(route('admin.products'))->assertOk()->assertSee('data-product-reject', false);
        $this->post(route('admin.products.reject', $new->id), ['reason' => 'No photo of the label.'])->assertSessionHas('success');
        $this->assertSame('No photo of the label.', $new->fresh()->rejection_reason);
        $this->post(route('admin.products.reject', $product->id), ['reason' => 'Too late now.'])->assertSessionHas('error');
    }

    public function test_bank_account_campaign_product_item_request_and_social_draft_are_decided_by_button(): void
    {
        $shop = $this->shop();
        // A bank account checked, after a yes
        $account = SellerBankAccount::create(['user_id' => $shop->id, 'bank' => 'bml', 'account_name' => 'Reef Goods', 'account_number' => '7730000123456', 'currency' => 'MVR']);
        $this->assertSame('bkv:'.$shop->id.':y', $this->press('bkv:'.$shop->id)[2][0][0]['data']);
        $this->assertNull($account->fresh()->verified_at);
        $this->press('bkv:'.$shop->id.':y');
        $this->assertNotNull($account->fresh()->verified_at);
        $this->assertStringContainsString('already marked as verified', $this->press('bkv:'.$shop->id.':y')[0]);

        // A product for a campaign: approved; another removed after a yes
        $campaign = Campaign::factory()->create(['name' => 'Eid sale']);
        $a = CampaignProduct::create(['campaign_id' => $campaign->id, 'product_id' => Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true])->id, 'seller_id' => $shop->id, 'discount_percent' => 15]);
        $b = CampaignProduct::create(['campaign_id' => $campaign->id, 'product_id' => Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true])->id, 'seller_id' => $shop->id, 'discount_percent' => 15]);
        $this->assertStringContainsString('is in Eid sale (approved by Admin Person)', $this->press('cpa:'.$a->id)[0]);
        $this->assertNotNull($a->fresh()->approved_at);
        $this->press('cpr:'.$b->id);
        $this->assertNotNull(CampaignProduct::find($b->id));
        $this->press('cpr:'.$b->id.':y');
        $this->assertNull(CampaignProduct::find($b->id));

        // An item request declined with a reason
        $request = new ItemRequest(['title' => 'Blue kettle', 'quantity' => 1]);
        $request->forceFill(['user_id' => User::factory()->create()->id, 'status' => ItemRequest::NEW])->save();
        $this->assertCount(count(TeamDecisions::REQUEST_REASONS) + 1, $this->press('ird:'.$request->id)[2]);
        $this->press('ird:'.$request->id.':1');
        $this->assertSame([ItemRequest::DECLINED, TeamDecisions::REQUEST_REASONS[1]], [$request->fresh()->status, $request->fresh()->declined_reason]);
        $this->assertStringContainsString('already been ordered, declined or cancelled', $this->press('ird:'.$request->id.':2')[0]);

        // A social post draft approved, another dropped
        $post = SocialPost::create(['message' => 'New in: Blue kettle', 'channels' => ['facebook'], 'status' => 'pending']);
        $this->press('spa:'.$post->id);
        $this->assertSame(['approved', $this->admin->id], [$post->fresh()->status, (int) $post->fresh()->approved_by]);
        $drop = SocialPost::create(['message' => 'Old news', 'channels' => ['facebook'], 'status' => 'pending']);
        $this->press('spr:'.$drop->id);
        $this->assertSame('rejected', $drop->fresh()->status);
    }

    public function test_hiding_a_review_blocking_messages_unlocking_staff_and_suspending_a_shop_ask_first_and_follow_the_role(): void
    {
        $shop = $this->shop();
        $live = Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true]);
        $catalogue = $this->staff('catalogue', '700');

        // Catalogue staff cannot suspend a shop or unlock a colleague; nothing happens before the yes
        $this->assertStringContainsString('Only iruali staff who may do this', $this->press('sus:'.$shop->id.':y', '700')[0]);
        $this->assertStringContainsString('Only iruali staff who may do this', $this->press('ulk:'.$this->admin->id.':y', '700')[0]);
        $this->assertSame('sus:'.$shop->id.':y', $this->press('sus:'.$shop->id)[2][0][0]['data']);
        $this->assertTrue((bool) $live->fresh()->is_active);
        $this->press('sus:'.$shop->id.':y');
        $this->assertSame('suspended', $shop->fresh()->status);
        $this->assertFalse((bool) $live->fresh()->is_active);
        $this->assertDatabaseHas('audit_logs', ['action' => 'seller.suspended', 'user_id' => $this->admin->id, 'user_agent' => 'Telegram']);
        $this->assertStringContainsString('already suspended', $this->press('sus:'.$shop->id.':y')[0]);

        // A locked colleague is unlocked, never oneself
        $this->assertStringContainsString('Nobody unlocks their own account', $this->press('ulk:'.$this->admin->id.':y')[0]);
        $this->assertStringContainsString('can sign in again', $this->press('ulk:'.$catalogue->id.':y')[0]);

        // A customer stopped from messaging; staff never
        $customer = User::factory()->create(['name' => 'Rude Person']);
        $this->press('mbk:'.$customer->id);
        $this->assertNull($customer->fresh()->messaging_blocked_at);
        $this->press('mbk:'.$customer->id.':y');
        $this->assertNotNull($customer->fresh()->messaging_blocked_at);
        $this->assertStringContainsString('staff are not blocked', $this->press('mbk:'.$catalogue->id.':y')[0]);

        // A review hidden
        $review = ProductReview::create(['product_id' => $live->id, 'user_id' => $customer->id, 'reviewer_name' => 'Rude Person', 'reviewer_email' => 'rude@example.mv', 'title' => 'Bad', 'rating' => 1, 'comment' => 'Rubbish', 'is_approved' => true]);
        $this->press('rvh:'.$review->id.':y');
        $this->assertFalse((bool) $review->fresh()->is_approved);
    }

    public function test_waiting_lists_what_the_person_may_decide_with_its_buttons_in_their_own_chat_only(): void
    {
        config(['services.telegram.bot_token' => '123:abc']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 5]]));
        $this->staff('finance', '703');
        $shop = $this->shop();
        foreach (range(1, 5) as $n) {
            Product::factory()->create(['seller_id' => $shop->id, 'is_active' => false, 'approved_at' => null, 'name' => ['en' => 'Waiting product '.$n]]);
        }
        $applicant = User::factory()->create(['is_seller' => true, 'seller_approved' => false, 'business_name' => 'Atoll Spices']);
        $applicant->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        $sent = fn (string $chat, string $needle) => Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chat && str_contains((string) $r['text'], $needle));

        $say = fn (string $chat, string $type = 'private') => app(TelegramInbox::class)->receive(['update_id' => random_int(1, PHP_INT_MAX), 'message' => ['text' => '/waiting', 'chat' => ['id' => (int) $chat, 'type' => $type], 'from' => ['id' => (int) $chat]]]);
        $say('900');
        $this->assertTrue($sent('900', 'Waiting for you:')->isNotEmpty());
        $this->assertSame(\App\Services\Telegram\TeamWaiting::EACH, $sent('900', 'New product: Waiting product')->count(), 'the oldest three');
        $this->assertTrue($sent('900', 'And 2 more: new products.')->isNotEmpty());
        $this->assertTrue($sent('900', 'Shop application: Atoll Spices')->isNotEmpty());
        $this->assertTrue(Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && str_contains((string) $r['text'], 'Waiting product 1') && ($r['reply_markup']['inline_keyboard'][0][0]['text'] ?? '') === 'Approve')->isNotEmpty());

        // Finance sees no products or shops to decide (not their pages)
        $say('703');
        $this->assertTrue($sent('703', 'New product:')->isEmpty());
        $this->assertTrue($sent('703', 'Shop application')->isEmpty());

        // Never in a group, and not for someone who is not staff
        Setting::set(['telegram_chat_id' => '-555']);
        $say('-555', 'group');
        $this->assertTrue($sent('-555', 'Waiting for you')->isEmpty());
    }

    public function test_one_message_per_edit_and_a_shop_changing_many_products_does_not_flood_the_team(): void
    {
        config(['services.telegram.bot_token' => '123:abc']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 5]]));
        $shop = $this->shop();
        $review = app(\App\Services\ProductReviewService::class);
        $edit = fn (Product $product, float $price) => $review->stage($product->fresh(), function (array $payload) use ($price) {
            $payload['product']['price'] = number_format($price, 2, '.', '');

            return $payload;
        }, $shop);
        $alerts = fn (string $needle) => Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === '900' && str_contains((string) $r['text'], $needle))->count();

        $product = Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true, 'approved_at' => now(), 'price' => 100, 'name' => ['en' => 'Reef Tee']]);
        $first = $edit($product, 110);
        $this->assertSame(1, $alerts('product edit to review: Reef Tee'));
        // Changed again while waiting: a message of its own, whose buttons are for the new edit
        $second = $edit($product, 120);
        $this->assertSame(1, $alerts('product edit changed, to review again: Reef Tee'));
        $this->assertStringContainsString('withdrawn or replaced', $this->press('pc:'.$first->id)[0]);
        $this->press('pc:'.$second->id);
        $this->assertSame(120.0, (float) $product->fresh()->price);

        // Many at once: five messages, then one line for the rest
        foreach (range(1, 8) as $n) {
            $edit(Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true, 'approved_at' => now(), 'price' => 50, 'name' => ['en' => 'Bulk item '.$n]]), 55);
        }
        $this->assertSame(3, $alerts('Bulk item'), 'two were used above, so three more');
        $this->assertSame(1, $alerts('is changing many products'));
    }

    public function test_a_product_alert_carries_its_details_and_photo_and_an_edit_what_changes(): void
    {
        config(['services.telegram.bot_token' => '123:abc', 'app.url' => 'https://iruali.test', 'filesystems.disks.public.url' => 'https://iruali.test/storage']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 5]]));
        $shop = $this->shop();
        $food = \App\Models\Category::factory()->create(['name' => ['en' => 'Food & Groceries']]);
        $oils = \App\Models\Category::factory()->create(['name' => ['en' => 'Oils & vinegar'], 'parent_id' => $food->id]);
        $product = Product::factory()->create([
            'seller_id' => $shop->id, 'is_active' => false, 'approved_at' => null, 'category_id' => $oils->id, 'brand' => 'Bragg', 'price' => 315, 'compare_price' => 350,
            'stock_quantity' => 12, 'name' => ['en' => 'Bragg Apple Cider Vinegar 473 ml'], 'description' => ['en' => '<p>Raw and unfiltered, with the mother.</p>'],
            'highlights' => ['Organic', 'With the mother'], 'main_image' => 'products/bragg.jpg',
        ]);

        $details = \App\Services\Telegram\TeamDetails::product($product);
        foreach (['Category: Food & Groceries › Oils & vinegar', 'Brand: Bragg', 'Price: MVR 315.00 (was MVR 350.00)', 'Stock: 12', 'Photos: 1', 'No Dhivehi name', 'Raw and unfiltered, with the mother.', '• Organic'] as $line) {
            $this->assertStringContainsString($line, $details);
        }
        $this->assertSame('https://iruali.test/storage/products/bragg.jpg', \App\Services\Telegram\TeamDetails::photo($product));

        // The alert on Telegram: the details, the photo under them, and the button to the product's own page
        \App\Support\TeamAlerts::send('product_review', 'iruali: new product to review: Bragg (Reef Goods).', route('products.show', $product), TeamActions::newProductButtons($product), null, $details, \App\Services\Telegram\TeamDetails::photo($product));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === '900' && str_contains((string) $r['text'], 'Brand: Bragg')
            && ($r['link_preview_options']['url'] ?? '') === 'https://iruali.test/storage/products/bragg.jpg'
            && ($r['reply_markup']['inline_keyboard'][1][0]['url'] ?? '') === route('products.show', $product));

        // The photo is not a file on this site (the test has none): Telegram is given its address
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/sendPhoto'));

        // A photo stored here is uploaded to Telegram above the words, once (the hosting's bot check can keep
        // Telegram from fetching it), and the words follow without a link preview
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Storage::disk('public')->put('products/bragg.jpg', 'jpeg-bytes');
        foreach ([1, 2] as $try) {
            \App\Support\TeamAlerts::send('product_review', 'iruali: product sent again: Bragg (Reef Goods).', route('products.show', $product), TeamActions::newProductButtons($product), null, $details, 'https://iruali.test/storage/products/bragg.jpg');
        }
        Http::assertSentCount(1 + 1 + 2); // the first alert, one photo, the two alerts after it
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendPhoto') && $r->isMultipart() && str_contains($r->body(), 'jpeg-bytes') && str_contains($r->body(), '900'));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage') && str_contains((string) $r['text'], 'product sent again') && ($r['disable_web_page_preview'] ?? false) === true && ! isset($r['link_preview_options']));

        // An edit says what changes
        $live = Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true, 'approved_at' => now(), 'price' => 150, 'name' => ['en' => 'Reef Tee']]);
        $change = app(\App\Services\ProductReviewService::class)->stage($live->fresh(), function (array $payload) {
            $payload['product']['price'] = '175.00';

            return $payload;
        }, $shop);
        $this->assertStringContainsString('• Price: 150.00 → 175.00', \App\Services\Telegram\TeamDetails::edit($change));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage') && str_contains((string) $r['text'], "What changes:\n• Price: 150.00 → 175.00"));
    }
}
