<?php

namespace Tests\Feature;

use App\Models\AiListing;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\Role;
use App\Models\SellerAdjustment;
use App\Models\SellerOrder;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ai\AiSettings;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Assistant;
use App\Services\PayoutService;
use App\Support\AdminInbox;
use App\Support\OwnShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeAssistant;
use Tests\TestCase;

/**
 * The listing helper, Part 5 (docs/AI_LISTING_BUILD.md): other shops, allowed one by one by an admin, pay a
 * fee per listing after their free tries, taken from their next payout; iruali's own shop never pays.
 * Claude is never called (FakeAssistant).
 */
class ListingHelperVendorsTest extends TestCase
{
    use RefreshDatabase;

    protected FakeAssistant $fake;

    protected User $own;

    protected User $vendor;

    protected User $admin;

    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Notification::fake();
        config(['ai.keys.claude' => null, 'ai.keys.gemini' => null]);
        $sellerRole = Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id;
        $this->own = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'iruali Direct', 'onboarding_completed_at' => now()]);
        $this->vendor = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Reef Goods', 'onboarding_completed_at' => now()]);
        $this->own->roles()->attach($sellerRole);
        $this->vendor->roles()->attach($sellerRole);
        $this->admin = User::factory()->create(['two_factor_enabled' => true]);
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        Setting::set(['own_shop_id' => $this->own->id, 'ai_enabled' => 1, 'ai_vendors_enabled' => 1, 'ai_fee_mvr' => 10, 'ai_free_tries' => 1, 'ai_unpaid_limit_mvr' => 25]);
        OwnShop::flush();
        app(AiSettings::class)->setKey('claude', 'sk-ant-api03-test-key-abcdefghijklmnop');
        $this->category = Category::factory()->create(['status' => 'active']);
        $this->fake = FakeAssistant::make();
        $this->app->instance(Assistant::class, $this->fake);
    }

    protected function asAdmin(): static
    {
        return $this->actingAs($this->admin)->withSession(['2fa_passed' => true]);
    }

    protected function allow(User $shop, bool $on = true): void
    {
        $this->asAdmin()->post(route('admin.listing-helper.shop', $shop), ['enabled' => $on ? 1 : 0])->assertRedirect();
        $shop->refresh(); // the shop then signs in with what is saved
    }

    /** The label has no brand or barcode, so there is no look-up: read, then write. */
    protected function queue(int $listings = 1): void
    {
        for ($i = 0; $i < $listings; $i++) {
            $this->fake->answers[] = [
                'is_product' => true, 'problem' => '', 'name' => 'Sea Salt 1 kg', 'brand' => '', 'model' => '', 'size' => '1 kg', 'variant' => '', 'barcode' => '',
                'ingredients' => '', 'specifications' => '', 'origin' => '', 'warnings' => '', 'weight_kg' => 1, 'category_id' => $this->category->id,
                'restricted' => '', 'restricted_reason' => '', 'unsure' => [],
            ];
            $this->fake->answers[] = ['description_en' => 'Sea salt.', 'tags' => [], 'name_dv' => '', 'description_dv' => ''];
        }
    }

    protected function upload(User $shop, array $extra = ['agree' => 1]): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($shop)->post(route('seller.products.from-photos.store'), ['photos' => [UploadedFile::fake()->image('front.jpg', 500, 500)]] + $extra);
    }

    public function test_a_shop_that_is_not_allowed_gets_404_and_an_allowed_one_works(): void
    {
        $this->actingAs($this->vendor)->get(route('seller.products.from-photos'))->assertNotFound();
        $this->upload($this->vendor)->assertNotFound();

        $this->asAdmin()->get(route('admin.sellers.performance', $this->vendor))->assertOk()->assertSee('data-listing-helper-allowed="off"', false);
        $this->allow($this->vendor);
        $this->assertTrue($this->vendor->fresh()->ai_listings_allowed);
        $this->assertSame(1, $this->vendor->fresh()->ai_listing_free_left);

        $this->queue();
        $this->actingAs($this->vendor)->get(route('seller.products.index'))->assertSee('data-add-from-photos', false);
        $this->upload($this->vendor)->assertRedirect();
        $this->assertSame(AiListing::READY, AiListing::sole()->status);

        // A suspended shop loses it at once
        $this->vendor->forceFill(['status' => 'suspended'])->save();
        $this->assertFalse(\App\Services\Ai\AiAccess::allowed($this->vendor->fresh()));
    }

    public function test_a_free_try_is_used_first_then_the_fee_is_charged_once_and_taken_in_the_next_payout(): void
    {
        $this->allow($this->vendor);
        $this->queue(2);

        $this->upload($this->vendor)->assertRedirect();
        $first = AiListing::sole();
        $this->assertSame('0.00', (string) $first->fee);
        $this->assertSame(0, $this->vendor->fresh()->ai_listing_free_left);
        $this->assertSame(0, SellerAdjustment::count());

        $this->upload($this->vendor)->assertRedirect();
        $second = AiListing::latest('id')->first();
        $this->assertSame('10.00', (string) $second->fee);
        $fee = SellerAdjustment::sole();
        $this->assertSame('-10.00', (string) $fee->amount);
        $this->assertSame($second->id, $fee->ai_listing_id);
        $this->assertSame('Listing helper: Sea Salt 1 kg', $fee->reason);

        // Charging again (a job run twice) changes nothing
        app(\App\Services\Ai\AiFees::class)->charge($second->fresh());
        $this->assertSame(1, SellerAdjustment::count());

        // It shows on the shop's earnings page and is taken from the next payout
        $this->actingAs($this->vendor)->get(route('seller.earnings'))->assertOk()->assertSee('Listing helper: Sea Salt 1 kg');
        $this->vendor->bankAccount()->create(['bank' => 'bml', 'account_name' => 'Reef Goods Pvt Ltd', 'account_number' => '7730000123456']);
        $product = Product::factory()->create(['seller_id' => $this->vendor->id, 'price' => 100]);
        $order = Order::factory()->create(['status' => 'delivered', 'payment_status' => 'paid']);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 100]);
        SellerOrder::where('order_id', $order->id)->update(['status' => 'delivered', 'delivered_at' => now(), 'commission_rate' => 10, 'commission_amount' => 10, 'seller_earnings' => 90]);
        $payout = app(PayoutService::class)->createPayout($this->vendor->fresh(), null, 'REF-1', null, $this->admin);
        $this->assertSame('80.00', (string) $payout->amount);
        $this->assertSame($payout->id, $fee->fresh()->payout_id);

        $this->asAdmin()->get(route('admin.listing-helper'))->assertOk()->assertSee('MVR 10.00');
    }

    public function test_a_failed_read_is_free_and_the_own_shop_is_never_charged(): void
    {
        $this->allow($this->vendor);
        $this->vendor->forceFill(['ai_listing_free_left' => 0])->save();
        $this->fake->answers = [new AiUnavailable('The helper could not read these photos. Try clearer photos.')];
        $this->upload($this->vendor)->assertRedirect();
        $this->assertSame(AiListing::FAILED, AiListing::sole()->status);
        $this->assertNull(AiListing::sole()->fee);
        $this->assertSame(0, SellerAdjustment::count());

        $this->queue();
        $this->upload($this->own, [])->assertRedirect();
        $own = AiListing::where('seller_id', $this->own->id)->sole();
        $this->assertSame(AiListing::READY, $own->status);
        $this->assertNull($own->fee);
        $this->assertSame(0, SellerAdjustment::count());
    }

    public function test_the_unpaid_limit_blocks_new_uploads_and_lifts_after_a_payout(): void
    {
        $this->allow($this->vendor);
        $this->vendor->forceFill(['ai_listing_free_left' => 0])->save();
        $this->queue(3);
        $this->upload($this->vendor)->assertRedirect();
        $this->upload($this->vendor)->assertRedirect();
        $this->upload($this->vendor)->assertRedirect();
        $this->assertSame(3, SellerAdjustment::count()); // MVR 30, over the MVR 25 limit

        $this->upload($this->vendor)->assertSessionHasErrors(['photos' => 'Your listing helper fees not yet taken from a payout have reached MVR 25.00. It works again after your next payout.']);
        $this->assertSame(3, AiListing::count());

        SellerAdjustment::query()->update(['payout_id' => \App\Models\SellerPayout::create(['seller_id' => $this->vendor->id, 'amount' => 0, 'status' => 'paid', 'paid_at' => now()])->id]);
        $this->queue();
        $this->upload($this->vendor)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(4, AiListing::count());
    }

    public function test_switching_other_shops_off_stops_vendors_not_the_own_shop(): void
    {
        $this->allow($this->vendor);
        $this->asAdmin()->put(route('admin.listing-helper.shops'), ['ai_vendors_enabled' => 0, 'ai_fee_mvr' => 10, 'ai_free_tries' => 1, 'ai_unpaid_limit_mvr' => 25])->assertSessionHasNoErrors();

        $this->actingAs($this->vendor)->get(route('seller.products.from-photos'))->assertNotFound();
        $this->actingAs($this->own)->get(route('seller.products.from-photos'))->assertOk();
        $this->actingAs($this->vendor)->get(route('seller.products.index'))->assertDontSee('data-helper-ask', false);
    }

    public function test_asking_for_access_makes_one_inbox_item_a_week(): void
    {
        $this->actingAs($this->vendor)->get(route('seller.products.index'))->assertOk()->assertSee('data-helper-ask', false);
        $this->actingAs($this->vendor)->post(route('seller.products.from-photos.ask'))->assertRedirect()->assertSessionHas('success', 'Thank you. iruali will look at your request and let you know.');
        $asked = $this->vendor->fresh()->ai_listings_requested_at;
        $this->assertNotNull($asked);

        $this->travel(2)->days();
        $this->actingAs($this->vendor)->post(route('seller.products.from-photos.ask'))->assertSessionHas('success', 'You have already asked. We will let you know when the listing helper is on for your shop.');
        $this->assertTrue($asked->equalTo($this->vendor->fresh()->ai_listings_requested_at));

        $this->actingAs($this->admin);
        $row = collect(AdminInbox::all())->firstWhere('key', 'listing_helper_requests');
        $this->assertSame(1, $row['count']);
        $this->asAdmin()->get(route('admin.listing-helper'))->assertSee('data-asking-shops', false)->assertSee('Reef Goods');

        // Allowing the shop answers the request
        $this->allow($this->vendor);
        $this->assertNull($this->vendor->fresh()->ai_listings_requested_at);
        AdminInbox::reset();
        $this->assertSame(0, collect(AdminInbox::all())->firstWhere('key', 'listing_helper_requests')['count'] ?? 0);
        // A shop that is allowed (or the own shop) cannot ask
        $this->actingAs($this->vendor)->post(route('seller.products.from-photos.ask'))->assertNotFound();
    }

    public function test_the_cost_and_where_photos_go_are_agreed_to_once(): void
    {
        $this->allow($this->vendor);
        $this->actingAs($this->vendor)->get(route('seller.products.from-photos'))->assertOk()->assertSee('data-helper-agree', false)->assertSee('MVR 10.00');
        $this->upload($this->vendor, [])->assertSessionHasErrors('agree');
        $this->assertSame(0, AiListing::count());

        $this->queue(2);
        $this->upload($this->vendor)->assertRedirect();
        $this->assertNotNull($this->vendor->fresh()->ai_listings_agreed_at);
        $this->actingAs($this->vendor)->get(route('seller.products.from-photos'))->assertOk()->assertDontSee('data-helper-agree', false)->assertSee('data-helper-cost', false);
        $this->upload($this->vendor, [])->assertRedirect()->assertSessionHasNoErrors();

        // The own shop is never asked
        $this->actingAs($this->own)->get(route('seller.products.from-photos'))->assertOk()->assertDontSee('data-helper-agree', false);
        // The terms and privacy page say it
        $this->get(route('policies.seller_terms'))->assertOk()->assertSee('data-listing-helper-terms', false);
        $this->get(route('policies.privacy'))->assertOk()->assertSee('photos of products being listed, so their labels can be read');
    }

    public function test_only_admins_can_allow_a_shop(): void
    {
        $support = User::factory()->create(['two_factor_enabled' => true]);
        $support->roles()->attach(Role::firstOrCreate(['name' => 'support'], ['display_name' => 'Support'])->id);
        $this->actingAs($support)->withSession(['2fa_passed' => true])->post(route('admin.listing-helper.shop', $this->vendor), ['enabled' => 1])->assertForbidden();
        $this->assertFalse((bool) $this->vendor->fresh()->ai_listings_allowed);
        $this->actingAs($this->vendor)->post(route('admin.listing-helper.shop', $this->vendor), ['enabled' => 1])->assertForbidden();
    }
}
