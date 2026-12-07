<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * "Share" on product cards, the product page and listing pages (a category, a brand, a shop, the deals): the
 * phone's own share sheet, or a small menu where there is none. A product's shares are counted.
 */
class ShareButtonsTest extends TestCase
{
    use RefreshDatabase;

    public function test_cards_listing_pages_and_the_product_page_have_a_share_button(): void
    {
        $category = Category::factory()->create(['status' => 'active', 'name' => ['en' => 'Food & Groceries'], 'slug' => 'food']);
        $product = Product::factory()->create(['category_id' => $category->id, 'is_active' => true, 'approved_at' => now(), 'stock_quantity' => 3, 'price' => 315, 'name' => ['en' => 'Bragg Vinegar']]);

        // A category page: the page itself and each card
        $page = $this->get(route('categories.show', $category))->assertOk()
            ->assertSee('data-share-page', false)
            ->assertSee('data-share-url="'.route('categories.show', $category).'"', false)
            ->assertSee('data-share-title="Food &amp; Groceries · iruali"', false)
            ->assertSee('data-share-url="'.route('products.show', $product).'"', false)
            ->assertSee('data-share-text="Bragg Vinegar – MVR 315.00"', false)
            ->assertSee(route('share.go', [$product, 'whatsapp']), false)
            ->assertSee('Copy link');
        $this->assertStringContainsString('wa.me/?text='.urlencode('Food & Groceries on iruali '.route('categories.show', $category)), $page->getContent());

        $this->get('/')->assertOk()->assertSee('data-share-url="'.route('products.show', $product).'"', false);
        $this->get(route('products.show', $product))->assertOk()->assertSee('data-share-count="'.route('share.copied', $product).'"', false);
        // A search is the visitor's own: no "share this page"
        $this->get(route('search', ['q' => 'bragg']))->assertOk()->assertDontSee('data-share-page', false);

        // Counted with how it was shared
        $this->post(route('share.copied', $product).'?via=share')->assertNoContent();
        $this->post(route('share.copied', $product))->assertNoContent();
        $this->assertSame(['share', 'copy'], DB::table('share_events')->where('product_id', $product->id)->orderBy('id')->pluck('network')->all());
    }
}
