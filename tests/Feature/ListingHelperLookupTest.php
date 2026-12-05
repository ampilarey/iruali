<?php

namespace Tests\Feature;

use App\Models\AiListing;
use App\Models\AiUsage;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ai\AiSettings;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Assistant;
use App\Support\OwnShop;
use App\Support\SafeHttp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeAssistant;
use Tests\TestCase;

/**
 * The listing helper, Part 3 (docs/AI_LISTING_BUILD.md): after the label is read, the product is looked up
 * online. Facts keep their page, a page the search did not return is dropped, the label beats the web, and
 * the maker's photos come only from the maker's page and only with the shop's tick. Claude is never called.
 */
class ListingHelperLookupTest extends TestCase
{
    use RefreshDatabase;

    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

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
        SafeHttp::resolveUsing(fn (string $host) => $host === 'intranet.test' ? ['10.0.0.5'] : ['93.184.216.34']);

        $this->shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'iruali Direct', 'onboarding_completed_at' => now()]);
        $this->shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        Setting::set(['own_shop_id' => $this->shop->id, 'ai_enabled' => 1]);
        OwnShop::flush();
        app(AiSettings::class)->setKey('claude', 'sk-ant-api03-test-key-abcdefghijklmnop');
        $this->category = Category::factory()->create(['status' => 'active']);

        $this->fake = FakeAssistant::make();
        $this->app->instance(Assistant::class, $this->fake);
    }

    protected function tearDown(): void
    {
        SafeHttp::resolveUsing(null);
        parent::tearDown();
    }

    protected function read(array $over = []): array
    {
        return array_merge([
            'is_product' => true, 'problem' => '', 'name' => 'Philips Steam Iron GC1740', 'brand' => 'Philips', 'model' => 'GC1740', 'size' => '',
            'variant' => '', 'barcode' => '', 'ingredients' => '', 'specifications' => '', 'origin' => 'China', 'warnings' => '',
            'weight_kg' => 0, 'category_id' => $this->category->id, 'restricted' => '', 'restricted_reason' => '', 'unsure' => [],
        ], $over);
    }

    protected function search(): array
    {
        return ['text' => 'The maker page lists 2000 W and a 200 ml tank.', 'sources' => [
            ['url' => 'https://www.philips.test/gc1740', 'title' => 'GC1740 Steam iron | Philips'],
            ['url' => 'https://shop.example.test/philips-gc1740', 'title' => 'Philips GC1740'],
        ]];
    }

    protected function shaped(array $facts, string $maker = 'https://www.philips.test/gc1740'): array
    {
        return ['found' => true, 'maker_url' => $maker, 'facts' => $facts];
    }

    protected function upload(): AiListing
    {
        $this->actingAs($this->shop)->post(route('seller.products.from-photos.store'), ['photos' => [UploadedFile::fake()->image('front.jpg', 600, 600)]])->assertRedirect();

        return AiListing::latest('id')->first();
    }

    public function test_facts_keep_their_page_and_a_page_the_search_did_not_return_is_dropped(): void
    {
        Http::fake(['www.philips.test/*' => Http::response('<html><head><title>x</title></head><body></body></html>', 200, ['Content-Type' => 'text/html'])]);
        $this->fake->answers = [$this->read(), $this->shaped([
            ['field' => 'specifications', 'value' => '2000 W, 200 ml water tank', 'url' => 'https://www.philips.test/gc1740'],
            ['field' => 'in_the_box', 'value' => 'Iron, measuring cup', 'url' => 'https://made-up.example/never-searched'],
            ['field' => 'nonsense', 'value' => 'x', 'url' => 'https://www.philips.test/gc1740'],
        ])];
        $this->fake->searches = [$this->search()];

        $listing = $this->upload();

        $this->assertSame(AiListing::READY, $listing->status);
        $this->assertCount(1, $this->fake->searched);
        $this->assertStringContainsString('GC1740', $this->fake->searched[0]);
        $this->assertSame([['field' => 'specifications', 'value' => '2000 W, 200 ml water tank', 'url' => 'https://www.philips.test/gc1740']], $listing->found['facts']);
        $this->assertSame('https://www.philips.test/gc1740', $listing->found['maker_url']);
        // The web's facts go to the specification rows (Product page Part 5), with their page, not to the description
        $this->assertContains(['label' => 'Specifications', 'value' => '2000 W, 200 ml water tank'], $listing->draft['fields']['specs']);
        $this->assertContains(['from' => 'web', 'url' => 'https://www.philips.test/gc1740'], $listing->draft['spec_sources']);
        $this->assertStringNotContainsString('measuring cup', json_encode($listing->draft['fields']));
        $this->assertArrayNotHasKey('in_the_box', $listing->draft['fields']);
        $this->assertSame('web', $listing->draft['marks']['specs']);

        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()
            ->assertSee('data-spec-source="web"', false)->assertSee('data-ai-web', false)->assertSee('https://www.philips.test/gc1740', false);

        // Every step's tokens are kept: the read, the search (with its searches), the shaping call and the writing (Part 4)
        $this->assertSame(['read', 'lookup', 'lookup', 'write'], AiUsage::orderBy('id')->pluck('step')->all());
        $this->assertSame(3, (int) AiUsage::where('step', 'lookup')->sum('searches'));
    }

    public function test_the_look_up_can_be_switched_off_for_every_shop_or_for_one(): void
    {
        // Off for every shop: nothing is searched, and the draft is made from the label alone
        Setting::set(['ai_web_lookup' => 0]);
        $this->fake->answers = [$this->read()];
        $this->fake->searches = [$this->search()];
        $listing = $this->upload();
        $this->assertSame(AiListing::READY, $listing->status);
        $this->assertCount(0, $this->fake->searched);
        $this->assertNull($listing->found);

        // On for this shop alone
        $this->shop->forceFill(['ai_web_lookup' => true])->save();
        $this->fake->answers = [$this->read(), $this->shaped([])];
        $this->fake->searches = [$this->search()];
        $this->upload();
        $this->assertCount(1, $this->fake->searched);

        // On for every shop, off for this one
        Setting::set(['ai_web_lookup' => 1]);
        $this->shop->forceFill(['ai_web_lookup' => false])->save();
        $this->fake->answers = [$this->read()];
        $this->upload();
        $this->assertCount(1, $this->fake->searched, 'no new search');
    }

    public function test_the_label_wins_and_the_difference_is_listed(): void
    {
        Http::fake(['*' => Http::response('', 404)]);
        $this->fake->answers = [$this->read(['origin' => 'Indonesia']), $this->shaped([
            ['field' => 'origin', 'value' => 'China', 'url' => 'https://shop.example.test/philips-gc1740'],
        ], '')];
        $this->fake->searches = [$this->search()];

        $listing = $this->upload();

        $this->assertSame([], $listing->found['facts']);
        $this->assertSame([['field' => 'origin', 'label' => 'Indonesia', 'web' => 'China', 'url' => 'https://shop.example.test/philips-gc1740']], $listing->found['differences']);
        $this->assertContains(['label' => 'Country of origin', 'value' => 'Indonesia'], $listing->draft['fields']['specs']);
        $this->assertStringNotContainsString('China', json_encode($listing->draft['fields']));
        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertSee('data-ai-differences', false);
    }

    public function test_the_makers_photos_are_used_only_with_the_tick_and_the_rest_are_deleted(): void
    {
        $page = '<html><head><script type="application/ld+json">{"@type":"Product","name":"GC1740","image":["https://www.philips.test/img/a.png","https://www.philips.test/img/b.png"]}</script></head><body></body></html>';
        Http::fake([
            'www.philips.test/gc1740' => Http::response($page, 200, ['Content-Type' => 'text/html']),
            'www.philips.test/img/*' => Http::response(base64_decode(self::PNG), 200, ['Content-Type' => 'image/png']),
        ]);
        $nothing = ['description_en' => '', 'tags' => [], 'name_dv' => '', 'description_dv' => '']; // the writing step (Part 4)
        $this->fake->answers = [$this->read(), $this->shaped([]), $nothing, $this->read(), $this->shaped([]), $nothing];
        $this->fake->searches = [$this->search(), $this->search()];
        $category = $this->category->id;
        $save = fn (AiListing $l, string $sku, array $extra) => $this->actingAs($this->shop)->post(route('seller.products.store'), [
            'ai_listing' => $l->id, 'ai_photos' => [0], 'name_en' => 'Steam iron', 'sku' => $sku, 'category_id' => $category,
            'price' => 300, 'stock_quantity' => 3, 'reorder_point' => 1, 'has_variants' => 0,
        ] + $extra)->assertSessionHasNoErrors();

        // Ticked photos, but no "I am allowed" tick: the shop is told and nothing is saved; with none ticked, none
        // is used and both are deleted
        $first = $this->upload();
        $this->assertCount(2, $first->found['maker_photos']);
        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $first->id]))->assertSee('data-ai-web-photos', false)->assertSee('name="ai_photos_allowed"', false);
        $this->post(route('seller.products.store'), ['ai_listing' => $first->id, 'ai_photos' => [0], 'name_en' => 'Steam iron', 'sku' => 'IRON-0', 'category_id' => $category,
            'price' => 300, 'stock_quantity' => 3, 'reorder_point' => 1, 'has_variants' => 0, 'ai_web_photos' => [0, 1]])->assertSessionHasErrors('ai_photos_allowed');
        $this->assertSame(0, Product::where('sku', 'IRON-0')->count());
        $save($first, 'IRON-1', []);
        $this->assertSame(1, Product::where('sku', 'IRON-1')->sole()->images()->count());
        foreach ($first->found['maker_photos'] as $path) {
            Storage::disk('public')->assertMissing($path);
        }

        // With the tick: the chosen one is added after the shop's own photo, the other is deleted
        $second = $this->upload();
        [$a, $b] = $second->found['maker_photos'];
        $save($second, 'IRON-2', ['ai_web_photos' => [1], 'ai_photos_allowed' => 1]);
        $product = Product::where('sku', 'IRON-2')->sole();
        $this->assertSame(2, $product->images()->count());
        $this->assertTrue($product->images()->where('url', Storage::url($b))->exists());
        Storage::disk('public')->assertExists($b);
        Storage::disk('public')->assertMissing($a);
    }

    public function test_a_private_address_for_the_makers_page_is_refused(): void
    {
        Http::fake();
        $this->fake->answers = [$this->read(), $this->shaped([], 'http://intranet.test/gc1740')];
        $this->fake->searches = [['text' => 'Found it.', 'sources' => [['url' => 'http://intranet.test/gc1740', 'title' => 'GC1740']]]];

        $listing = $this->upload();

        $this->assertSame([], $listing->found['maker_photos']);
        Http::assertNothingSent();
    }

    public function test_a_failed_look_up_still_gives_the_label_draft(): void
    {
        $this->fake->answers = [$this->read()];
        $this->fake->searches = [new AiUnavailable('The helper is busy just now. Try again in a minute.', retry: true)];

        $listing = $this->upload();

        $this->assertSame(AiListing::READY, $listing->status);
        $this->assertSame('failed', $listing->found['skipped']);
        $this->assertSame('Philips Steam Iron GC1740', $listing->draft['fields']['name_en']);
        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()->assertSee('data-ai-not-looked-up', false);
    }

    public function test_with_gemini_picked_and_no_claude_key_the_look_up_is_skipped_without_an_error(): void
    {
        app(AiSettings::class)->setKey('claude', '');
        app(AiSettings::class)->setKey('gemini', 'AIzaSyTESTGEMINIKEY-1234567890abcdefWXYZ');
        Setting::set(['ai_service' => 'gemini']);
        $text = json_encode($this->read());
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => $text]]]]], 'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200]])]);

        $listing = $this->upload();

        $this->assertSame(AiListing::READY, $listing->status);
        $this->assertNull($listing->found);
        $this->assertSame([], $this->fake->searched);
        $this->assertSame('Philips Steam Iron GC1740', $listing->draft['fields']['name_en']);
        $this->assertSame(['gemini', 'gemini'], AiUsage::pluck('service')->all());
    }
}
