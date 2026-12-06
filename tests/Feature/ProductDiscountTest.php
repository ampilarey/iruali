<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The product form's "% off" box: it works from the Price alone (the Price moves to Compare-at and the sale
 * price is worked out in the browser), and a saved sale shows on the product page crossed out with its % off.
 */
class ProductDiscountTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_percent_box_works_from_the_price_and_a_saved_sale_shows_on_the_product_page(): void
    {
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Island Pantry', 'auto_approve_listings' => true]);
        $shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);

        $this->actingAs($shop)->get(route('seller.products.create'))->assertOk()
            ->assertSee('data-discount-percent', false)
            ->assertSee('Type the usual price in Price, then the % off: the sale price is worked out.')
            ->assertSee('compare.value = parseFloat(price.value).toFixed(2);', false);

        // What the box fills in for 10% off MVR 175
        $product = Product::factory()->create(['seller_id' => $shop->id, 'price' => 157.50, 'compare_price' => 175, 'is_active' => true, 'approved_at' => now(), 'stock_quantity' => 5]);
        $this->assertSame(10, $product->discount_percentage);
        $this->get(route('products.show', $product))->assertOk()->assertSee('175.00')->assertSee('157.50')->assertSee('10%');
    }
}
