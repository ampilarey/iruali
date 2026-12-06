<?php

namespace Tests\Feature;

use App\Models\AiListing;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ai\AiSettings;
use App\Services\Ai\Assistant;
use App\Support\OwnShop;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeAssistant;
use Tests\TestCase;

/**
 * The listing helper, Part 4 (docs/AI_LISTING_BUILD.md): the description, tags and a Dhivehi draft are written
 * from what was read, and the admin who approves the product sees what the helper read and found.
 * Claude is never called (FakeAssistant).
 */
class ListingHelperWriteTest extends TestCase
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
        Setting::set(['own_shop_id' => $this->shop->id, 'ai_enabled' => 1]);
        OwnShop::flush();
        app(AiSettings::class)->setKey('claude', 'sk-ant-api03-test-key-abcdefghijklmnop');
        $this->category = Category::factory()->create(['status' => 'active']);
        $this->fake = FakeAssistant::make();
        $this->app->instance(Assistant::class, $this->fake);
    }

    /** The label has no brand or barcode, so the look-up is skipped: read, then write. */
    protected function read(array $over = []): array
    {
        return array_merge([
            'is_product' => true, 'problem' => '', 'name' => 'Coconut Oil 500 ml', 'brand' => '', 'model' => '', 'size' => '500 ml', 'variant' => '',
            'barcode' => '', 'ingredients' => '100% coconut oil', 'specifications' => '', 'origin' => 'Sri Lanka', 'warnings' => '',
            'weight_kg' => 0, 'category_id' => $this->category->id, 'restricted' => '', 'restricted_reason' => '', 'unsure' => [],
        ], $over);
    }

    protected function written(): array
    {
        return [
            'description_en' => "Pure coconut oil for cooking.\nSize: 500 ml\nIngredients: 100% coconut oil\nMade in: Sri Lanka",
            'tags' => ['coconut oil', 'Cooking Oil', 'coconut oil', 'sri lanka'],
            'name_dv' => 'ކާށިތެޔޮ 500 ml',
            'description_dv' => 'ކެއްކުމަށް ބޭނުންކުރާ ސާފު ކާށިތެޔޮ.',
        ];
    }

    protected function upload(): AiListing
    {
        $this->actingAs($this->shop)->post(route('seller.products.from-photos.store'), ['photos' => [UploadedFile::fake()->image('front.jpg', 600, 600)]])->assertRedirect();

        return AiListing::latest('id')->first();
    }

    protected function admin(string $role = 'admin'): User
    {
        $user = User::factory()->create(['two_factor_enabled' => true]);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)])->id);

        return $user;
    }

    public function test_the_description_tags_and_a_marked_dhivehi_draft_are_written(): void
    {
        Setting::set(['ai_write_dhivehi' => 1]); // an admin turned "Write a Dhivehi draft with every listing" on
        $this->fake->answers = [$this->read(), $this->written()];
        $listing = $this->upload();

        $this->assertSame(AiListing::READY, $listing->status);
        $fields = $listing->draft['fields'];
        $this->assertSame('Coconut Oil 500 ml', $fields['name_en'], 'the name stays as it was read');
        $this->assertStringStartsWith('Pure coconut oil for cooking.', $fields['description_en']);
        $this->assertSame(['coconut oil', 'cooking oil', 'sri lanka'], $fields['tags']);
        $this->assertSame('ކާށިތެޔޮ 500 ml', $fields['name_dv']);
        $this->assertSame(['dv', 'dv', 'written'], [$listing->draft['marks']['name_dv'], $listing->draft['marks']['description_dv'], $listing->draft['marks']['description_en']]);
        $this->assertStringContainsString('Write the Dhivehi name, description and key points too.', $this->fake->sent[1]['messages'][0]['content'][0]['text']);

        $this->actingAs($this->shop)->get(route('seller.products.create', ['ai_listing' => $listing->id]))->assertOk()
            ->assertSee('ކާށިތެޔޮ 500 ml')->assertSee('data-ai-mark="dv"', false)->assertSee('Draft: have a Dhivehi speaker check');

        $this->post(route('seller.products.store'), [
            'ai_listing' => $listing->id, 'ai_photos' => [0], 'name_en' => 'Coconut Oil 500 ml', 'name_dv' => 'ކާށިތެޔޮ 500 ml', 'sku' => 'OIL-500',
            'category_id' => $this->category->id, 'price' => 60, 'stock_quantity' => 5, 'reorder_point' => 1, 'has_variants' => 0,
        ])->assertSessionHasNoErrors();
        $this->assertSame(['coconut oil', 'cooking oil', 'sri lanka'], Product::where('sku', 'OIL-500')->sole()->tags);
    }

    public function test_dhivehi_is_written_with_the_sites_dhivehi_off_and_not_with_the_helpers_own_switch_off(): void
    {
        // By itself the helper writes no Dhivehi: the shop asks for it with "Translate to Dhivehi" on the form
        $this->fake->answers = [$this->read(), $this->written()];
        $this->assertArrayNotHasKey('name_dv', $this->upload()->draft['fields']);
        $this->fake->sent = [];

        // An admin turned it on: written whatever the site's own Dhivehi switch says
        Setting::set(['dhivehi_enabled' => 0, 'ai_write_dhivehi' => 1]);
        $this->fake->answers = [$this->read(), $this->written()];
        $this->assertSame('ކާށިތެޔޮ 500 ml', $this->upload()->draft['fields']['name_dv']);
        $this->fake->sent = [];

        Setting::set(['ai_write_dhivehi' => 0]);
        $this->fake->answers = [$this->read(), $this->written()];
        $listing = $this->upload();

        $this->assertStringContainsString('No Dhivehi', $this->fake->sent[1]['messages'][0]['content'][0]['text']);
        $this->assertArrayNotHasKey('name_dv', $listing->draft['fields']);
        $this->assertArrayNotHasKey('description_dv', $listing->draft['fields']);
    }

    public function test_an_unsure_reading_keeps_its_mark_and_a_failed_writing_keeps_the_label_draft(): void
    {
        $this->fake->answers = [$this->read(['unsure' => ['ingredients']]), $this->written()];
        $this->assertSame('unsure', $this->upload()->draft['marks']['description_en']);

        $this->fake->answers = [$this->read(), new \App\Services\Ai\AiUnavailable('The helper is busy just now. Try again in a minute.', retry: true)];
        $second = $this->upload();
        $this->assertSame(AiListing::READY, $second->status);
        $this->assertContains(['label' => 'Ingredients', 'value' => '100% coconut oil'], $second->draft['fields']['specs']);
        $this->assertSame('label', $second->draft['marks']['specs']);
    }

    public function test_the_admin_sees_what_was_read_and_found_for_a_helper_product_and_nobody_else_does(): void
    {
        $this->fake->answers = [$this->read(['restricted' => 'pork', 'restricted_reason' => 'Lard is listed.']), $this->written()];
        $listing = $this->upload();
        $listing->update(['found' => ['facts' => [['field' => 'how_to_use', 'value' => 'Melt before use.', 'url' => 'https://maker.test/oil']], 'maker_url' => 'https://maker.test/oil', 'maker_photos' => [], 'differences' => [['field' => 'origin', 'label' => 'Sri Lanka', 'web' => 'India', 'url' => 'https://shop.test/oil']], 'sources' => [], 'skipped' => null]]);
        $this->actingAs($this->shop)->post(route('seller.products.store'), [
            'ai_listing' => $listing->id, 'ai_photos' => [0], 'name_en' => 'Coconut Oil 500 ml', 'sku' => 'OIL-500',
            'category_id' => $this->category->id, 'price' => 60, 'stock_quantity' => 5, 'reorder_point' => 1, 'has_variants' => 0,
        ])->assertSessionHasNoErrors();
        $product = Product::where('sku', 'OIL-500')->sole();
        $ordinary = Product::factory()->create(['seller_id' => $this->shop->id]);

        $admin = $this->admin();
        $this->actingAs($admin)->withSession(['2fa_passed' => true])->get(route('admin.products'))->assertOk()
            ->assertSee(route('admin.listing-helper.product', $product), false)->assertDontSee(route('admin.listing-helper.product', $ordinary), false);
        $this->actingAs($admin)->withSession(['2fa_passed' => true])->get(route('admin.listing-helper.product', $product))->assertOk()
            ->assertSee('data-helper-panel', false)->assertSee('Restricted: pork.')->assertSee('Melt before use.')->assertSee('https://maker.test/oil', false)
            ->assertSee('data-differences', false)->assertSee('100% coconut oil')->assertSee('data-photo-from="shop"', false);
        $this->actingAs($admin)->withSession(['2fa_passed' => true])->get(route('admin.listing-helper.photo', [$listing, 0]))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->actingAs($admin)->withSession(['2fa_passed' => true])->get(route('admin.listing-helper.product', $ordinary))->assertNotFound();

        // Not for the shop, and not for staff who may approve products but are not admins
        $this->actingAs($this->shop)->get(route('admin.listing-helper.product', $product))->assertStatus(403);
        $this->actingAs($this->admin('support'))->withSession(['2fa_passed' => true])->get(route('admin.listing-helper.product', $product))->assertForbidden();
    }
}
