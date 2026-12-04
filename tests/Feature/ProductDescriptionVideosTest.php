<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductChangeRequest;
use App\Models\Role;
use App\Models\User;
use App\Support\ProductText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * A fuller product page, Part 3 (docs/PRODUCT_PAGE_BUILD.md): a description with headings and lists (still
 * plain text), and up to four videos.
 */
class ProductDescriptionVideosTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Category $category;

    protected const YT = ['https://youtu.be/dQw4w9WgXcQ', 'https://www.youtube.com/shorts/aqz-KE-bpKQ', 'https://www.tiktok.com/@reefshop/video/6718335390845095173', 'https://www.instagram.com/reel/C1a2b3c4d5E/'];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->shop = $this->staffedShop('Reef Goods', ['onboarding_completed_at' => now()]);
        $this->category = Category::factory()->create(['status' => 'active']);
    }

    protected function form(array $extra = []): array
    {
        return array_merge(['name_en' => 'Reef sandals', 'sku' => 'SANDAL-1', 'category_id' => $this->category->id, 'price' => 250, 'stock_quantity' => 4, 'reorder_point' => 1, 'has_variants' => 0], $extra);
    }

    public function test_headings_and_lists_render_and_nothing_else_does(): void
    {
        $html = (string) ProductText::render("Made for the beach.\n\n## Care\n- Rinse in fresh water\n• Dry in the shade\nThen store.\n\n## Fit\nTrue to size.");
        $this->assertStringContainsString('<p>Made for the beach.</p>', $html);
        $this->assertStringContainsString('<h3 class="mt-4 font-semibold text-dark">Care</h3>', $html);
        $this->assertStringContainsString('<ul class="list-disc space-y-1 ps-5"><li>Rinse in fresh water</li><li>Dry in the shade</li></ul><p>Then store.</p>', $html);

        $evil = (string) ProductText::render("<b>bold</b> <script>alert(1)</script>\n- [click](javascript:alert(1))\n![img](https://evil.test/x.png)\n## <img src=x onerror=alert(1)>");
        $this->assertStringNotContainsString('<b>', $evil);
        $this->assertStringNotContainsString('<script', $evil);
        $this->assertStringNotContainsString('<img', $evil);
        $this->assertStringNotContainsString('href', $evil);
        $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $evil);
        $this->assertStringContainsString('[click](javascript:alert(1))', $evil);

        // No marks: lines kept, as before
        $this->assertSame('<div class="space-y-3"><p>One line.<br>Two line.</p></div>', (string) ProductText::render("One line.\nTwo line."));
        // The automatic key features skip headings and list marks
        $this->assertSame(['Made for the beach.', 'Rinse in fresh water', 'Dry in the shade', 'Then store.', 'True to size.'], ProductText::sentences("Made for the beach.\n\n## Care\n- Rinse in fresh water\n• Dry in the shade\nThen store.\n\n## Fit\nTrue to size."));
    }

    public function test_the_product_page_shows_the_formatted_description(): void
    {
        $product = Product::factory()->create(['is_active' => true, 'description' => ['en' => "Light sandals.\n## Care\n- Rinse\n- Dry"]]);
        $html = $this->get(route('products.show', $product))->assertOk()->getContent();
        preg_match('#data-description>(.*?)</div>\s*</div>#s', $html, $m);
        $this->assertStringContainsString('<h3 class="mt-4 font-semibold text-dark">Care</h3>', $m[1] ?? '');
        $this->assertStringContainsString('<li>Rinse</li><li>Dry</li>', $m[1] ?? '');
        $this->actingAs($this->shop)->get(route('seller.products.create'))->assertSee('data-description-help', false);
    }

    public function test_four_videos_save_and_show_and_a_fifth_or_a_bad_link_is_refused(): void
    {
        $this->actingAs($this->shop)->post(route('seller.products.store'), $this->form(['video_url' => self::YT[0], 'extra_video_urls' => [self::YT[1], self::YT[2], self::YT[3]]]))->assertSessionHasNoErrors();
        $product = Product::where('sku', 'SANDAL-1')->sole();
        $this->assertSame([['provider' => 'youtube_short', 'id' => 'aqz-KE-bpKQ'], ['provider' => 'tiktok', 'id' => '6718335390845095173'], ['provider' => 'instagram_reel', 'id' => 'C1a2b3c4d5E']], $product->extra_videos);

        $this->actingAs($this->shop)->post(route('seller.products.store'), $this->form(['sku' => 'S-2', 'extra_video_urls' => [self::YT[1], self::YT[2], self::YT[3], self::YT[0]]]))->assertSessionHasErrors('extra_video_urls');
        $this->actingAs($this->shop)->post(route('seller.products.store'), $this->form(['sku' => 'S-3', 'extra_video_urls' => ['https://vimeo.com/123456789']]))
            ->assertSessionHasErrors(['extra_video_urls.0' => 'Use a link to a video on YouTube, TikTok, Instagram or Facebook.']);

        $product->forceFill(['is_active' => true])->save();
        $html = $this->get(route('products.show', $product))->assertOk()->assertSee('data-more-videos', false)->getContent();
        $this->assertSame(4, substr_count($html, 'data-video-play data-src='));
        // Nothing from a video site before a press: no frame, image or script from any of them
        $this->assertStringNotContainsString('<iframe', $html);
        $this->assertDoesNotMatchRegularExpression('/\s(?:src|srcset|href)="https?:\/\/[^"]*(?:youtube|ytimg|tiktok|instagram|cdninstagram|fbcdn)/i', preg_replace('/<noscript>.*?<\/noscript>/s', '', $html));

        // The form shows them; a form without the field leaves them; emptied boxes remove them
        $this->get(route('seller.products.edit', $product))->assertSee('value="https://www.tiktok.com/embed/v2/6718335390845095173"', false);
        $product->forceFill(['is_active' => false, 'approved_at' => null])->save();
        $this->put(route('seller.products.update', $product), $this->form())->assertSessionHasNoErrors();
        $this->assertCount(3, $product->fresh()->extra_videos);
        $this->put(route('seller.products.update', $product), $this->form(['extra_video_urls' => ['', '', '']]))->assertSessionHasNoErrors();
        $this->assertSame([], $product->fresh()->extra_videos);
        $this->get(route('products.show', Product::factory()->create(['is_active' => true])))->assertDontSee('data-more-videos', false);
    }

    public function test_with_no_first_video_the_next_one_becomes_it_and_a_repeat_of_the_first_is_left_out(): void
    {
        $this->actingAs($this->shop)->post(route('seller.products.store'), $this->form(['sku' => 'V-1', 'video_url' => '', 'extra_video_urls' => [self::YT[1], self::YT[2]]]))->assertSessionHasNoErrors();
        $product = Product::where('sku', 'V-1')->sole();
        $this->assertSame(self::YT[1], \App\Support\ProductVideo::fromProduct($product)?->watchUrl());
        $this->assertSame([\App\Support\ProductVideo::parse(self::YT[2])?->watchUrl()], array_map(fn ($v) => $v->watchUrl(), \App\Support\ProductVideo::extrasFromProduct($product)));

        $this->post(route('seller.products.store'), $this->form(['sku' => 'V-2', 'video_url' => self::YT[0], 'extra_video_urls' => [self::YT[0], self::YT[3]]]))->assertSessionHasNoErrors();
        $this->assertSame([\App\Support\ProductVideo::parse(self::YT[3])?->watchUrl()], array_map(fn ($v) => $v->watchUrl(), \App\Support\ProductVideo::extrasFromProduct(Product::where('sku', 'V-2')->sole())));
    }

    public function test_a_live_products_change_to_videos_waits_for_review(): void
    {
        $product = Product::factory()->create(['seller_id' => $this->shop->id, 'category_id' => $this->category->id, 'sku' => 'SANDAL-1', 'name' => ['en' => 'Reef sandals'], 'price' => 250, 'compare_price' => null,
            'stock_quantity' => 4, 'reorder_point' => 1, 'is_active' => true, 'approved_at' => now()->subDay(), 'brand' => null, 'weight' => null, 'description' => ['en' => 'Light.']])->fresh();

        $this->actingAs($this->shop)->put(route('seller.products.update', $product), $this->form(['description_en' => 'Light.', 'extra_video_urls' => [self::YT[2]]]))->assertSessionHasNoErrors();
        $this->assertNull($product->fresh()->extra_videos);
        $change = ProductChangeRequest::sole();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->get(route('admin.product-changes.show', $change))->assertOk()->assertSee('More videos')->assertSee('tiktok.com');
        $this->actingAs($admin)->post(route('admin.product-changes.approve', $change))->assertRedirect();
        $this->assertSame([['provider' => 'tiktok', 'id' => '6718335390845095173']], $product->fresh()->extra_videos);
    }
}
