<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A product that is not live yet (waiting for approval, or switched off): Admin → Products "View" and the
 * shop itself open a preview; customers and other shops still get "not found", and nobody can order it.
 */
class ProductPreviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_and_the_products_shop_preview_a_product_that_is_not_live_and_others_get_not_found(): void
    {
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Island Pantry']);
        $product = Product::factory()->create(['seller_id' => $shop->id, 'is_active' => false, 'name' => ['en' => 'Borges Apple Cider Vinegar 250 ml']]);

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);

        $this->actingAs($admin)->get(route('admin.products'))->assertOk()->assertSee(route('products.show', $product));
        $this->get(route('products.show', $product))->assertOk()
            ->assertSee('data-product-preview', false)->assertSee('Preview: this product is not live yet')
            ->assertSee('<meta name="robots" content="noindex, nofollow">', false)->assertSee('Borges Apple Cider Vinegar 250 ml');

        $this->actingAs($shop)->get(route('products.show', $product))->assertOk()->assertSee('data-product-preview', false);

        $this->actingAs(User::factory()->create())->get(route('products.show', $product))->assertNotFound();
        $other = User::factory()->create(['is_seller' => true, 'seller_approved' => true]);
        $this->actingAs($other)->get(route('products.show', $product))->assertNotFound();
        auth()->logout();
        $this->get(route('products.show', $product))->assertNotFound();

        // Still nothing to order, even for the admin looking at the preview
        $this->actingAs($admin)->post(route('cart.add', $product), ['quantity' => 1]);
        $this->assertSame(0, \App\Models\CartItem::count());

        // Live: no preview note
        $product->forceFill(['is_active' => true, 'approved_at' => now()])->save();
        $this->get(route('products.show', $product))->assertOk()->assertDontSee('data-product-preview', false);
    }
}
