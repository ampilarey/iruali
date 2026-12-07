<?php

namespace Tests\Feature;

use App\Models\AiListing;
use App\Models\AiUsage;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\ListingDraftReady;
use App\Services\Ai\AiSettings;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Assistant;
use App\Support\OwnShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeAssistant;
use Tests\TestCase;

/**
 * The listing helper, Part 2 (docs/AI_LISTING_BUILD.md): iruali's own shop uploads photos, the helper reads
 * the label in the queue, and the product form opens filled in, without a price or stock, for the shop to
 * check and save; the product then waits for an admin. Claude is never called (FakeAssistant).
 */
class ListingHelperShopTest extends TestCase
{
    use RefreshDatabase;

    protected FakeAssistant $fake;

    protected User $shop;

    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Notification::fake();
        config(['ai.keys.claude' => null, 'ai.keys.gemini' => null]);

        $this->shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'iruali Direct', 'onboarding_completed_at' => now()]);
        $this->shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        Setting::set(['own_shop_id' => $this->shop->id]);
        OwnShop::flush();
        app(AiSettings::class)->setKey('claude', 'sk-ant-api03-test-key-abcdefghijklmnop');
        Setting::set(['ai_enabled' => 1]);
        $this->category = Category::factory()->create(['status' => 'active', 'name' => ['en' => 'Groceries']]);

        $this->fake = FakeAssistant::make();
        $this->app->instance(Assistant::class, $this->fake);
    }

    /** @return array<string, mixed> an answer as the reader gives it */
    protected function answer(array $over = []): array
    {
        return array_merge([
            'is_product' => true, 'problem' => '',
            'name' => 'Anchor Full Cream Milk Powder 400 g', 'brand' => 'Anchor', 'model' => '', 'size' => '400 g', 'variant' => '',
            'barcode' => '9415007012345', 'ingredients' => 'Milk solids, <b>soy lecithin</b>.', 'specifications' => '', 'origin' => 'New Zealand', 'warnings' => '',
            'weight_kg' => 0.4, 'category_id' => $this->category->id, 'restricted' => '', 'restricted_reason' => '', 'unsure' => [],
        ], $over);
    }

    /** A real JPEG with a made-up EXIF block (GPS-like text) inside it. */
    protected function photoWithExif(): UploadedFile
    {
        $fake = UploadedFile::fake()->image('front.jpg', 900, 600); // kept: its temporary file goes with it
        $jpeg = (string) file_get_contents($fake->getRealPath());
        $payload = "Exif\0\0GPSLatitude 4.1755 N SECRET-PLACE";
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
        $path = tempnam(sys_get_temp_dir(), 'exif').'.jpg';
        file_put_contents($path, substr($jpeg, 0, 2).$app1.substr($jpeg, 2));

        return new UploadedFile($path, 'front.jpg', 'image/jpeg', null, true);
    }

    protected function upload(array $files = [], array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->shop)->post(route('seller.products.from-photos.store'), ['photos' => $files ?: [$this->photoWithExif(), UploadedFile::fake()->image('back.png', 500, 700)]] + $extra);
    }

    public function test_the_own_shop_uploads_photos_and_gets_a_filled_product_form_without_price_or_stock(): void
    {
        $this->fake->answers = [$this->answer()];

        $this->actingAs($this->shop)->get(route('seller.products.index'))->assertOk()->assertSee('data-add-from-photos', false);
        $this->get(route('seller.products.from-photos'))->assertOk()->assertSee('data-from-photos-form', false);
        $response = $this->upload(extra: ['note' => 'the 400 g tin']);

        $listing = AiListing::sole();
        $response->assertRedirect(route('seller.products.from-photos.show', $listing));
        $this->assertSame(AiListing::READY, $listing->status);
        $this->assertCount(2, $listing->photos);
        foreach ($listing->photos as $path) {
            Storage::disk('local')->assertExists($path);
            $bytes = Storage::disk('local')->get($path);
            $this->assertStringNotContainsString('SECRET-PLACE', $bytes, 'hidden data in the photo is removed');
            $this->assertSame('image/jpeg', getimagesizefromstring($bytes)['mime']);
        }
        Notification::assertSentTo($this->shop, ListingDraftReady::class);

        // What was sent: the photos as JPEGs, the category list, and the note marked as information only
        $sent = $this->fake->sent[0];
        $this->assertCount(3, $sent['messages'][0]['content']);
        $this->assertSame('image/jpeg', $sent['messages'][0]['content'][0]['source']['mediaType']);
        $this->assertStringContainsString('the 400 g tin', $sent['messages'][0]['content'][2]['text']);
        $this->assertStringContainsString($this->category->id.': Groceries', $sent['system'][1]['text']);
        $this->assertSame($this->shop->id, AiUsage::where('step', 'read')->sole()->user_id);

        $this->get(route('seller.products.from-photos.show', $listing))->assertOk()->assertSee('data-ready', false)->assertSee('Anchor Full Cream Milk Powder 400 g')
            ->assertSee(route('seller.products.create', ['ai_listing' => $listing->id]), false);
        $this->get(route('seller.products.from-photos.photo', [$listing, 0]))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $form = $this->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()
            ->assertSee('data-ai-draft', false)
            ->assertSee('value="Anchor Full Cream Milk Powder 400 g"', false)
            ->assertSee('value="Anchor"', false)
            ->assertSee('value="0.4"', false)
            ->assertSee('data-ai-mark="label"', false)
            ->assertSee('name="ai_photos[]"', false);
        $html = $form->getContent();
        // The label's facts arrive as specification rows (Product page Part 5)
        $this->assertMatchesRegularExpression('/value="Ingredients"[\s\S]{0,600}value="Milk solids, soy lecithin."/', $html, 'tags are stripped');
        $this->assertMatchesRegularExpression('/<option value="'.$this->category->id.'"\s+selected/', $html);
        $this->assertMatchesRegularExpression('/id="price"[^>]*value=""/', $html);
        $this->assertMatchesRegularExpression('/id="stock_quantity"[^>]*value=""/', $html);
    }

    public function test_saving_attaches_the_kept_photos_links_the_draft_and_waits_for_approval_even_for_a_trusted_shop(): void
    {
        $this->shop->forceFill(['auto_approve_listings' => true])->save();
        $this->fake->answers = [$this->answer()];
        $this->upload();
        $listing = AiListing::sole();

        $this->actingAs($this->shop)->post(route('seller.products.store'), [
            'ai_listing' => $listing->id, 'ai_photos' => [1],
            'name_en' => 'Anchor Full Cream Milk Powder 400 g', 'sku' => 'ANC-400', 'category_id' => $this->category->id,
            'price' => 95, 'stock_quantity' => 12, 'reorder_point' => 2, 'has_variants' => 0,
        ])->assertSessionHasNoErrors()->assertRedirect(route('seller.products.index'));

        $product = Product::where('sku', 'ANC-400')->sole();
        $this->assertFalse((bool) $product->is_active, 'a helper product waits for an admin even in a trusted shop');
        $this->assertSame($listing->id, $product->ai_listing_id);
        $this->assertSame(1, $product->images()->count());
        Storage::disk('public')->assertExists($product->main_image);
        $this->assertSame(AiListing::USED, $listing->fresh()->status);
        $this->assertSame($product->id, $listing->fresh()->product_id);
        $this->get('/products/'.$product->slug)->assertOk()->assertSee('data-product-preview', false); // the shop sees a preview
        $this->actingAs(User::factory()->create())->get('/products/'.$product->slug)->assertNotFound(); // shoppers do not

        // The admin approves it as any other product
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->withSession(['2fa_passed' => true])->post(route('admin.products.approve', $product->id))->assertRedirect();
        $this->assertTrue((bool) $product->fresh()->is_active);
    }

    /** The size of a stored picture, as "width x height" */
    protected function sizeOf(string $disk, string $path): string
    {
        $size = getimagesizefromstring((string) Storage::disk($disk)->get($path));

        return $size[0].'x'.$size[1];
    }

    public function test_up_to_nine_photos_and_the_one_chosen_as_the_main_photo_goes_first(): void
    {
        $this->fake->answers = [$this->answer()];
        $this->assertSame(9, app(AiSettings::class)->photosFor($this->shop), 'as many as a product shows');
        $this->actingAs($this->shop)->get(route('seller.products.from-photos'))->assertOk()
            ->assertSee('Up to 9 photos, 8 MB each.')->assertSee('data-photo-previews', false)->assertSee('name="key_photo"', false);

        $files = [UploadedFile::fake()->image('a.jpg', 900, 600), UploadedFile::fake()->image('b.jpg', 500, 700), UploadedFile::fake()->image('c.jpg', 300, 300)];
        $this->upload($files, ['key_photo' => 2])->assertSessionHasNoErrors();

        $listing = AiListing::sole();
        $this->assertSame(['300x300', '900x600', '500x700'], array_map(fn ($path) => $this->sizeOf('local', $path), $listing->photos));
    }

    public function test_the_photo_marked_main_on_the_draft_becomes_the_main_image(): void
    {
        $this->fake->answers = [$this->answer()];
        $files = fn () => [UploadedFile::fake()->image('a.jpg', 900, 600), UploadedFile::fake()->image('b.jpg', 500, 700), UploadedFile::fake()->image('c.jpg', 300, 300)];
        $save = fn (AiListing $listing, string $sku, array $photos) => $this->actingAs($this->shop)->post(route('seller.products.store'), [
            'ai_listing' => $listing->id, 'name_en' => 'Anchor Milk Powder '.$sku, 'sku' => $sku, 'category_id' => $this->category->id,
            'price' => 95, 'stock_quantity' => 12, 'reorder_point' => 2, 'has_variants' => 0,
        ] + $photos)->assertSessionHasNoErrors();

        $this->upload($files());
        $first = AiListing::sole();
        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $first->id]))->assertOk()
            ->assertSee('name="ai_main" value="own:0"', false)->assertSee('name="ai_main" value="own:2"', false)->assertSee('data-ai-keep', false);
        $save($first, 'ANC-1', ['ai_photos' => [0, 1, 2], 'ai_main' => 'own:1']);
        $product = Product::where('sku', 'ANC-1')->sole();
        $this->assertSame('500x700', $this->sizeOf('public', $product->main_image), 'the second photo is the main image');
        $this->assertSame(3, $product->images()->count());
        $this->assertSame(1, $product->images()->where('is_main', true)->count());

        // A photo that was not kept cannot be the main image: the first one kept is
        $this->fake->answers = [$this->answer()];
        $this->upload($files());
        $second = AiListing::where('id', '!=', $first->id)->sole();
        $save($second, 'ANC-2', ['ai_photos' => [1, 2], 'ai_main' => 'own:0']);
        $product = Product::where('sku', 'ANC-2')->sole();
        $this->assertSame('500x700', $this->sizeOf('public', $product->main_image));
        $this->assertSame(2, $product->images()->count());
    }

    public function test_not_a_product_and_an_unreadable_photo_fail_with_a_plain_message_and_no_draft(): void
    {
        $this->fake->answers = [
            $this->answer(['is_product' => false, 'problem' => 'The photo is too blurred to read: take it again in good light.', 'name' => '']),
            new AiUnavailable('The helper could not read these photos. Try clearer photos.'),
        ];

        $this->upload();
        $first = AiListing::sole();
        $this->assertSame(AiListing::FAILED, $first->status);
        $this->assertNull($first->draft);
        $this->actingAs($this->shop)->get(route('seller.products.from-photos.show', $first))->assertOk()
            ->assertSee('data-failed', false)->assertSee('The photo is too blurred to read: take it again in good light.');
        // A failed draft cannot fill the form
        $this->get(route('seller.products.create', ['ai_listing' => $first->id]))->assertOk()->assertDontSee('data-ai-draft', false);

        $this->upload();
        $second = AiListing::latest('id')->first();
        $this->assertSame(AiListing::FAILED, $second->status);
        $this->assertSame('The helper could not read these photos. Try clearer photos.', $second->failure);
        Notification::assertSentTo($this->shop, ListingDraftReady::class, 2);
    }

    public function test_an_unsure_field_is_marked_and_a_restricted_product_shows_a_notice(): void
    {
        $this->fake->answers = [$this->answer(['unsure' => ['brand', 'not-a-field'], 'restricted' => 'alcohol', 'restricted_reason' => 'The label says 5% alcohol.', 'category_id' => 999999])];
        $this->upload();
        $listing = AiListing::sole();
        $this->assertSame(['brand'], $listing->read['unsure']);
        $this->assertArrayNotHasKey('category_id', $listing->draft['fields'], 'a category that does not exist is dropped');

        $this->actingAs($this->shop)->get(route('seller.products.from-photos.show', $listing))->assertSee('data-restricted', false);
        $this->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()
            ->assertSee('data-ai-mark="unsure"', false)->assertSee('Not sure: check this')->assertSee('data-restricted', false)->assertSee('(alcohol)', false);
    }

    public function test_vendor_shops_visitors_and_a_switched_off_helper_get_404(): void
    {
        $this->fake->answers = [$this->answer()];
        $this->upload();
        $listing = AiListing::sole();

        $vendor = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'onboarding_completed_at' => now()]);
        $vendor->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        $routes = fn () => [
            ['get', route('seller.products.from-photos')],
            ['post', route('seller.products.from-photos.store')],
            ['get', route('seller.products.from-photos.show', $listing)],
            ['get', route('seller.products.from-photos.status', $listing)],
            ['get', route('seller.products.from-photos.photo', [$listing, 0])],
            ['delete', route('seller.products.from-photos.discard', $listing)],
        ];
        foreach ($routes() as [$method, $url]) {
            $this->actingAs($vendor)->{$method}($url)->assertNotFound();
        }
        $this->actingAs($vendor)->get(route('seller.products.index'))->assertOk()->assertDontSee('data-add-from-photos', false);
        $this->actingAs($vendor)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()->assertDontSee('data-ai-draft', false);

        auth()->logout();
        $this->get(route('seller.products.from-photos'))->assertRedirect();

        Setting::set(['ai_enabled' => 0]);
        $this->actingAs($this->shop)->get(route('seller.products.index'))->assertOk()->assertDontSee('data-add-from-photos', false);
        foreach ($routes() as [$method, $url]) {
            $this->actingAs($this->shop)->{$method}($url)->assertNotFound();
        }
    }

    public function test_the_daily_limit_and_the_monthly_budget_stop_a_new_upload_with_a_clear_message(): void
    {
        Setting::set(['ai_daily_per_shop' => 1]);
        $this->fake->answers = [$this->answer()];
        $this->upload()->assertRedirect();
        $this->upload()->assertSessionHasErrors(['photos' => 'Your shop has used the listing helper 1 times today, the most for one day. Try again tomorrow, or add the product yourself.']);
        $this->assertSame(1, AiListing::count());

        // The own shop keeps working past the monthly limit (other shops stop: Part 5)
        Setting::set(['ai_daily_per_shop' => 10, 'ai_monthly_limit_usd' => 1]);
        AiUsage::create(['step' => 'read', 'service' => 'claude', 'model' => 'claude-opus-5-5', 'cost_usd' => 5]);
        $this->fake->answers = [$this->answer()];
        $this->upload()->assertSessionHasNoErrors();
        $this->assertSame(2, AiListing::count());
    }

    public function test_too_many_photos_or_a_file_that_is_not_a_photo_is_refused(): void
    {
        Setting::set(['ai_photos_per_listing' => 2]);
        $this->upload([UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg'), UploadedFile::fake()->image('c.jpg')])->assertSessionHasErrors('photos');
        $this->upload([UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')])->assertSessionHasErrors('photos.0');
        $this->assertSame(0, AiListing::count());
        $this->assertSame([], $this->fake->sent);
    }

    public function test_the_clean_up_deletes_old_drafts_and_their_photos(): void
    {
        $this->fake->answers = [$this->answer(), $this->answer()];
        $this->upload();
        $this->upload();
        [$old, $fresh] = AiListing::orderBy('id')->get()->all();
        $oldPhotos = $old->photos;
        AiListing::whereKey($old->id)->update(['updated_at' => now()->subDays(31)]);

        $this->artisan('ai:prune-listings')->assertSuccessful();

        $this->assertNull(AiListing::find($old->id));
        foreach ($oldPhotos as $path) {
            Storage::disk('local')->assertMissing($path);
        }
        $this->assertNotNull($fresh->fresh());
        Storage::disk('local')->assertExists($fresh->photos[0]);
    }

    public function test_discarding_a_draft_deletes_its_photos(): void
    {
        $this->fake->answers = [$this->answer()];
        $this->upload();
        $listing = AiListing::sole();
        $photos = $listing->photos;

        $this->actingAs($this->shop)->delete(route('seller.products.from-photos.discard', $listing))->assertRedirect(route('seller.products.from-photos'));
        $this->assertSame(AiListing::DISCARDED, $listing->fresh()->status);
        Storage::disk('local')->assertMissing($photos[0]);
    }

    public function test_translate_to_dhivehi_fills_nothing_by_itself_and_answers_only_for_a_shop_with_the_helper(): void
    {
        $english = ['name' => 'Reef Veridian Perfume 150 ml', 'description' => "A perfume from Reef.\n- Made in Saudi Arabia", 'highlights' => ['Unisex', ''], 'in_the_box' => ['1 bottle']];
        $this->fake->answers = [['name' => 'Reef Veridian ޕަރފިއުމް 150 ml', 'description' => "Reef ގެ ޕަރފިއުމެއް.\n- ސައުދީ އަރަބިއްޔާގައި އުފެއްދި", 'highlights' => ['އަންހެނުންނާއި ފިރިހެނުންނަށް', 'އިތުރު ލައިނެއް'], 'in_the_box' => ['1 ފުޅި']]];

        // The button is on the product form (also for a product typed by hand), and saves nothing
        $this->actingAs($this->shop)->get(route('seller.products.create'))->assertOk()->assertSee('data-translate-dhivehi', false)->assertSee('Translate to Dhivehi');
        $answer = $this->postJson(route('seller.products.translate-dhivehi'), $english)->assertOk()->json();
        $this->assertSame(['name' => 'Reef Veridian ޕަރފިއުމް 150 ml', 'description' => "Reef ގެ ޕަރފިއުމެއް.\n- ސައުދީ އަރަބިއްޔާގައި އުފެއްދި", 'highlights' => ['އަންހެނުންނާއި ފިރިހެނުންނަށް'], 'in_the_box' => ['1 ފުޅި']], $answer, 'no more lines than were sent');
        $this->assertSame(0, Product::count());
        // What was sent: the English as typed, with the empty line left out; recorded as its own step
        $sent = $this->fake->sent[0]['messages'][0]['content'][0]['text'];
        $this->assertStringContainsString('Reef Veridian Perfume 150 ml', $sent);
        $this->assertStringContainsString('"Unisex"', $sent);
        $this->assertSame('translate', AiUsage::latest('id')->first()->step);

        // No name, or the helper failing: a message, not an error page
        $this->postJson(route('seller.products.translate-dhivehi'), ['name' => ''])->assertStatus(422)->assertJsonValidationErrors('name');
        $this->fake->answers = [new \App\Services\Ai\AiUnavailable('The helper is busy just now. Try again in a minute.', retry: true)];
        $this->postJson(route('seller.products.translate-dhivehi'), $english)->assertStatus(503)->assertJson(['message' => 'The helper is busy just now. Try again in a minute.']);

        // A shop without the helper has neither the button nor the answer
        $other = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Reef Goods', 'onboarding_completed_at' => now()]);
        $other->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        $this->actingAs($other)->get(route('seller.products.create'))->assertOk()->assertDontSee('data-translate-dhivehi', false);
        $this->postJson(route('seller.products.translate-dhivehi'), $english)->assertNotFound();
    }

    public function test_a_product_photo_sent_to_the_telegram_bot_starts_a_draft_for_the_persons_shop(): void
    {
        config(['services.telegram.bot_token' => '123:abc']);
        $upload = UploadedFile::fake()->image('front.jpg', 900, 600); // kept: its temporary file goes with it
        $jpeg = (string) file_get_contents($upload->getRealPath());
        \Illuminate\Support\Facades\Http::fake(fn ($request) => match (true) {
            str_contains($request->url(), '/getFile') => \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => ['file_path' => 'photos/file_1.jpg', 'file_size' => strlen($jpeg)]]),
            str_contains($request->url(), '/file/bot') => \Illuminate\Support\Facades\Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']),
            default => \Illuminate\Support\Facades\Http::response(['ok' => true, 'result' => ['message_id' => 9]]),
        });
        $link = new \App\Models\TelegramLink;
        $link->forceFill(['user_id' => $this->shop->id, 'shop_id' => $this->shop->id, 'scope' => \App\Models\TelegramLink::SHOP_OWNER, 'chat_id' => '500', 'chat_type' => 'private', 'active' => true])->save();
        $this->fake->answers = [$this->answer()];
        $photo = fn (string $chat) => app(\App\Services\Telegram\TelegramInbox::class)->receive(['update_id' => random_int(1, PHP_INT_MAX), 'message' => [
            'chat' => ['id' => (int) $chat, 'type' => 'private'], 'from' => ['id' => (int) $chat], 'caption' => 'the 500 g one',
            'photo' => [['file_id' => 'small', 'width' => 90, 'height' => 60], ['file_id' => 'big', 'width' => 900, 'height' => 600]],
        ]]);

        $photo('500');
        $listing = AiListing::sole();
        $this->assertSame([$this->shop->id, $this->shop->id, 'the 500 g one'], [(int) $listing->seller_id, (int) $listing->user_id, $listing->note]);
        $this->assertCount(1, (array) $listing->photos);
        $this->assertNotSame(AiListing::FAILED, $listing->status);
        $this->assertNotEmpty($this->fake->sent, 'the photo was read');
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains($r->url(), '/getFile') && $r['file_id'] === 'big');
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === '500' && str_contains((string) $r['text'], 'Reading your photo for a new product in iruali Direct'));

        // A chat that is not a shop's (a customer, a stranger) starts nothing
        $photo('999');
        $this->assertSame(1, AiListing::count());
    }
}
