<?php

namespace Tests\Feature;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Role;
use App\Models\User;
use App\Services\OrderService;
use App\Support\StockUnits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Selling options that share one stock (App\Support\StockUnits): "1 piece" and "Box of 24" come out of one
 * stock counted in pieces; "100 g" and "1 kg" out of one counted in grams.
 */
class SharedStockTest extends TestCase
{
    use RefreshDatabase;

    protected User $customer;

    protected User $shop;

    protected Product $product;

    protected ProductVariant $piece;

    protected ProductVariant $box;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->customer = User::factory()->create();
        $this->shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Island Scents']);
        $this->shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);

        // Scent sticks: 60 pieces on the shelf, sold one by one or in a box of 24
        $this->product = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 10, 'has_variants' => true, 'shared_stock' => true, 'stock_unit' => 'piece', 'stock_quantity' => 60, 'reorder_point' => 24, 'name' => ['en' => 'Scent stick']]);
        $this->piece = ProductVariant::factory()->for($this->product)->attributes(['Pack' => '1 piece'])->priced(10)->create(['sku' => 'SCENT-1', 'units' => 1]);
        $this->box = ProductVariant::factory()->for($this->product)->attributes(['Pack' => 'Box of 24'])->priced(200)->create(['sku' => 'SCENT-24', 'units' => 24]);
        $this->product->refresh();
    }

    /** @return array<string, string> */
    protected function shipping(): array
    {
        return [
            'shipping_address' => 'M. Blue House', 'shipping_city' => 'Male', 'shipping_state' => 'Male',
            'shipping_zip' => '20000', 'shipping_country' => 'Maldives', 'shipping_phone' => '7771234', 'payment_method' => 'bml',
        ];
    }

    /** @param  list<array{0: ProductVariant, 1: int}>  $lines */
    protected function cartWith(array $lines): Cart
    {
        Cart::where('user_id', $this->customer->id)->delete();
        $cart = Cart::factory()->create(['user_id' => $this->customer->id, 'status' => 'active']);
        foreach ($lines as [$variant, $qty]) {
            CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $this->product->id, 'product_variant_id' => $variant->id, 'quantity' => $qty, 'price' => 100]);
        }

        return $cart;
    }

    public function test_each_option_can_be_bought_as_often_as_it_fits_into_the_one_stock(): void
    {
        $this->assertSame(60, (int) $this->product->stock_quantity, 'the product keeps the stock: it is not the sum of the options');
        $this->assertSame(60, $this->piece->fresh()->stock_quantity);
        $this->assertSame(2, $this->box->fresh()->stock_quantity, '60 pieces hold two boxes of 24');
        $this->assertSame(60, $this->product->fresh()->effectiveStock());

        $this->product->update(['stock_quantity' => 23]);
        $this->assertSame(0, $this->box->fresh()->stock_quantity);
        $this->assertSame(23, $this->piece->fresh()->stock_quantity);
        $this->assertTrue($this->product->fresh()->isLowStock(), 'the one stock is what runs low');
    }

    public function test_an_order_takes_quantity_times_units_and_a_cancellation_puts_them_back(): void
    {
        $this->cartWith([[$this->box, 2], [$this->piece, 5]]);

        $result = app(OrderService::class)->createOrderFromCart($this->customer, $this->shipping());
        $this->assertTrue($result['success'], $result['message'] ?? '');

        $this->assertSame(60 - 48 - 5, (int) $this->product->fresh()->stock_quantity);
        $this->assertSame(7, $this->piece->fresh()->stock_quantity);
        $this->assertSame(0, $this->box->fresh()->stock_quantity);
        $this->assertEquals(2 * 200 + 5 * 10 + $result['order']->shipping_amount, $result['order']->total_amount);

        $this->assertTrue(app(OrderService::class)->updateOrderStatus($result['order'], 'cancelled'));
        $this->assertSame(60, (int) $this->product->fresh()->stock_quantity);
        $this->assertSame(2, $this->box->fresh()->stock_quantity);
    }

    public function test_more_than_the_stock_holds_is_refused_across_the_options_together(): void
    {
        // Two boxes fit, and 13 pieces fit, but not both: 48 + 13 is more than 60
        $this->cartWith([[$this->box, 2], [$this->piece, 13]]);
        $result = app(OrderService::class)->createOrderFromCart($this->customer, $this->shipping());

        $this->assertFalse($result['success']);
        $this->assertSame(60, (int) $this->product->fresh()->stock_quantity, 'nothing is taken when the order fails');
        $this->assertSame(2, $this->box->fresh()->stock_quantity);

        $this->cartWith([[$this->box, 3]]);
        $this->assertFalse(app(OrderService::class)->createOrderFromCart($this->customer, $this->shipping())['success']);
    }

    public function test_the_shop_sets_it_up_on_the_product_form_and_the_stock_is_the_products(): void
    {
        $category = Category::factory()->create();
        $row = fn (string $label, string $sku, array $extra) => ['attributes' => json_encode(['Weight' => $label]), 'sku' => $sku, 'low_stock_threshold' => '', 'is_active' => 1] + $extra;

        $this->actingAs($this->shop)->get(route('seller.products.create'))->assertOk()->assertSee('data-shared-stock', false)->assertSee('name="stock_unit"', false);

        $form = [
            'name_en' => 'Dried chilli', 'sku' => 'CHILLI', 'category_id' => $category->id, 'price' => 30,
            'has_variants' => 1, 'shared_stock' => 1, 'stock_unit' => 'g', 'stock_quantity' => 2000,
            'variants' => [$row('100 g', 'CHILLI-100', ['units' => 100, 'price' => 30]), $row('1 kg', 'CHILLI-1000', ['units' => 1000, 'price' => 250])],
        ];
        $this->post(route('seller.products.store'), $form)->assertSessionHasNoErrors()->assertRedirect();

        $product = Product::where('sku', 'CHILLI')->sole();
        $this->assertTrue($product->sharesStock());
        $this->assertSame('g', $product->stock_unit);
        $this->assertSame(2000, (int) $product->stock_quantity);
        $this->assertSame([20, 2], $product->variants()->orderBy('units')->pluck('stock_quantity')->all());

        // Each option must say what it uses, and the unit must be one of ours
        $bad = $form;
        $bad['sku'] = 'CHILLI-2';
        $bad['variants'][0]['sku'] = 'C2-100';
        $bad['variants'][1]['sku'] = 'C2-1000';
        unset($bad['variants'][0]['units']);
        $bad['stock_unit'] = 'box';
        $this->post(route('seller.products.store'), $bad)->assertSessionHasErrors(['variants.0.units', 'stock_unit']);

        // The stock page: one number for the product, none to type per option
        $this->get(route('seller.stock'))->assertOk()->assertSee('data-shared-stock', false)->assertSee('name="products['.$product->id.']"', false)
            ->assertDontSee('name="variants['.$product->variants()->first()->id.']"', false);
        $this->put(route('seller.stock.update'), ['products' => [$product->id => 3000], 'original' => ['products' => [$product->id => 2000]]])->assertSessionHasNoErrors();
        $this->assertSame(3000, (int) $product->fresh()->stock_quantity);
        $this->assertSame([30, 3], $product->variants()->orderBy('units')->pluck('stock_quantity')->all());

        // Editing the product: the stock typed is the product's, as the difference from what the form showed
        $variants = $product->variants()->orderBy('units')->get();
        $edit = ['name_en' => 'Dried chilli', 'sku' => 'CHILLI', 'category_id' => $category->id, 'price' => 30, 'has_variants' => 1, 'shared_stock' => 1, 'stock_unit' => 'g', 'stock_quantity' => 3500,
            'original' => ['products' => [$product->id => 3000]],
            'variants' => [$row('100 g', 'CHILLI-100', ['id' => $variants[0]->id, 'units' => 100, 'price' => 30]), $row('1 kg', 'CHILLI-1000', ['id' => $variants[1]->id, 'units' => 500, 'price' => 250])]];
        $this->put(route('seller.products.update', $product), $edit)->assertSessionHasNoErrors();
        $this->assertSame(3500, (int) $product->fresh()->stock_quantity);
        $this->assertSame([35, 7], $product->variants()->orderBy('units')->pluck('stock_quantity')->all(), 'the second option now uses 500 g');

        // Switched off again: the options keep their own stock, typed per row
        $edit['shared_stock'] = 0;
        unset($edit['stock_quantity'], $edit['stock_unit'], $edit['original']);
        $edit['variants'][0]['stock_quantity'] = 4;
        $edit['variants'][1]['stock_quantity'] = 6;
        $this->put(route('seller.products.update', $product), $edit)->assertSessionHasNoErrors();
        $product->refresh();
        $this->assertFalse($product->sharesStock());
        $this->assertNull($product->stock_unit);
        $this->assertSame(10, (int) $product->stock_quantity);
        $this->assertNull($product->variants()->first()->units);
    }

    public function test_the_shop_page_says_what_each_option_holds_and_its_unit_price(): void
    {
        $this->product->forceFill(['is_active' => true, 'approved_at' => now()])->save();

        $this->get(route('products.show', $this->product))->assertOk()
            ->assertSee('data-variant-unit-note', false)
            ->assertSee('24 pieces', false)
            ->assertSee('8.33'); // MVR 200 for 24

        $this->assertSame('250 g', StockUnits::amount(250, 'g'));
        $this->assertSame('1.5 kg', StockUnits::amount(1500, 'g'));
        $this->assertSame('2 l', StockUnits::amount(2000, 'ml'));
        $this->assertSame(['price' => 12.5, 'per' => 'per 100 g'], StockUnits::unitPrice(250, 2000, 'g'));
        $this->assertNull(StockUnits::unitPrice(10, 1, 'piece'));
    }

    public function test_a_product_sharing_one_stock_takes_no_pre_orders(): void
    {
        $this->shop->forceFill(['preorders_allowed' => true])->save();
        $category = Category::factory()->create();
        $this->actingAs($this->shop)->put(route('seller.products.update', $this->product), [
            'name_en' => 'Scent stick', 'sku' => $this->product->sku, 'category_id' => $category->id, 'price' => 10,
            'has_variants' => 1, 'shared_stock' => 1, 'stock_unit' => 'piece', 'stock_quantity' => 60,
            'preorder_form' => 1, 'preorder_enabled' => 1, 'preorder_lead_days' => 14,
            'variants' => [
                ['id' => $this->piece->id, 'attributes' => json_encode(['Pack' => '1 piece']), 'sku' => 'SCENT-1', 'units' => 1, 'price' => 10, 'is_active' => 1],
                ['id' => $this->box->id, 'attributes' => json_encode(['Pack' => 'Box of 24']), 'sku' => 'SCENT-24', 'units' => 24, 'price' => 200, 'is_active' => 1],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertFalse((bool) $this->product->fresh()->preorder_enabled);
    }

    public function test_an_edit_that_waits_for_review_keeps_the_stock_right(): void
    {
        $category = Category::factory()->create();
        $this->product->forceFill(['is_active' => true, 'approved_at' => now()->subDay(), 'category_id' => $category->id])->save();
        $rows = fn (int $boxUnits, int $boxPrice) => [
            ['id' => $this->piece->id, 'attributes' => json_encode(['Pack' => '1 piece']), 'sku' => 'SCENT-1', 'units' => 1, 'price' => 10, 'is_active' => 1],
            ['id' => $this->box->id, 'attributes' => json_encode(['Pack' => 'Box of 24']), 'sku' => 'SCENT-24', 'units' => $boxUnits, 'price' => $boxPrice, 'is_active' => 1],
        ];
        $form = fn (array $more) => $more + ['name_en' => 'Scent stick', 'description_en' => $this->product->getTranslation('description', 'en', false), 'brand' => $this->product->brand, 'weight' => $this->product->weight, 'compare_price' => $this->product->compare_price, 'reorder_point' => $this->product->reorder_point, 'sku' => $this->product->sku, 'category_id' => $category->id, 'price' => 10, 'has_variants' => 1, 'shared_stock' => 1, 'stock_unit' => 'piece'];

        // Only the stock changed: live at once, nothing to review
        $this->actingAs($this->shop)->put(route('seller.products.update', $this->product), $form(['stock_quantity' => 100, 'original' => ['products' => [$this->product->id => 60]], 'variants' => $rows(24, 200)]))->assertSessionHasNoErrors();
        $this->assertSame(100, (int) $this->product->fresh()->stock_quantity);
        $this->assertSame(4, $this->box->fresh()->stock_quantity);
        $this->assertNull($pending = $this->product->fresh()->pendingChange, json_encode($pending ? app(\App\Services\ProductReviewService::class)->changes($pending) : null));

        // The box becomes 12 pieces at a new price: that waits, and the live option keeps using 24
        $this->put(route('seller.products.update', $this->product), $form(['stock_quantity' => 100, 'original' => ['products' => [$this->product->id => 100]], 'variants' => $rows(12, 110)]))->assertSessionHasNoErrors();
        $change = $this->product->fresh()->pendingChange;
        $this->assertNotNull($change);
        $this->assertSame(24, $this->box->fresh()->units);
        $this->assertSame(4, $this->box->fresh()->stock_quantity);

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->get(route('admin.product-changes.show', $change))->assertOk();
        app(\App\Services\ProductReviewService::class)->approve($change, $admin);

        $this->assertSame(12, $this->box->fresh()->units);
        $this->assertSame(110.0, (float) $this->box->fresh()->price);
        $this->assertSame(100, (int) $this->product->fresh()->stock_quantity, 'approving an edit never changes the stock');
        $this->assertSame(8, $this->box->fresh()->stock_quantity);
        $this->assertSame(100, $this->piece->fresh()->stock_quantity);
    }

    public function test_an_amount_the_shopper_types_is_sold_in_steps_with_a_smallest_amount(): void
    {
        $category = Category::factory()->create();
        $row = fn (string $label, string $sku, array $extra) => ['attributes' => json_encode(['Weight' => $label]), 'sku' => $sku, 'is_active' => 1] + $extra;
        $form = [
            'name_en' => 'Dried chilli', 'sku' => 'CHILLI', 'category_id' => $category->id, 'price' => 30,
            'has_variants' => 1, 'shared_stock' => 1, 'stock_unit' => 'g', 'stock_quantity' => 2000,
            'variants' => [
                $row('250 g', 'CHILLI-250', ['units' => 250, 'price' => 70]),
                $row('Other amount', 'CHILLI-X', ['units' => 50, 'price' => 15, 'typed_amount' => 1, 'smallest' => 100]),
            ],
        ];
        $this->actingAs($this->shop)->post(route('seller.products.store'), $form)->assertSessionHasNoErrors();

        $product = Product::where('sku', 'CHILLI')->sole();
        $product->forceFill(['is_active' => true, 'approved_at' => now()])->save();
        $typed = $product->variants()->where('sku', 'CHILLI-X')->sole();
        $this->assertTrue($typed->isTypedAmount());
        $this->assertSame(2, $typed->minimumQuantity(), '100 g is two steps of 50 g');
        $this->assertSame(40, $typed->stock_quantity);
        $this->assertSame('per 50 g', $typed->displayName());
        $this->assertFalse($product->variants()->where('sku', 'CHILLI-250')->sole()->isTypedAmount());

        // Two typed options, or a stock counted in pieces, are refused
        $two = $form;
        $two['sku'] = 'CHILLI-B';
        $two['variants'][0] = $row('250 g', 'B-250', ['units' => 250, 'price' => 70, 'typed_amount' => 1, 'smallest' => 250]);
        $two['variants'][1]['sku'] = 'B-X';
        $this->post(route('seller.products.store'), $two)->assertSessionHasErrors('variants');
        $pieces = ['sku' => 'CHILLI-C', 'stock_unit' => 'piece'] + $form;
        $pieces['variants'][0]['sku'] = 'C-250';
        $pieces['variants'][1]['sku'] = 'C-X';
        $this->post(route('seller.products.store'), $pieces)->assertSessionHasErrors('variants');

        // The shop page offers the amount box; the form on the seller side shows the smallest amount again
        $this->get(route('seller.products.edit', $product))->assertOk()->assertSee('data-typed-amount', false)->assertSee('value="100"', false);
        auth()->logout();
        $this->get(route('products.show', $product))->assertOk()->assertSee('data-typed-amount-box', false)->assertSee('&quot;step&quot;:50', false)->assertSee('&quot;min&quot;:100', false);

        // 350 g is a quantity of 7 steps; under the smallest amount is refused
        $this->actingAs($this->customer)->post(route('cart.add'), ['product_id' => $product->id, 'product_variant_id' => $typed->id, 'quantity' => 1])->assertRedirect();
        $this->assertSame(0, CartItem::where('product_id', $product->id)->count());
        $this->post(route('cart.add'), ['product_id' => $product->id, 'product_variant_id' => $typed->id, 'quantity' => 7])->assertRedirect(route('cart'));
        $line = CartItem::where('product_id', $product->id)->sole();
        $this->assertSame(7, $line->quantity);
        $this->assertSame(105.0, (float) $line->subtotal);

        // The cart never goes under the smallest amount
        $this->put(route('cart.update', $line), ['quantity' => 1])->assertRedirect();
        $this->assertSame(2, $line->fresh()->quantity);
        $this->put(route('cart.update', $line), ['quantity' => 7]);

        // The cart shows the amount, priced per kg, and it is changed as an amount (rounded to a step)
        $this->get(route('cart'))->assertOk()->assertSee('data-typed-line', false)->assertSee('350 g')->assertSee('per kg')
            ->assertSee('data-typed-cart-amount', false)->assertSee('name="amount" value="350"', false)->assertSee('step="50"', false)->assertDontSee('per 50 g');
        $this->assertSame(1, app(\App\Services\CartService::class)->count(), 'a typed amount is one item in the cart, not seven');
        $this->put(route('cart.update', $line), ['amount' => 1260])->assertRedirect();
        $this->assertSame(25, $line->fresh()->quantity, '1,260 g is 25 steps of 50 g (1.25 kg): more than the old list of 20');
        $this->get(route('cart'))->assertSee('1.25 kg');
        $this->put(route('cart.update', $line), ['amount' => 20])->assertRedirect();
        $this->assertSame(2, $line->fresh()->quantity, 'never under the smallest amount');
        $this->put(route('cart.update', $line), ['amount' => 350])->assertRedirect();
        $this->get(route('checkout'))->assertOk()->assertSee('data-typed-line', false)->assertSee('350 g');

        $this->product = $product;
        $result = app(OrderService::class)->createOrderFromCart($this->customer, $this->shipping());
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(2000 - 350, (int) $product->fresh()->stock_quantity);
        $this->assertSame('350 g (7 × 50 g)', $result['order']->items()->sole()->variant_name);
    }

    public function test_a_wholesale_option_labels_the_product_is_filtered_for_and_has_a_minimum_quantity(): void
    {
        $category = Category::factory()->create(['status' => 'active']);
        $this->product->forceFill(['is_active' => true, 'approved_at' => now(), 'category_id' => $category->id, 'brand' => 'Reef'])->save();
        $retail = Product::factory()->create(['seller_id' => $this->shop->id, 'category_id' => $category->id, 'is_active' => true, 'approved_at' => now(), 'name' => ['en' => 'Plain candle'], 'stock_quantity' => 5]);
        $this->assertFalse((bool) $this->product->fresh()->has_wholesale);

        $rows = fn (array $box) => [
            ['id' => $this->piece->id, 'attributes' => json_encode(['Pack' => '1 piece']), 'sku' => 'SCENT-1', 'units' => 1, 'price' => 10, 'is_active' => 1],
            ['id' => $this->box->id, 'attributes' => json_encode(['Pack' => 'Box of 24']), 'sku' => 'SCENT-24', 'units' => 24, 'price' => 200, 'is_active' => 1] + $box,
        ];
        $form = fn (array $box) => ['name_en' => 'Scent stick', 'sku' => $this->product->sku, 'category_id' => $category->id, 'price' => 10, 'brand' => 'Reef', 'has_variants' => 1, 'shared_stock' => 1, 'stock_unit' => 'piece', 'stock_quantity' => 240, 'variants' => $rows($box)];

        $this->shop->forceFill(['auto_approve_listings' => true])->save(); // the edit goes live at once
        $this->actingAs($this->shop)->get(route('seller.products.edit', $this->product))->assertOk()->assertSee('data-wholesale', false)->assertSee('data-min-quantity', false);
        $this->put(route('seller.products.update', $this->product), $form(['wholesale' => 1, 'min_quantity' => 2]))->assertSessionHasNoErrors();

        $this->assertTrue($this->box->fresh()->wholesale);
        $this->assertSame(2, $this->box->fresh()->minimumQuantity());
        $this->assertSame(1, $this->piece->fresh()->minimumQuantity());
        $this->assertTrue((bool) $this->product->fresh()->has_wholesale);
        auth()->logout();

        // The shop: a label on the card, the brand name a link, and a filter for wholesale only
        $this->get(route('products.index'))->assertOk()->assertSee('Scent stick')->assertSee('Plain candle')->assertSee('data-wholesale-label', false)->assertSee('data-wholesale-filter', false)->assertSee('data-card-brand', false);
        $this->assertContains($this->get(route('brands.show', ['brand' => 'Reef']))->status(), [200, 301, 302], 'the card links to the brand by name');
        $this->get(route('products.index', ['wholesale' => 1]))->assertOk()->assertSee('Scent stick')->assertDontSee('Plain candle');
        $this->get(route('products.show', $this->product))->assertOk()->assertSee('Sold from 2', false)->assertSee('&quot;min&quot;:2', false);

        // One box is under the minimum; two are sold
        $this->actingAs($this->customer)->post(route('cart.add'), ['product_id' => $this->product->id, 'product_variant_id' => $this->box->id, 'quantity' => 1])->assertRedirect();
        $this->assertSame(0, CartItem::where('product_id', $this->product->id)->count());
        $this->post(route('cart.add'), ['product_id' => $this->product->id, 'product_variant_id' => $this->box->id, 'quantity' => 2])->assertRedirect(route('cart'));
        $this->assertSame(2, CartItem::where('product_id', $this->product->id)->sole()->quantity);

        // No longer wholesale, or the option switched off: the label goes
        $this->actingAs($this->shop)->put(route('seller.products.update', $this->product), $form(['wholesale' => 0]))->assertSessionHasNoErrors();
        $this->assertFalse((bool) $this->product->fresh()->has_wholesale);
        $this->assertSame(1, $this->box->fresh()->minimumQuantity());
        $this->assertFalse((bool) $retail->fresh()->has_wholesale);
    }

    public function test_quantity_prices_lower_the_price_each_from_a_quantity_up(): void
    {
        $this->shop->forceFill(['auto_approve_listings' => true])->save();
        $category = Category::factory()->create(['status' => 'active']);

        // A product without variants: wholesale, sold from 6, MVR 50 each, 42 from 12 and 38 from 48
        $this->actingAs($this->shop)->get(route('seller.products.create'))->assertOk()->assertSee('data-quantity-fieldset', false)->assertSee('name="quantity_prices[0][min_qty]"', false);
        $this->post(route('seller.products.store'), [
            'name_en' => 'Incense cone', 'sku' => 'CONE', 'category_id' => $category->id, 'price' => 50, 'stock_quantity' => 500,
            'quantity_form' => 1, 'wholesale' => 1, 'min_quantity' => 6,
            'quantity_prices' => [['min_qty' => 48, 'price' => 38], ['min_qty' => 12, 'price' => 42], ['min_qty' => '', 'price' => '']],
        ])->assertSessionHasNoErrors();
        $cone = Product::where('sku', 'CONE')->sole();
        $cone->forceFill(['is_active' => true, 'approved_at' => now()])->save();
        $this->assertEquals([['min_qty' => 12, 'price' => 42.0], ['min_qty' => 48, 'price' => 38.0]], $cone->wholesale_pricing);
        $this->assertTrue((bool) $cone->fresh()->has_wholesale);
        $this->assertSame(6, $cone->minimumQuantity());
        auth()->logout();

        $this->get(route('products.show', $cone))->assertOk()->assertSee('data-quantity-note', false)->assertSee('Sold from 6')->assertSee('12+ MVR 42.00 each')->assertSee('name="quantity" type="number" inputmode="numeric" min="6"', false);
        $this->get(route('products.index', ['wholesale' => 1]))->assertOk()->assertSee('Incense cone');

        $this->actingAs($this->customer)->post(route('cart.add'), ['product_id' => $cone->id, 'quantity' => 5])->assertRedirect();
        $this->assertSame(0, CartItem::where('product_id', $cone->id)->count(), 'under the minimum');
        $this->post(route('cart.add'), ['product_id' => $cone->id, 'quantity' => 6])->assertRedirect(route('cart'));
        $line = CartItem::where('product_id', $cone->id)->sole();
        $this->assertSame(50.0, $line->unit_price);
        $this->put(route('cart.update', $line), ['quantity' => 12]);
        $this->assertSame(42.0, $line->fresh()->unit_price);
        $this->assertSame(504.0, (float) $line->fresh()->subtotal);
        $this->put(route('cart.update', $line), ['quantity' => 50]);
        $this->assertSame(38.0, $line->fresh()->unit_price);
        $this->put(route('cart.update', $line), ['quantity' => 1]);
        $this->assertSame(6, $line->fresh()->quantity, 'the cart never goes under the minimum');
        $this->put(route('cart.update', $line), ['quantity' => 12]);

        // A price under a step still wins: a step never raises what a line pays
        $this->assertSame(40.0, \App\Support\QuantityPrices::priceFor($cone->wholesale_pricing, 12, 40.0));
        $this->assertSame(50.0, \App\Support\QuantityPrices::priceFor($cone->wholesale_pricing, 11, 50.0));

        // The order is made at the quantity's price
        $this->product = $cone;
        $result = app(OrderService::class)->createOrderFromCart($this->customer, $this->shipping());
        $this->assertTrue($result['success'], $result['message'] ?? '');
        $this->assertSame(42.0, (float) $result['order']->items()->sole()->price);
        $this->assertEquals(12 * 42 + $result['order']->shipping_amount, $result['order']->total_amount);

        // On an option: the box is MVR 200, and 180 each from 5 boxes
        $this->box->update(['price_tiers' => [['min_qty' => 5, 'price' => 180]]]);
        $this->product = Product::find($this->box->product_id);
        $this->product->update(['stock_quantity' => 240]);
        $cart = $this->cartWith([[$this->box, 5]]);
        $this->assertSame(180.0, $cart->items()->sole()->unit_price);
        $cart->items()->sole()->update(['quantity' => 4]);
        $this->assertSame(200.0, $cart->items()->sole()->unit_price);
    }
}
