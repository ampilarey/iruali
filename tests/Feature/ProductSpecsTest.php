<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductChangeRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\ProductCsvService;
use App\Support\ProductSpecs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * A fuller product page, Part 1 (docs/PRODUCT_PAGE_BUILD.md): specifications a shop fills in, shown first in
 * the Specs table, reviewed on a live product, searched, compared, copied and carried by the CSV.
 */
class ProductSpecsTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('public');
        $this->shop = $this->staffedShop('Reef Goods', ['onboarding_completed_at' => now()]);
        $this->category = Category::factory()->create(['status' => 'active', 'slug' => 'kitchen']);
    }

    protected function liveProduct(array $attributes = []): Product
    {
        return Product::factory()->create(array_merge([
            'seller_id' => $this->shop->id, 'category_id' => $this->category->id, 'name' => ['en' => 'Olive Oil'], 'description' => ['en' => 'Cold pressed.'],
            'sku' => 'OIL-1', 'price' => 120, 'compare_price' => null, 'stock_quantity' => 10, 'reorder_point' => 5, 'brand' => null, 'weight' => 1.2,
            'is_active' => true, 'approved_at' => now()->subWeek(),
        ], $attributes))->fresh();
    }

    protected function form(Product $product, array $changes = []): array
    {
        return array_merge([
            'name_en' => $product->getTranslation('name', 'en', false), 'description_en' => $product->getTranslation('description', 'en', false),
            'sku' => $product->sku, 'category_id' => $product->category_id, 'price' => $product->price, 'stock_quantity' => $product->stock_quantity,
            'reorder_point' => $product->reorder_point, 'brand' => $product->brand, 'weight' => $product->weight, 'has_variants' => 0,
        ], $changes);
    }

    protected function admin(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);

        return $user;
    }

    public function test_a_less_than_sign_is_text_not_a_tag_and_helper_labels_are_translated(): void
    {
        $this->assertSame('Under <5 kg', \App\Support\ProductSpecs::text('Under <5 kg', 300));
        $this->assertSame('5<6 and 7>3', \App\Support\ProductSpecs::text('5<6 and 7>3', 300));
        $this->assertSame('Store below <25°C', \App\Services\Ai\ListingReader::text('Store below <25°C', 300));
        $this->assertSame('alert(1) bold', \App\Support\ProductSpecs::text('<script>alert(1)</script> <b>bold</b><!-- hidden -->', 300));
        $this->assertSame([['label' => 'Net weight', 'value' => '<5 kg']], \App\Support\ProductSpecs::clean([['label' => 'Net weight', 'value' => '<5 kg']]));

        // A colon in a label does not break the CSV cell
        $cell = \App\Support\ProductSpecs::toCell([['label' => 'Size: outer', 'value' => '10:20 cm']]);
        $this->assertSame([['label' => 'Size - outer', 'value' => '10:20 cm']], \App\Support\ProductSpecs::fromCell($cell));

        app()->setLocale('dv');
        $this->assertSame(__('Warnings'), \App\Support\ProductSpecs::label('Warnings'));
        $this->assertNotSame('Warnings', \App\Support\ProductSpecs::label('warnings'));
        $this->assertSame('My own label', \App\Support\ProductSpecs::label('My own label'));
    }

    public function test_rows_are_saved_cleaned(): void
    {
        $rows = [
            ['label' => ' Capacity ', 'value' => ' 1  L '],
            ['label' => '', 'value' => ''],
            ['label' => 'Material', 'value' => ''],
            ['label' => 'capacity', 'value' => '2 L'],
            ['label' => '<b>Power</b>', 'value' => "2000\x07 W"],
        ];
        $this->actingAs($this->shop)->post(route('seller.products.store'), $this->form(new Product(['stock_quantity' => 0, 'reorder_point' => 5]), [
            'name_en' => 'Kettle', 'sku' => 'KET-1', 'category_id' => $this->category->id, 'price' => 300, 'stock_quantity' => 2, 'specs' => $rows,
        ]))->assertSessionHasNoErrors();

        $this->assertSame([['label' => 'Capacity', 'value' => '1 L'], ['label' => 'Power', 'value' => '2000 W']], Product::where('sku', 'KET-1')->sole()->specs);
        $this->assertCount(ProductSpecs::MAX_ROWS, ProductSpecs::clean(array_map(fn ($i) => ['label' => 'Row '.$i, 'value' => 'x'], range(1, 60))));
    }

    public function test_a_product_with_none_looks_as_before_and_the_shops_rows_come_first_without_a_repeated_label(): void
    {
        $plain = $this->liveProduct();
        $page = $this->get(route('products.show', $plain))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<th scope="row"[^>]*>SKU</th>\s*<td[^>]*>OIL-1</td>#', $page);
        $this->assertStringContainsString('1.2 kg', $page);

        $withSpecs = $this->liveProduct(['sku' => 'OIL-2', 'specs' => [['label' => 'Capacity', 'value' => '1 L'], ['label' => 'Weight', 'value' => '1.1 kg with bottle'], ['label' => 'Use', 'value' => 'Salads & frying'], ['label' => 'Pressing', 'value' => '<script>alert(1)</script>']]]);
        $page = $this->get(route('products.show', $withSpecs))->assertOk()->getContent();
        preg_match('#<section id="specs".*?</section>#s', $page, $table);
        $this->assertMatchesRegularExpression('#Capacity.*1 L.*Weight.*1.1 kg with bottle.*Pressing.*SKU#s', $table[0]);
        $this->assertStringNotContainsString('1.2 kg', $table[0], "the shop's Weight replaces the computed one");
        $this->assertStringContainsString('Salads &amp; frying', $table[0]);
        // A row saved with markup by some other way than the form is still shown as plain text
        $this->assertStringNotContainsString('<script>alert(1)</script>', $page);
        $this->assertStringContainsString('<td class="px-4 py-2.5 text-dark">alert(1)</td>', $page);
        // Search engines get them too
        $this->assertStringContainsString('"additionalProperty"', $page);
    }

    public function test_an_edit_to_a_live_products_specifications_waits_for_review(): void
    {
        $product = $this->liveProduct(['specs' => [['label' => 'Capacity', 'value' => '1 L'], ['label' => 'Origin', 'value' => 'Spain']]]);

        $this->actingAs($this->shop)->put(route('seller.products.update', $product), $this->form($product, ['specs' => [
            ['label' => 'Capacity', 'value' => '1.5 L'], ['label' => 'Acidity', 'value' => '0.3%'],
        ]]))->assertSessionHasNoErrors();

        $this->assertSame('1 L', $product->fresh()->specs[0]['value'], 'shoppers keep the approved rows');
        $change = ProductChangeRequest::sole();
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.product-changes.show', $change))->assertOk()
            ->assertSee('Specification: Capacity')->assertSee('1.5 L')->assertSee('Specification: Acidity')->assertSee('Specification: Origin');

        $this->actingAs($admin)->post(route('admin.product-changes.approve', $change))->assertRedirect();
        $this->assertSame([['label' => 'Capacity', 'value' => '1.5 L'], ['label' => 'Acidity', 'value' => '0.3%']], $product->fresh()->specs);

        // Rejected: the rows stay as they were
        $this->actingAs($this->shop)->put(route('seller.products.update', $product), $this->form($product->fresh(), ['specs' => [['label' => 'Capacity', 'value' => '5 L']]]));
        $second = ProductChangeRequest::where('status', ProductChangeRequest::PENDING)->sole();
        $this->actingAs($admin)->post(route('admin.product-changes.reject', $second), ['reason' => 'Check the size.'])->assertRedirect();
        $this->assertSame('1.5 L', $product->fresh()->specs[0]['value']);

        // Saving the form unchanged makes no edit
        $this->actingAs($this->shop)->put(route('seller.products.update', $product), $this->form($product->fresh(), ['specs' => $product->fresh()->specs]));
        $this->assertSame(0, ProductChangeRequest::where('status', ProductChangeRequest::PENDING)->count());
    }

    public function test_duplicate_search_and_compare_use_them(): void
    {
        $product = $this->liveProduct(['specs' => [['label' => 'Capacity', 'value' => '1.5 litres'], ['label' => 'Origin', 'value' => 'Spain']]]);
        $other = $this->liveProduct(['sku' => 'OIL-9', 'name' => ['en' => 'Sunflower Oil'], 'specs' => [['label' => 'capacity', 'value' => '2 litres'], ['label' => 'Smoke point', 'value' => '230 °C']]]);

        $this->actingAs($this->shop)->post(route('seller.products.duplicate', $product))->assertRedirect();
        $this->assertSame($product->specs, Product::where('id', '!=', $product->id)->where('id', '!=', $other->id)->sole()->specs);

        $this->assertStringContainsString('1.5 litres', $product->fresh()->search_text);
        $this->get(route('search', ['q' => '1.5 litres']))->assertOk()->assertSee('Olive Oil');

        auth()->logout();
        $this->post(route('compare.toggle', $product));
        $this->post(route('compare.toggle', $other));
        $page = $this->get(route('compare'))->assertOk()->getContent();
        $this->assertSame(3, substr_count($page, 'data-compare-spec'), 'Capacity (once, any case), Origin, Smoke point');
        $this->assertStringContainsString('230 °C', $page);
    }

    public function test_the_csv_carries_them_both_ways(): void
    {
        $product = Product::factory()->create(['seller_id' => $this->shop->id, 'category_id' => $this->category->id, 'sku' => 'OIL-1', 'is_active' => false, 'approved_at' => null,
            'specs' => [['label' => 'Capacity', 'value' => '1 L'], ['label' => 'Origin', 'value' => 'Spain']]]);
        $csv = app(ProductCsvService::class)->export($this->shop);
        $this->assertStringContainsString('Capacity: 1 L | Origin: Spain', $csv);

        $edited = str_replace('Capacity: 1 L | Origin: Spain', 'Capacity: 1.5 L | Acidity: 0.3%', $csv);
        $rows = app(ProductCsvService::class)->parse($edited)['rows'];
        $this->actingAs($this->shop);
        $this->assertContains('specifications updated', app(ProductCsvService::class)->preview($this->shop, $rows)['rows'][0]['changes']);
        app(ProductCsvService::class)->apply($this->shop, $rows);
        $this->assertSame([['label' => 'Capacity', 'value' => '1.5 L'], ['label' => 'Acidity', 'value' => '0.3%']], $product->fresh()->specs);

        // An empty cell leaves them alone
        $blank = preg_replace('/Capacity: 1\.5 L \| Acidity: 0\.3%/', '', app(ProductCsvService::class)->export($this->shop));
        app(ProductCsvService::class)->apply($this->shop, app(ProductCsvService::class)->parse($blank)['rows']);
        $this->assertCount(2, $product->fresh()->specs);

        // On a live product it joins the edit waiting for review
        $product->forceFill(['is_active' => true, 'approved_at' => now()])->save();
        $live = str_replace('Capacity: 1.5 L | Acidity: 0.3%', 'Capacity: 3 L', app(ProductCsvService::class)->export($this->shop));
        app(ProductCsvService::class)->apply($this->shop, app(ProductCsvService::class)->parse($live)['rows']);
        $this->assertSame('1.5 L', $product->fresh()->specs[0]['value']);
        $this->assertSame([['label' => 'Capacity', 'value' => '3 L']], ProductChangeRequest::sole()->payload['product']['specs']);
    }

    public function test_the_form_shows_the_rows_with_room_to_add(): void
    {
        $product = $this->liveProduct(['specs' => [['label' => 'Capacity', 'value' => '1 L']]]);
        $html = $this->actingAs($this->shop)->get(route('seller.products.edit', $product))->assertOk()->assertSee('data-specs', false)->getContent();
        $this->assertStringContainsString('name="specs[0][label]" value="Capacity"', $html);
        $this->assertStringContainsString('name="specs[1][label]" value=""', $html, 'one empty row to fill, and "Add a row" for more');
        $this->assertStringNotContainsString('name="specs[2][label]"', $html);
        $this->assertStringContainsString('<datalist id="spec-labels">', $html);
    }
}
