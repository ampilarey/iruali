<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductChangeRequest;
use App\Models\Role;
use App\Models\User;
use App\Support\ProductAccessories;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * A fuller product page, Part 4 (docs/PRODUCT_PAGE_BUILD.md): "Goes well with", the shop's own products
 * shown with one of them.
 */
class ProductAccessoriesTest extends TestCase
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

    protected function product(string $name, array $attributes = []): Product
    {
        return Product::factory()->create(array_merge([
            'seller_id' => $this->shop->id, 'category_id' => $this->category->id, 'name' => ['en' => $name], 'description' => ['en' => 'x'],
            'sku' => strtoupper(substr(md5($name), 0, 8)), 'price' => 100, 'compare_price' => null, 'stock_quantity' => 5, 'reorder_point' => 1,
            'brand' => null, 'weight' => null, 'is_active' => true, 'approved_at' => now()->subDay(),
        ], $attributes))->fresh();
    }

    protected function form(Product $product, array $changes = []): array
    {
        return array_merge([
            'name_en' => $product->getTranslation('name', 'en', false), 'description_en' => 'x', 'sku' => $product->sku, 'category_id' => $product->category_id,
            'price' => $product->price, 'stock_quantity' => $product->stock_quantity, 'reorder_point' => 1, 'has_variants' => 0, 'accessories_form' => 1,
        ], $changes);
    }

    public function test_a_shop_adds_its_own_products_but_not_another_shops_not_itself_and_at_most_eight(): void
    {
        $phone = $this->product('Phone', ['is_active' => false, 'approved_at' => null]);
        $case = $this->product('Case');
        $charger = $this->product('Charger');
        $foreign = Product::factory()->create(['is_active' => true]);
        $mine = collect(range(1, 9))->map(fn ($i) => $this->product('Cable '.$i));

        $this->actingAs($this->shop)->put(route('seller.products.update', $phone), $this->form($phone, ['accessories' => [$case->id, $foreign->id, $phone->id, $charger->id, $case->id]]))->assertSessionHasNoErrors();
        $this->assertSame([$case->id, $charger->id], ProductAccessories::ids($phone));

        $this->put(route('seller.products.update', $phone), $this->form($phone, ['accessories' => $mine->pluck('id')->all()]))->assertSessionHasErrors('accessories');
        $this->assertSame(8, count(ProductAccessories::clean($mine->pluck('id')->all(), $this->shop->id, $phone->id)));

        // A form without the section leaves them; an empty section clears them
        $this->put(route('seller.products.update', $phone), array_diff_key($this->form($phone), ['accessories_form' => 1]))->assertSessionHasNoErrors();
        $this->assertCount(2, ProductAccessories::ids($phone));
        $this->put(route('seller.products.update', $phone), $this->form($phone))->assertSessionHasNoErrors();
        $this->assertSame([], ProductAccessories::ids($phone));
    }

    public function test_the_page_shows_only_accessories_a_customer_could_open_and_a_deleted_one_disappears(): void
    {
        $phone = $this->product('Phone');
        $case = $this->product('Clear Case');
        $hidden = $this->product('Hidden Strap', ['is_active' => false]);
        $gone = $this->product('Old Charger');
        ProductAccessories::sync($phone, [$case->id, $hidden->id, $gone->id]);
        $gone->delete();

        $html = $this->get(route('products.show', $phone))->assertOk()->assertSee('data-accessories-row', false)->getContent();
        $this->assertStringContainsString('Clear Case', $html);
        $this->assertStringNotContainsString('Hidden Strap', $html);
        $this->assertStringNotContainsString('Old Charger', $html);

        $this->get(route('products.show', $case))->assertOk()->assertDontSee('data-accessories-row', false);
    }

    public function test_a_live_products_change_waits_for_review_and_duplicate_copies_them(): void
    {
        $phone = $this->product('Phone');
        $case = $this->product('Clear Case');

        $this->actingAs($this->shop)->put(route('seller.products.update', $phone), $this->form($phone, ['accessories' => [$case->id]]))->assertSessionHasNoErrors();
        $this->assertSame([], ProductAccessories::ids($phone), 'shoppers keep the approved version');
        $change = ProductChangeRequest::sole();
        $this->get(route('seller.products.edit', $phone))->assertSee('data-accessory="'.$case->id.'"', false);

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->get(route('admin.product-changes.show', $change))->assertOk()->assertSee('Goes well with')->assertSee('• Clear Case');
        $this->actingAs($admin)->post(route('admin.product-changes.approve', $change))->assertRedirect();
        $this->assertSame([$case->id], ProductAccessories::ids($phone));

        // Saving the form unchanged makes no new edit
        $this->actingAs($this->shop)->put(route('seller.products.update', $phone), $this->form($phone->fresh(), ['accessories' => [$case->id]]));
        $this->assertSame(0, ProductChangeRequest::where('status', ProductChangeRequest::PENDING)->count());

        $this->post(route('seller.products.duplicate', $phone))->assertRedirect();
        $copy = Product::whereNotIn('id', [$phone->id, $case->id])->sole();
        $this->assertSame([$case->id], ProductAccessories::ids($copy));
    }

    public function test_the_search_returns_only_the_shops_own_products(): void
    {
        $phone = $this->product('Phone');
        $this->product('Leather Case');
        Product::factory()->create(['name' => ['en' => 'Leather Case Elsewhere'], 'is_active' => true]);

        $results = $this->actingAs($this->shop)->getJson(route('seller.products.accessory-search', ['q' => 'leather', 'except' => $phone->id]))->assertOk()->json('results');
        $this->assertSame(['Leather Case'], array_column($results, 'name'));
        $this->getJson(route('seller.products.accessory-search', ['q' => 'phone', 'except' => $phone->id]))->assertOk()->assertJson(['results' => []]);
        $this->getJson(route('seller.products.accessory-search', ['q' => 'l']))->assertJson(['results' => []]);

        auth()->logout();
        $this->getJson(route('seller.products.accessory-search', ['q' => 'leather']))->assertUnauthorized();
    }
}
