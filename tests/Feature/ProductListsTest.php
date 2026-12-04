<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductChangeRequest;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * A fuller product page, Part 2 (docs/PRODUCT_PAGE_BUILD.md): the shop's own key points and what is in the box.
 */
class ProductListsTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->shop = $this->staffedShop('Reef Goods', ['onboarding_completed_at' => now()]);
        $this->category = Category::factory()->create(['status' => 'active']);
    }

    protected function product(array $attributes = []): Product
    {
        return Product::factory()->create(array_merge([
            'seller_id' => $this->shop->id, 'category_id' => $this->category->id, 'name' => ['en' => 'Kettle'],
            'description' => ['en' => 'Boils fast. Stainless steel. Auto off.'], 'sku' => 'KET-1', 'price' => 300, 'compare_price' => null,
            'stock_quantity' => 4, 'reorder_point' => 1, 'brand' => null, 'weight' => null, 'is_active' => true, 'approved_at' => now()->subDay(),
        ], $attributes))->fresh();
    }

    protected function form(Product $product, array $changes = []): array
    {
        return array_merge([
            'name_en' => $product->getTranslation('name', 'en', false), 'description_en' => $product->getTranslation('description', 'en', false),
            'sku' => $product->sku, 'category_id' => $product->category_id, 'price' => $product->price, 'stock_quantity' => $product->stock_quantity,
            'reorder_point' => $product->reorder_point, 'has_variants' => 0,
            'highlights' => $product->highlights, 'in_the_box' => $product->in_the_box,
        ], $changes);
    }

    protected function keyFeatures(string $html): string
    {
        preg_match('#data-key-features>.*?</ul>#s', $html, $m);

        return $m[0] ?? '';
    }

    public function test_the_shops_key_points_replace_the_automatic_ones_and_the_automatic_ones_stay_without_them(): void
    {
        $plain = $this->product();
        $auto = $this->keyFeatures($this->get(route('products.show', $plain))->assertOk()->getContent());
        $this->assertStringContainsString('Boils fast.', $auto);
        $this->assertStringContainsString('Auto off.', $auto);

        $own = $this->product(['sku' => 'KET-2', 'highlights' => ['en' => ['1.7 L, boils in 3 minutes', 'Turns itself off']]]);
        $shown = $this->keyFeatures($this->get(route('products.show', $own))->getContent());
        $this->assertStringContainsString('1.7 L, boils in 3 minutes', $shown);
        $this->assertStringNotContainsString('Boils fast.', $shown);
    }

    public function test_in_the_box_and_its_link_appear_only_when_filled_and_dhivehi_falls_back_to_english(): void
    {
        $plain = $this->product();
        $this->get(route('products.show', $plain))->assertDontSee('data-in-the-box', false)->assertDontSee('data-tab-in-the-box', false);

        $boxed = $this->product(['sku' => 'KET-2', 'in_the_box' => ['en' => ['Kettle', 'Power base', '<i>Manual</i>']], 'highlights' => ['en' => ['Fast'], 'dv' => ['އަވަސް']]]);
        $html = $this->get(route('products.show', $boxed))->assertSee('data-in-the-box', false)->assertSee('data-tab-in-the-box', false)->getContent();
        $this->assertStringContainsString('Power base', $html);
        $this->assertStringNotContainsString('<i>Manual</i>', $html);

        $dv = $this->get('/dv/products/'.$boxed->slug)->assertOk()->getContent();
        $this->assertStringContainsString('Power base', $dv, 'no Dhivehi box list: the English one');
        $this->assertStringContainsString('އަވަސް', $this->keyFeatures($dv), 'the Dhivehi key points on the Dhivehi page');
    }

    public function test_they_are_saved_cleaned_and_a_live_products_change_waits_for_review(): void
    {
        $product = $this->product(['highlights' => ['en' => ['Fast']]]);

        $this->actingAs($this->shop)->put(route('seller.products.update', $product), $this->form($product, [
            'highlights' => ['en' => [' Boils in 3 minutes ', '', 'Boils in 3 minutes', 'Auto off'], 'dv' => ['']],
            'in_the_box' => ['en' => ['Kettle', 'Base']],
        ]))->assertSessionHasNoErrors();

        $this->assertSame(['en' => ['Fast']], $product->fresh()->highlights, 'shoppers keep the approved version');
        $change = ProductChangeRequest::sole();
        $this->assertSame(['en' => ['Boils in 3 minutes', 'Auto off']], $change->payload['product']['highlights']);

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->get(route('admin.product-changes.show', $change))->assertOk()
            ->assertSee('Key points (English)')->assertSee('• Auto off')->assertSee('In the box (English)')->assertSee('• Base');
        $this->actingAs($admin)->post(route('admin.product-changes.approve', $change))->assertRedirect();
        $product->refresh();
        $this->assertSame(['en' => ['Kettle', 'Base']], $product->in_the_box);
        $this->assertStringContainsString('auto off', $product->search_text);
    }

    public function test_duplicate_copies_them_and_the_form_shows_them(): void
    {
        $product = $this->product(['highlights' => ['en' => ['Fast']], 'in_the_box' => ['en' => ['Kettle'], 'dv' => ['ކެޓްލް']]]);
        $html = $this->actingAs($this->shop)->get(route('seller.products.edit', $product))->assertOk()->getContent();
        $this->assertStringContainsString('name="highlights[en][]" value="Fast"', $html);
        $this->assertStringContainsString('name="in_the_box[dv][]" value="ކެޓްލް"', $html);

        $this->post(route('seller.products.duplicate', $product))->assertRedirect();
        $copy = Product::whereKeyNot($product->id)->sole();
        $this->assertSame($product->highlights, $copy->highlights);
        $this->assertSame($product->in_the_box, $copy->in_the_box);
    }
}
