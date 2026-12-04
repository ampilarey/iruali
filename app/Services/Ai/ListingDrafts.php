<?php

namespace App\Services\Ai;

use App\Models\AiListing;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductEditService;

/**
 * A ready listing-helper draft and the product form (docs/AI_LISTING_BUILD.md, Part 2): filling a new product
 * from it, and, when the shop saves, putting the photos it kept on the product and linking the two. Price and
 * stock are never filled. A product made from a draft always waits for an admin's approval.
 */
class ListingDrafts
{
    public function __construct(protected ListingPhotos $photos) {}

    /** The shop's ready draft by its id, when the shop may use the helper; else null. */
    public function forShop(User $shop, mixed $id): ?AiListing
    {
        if (! is_numeric($id) || ! AiAccess::allowed($shop)) {
            return null;
        }

        return AiListing::where('seller_id', $shop->id)->where('status', AiListing::READY)->find((int) $id);
    }

    public function fill(Product $product, AiListing $listing): void
    {
        $fields = (array) ($listing->draft['fields'] ?? []);
        if (($fields['name_en'] ?? '') !== '') {
            $product->setTranslation('name', 'en', (string) $fields['name_en']);
        }
        if (($fields['description_en'] ?? '') !== '') {
            $product->setTranslation('description', 'en', (string) $fields['description_en']);
        }
        $product->fill(array_intersect_key($fields, array_flip(['brand', 'weight', 'category_id'])));
    }

    /** @return array<string, string> form field => "label", "unsure" or "web" */
    public function marks(AiListing $listing): array
    {
        return array_map('strval', (array) ($listing->draft['marks'] ?? []));
    }

    /**
     * The saved product gets the photos the shop kept (in its order; the first is the main image unless the
     * shop uploaded one) and is linked to the draft, which is then used.
     *
     * @param  list<int>  $keep  indexes into the draft's photos
     */
    public function attach(Product $product, AiListing $listing, array $keep, bool $uploadedMain, ProductEditService $editor): void
    {
        $paths = (array) $listing->photos;
        $public = [];
        foreach ($keep as $n) {
            if (isset($paths[$n]) && ($path = $this->photos->toPublic((string) $paths[$n]))) {
                $public[] = $path;
            }
        }
        if (! $uploadedMain && $public !== []) {
            $editor->storeImage($product, array_shift($public));
        }
        $order = (int) $product->images()->max('sort_order');
        foreach ($public as $path) {
            $product->images()->create(['url' => \Illuminate\Support\Facades\Storage::url($path), 'alt_text' => $product->getTranslation('name', 'en', false), 'is_main' => false, 'sort_order' => ++$order]);
        }

        $product->forceFill(['ai_listing_id' => $listing->id])->save();
        $listing->update(['status' => AiListing::USED, 'product_id' => $product->id]);
    }
}
