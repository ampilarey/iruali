<?php

namespace Tests\Feature;

use App\Models\AiListing;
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
 * The fuller product page, Part 5 (docs/PRODUCT_PAGE_BUILD.md): the listing helper fills key points,
 * specification rows and box items instead of putting everything into the description. Each row keeps where it
 * came from, the label beats the web row by row, and a row that cannot be traced never reaches the form.
 * Claude and Google are never called (FakeAssistant).
 */
class ListingHelperFormatTest extends TestCase
{
    use RefreshDatabase;

    protected const MAKER = 'https://www.philips.test/gc1740';

    protected const SHOP_PAGE = 'https://shop.example.test/philips-gc1740';

    protected FakeAssistant $fake;

    protected User $shop;

    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        Notification::fake();
        Http::fake(['*' => Http::response('', 404)]);
        config(['ai.keys.claude' => null, 'ai.keys.gemini' => null]);
        SafeHttp::resolveUsing(fn (string $host) => ['93.184.216.34']);

        $this->shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'iruali Direct', 'onboarding_completed_at' => now(), 'auto_approve_listings' => true]);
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
            'variant' => '', 'barcode' => '', 'ingredients' => '', 'specifications' => '', 'origin' => 'Indonesia', 'warnings' => '',
            'weight_kg' => 0, 'category_id' => $this->category->id, 'restricted' => '', 'restricted_reason' => '', 'unsure' => [],
        ], $over);
    }

    /** The look-up: the search's pages, then the facts shaped from them. */
    protected function lookedUp(array $facts): void
    {
        $this->fake->searches = [['text' => 'The maker page lists 2000 W and a 200 ml tank.', 'sources' => [
            ['url' => self::MAKER, 'title' => 'GC1740 Steam iron | Philips'],
            ['url' => self::SHOP_PAGE, 'title' => 'Philips GC1740'],
        ]]];
        $this->fake->answers[] = ['found' => true, 'maker_url' => '', 'facts' => $facts];
    }

    protected function facts(): array
    {
        return [
            ['field' => 'specifications', 'value' => '2000 W, 200 ml water tank', 'url' => self::MAKER],
            ['field' => 'in_the_box', 'value' => 'Steam iron; measuring cup', 'url' => self::MAKER],
        ];
    }

    protected function written(array $over = []): array
    {
        return array_merge([
            'description_en' => "A light steam iron for everyday clothes.\n- Non-stick soleplate",
            'highlights' => ['2000 W for quick heating', '200 ml water tank', '2000 W for quick heating'],
            'specs' => [
                ['label' => 'Power', 'value' => '2000 W', 'from' => self::MAKER],
                ['label' => 'Capacity', 'value' => '200 ml', 'from' => self::MAKER],
                ['label' => 'Model number', 'value' => 'GC1740', 'from' => 'label'],
                ['label' => 'Country of origin', 'value' => 'China', 'from' => self::MAKER],
                ['label' => 'Country of origin', 'value' => 'Indonesia', 'from' => 'label'],
                ['label' => 'Warranty', 'value' => '2 years', 'from' => 'https://made-up.example/never-searched'],
                ['label' => 'Colour', 'value' => 'Blue', 'from' => ''],
            ],
            'in_the_box' => [
                ['item' => 'Steam iron', 'from' => self::MAKER],
                ['item' => 'Measuring cup', 'from' => self::MAKER],
                ['item' => 'Free gift', 'from' => 'https://made-up.example/never-searched'],
            ],
            'tags' => ['steam iron', 'philips'],
            'name_dv' => 'ފިލިޕްސް ސްޓީމް އަޔަން GC1740',
            'description_dv' => 'ފަސޭހަ ސްޓީމް އަޔަނެއް.',
            'highlights_dv' => ['2000 W', '200 ml ފެން ޓޭންކް'],
        ], $over);
    }

    protected function upload(): AiListing
    {
        $this->actingAs($this->shop)->post(route('seller.products.from-photos.store'), ['photos' => [UploadedFile::fake()->image('front.jpg', 600, 600)]])->assertRedirect();

        return AiListing::latest('id')->first();
    }

    public function test_a_draft_fills_key_points_specification_rows_and_box_items_on_the_form(): void
    {
        $this->fake->answers = [$this->read()];
        $this->lookedUp($this->facts());
        $this->fake->answers[] = $this->written();
        $listing = $this->upload();

        $this->assertSame(AiListing::READY, $listing->status);
        $fields = $listing->draft['fields'];
        $this->assertSame(['2000 W for quick heating', '200 ml water tank'], $fields['highlights']['en']);
        $this->assertSame(['Steam iron', 'Measuring cup'], $fields['in_the_box']['en']);
        $this->assertSame('web', $listing->draft['marks']['in_the_box']);
        $this->assertSame([
            ['label' => 'Model number', 'value' => 'GC1740'],
            ['label' => 'Country of origin', 'value' => 'Indonesia'],
            ['label' => 'Power', 'value' => '2000 W'],
            ['label' => 'Capacity', 'value' => '200 ml'],
        ], $fields['specs']);
        $this->assertSame([['from' => 'label'], ['from' => 'label'], ['from' => 'web', 'url' => self::MAKER], ['from' => 'web', 'url' => self::MAKER]], $listing->draft['spec_sources']);
        $this->assertSame('web', $listing->draft['marks']['specs']);
        $this->assertStringNotContainsString('2000 W', $fields['description_en'], 'the overview does not repeat the specifications');
        // The writer is asked for the new boxes, with the found facts' pages to cite
        $this->assertSame(['description_en', 'highlights', 'specs', 'in_the_box', 'tags', 'name_dv', 'description_dv', 'highlights_dv'], array_keys(\App\Services\Ai\ListingWriter::schema()['properties']));
        $this->assertStringContainsString(self::MAKER, $this->fake->sent[2]['messages'][0]['content'][0]['text']);

        $form = $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()
            ->assertSee('value="2000 W for quick heating"', false)
            ->assertSee('value="Measuring cup"', false)
            ->assertSee('value="Model number"', false)->assertSee('value="GC1740"', false)
            ->assertSee('value="Power"', false)->assertSee('value="2000 W"', false)
            ->assertSee('data-ai-mark="web"', false);
        $html = $form->getContent();
        $this->assertMatchesRegularExpression('/id="price"[^>]*value=""/', $html);
        $this->assertMatchesRegularExpression('/id="stock_quantity"[^>]*value=""/', $html);
    }

    public function test_a_web_row_is_dropped_when_the_label_gives_the_same_label_and_the_difference_is_listed(): void
    {
        $this->fake->answers = [$this->read()];
        $this->lookedUp($this->facts());
        $this->fake->answers[] = $this->written();
        $listing = $this->upload();

        $this->assertNotContains(['label' => 'Country of origin', 'value' => 'China'], $listing->draft['fields']['specs']);
        $this->assertSame([['field' => 'specifications', 'name' => 'Country of origin', 'label' => 'Indonesia', 'web' => 'China', 'url' => self::MAKER]], $listing->draft['differences']);

        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()
            ->assertSee('data-ai-differences', false)->assertSee('"China"', false);
    }

    public function test_a_row_whose_page_was_not_in_the_search_results_never_reaches_the_form(): void
    {
        $this->fake->answers = [$this->read()];
        $this->lookedUp([
            ['field' => 'specifications', 'value' => '2000 W', 'url' => self::MAKER],
            ['field' => 'in_the_box', 'value' => 'Iron, free kettle', 'url' => 'https://made-up.example/never-searched'],
            ['field' => 'other', 'value' => 'Lifetime warranty', 'url' => 'https://made-up.example/never-searched'],
        ]);
        $this->fake->answers[] = $this->written();
        $listing = $this->upload();

        $draft = json_encode($listing->draft);
        $this->assertStringNotContainsString('Lifetime warranty', $draft);
        $this->assertStringNotContainsString('free kettle', $draft);
        $this->assertStringNotContainsString('2 years', $draft, 'a writer row citing an unknown page is dropped');
        $this->assertStringNotContainsString('Blue', $draft, 'a writer row citing nothing is dropped');
        $this->assertStringNotContainsString('Free gift', $draft);
        $this->assertArrayNotHasKey('in_the_box', $listing->draft['fields'], 'no box fact from a searched page, so no box items');

        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()
            ->assertDontSee('Lifetime warranty')->assertDontSee('2 years')->assertDontSee('Free gift');
    }

    public function test_with_the_writer_failing_the_labels_facts_still_arrive_as_specification_rows(): void
    {
        $this->fake->answers = [$this->read(['size' => '200 ml', 'variant' => 'Blue', 'warnings' => 'Hot surface', 'unsure' => ['warnings']])];
        $this->lookedUp($this->facts());
        $this->fake->answers[] = new AiUnavailable('The helper is busy just now. Try again in a minute.', retry: true);
        $listing = $this->upload();

        $this->assertSame(AiListing::READY, $listing->status);
        $this->assertSame([
            ['label' => 'Size', 'value' => '200 ml'],
            ['label' => 'Variety', 'value' => 'Blue'],
            ['label' => 'Model number', 'value' => 'GC1740'],
            ['label' => 'Country of origin', 'value' => 'Indonesia'],
            ['label' => 'Warnings', 'value' => 'Hot surface'],
            ['label' => 'Specifications', 'value' => '2000 W, 200 ml water tank'],
        ], $listing->draft['fields']['specs']);
        $this->assertSame(['from' => 'unsure'], $listing->draft['spec_sources'][4]);
        $this->assertSame(['from' => 'web', 'url' => self::MAKER], $listing->draft['spec_sources'][5]);
        $this->assertSame('unsure', $listing->draft['marks']['specs'], 'one hard-to-read fact marks the section');
        $this->assertSame(['Steam iron', 'measuring cup'], $listing->draft['fields']['in_the_box']['en']);
        $this->assertArrayNotHasKey('description_en', $listing->draft['fields'], 'nothing goes into the description any more');

        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()
            ->assertSee('value="Hot surface"', false)->assertSee('data-ai-mark="unsure"', false);
    }

    public function test_a_fact_too_long_for_a_row_stays_whole_in_the_description(): void
    {
        $ingredients = 'Wheat flour, '.str_repeat('sugar, palm oil, ', 25).'may contain traces of peanuts.';
        $this->assertGreaterThan(300, mb_strlen($ingredients));

        // The writer fails: the long fact is under its own heading, not cut off in a row
        $this->fake->answers = [$this->read(['brand' => '', 'model' => '', 'ingredients' => $ingredients]), new AiUnavailable('The helper is busy just now. Try again in a minute.', retry: true)];
        $failed = $this->upload();
        $this->assertSame("## Ingredients\n".$ingredients, $failed->draft['fields']['description_en']);
        $this->assertNotContains('Ingredients', array_column($failed->draft['fields']['specs'], 'label'));
        $this->assertSame('label', $failed->draft['marks']['description_en']);

        // The writer answers: its overview first, the long fact kept whole under it, and its own cut-down row refused
        $this->fake->answers = [$this->read(['brand' => '', 'model' => '', 'ingredients' => $ingredients]), $this->written([
            'description_en' => 'Crisp biscuits.',
            'specs' => [['label' => 'Ingredients', 'value' => $ingredients, 'from' => 'label'], ['label' => 'Country of origin', 'value' => 'Indonesia', 'from' => 'label']],
            'in_the_box' => [],
        ])];
        $written = $this->upload();
        $this->assertSame("Crisp biscuits.\n\n## Ingredients\n".$ingredients, $written->draft['fields']['description_en']);
        $this->assertSame([['label' => 'Country of origin', 'value' => 'Indonesia']], $written->draft['fields']['specs']);
        $this->assertStringContainsString('traces of peanuts', $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $written->id]))->assertOk()->getContent());
    }

    public function test_a_web_fact_the_writer_left_out_is_kept(): void
    {
        $this->fake->answers = [$this->read()];
        $this->lookedUp($this->facts());
        $this->fake->answers[] = $this->written(['specs' => [['label' => 'Model number', 'value' => 'GC1740', 'from' => 'label']]]);
        $listing = $this->upload();

        $this->assertContains(['label' => 'Specifications', 'value' => '2000 W, 200 ml water tank'], $listing->draft['fields']['specs']);
        $this->assertContains(['from' => 'web', 'url' => self::MAKER], $listing->draft['spec_sources']);
        $this->assertContains(['label' => 'Country of origin', 'value' => 'Indonesia'], $listing->draft['fields']['specs']);
        $this->assertSame('web', $listing->draft['marks']['specs']);
    }

    public function test_dhivehi_key_points_only_while_dhivehi_is_on(): void
    {
        $this->fake->answers = [$this->read()];
        $this->lookedUp($this->facts());
        $this->fake->answers[] = $this->written();
        $on = $this->upload();
        $this->assertSame(['2000 W', '200 ml ފެން ޓޭންކް'], $on->draft['fields']['highlights']['dv']);
        $this->assertSame('dv', $on->draft['marks']['highlights_dv']);
        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $on->id]))->assertOk()->assertSee('value="200 ml ފެން ޓޭންކް"', false);

        Setting::set(['dhivehi_enabled' => 0]);
        $this->fake->answers = [$this->read()];
        $this->lookedUp($this->facts());
        $this->fake->answers[] = $this->written();
        $off = $this->upload();
        $this->assertArrayNotHasKey('dv', $off->draft['fields']['highlights']);
        $this->assertArrayNotHasKey('highlights_dv', $off->draft['marks']);
    }

    public function test_the_saved_product_still_waits_for_an_admin_who_sees_where_each_row_came_from(): void
    {
        $this->fake->answers = [$this->read()];
        $this->lookedUp($this->facts());
        $this->fake->answers[] = $this->written();
        $listing = $this->upload();

        $this->actingAs($this->shop)->post(route('seller.products.store'), [
            'ai_listing' => $listing->id, 'ai_photos' => [0],
            'name_en' => 'Philips Steam Iron GC1740', 'sku' => 'GC-1740', 'category_id' => $this->category->id,
            'price' => 450, 'stock_quantity' => 3, 'reorder_point' => 1, 'has_variants' => 0,
            'specs' => $listing->draft['fields']['specs'],
            'highlights' => $listing->draft['fields']['highlights'],
            'in_the_box' => $listing->draft['fields']['in_the_box'],
        ])->assertSessionHasNoErrors();

        $product = Product::where('sku', 'GC-1740')->sole();
        $this->assertFalse((bool) $product->is_active, 'a helper product waits for an admin even in a trusted shop');
        $this->assertSame('2000 W', collect($product->specs)->firstWhere('label', 'Power')['value']);
        $this->assertSame(['Steam iron', 'Measuring cup'], $product->in_the_box['en']);

        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->withSession(['2fa_passed' => true])->get(route('admin.listing-helper.product', $product))->assertOk()
            ->assertSee('data-helper-specs', false)
            ->assertSee('data-spec-from="web"', false)->assertSee('data-spec-from="label"', false)
            ->assertSee(self::MAKER, false)
            ->assertSee('data-helper-highlights', false)->assertSee('data-helper-in-the-box', false)
            ->assertSee('label "Indonesia", web "China"', false);
    }
}
