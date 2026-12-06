<?php

namespace App\Services;

use App\Http\Requests\Seller\ProductRequest;
use App\Models\Product;
use App\Support\ProductAccessories;
use App\Traits\SecureFileUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Writes a shop's product form to a product: its columns, the video, pre-order and quote fields, the
 * main image, the variants (VariantService::sync) and the multi-buy offer (MultiBuyService).
 * Seller\ProductController's store and update use it, and so does approving an edit that waited
 * for review (ProductReviewService), so all three save a product the same way.
 *
 * The form, as formFromRequest() reads it:
 *   product    fillable columns (Seller\ProductRequest::productAttributes())
 *   extra      video, pre-order and quote columns, forceFilled (only those the form sent)
 *   variants   variant rows for VariantService::sync() (empty when variants are off)
 *   multibuy   the multi-buy fieldset, or null when the form did not have it
 *   main_image an upload, the path of a file already stored, or null to keep the image
 *   gallery    the photos after the main one: paths to remove and new uploads, or "set" (the whole list, from a
 *              reviewed edit); null when the form did not have the section
 *
 * @phpstan-type Form array{product: array<string, mixed>, extra: array<string, mixed>, variants: list<array<string, mixed>>, multibuy: array<string, mixed>|null, main_image: UploadedFile|string|null, launch?: array<string, mixed>, accessories?: list<int>|null, gallery?: array{remove?: list<string>, new?: list<UploadedFile>, set?: list<string>}|null}
 */
class ProductEditService
{
    use SecureFileUpload;

    public function __construct(protected VariantService $variants, protected MultiBuyService $multibuy) {}

    /**
     * @return Form
     */
    public function formFromRequest(ProductRequest $request): array
    {
        $file = $request->file('main_image');

        return [
            'product' => $request->productAttributes(),
            'extra' => $request->videoAttributes() + $request->preorderAttributes() + $request->quoteAttributes(),
            'variants' => array_values($request->variantRows()),
            'multibuy' => $request->has('multibuy') ? (array) ($request->validated()['multibuy'] ?? []) : null,
            'main_image' => $file instanceof UploadedFile ? $file : null,
            'launch' => $request->comingSoonAttributes(), // "coming soon": applied at once, never reviewed
            'accessories' => $request->accessoryIds(), // null: the form had no "Goes well with" section
            // null: the form had no "More photos" section
            'gallery' => $request->boolean('gallery_form') ? [
                'remove' => array_values(array_filter((array) $request->input('gallery_remove', []), 'is_string')),
                'new' => array_values(array_filter((array) $request->file('more_images', []), fn ($file) => $file instanceof UploadedFile)),
            ] : null,
        ];
    }

    /**
     * Save the form to the product (a new one is created). The caller sets seller_id and
     * is_active on a new product first.
     *
     * @param  Form  $form
     */
    public function apply(Product $product, array $form): Product
    {
        $product->fill($form['product']);
        if (! $product->exists && $product->has_variants && ! $product->shared_stock) {
            $product->stock_quantity = 0; // set from the variants below
        }
        if ($product->has_variants && $product->shared_stock) {
            $form['extra'] = ['preorder_enabled' => false] + $form['extra']; // one shared stock takes no pre-orders (StockUnits)
        }
        $product->forceFill($form['extra']); // video link, pre-orders (a new date emails waiting customers), quote minimum
        $product->forceFill($form['launch'] ?? []); // "coming soon" and its launch day
        // Only for a shop an admin allowed them: an edit approved after the shop lost them keeps them off
        if ($product->seller_id && $product->preorder_enabled && $product->isDirty('preorder_enabled') && ! $product->seller?->allowsPreorders()) {
            $product->forceFill(['preorder_enabled' => false]);
        }
        if ($product->seller_id && $product->coming_soon && $product->isDirty('coming_soon') && ! $product->seller?->allowsComingSoon()) {
            $product->forceFill(['coming_soon' => false, 'available_on' => null]);
        }
        $product->save();

        $this->storeImage($product, $form['main_image']);
        $this->variants->sync($product, $form['variants']);
        if ($form['multibuy'] !== null) {
            $this->multibuy->saveFromForm($product, $form['multibuy']);
        }
        if (($form['accessories'] ?? null) !== null) {
            ProductAccessories::sync($product, $form['accessories']);
        }
        if (($form['gallery'] ?? null) !== null) {
            $paths = $form['gallery']['set'] ?? array_values(array_diff($this->galleryPaths($product), $form['gallery']['remove'] ?? []));
            foreach ($form['gallery']['new'] ?? [] as $file) {
                if (count($paths) < self::MAX_GALLERY && ($path = $this->storeFileSecurely($file, 'products'))) {
                    $paths[] = $path;
                }
            }
            $this->syncGallery($product, $paths);
        }

        return $product;
    }

