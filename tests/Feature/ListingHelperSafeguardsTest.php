<?php

namespace Tests\Feature;

use App\Models\AiListing;
use App\Models\Category;
use App\Models\SellerAdjustment;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ai\AiSettings;
use App\Services\Ai\Assistant;
use App\Services\Ai\ListingPhotos;
use App\Support\OwnShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeAssistant;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * The listing helper's safeguards added at review: a draft whose queued step never finished does not leave
 * the shop waiting, only the shop's owner agrees to the cost, and a picture too large to open is refused
 * instead of stopping the request.
 */
class ListingHelperSafeguardsTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Notification::fake();
        config(['ai.keys.claude' => null, 'ai.keys.gemini' => null]);
        $this->shop = $this->staffedShop('Reef Goods', ['onboarding_completed_at' => now()]);
        $this->shop->forceFill(['ai_listings_allowed' => true, 'ai_listing_free_left' => 0])->save();
        $own = User::factory()->create(['is_seller' => true, 'seller_approved' => true]);
        Setting::set(['own_shop_id' => $own->id, 'ai_enabled' => 1, 'ai_vendors_enabled' => 1, 'ai_fee_mvr' => 10]);
        OwnShop::flush();
        app(AiSettings::class)->setKey('claude', 'sk-ant-api03-test-key-abcdefghijklmnop');
        Category::factory()->create(['status' => 'active']);
        $this->app->instance(Assistant::class, FakeAssistant::make());
    }

    public function test_a_draft_stuck_reading_becomes_ready_or_failed_instead_of_waiting_for_ever(): void
    {
        $unread = AiListing::create(['seller_id' => $this->shop->id, 'status' => AiListing::READING, 'photos' => []]);
        $read = AiListing::create(['seller_id' => $this->shop->id, 'status' => AiListing::READING, 'photos' => [], 'read' => ['name' => 'Sea Salt'], 'draft' => ['fields' => ['name_en' => 'Sea Salt'], 'marks' => ['name_en' => 'label']]]);

        // Still inside the time a slow read may take: left alone
        $this->actingAs($this->shop)->getJson(route('seller.products.from-photos.status', $unread))->assertOk()->assertJson(['status' => 'reading']);

        $this->travel(16)->minutes();
        $this->actingAs($this->shop)->getJson(route('seller.products.from-photos.status', $unread))->assertJson(['status' => 'failed']);
        $this->actingAs($this->shop)->get(route('seller.products.from-photos.show', $read))->assertOk()->assertSee('data-ready', false);
        $this->assertSame(AiListing::READY, $read->fresh()->status);
        // The label was read, so it is charged like any ready draft, once
        $this->assertSame(1, SellerAdjustment::where('ai_listing_id', $read->id)->count());
        $this->get(route('seller.products.from-photos.show', $read))->assertOk();
        $this->assertSame(1, SellerAdjustment::count());
    }

    public function test_only_the_shops_owner_can_agree_to_the_cost(): void
    {
        $staff = $this->staffMember($this->shop, 'manager');
        $photos = fn () => ['photos' => [UploadedFile::fake()->image('front.jpg', 400, 400)], 'agree' => 1];

        $this->actingAs($staff)->get(route('seller.products.from-photos'))->assertOk()->assertSee('data-owner-must-agree', false)->assertDontSee('name="agree"', false);
        $this->actingAs($staff)->post(route('seller.products.from-photos.store'), $photos())->assertSessionHasErrors('agree');
        $this->assertSame(0, AiListing::count());
        $this->assertNull($this->shop->fresh()->ai_listings_agreed_at);

        // Once the owner has agreed, staff can use it
        $this->actingAs($this->shop)->post(route('seller.products.from-photos.store'), $photos())->assertSessionHasNoErrors();
        $this->shop->refresh();
        $this->actingAs($staff)->post(route('seller.products.from-photos.store'), ['photos' => [UploadedFile::fake()->image('b.jpg', 400, 400)]])->assertSessionHasNoErrors();
        $this->assertSame(2, AiListing::count());
    }

    public function test_a_picture_too_large_to_open_is_refused_not_opened(): void
    {
        // A PNG header that claims 9,000 × 9,000 pixels (81 megapixels): only its size is read
        $png = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 9000, 9000)."\x08\x02\x00\x00\x00".pack('N', 0);
        $this->assertSame([9000, 9000], array_slice((array) getimagesizefromstring($png), 0, 2));
        $path = tempnam(sys_get_temp_dir(), 'big').'.png';
        file_put_contents($path, $png);
        $listing = AiListing::create(['seller_id' => $this->shop->id, 'status' => AiListing::READING]);

        $this->assertSame([], app(ListingPhotos::class)->store($listing, [new UploadedFile($path, 'huge.png', 'image/png', null, true)]));
        @unlink($path);
    }
}
