<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductChangeRequest;
use App\Services\ProductEditService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * "More photos" on the Seller Centre product form: photos after the main image, added several at a time and
 * removed with a tick. On a live product of a shop that is reviewed they wait for an admin like any edit.
 */
class ProductMorePhotosTest extends ProductChangeReviewTest
{
    /** @return list<string> */
    protected function gallery(Product $product): array
    {
        return app(ProductEditService::class)->galleryPaths($product);
    }

    public function test_a_new_product_keeps_its_main_image_and_the_other_photos_in_order(): void
    {
        $this->actingAs($this->shop)->get(route('seller.products.create'))->assertOk()->assertSee('data-more-photos', false)->assertSee('name="more_images[]"', false);

        $this->post(route('seller.products.store'), $this->form(new Product(['name' => ['en' => 'Reef Mug'], 'description' => ['en' => 'A mug.'], 'sku' => 'MUG-1', 'category_id' => $this->category->id, 'price' => 80, 'stock_quantity' => 5]), [
            'gallery_form' => 1,
            'main_image' => UploadedFile::fake()->image('main.jpg', 600, 600),
            'more_images' => [UploadedFile::fake()->image('side.jpg', 600, 600), UploadedFile::fake()->image('back.png', 600, 600)],
        ]))->assertSessionHasNoErrors()->assertRedirect();

        $product = Product::where('sku', 'MUG-1')->sole();
        $this->assertNotNull($product->main_image);
        $this->assertCount(2, $this->gallery($product));
        $this->assertSame(1, $product->images()->where('is_main', true)->count());
        $this->assertSame([1, 2], $product->images()->where('is_main', false)->orderBy('sort_order')->pluck('sort_order')->all());
        foreach ($this->gallery($product) as $path) {
            Storage::disk('public')->assertExists($path);
        }
    }

    public function test_photos_are_added_and_removed_on_a_product_not_yet_approved(): void
    {
        $product = $this->liveProduct(['approved_at' => null, 'is_active' => false]);
        $this->actingAs($this->shop)->put(route('seller.products.update', $product), $this->form($product, ['gallery_form' => 1, 'more_images' => [UploadedFile::fake()->image('a.jpg'), UploadedFile::fake()->image('b.jpg')]]))->assertSessionHasNoErrors();
        [$first, $second] = $this->gallery($product);

        $this->get(route('seller.products.edit', $product))->assertOk()->assertSee('data-gallery-photo', false)->assertSee('value="'.$first.'"', false);

        $this->put(route('seller.products.update', $product), $this->form($product, ['gallery_form' => 1, 'gallery_remove' => [$first], 'more_images' => [UploadedFile::fake()->image('c.jpg')]]))->assertSessionHasNoErrors();
        $now = $this->gallery($product);
        $this->assertCount(2, $now);
        $this->assertSame($second, $now[0]);
        Storage::disk('public')->assertMissing($first);

        // A form without the section (an older page, another tool) leaves the photos alone
        $this->put(route('seller.products.update', $product), $this->form($product, ['name_en' => 'Reef Tee 2']))->assertSessionHasNoErrors();
        $this->assertSame($now, $this->gallery($product));
    }

    public function test_no_more_than_the_limit_and_only_pictures(): void
    {
        $product = $this->liveProduct(['approved_at' => null, 'is_active' => false]);
        $many = array_map(fn ($n) => UploadedFile::fake()->image("p{$n}.jpg"), range(1, ProductEditService::MAX_GALLERY + 1));
        $this->actingAs($this->shop)->put(route('seller.products.update', $product), $this->form($product, ['gallery_form' => 1, 'more_images' => $many]))->assertSessionHasErrors('more_images');
        $this->put(route('seller.products.update', $product), $this->form($product, ['gallery_form' => 1, 'more_images' => [UploadedFile::fake()->create('notes.pdf', 10, 'application/pdf')]]))->assertSessionHasErrors('more_images.0');
        $this->assertSame([], $this->gallery($product));

        // Seven kept and three sent: one place is left
        $this->put(route('seller.products.update', $product), $this->form($product, ['gallery_form' => 1, 'more_images' => array_slice($many, 0, 7)]))->assertSessionHasNoErrors();
        $this->put(route('seller.products.update', $product), $this->form($product, ['gallery_form' => 1, 'more_images' => [UploadedFile::fake()->image('x.jpg'), UploadedFile::fake()->image('y.jpg'), UploadedFile::fake()->image('z.jpg')]]))->assertSessionHasNoErrors();
        $this->assertCount(ProductEditService::MAX_GALLERY, $this->gallery($product));
    }

    public function test_on_a_live_product_new_photos_wait_for_an_admin_and_go_live_on_approval(): void
    {
        $product = $this->liveProduct();
        $old = UploadedFile::fake()->image('old.jpg')->store('products', 'public');
        app(ProductEditService::class)->syncGallery($product, [$old]);

        $this->actingAs($this->shop)->put(route('seller.products.update', $product), $this->form($product, ['gallery_form' => 1, 'gallery_remove' => [$old], 'more_images' => [UploadedFile::fake()->image('new.jpg')]]))->assertSessionHasNoErrors();

        $change = ProductChangeRequest::where('product_id', $product->id)->where('status', ProductChangeRequest::PENDING)->sole();
        $this->assertSame([$old], $this->gallery($product), 'shoppers still see the approved photos');
        $this->assertCount(1, $change->payload['gallery']);
        $new = $change->payload['gallery'][0];
        $this->assertContains($new, $change->stagedFiles());
        Storage::disk('public')->assertExists($old);

        $this->get(route('seller.products.edit', $product))->assertOk()->assertSee('value="'.$new.'"', false)->assertSee('Waiting for review')->assertDontSee('value="'.$old.'"', false);

        $admin = $this->staff('admin');
        $this->actingAs($admin)->get(route('admin.product-changes.show', $change))->assertOk()->assertSee('Photo added')->assertSee('Photo removed');
        $this->post(route('admin.product-changes.approve', $change))->assertSessionHas('success');

        $this->assertSame([$new], $this->gallery($product));
        Storage::disk('public')->assertExists($new);
        Storage::disk('public')->assertMissing($old);
    }

    public function test_a_rejected_or_withdrawn_edit_deletes_its_new_photos_and_keeps_the_live_ones(): void
    {
        $product = $this->liveProduct();
        $old = UploadedFile::fake()->image('old.jpg')->store('products', 'public');
        app(ProductEditService::class)->syncGallery($product, [$old]);

        $this->actingAs($this->shop)->put(route('seller.products.update', $product), $this->form($product, ['gallery_form' => 1, 'more_images' => [UploadedFile::fake()->image('new.jpg')]]));
        $change = ProductChangeRequest::where('product_id', $product->id)->where('status', ProductChangeRequest::PENDING)->sole();
        $new = array_values(array_diff($change->payload['gallery'], [$old]))[0];

        $this->post(route('seller.products.changes.withdraw', $product))->assertRedirect();

        Storage::disk('public')->assertMissing($new);
        Storage::disk('public')->assertExists($old);
        $this->assertSame([$old], $this->gallery($product));

        // Saving the form with nothing changed asks for no review
        $this->put(route('seller.products.update', $product), $this->form($product, ['gallery_form' => 1]));
        $this->assertFalse(ProductChangeRequest::where('product_id', $product->id)->where('status', ProductChangeRequest::PENDING)->exists());
    }
}
