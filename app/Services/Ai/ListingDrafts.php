<?php

namespace App\Services\Ai;

use App\Models\AiListing;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductEditService;
use App\Support\ProductLists;
use App\Support\ProductSpecs;
use Illuminate\Support\Facades\Storage;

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
        foreach (['name_dv' => 'name', 'description_dv' => 'description'] as $field => $column) {
            if (($fields[$field] ?? '') !== '') {
                $product->setTranslation($column, 'dv', (string) $fields[$field]);
            }
        }
        $product->fill(array_intersect_key($fields, array_flip(['brand', 'weight', 'category_id'])));
        // The fuller product page's boxes (docs/PRODUCT_PAGE_BUILD.md, Part 5), cleaned as the form would
        if (($specs = ProductSpecs::clean($fields['specs'] ?? [])) !== []) {
            $product->specs = $specs;
        }
        foreach (['highlights' => ProductLists::HIGHLIGHTS, 'in_the_box' => ProductLists::IN_THE_BOX] as $column => $limits) {
            if (($list = ProductLists::clean($fields[$column] ?? [], $limits)) !== []) {
                $product->{$column} = $list;
            }
        }
    }

    /**
     * The draft's specification rows with where each came from: "label", "web" (with its page) or "unsure".
     *
     * @return list<array{label: string, value: string, from: string, url: string}>
     */
    public static function specRows(AiListing $listing): array
    {
        $sources = array_values((array) ($listing->draft['spec_sources'] ?? []));
        $rows = [];
        foreach (ProductSpecs::clean($listing->draft['fields']['specs'] ?? []) as $i => $row) {
            $rows[] = $row + ['from' => (string) ($sources[$i]['from'] ?? 'label'), 'url' => (string) ($sources[$i]['url'] ?? '')];
        }

        return $rows;
    }

    /**
     * A draft made from a product page (not from a label): everything it holds came from that page, so each
     * mark that says "label" says "web", and each specification row points at the page.
     *
     * @param  array<string, mixed>  $draft
     * @return array<string, mixed>
     */
    public static function fromPage(array $draft, string $url): array
    {
        $draft['marks'] = array_map(fn ($mark) => $mark === 'label' ? 'web' : $mark, (array) ($draft['marks'] ?? []));
        $draft['spec_sources'] = array_map(
            fn ($source) => in_array($source['from'] ?? 'label', ['label', 'web'], true) ? ['from' => 'web', 'url' => ($source['url'] ?? '') ?: $url] : $source,
            array_values((array) ($draft['spec_sources'] ?? [])),
        );

        return $draft;
    }

    /**
     * Where the web differed from the label: the look-up's list and the writer's.
     *
     * @return list<array<string, string>>
     */
    public static function differences(AiListing $listing): array
    {
        return array_values(array_merge((array) ($listing->found['differences'] ?? []), (array) ($listing->draft['differences'] ?? [])));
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
     * The maker's photos found online (Part 3) are added after the shop's own, only the ones ticked and only
     * when the shop confirmed it may use them; the others are deleted.
     *
     * @param  list<int>  $keep  indexes into the draft's photos
     * @param  list<int>  $keepWeb  indexes into the maker's photos
     * @param  string|null  $main  the photo to be the main image: "own:2" or "web:0"; otherwise the first one kept
     */
    public function attach(Product $product, AiListing $listing, array $keep, bool $uploadedMain, ProductEditService $editor, array $keepWeb = [], bool $webAllowed = false, ?string $main = null): void
    {
        $paths = (array) $listing->photos;
        $public = [];
        $mainPath = null;
        foreach ($keep as $n) {
            if (isset($paths[$n]) && ($path = $this->photos->toPublic((string) $paths[$n]))) {
                $public[] = $path;
                $mainPath = $main === 'own:'.$n ? $path : $mainPath;
            }
        }
        $web = array_values((array) ($listing->found['maker_photos'] ?? []));
        $usedWeb = [];
        if ($webAllowed) {
            foreach ($keepWeb as $n) {
                if (isset($web[$n]) && is_string($web[$n]) && Storage::disk('public')->exists($web[$n])) {
                    $usedWeb[] = $public[] = $web[$n];
                    $mainPath = $main === 'web:'.$n ? $web[$n] : $mainPath;
                }
            }
        }
        ListingLookup::deletePhotos((array) $listing->found, $usedWeb);
        // The photo the shop marked as the main one goes first (one it did not keep cannot be the main image)
        if ($mainPath !== null) {
            $public = array_values(array_unique(array_merge([$mainPath], $public)));
        }
        if (! $uploadedMain && $public !== []) {
            $editor->storeImage($product, array_shift($public));
        }
        $order = (int) $product->images()->max('sort_order');
        foreach ($public as $path) {
            $product->images()->create(['url' => Storage::url($path), 'alt_text' => $product->getTranslation('name', 'en', false), 'is_main' => false, 'sort_order' => ++$order]);
        }

        $tags = array_values(array_filter((array) ($listing->draft['fields']['tags'] ?? []), 'is_string'));
        $product->forceFill(['ai_listing_id' => $listing->id] + ($tags !== [] && empty($product->tags) ? ['tags' => $tags] : []))->save();
        // Which of the maker's photos went on the product, for the admin's panel
        $listing->update(['status' => AiListing::USED, 'product_id' => $product->id, 'found' => $listing->found === null ? null : array_merge((array) $listing->found, ['used_maker_photos' => $usedWeb])]);
    }
}
