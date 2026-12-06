<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\ProductReviewService;
use App\Support\CategoryOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin → Categories: sub-categories under the departments, one level deep. The product form offers them
 * grouped, the shop lists them on a department's page, and shops move products in bulk.
 */
class AdminCategoriesTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Category $food;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->staff('admin');
        $this->food = Category::factory()->create(['slug' => 'food-groceries', 'name' => ['en' => 'Food & Groceries', 'dv' => 'ކާބޯތަކެތި'], 'status' => 'active']);
    }

    protected function staff(string $role): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)])->id);

        return $user;
    }

    protected function shop(): User
    {
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Island Pantry']);
        $shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);

        return $shop;
    }

    public function test_an_admin_adds_renames_switches_off_and_deletes_a_sub_category(): void
    {
        $this->actingAs($this->admin)->get(route('admin.categories'))->assertOk()->assertSee('data-nav="admin.categories"', false)
            ->assertSee('data-department="food-groceries"', false)->assertSee('No sub-categories yet');

        $this->post(route('admin.categories.store'), ['parent_id' => $this->food->id, 'name_en' => 'Oils & vinegar', 'name_dv' => 'ތެލާއި ވިނިގަރ'])
            ->assertRedirect()->assertSessionHas('success', 'Oils & vinegar added under Food & Groceries.');
        $oils = Category::where('slug', 'oils-vinegar')->sole();
        $this->assertSame($this->food->id, $oils->parent_id);
        $this->assertSame('ތެލާއި ވިނިގަރ', $oils->getTranslation('name', 'dv', false));

        // The same name again gets its own address
        $this->post(route('admin.categories.store'), ['parent_id' => $this->food->id, 'name_en' => 'Oils & vinegar']);
        $this->assertTrue(Category::where('slug', 'oils-vinegar-2')->exists());

        // A sub-category cannot be a parent, and a name is needed
        $this->post(route('admin.categories.store'), ['parent_id' => $oils->id, 'name_en' => 'Olive oil'])->assertSessionHasErrors('parent_id');
        $this->post(route('admin.categories.store'), ['parent_id' => $this->food->id, 'name_en' => ''])->assertSessionHasErrors('name_en');

        $this->put(route('admin.categories.update', $oils), ['name_en' => 'Oils, vinegar & sauces', 'name_dv' => '', 'active' => 0])->assertRedirect();
        $oils->refresh();
        $this->assertSame('Oils, vinegar & sauces', $oils->getTranslation('name', 'en', false));
        $this->assertSame('inactive', $oils->status);
        $this->assertSame('oils-vinegar', $oils->slug, 'the address stays');

        // Deleting moves its products up to the department
        $product = Product::factory()->create(['category_id' => $oils->id]);
        $this->delete(route('admin.categories.destroy', $oils))->assertRedirect()->assertSessionHas('success', 'Oils, vinegar & sauces deleted. 1 product moved to Food & Groceries.');
        $this->assertSame($this->food->id, $product->fresh()->category_id);
        $this->assertNull(Category::find($oils->id));

        // A department is renamed but never deleted
        $this->put(route('admin.categories.update', $this->food), ['name_en' => 'Food & Drink', 'active' => 1])->assertRedirect();
        $this->assertSame('Food & Drink', $this->food->fresh()->getTranslation('name', 'en', false));
        $this->delete(route('admin.categories.destroy', $this->food))->assertStatus(422);
    }

    public function test_catalogue_staff_manage_categories_and_support_cannot(): void
    {
        $this->actingAs($this->staff('catalogue'))->get(route('admin.categories'))->assertOk();
        $this->actingAs($this->staff('support'))->get(route('admin.categories'))->assertForbidden();
        $this->actingAs($this->shop())->get(route('admin.categories'))->assertForbidden();
    }

    public function test_the_product_form_offers_departments_with_their_sub_categories_and_refuses_one_that_is_off(): void
    {
        $spices = Category::factory()->create(['slug' => 'spices', 'name' => ['en' => 'Spices & condiments'], 'parent_id' => $this->food->id]);
        $off = Category::factory()->create(['slug' => 'old', 'name' => ['en' => 'Old shelf'], 'parent_id' => $this->food->id, 'status' => 'inactive']);
        $shop = $this->shop();

        $this->actingAs($shop)->get(route('seller.products.create'))->assertOk()
            ->assertSee('<optgroup label="Food &amp; Groceries">', false)->assertSee('Food &amp; Groceries (general)', false)->assertSee('Spices &amp; condiments', false)->assertDontSee('Old shelf');

        $form = ['name_en' => 'Chilli flakes', 'sku' => 'CHI-1', 'price' => 20, 'stock_quantity' => 5];
        $this->post(route('seller.products.store'), $form + ['category_id' => $off->id])->assertSessionHasErrors('category_id');
        $this->post(route('seller.products.store'), $form + ['category_id' => $spices->id])->assertSessionHasNoErrors();
        $product = Product::where('sku', 'CHI-1')->sole();
        $this->assertSame($spices->id, $product->category_id);

        // The shop: the department's page lists its sub-categories; the product's breadcrumb shows both
        $product->forceFill(['is_active' => true, 'approved_at' => now()])->save();
        $this->get(route('categories.show', $this->food))->assertOk()->assertSee(route('categories.show', $spices))->assertDontSee('Old shelf');
        $this->get(route('categories.show', $spices))->assertOk()->assertSee('Chilli flakes');
        $this->get(route('products.show', $product))->assertOk()->assertSee(route('categories.show', $this->food))->assertSee(route('categories.show', $spices));

        $this->assertSame('Food & Groceries › Spices & condiments', CategoryOptions::label($spices->id));
        $this->assertNull(CategoryOptions::label($off->id));
    }

    public function test_a_shop_moves_products_to_a_category_in_bulk_and_a_reviewed_shops_move_waits(): void
    {
        $spices = Category::factory()->create(['slug' => 'spices', 'name' => ['en' => 'Spices & condiments'], 'parent_id' => $this->food->id]);
        $shop = $this->shop();
        $shop->forceFill(['auto_approve_listings' => true])->save();
        $a = Product::factory()->create(['seller_id' => $shop->id, 'category_id' => $this->food->id, 'name' => ['en' => 'Cumin']]);
        $b = Product::factory()->create(['seller_id' => $shop->id, 'category_id' => $this->food->id, 'name' => ['en' => 'Turmeric']]);

        $this->actingAs($shop)->get(route('seller.products.index'))->assertOk()->assertSee('data-bulk-category', false)->assertSee('Move to category');
        $this->post(route('seller.products.bulk'), ['ids' => [$a->id, $b->id], 'action' => 'category', 'value' => $spices->id])->assertOk()
            ->assertSee('Move to Food &amp; Groceries › Spices &amp; condiments', false)->assertSee('Food &amp; Groceries → Food &amp; Groceries › Spices &amp; condiments', false);
        $this->post(route('seller.products.bulk.apply'), ['ids' => [$a->id, $b->id], 'action' => 'category', 'value' => $spices->id])->assertRedirect();
        $this->assertSame([$spices->id, $spices->id], [$a->fresh()->category_id, $b->fresh()->category_id]);

        $this->post(route('seller.products.bulk.apply'), ['ids' => [$a->id], 'action' => 'category', 'value' => 999999])->assertSessionHasErrors('value');

        // A shop that is reviewed: a live product's move waits for an admin
        $shop->forceFill(['auto_approve_listings' => false])->save();
        $a->forceFill(['is_active' => true, 'approved_at' => now()->subDay()])->save();
        $this->post(route('seller.products.bulk.apply'), ['ids' => [$a->id], 'action' => 'category', 'value' => $this->food->id])->assertRedirect();
        $this->assertSame($spices->id, $a->fresh()->category_id, 'shoppers still see the old category');
        $change = $a->fresh()->pendingChange;
        $this->assertNotNull($change);
        app(ProductReviewService::class)->approve($change, $this->admin);
        $this->assertSame($this->food->id, $a->fresh()->category_id);
    }
}