    /**
     * The main image: a new upload, or a file stored earlier (an edit that waited for review).
     * The old file and its image row are replaced.
     */
    public function storeImage(Product $product, UploadedFile|string|null $image): void
    {
        $path = $image instanceof UploadedFile ? $this->storeFileSecurely($image, 'products') : $image;
        if (! $path || $path === $product->main_image) {
            return;
        }

        if ($product->main_image) {
            $this->deleteFile($product->main_image);
        }

        $product->forceFill(['main_image' => $path])->save();

        $product->images()->where('is_main', true)->delete();
        $product->images()->create([
            'url' => Storage::url($path),
            'alt_text' => $product->getTranslation('name', 'en', false),
            'is_main' => true,
            'sort_order' => 0,
        ]);
    }

    /** The photos a product can have after its main image. */
    public const MAX_GALLERY = 8;

    /**
     * The product's photos after the main one, as stored paths in the order shoppers see them.
     *
     * @return list<string>
     */
    public function galleryPaths(Product $product): array
    {
        return array_values($product->images()->where('is_main', false)->orderBy('sort_order')->orderBy('id')->pluck('url')
            ->map(fn ($url) => self::pathOf((string) $url))->filter()->all());
    }

    /** The stored path behind an image's public address ("/storage/products/a.jpg" is "products/a.jpg"). */
    public static function pathOf(string $url): string
    {
        return str_contains($url, '/storage/') ? Str::after($url, '/storage/') : '';
    }

    /**
     * Make the product's photos after the main one exactly these stored paths, in this order: the others
     * are deleted with their files.
     *
     * @param  list<string>  $paths
     */
    public function syncGallery(Product $product, array $paths): void
    {
        $paths = array_slice(array_values(array_unique($paths)), 0, self::MAX_GALLERY);
        $rows = $product->images()->where('is_main', false)->get()->keyBy(fn ($image) => self::pathOf((string) $image->url));
        foreach ($rows as $path => $row) {
            if (! in_array($path, $paths, true)) {
                $row->delete();
                if ($path !== '' && $path !== $product->main_image) {
                    $this->deleteFile($path);
                }
            }
        }
        foreach ($paths as $n => $path) {
            if ($row = $rows->get($path)) {
                $row->update(['sort_order' => $n + 1]);
            } elseif (Storage::disk('public')->exists($path)) {
                $product->images()->create(['url' => Storage::url($path), 'alt_text' => $product->getTranslation('name', 'en', false), 'is_main' => false, 'sort_order' => $n + 1]);
            }
        }
    }

    /** Store an upload for an edit waiting for review; null when it is not a usable image. */
    public function stageUpload(UploadedFile $file, string $directory): ?string
    {
        return $this->storeFileSecurely($file, $directory);
    }

    /** Delete a file an edit waiting for review had stored (and its WebP copies). */
    public function deleteStaged(string $path): void
    {
        $this->deleteFile($path);
    }
}
