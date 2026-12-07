<?php

namespace Tests\Feature;

use App\Models\Campaign;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The picture and summary WhatsApp, Facebook, Telegram and Viber show when a link is shared (og:image).
 * The address must be one that opens: an upload lives under /storage/.
 */
class SharePreviewTest extends TestCase
{
    use RefreshDatabase;

    protected function ogImage(string $url): string
    {
        preg_match('/<meta property="og:image" content="([^"]+)"/', $this->get($url)->assertOk()->getContent(), $m);

        return html_entity_decode($m[1] ?? '');
    }

    protected function product(array $attributes = []): Product
    {
        $category = Category::factory()->create(['status' => 'active']);

        return Product::factory()->create(['category_id' => $category->id, 'is_active' => true, 'approved_at' => now(), 'stock_quantity' => 3] + $attributes);
    }

    public function test_a_product_shares_its_main_photo_from_storage(): void
    {
        Storage::fake('public');
        $product = $this->product(['main_image' => 'products/legacy.jpg']);
        ProductImage::create(['product_id' => $product->id, 'url' => Storage::disk('public')->url('products/second.jpg'), 'is_main' => false, 'sort_order' => 1]);
        ProductImage::create(['product_id' => $product->id, 'url' => Storage::disk('public')->url('products/main.jpg'), 'is_main' => true, 'sort_order' => 0]);

        $this->assertSame(url('/storage/products/main.jpg'), $this->ogImage(route('products.show', $product)));

        // The original (JPEG/PNG every app shows), not the smaller WebP copy
        Storage::disk('public')->put('products/main-1200.webp', 'x');
        $this->assertSame(url('/storage/products/main.jpg'), $this->ogImage(route('products.show', $product)));
    }

    public function test_a_product_with_only_the_old_main_image_column_shares_it_from_storage(): void
    {
        $product = $this->product(['main_image' => 'products/legacy.jpg']);

        // Not /products/legacy.jpg, which is a page that does not exist
        $this->assertSame(url('/storage/products/legacy.jpg'), $this->ogImage(route('products.show', $product)));
    }

    public function test_a_shop_shares_its_banner_or_logo(): void
    {
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Reef Shop', 'shop_logo' => 'shops/logo.png']);
        $shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);

        $this->assertSame(url('/storage/shops/logo.png'), $this->ogImage(route('sellers.show', $shop)));

        $shop->forceFill(['shop_banner' => 'shops/banner.jpg'])->save();
        $this->assertSame(url('/storage/shops/banner.jpg'), $this->ogImage(route('sellers.show', $shop)));
    }

    public function test_a_campaign_shares_its_banner_and_subheadline(): void
    {
        $campaign = Campaign::factory()->create(['slug' => 'eid', 'banner_image' => 'https://cdn.example.com/eid.jpg']);

        $page = $this->get(route('campaigns.show', $campaign))->assertOk();
        $page->assertSee('<meta property="og:image" content="https://cdn.example.com/eid.jpg">', false)
            ->assertSee('<meta property="og:description" content="Big savings this week">', false);
    }

    public function test_pages_without_their_own_picture_share_the_site_picture(): void
    {
        $this->assertSame(asset('images/og-image.png'), $this->ogImage('/'));
        $this->assertSame(asset('images/og-image.png'), $this->ogImage(route('products.show', $this->product())));
    }
}
