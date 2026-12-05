<?php

namespace App\Jobs;

use App\Models\AiListing;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\ListingDrafts;
use App\Services\Ai\ListingLookup;
use App\Services\Ai\ListingReader;
use App\Services\ProductImportService;
use RuntimeException;

/**
 * The listing helper from a link instead of photos: the shop pasted the address of the product's page (the
 * maker's or a shop's). The page is fetched safely and read (ProductImportService, as "Import from a link"
 * does), the helper reads the product out of it as it reads a label, and the page's photos are kept to offer
 * the shop, used only if it ticks that it may use them. The page is the source, so nothing more is searched:
 * the draft is written next (WriteListing), and every field is marked "from the web" with the page.
 */
class ReadListingLink extends ReadListingPhotos
{
    public function handle(ListingReader $reader): void
    {
        $listing = $this->listing->fresh();
        if (! $listing || $listing->status !== AiListing::READING || blank($listing->source_url)) {
            return;
        }
        $imports = app(ProductImportService::class);

        try {
            $page = $imports->page((string) $listing->source_url);
        } catch (RuntimeException $e) {
            $this->giveUp($listing, $e->getMessage());

            return;
        }

        try {
            $read = $reader->readPage($listing, $page);
        } catch (AiUnavailable $e) {
            if ($e->retry && $this->attempts() < $this->tries) {
                $this->release(60);

                return;
            }
            $this->giveUp($listing, $e->getMessage());

            return;
        }
        if (! $read['is_product']) {
            $this->giveUp($listing, $read['problem'] !== '' ? $read['problem'] : __('No product could be read from that page. Check the link opens one product, or add it from photos.'), $read);

            return;
        }

        // The page's own photos, offered to the shop (it must tick that it may use them)
        $photos = [];
        foreach (array_slice($page['details']['images'], 0, ListingLookup::MAX_PHOTOS * 2) as $src) {
            if (count($photos) >= ListingLookup::MAX_PHOTOS) {
                break;
            }
            if ($path = $imports->downloadImage($src)) {
                $photos[] = $path;
            }
        }

        $draft = $reader->draft($read);
        if (empty($draft['fields']['weight']) && ($page['details']['weight'] ?? null)) {
            $draft['fields']['weight'] = min(999.99, round((float) $page['details']['weight'], 2));
            $draft['marks']['weight'] = 'web';
        }
        $listing->update([
            'read' => $read,
            'draft' => ListingDrafts::fromPage($draft, $page['url']),
            'found' => ['facts' => [], 'maker_url' => $page['url'], 'maker_photos' => $photos, 'differences' => [], 'weight_kg' => null, 'sources' => [['url' => $page['url'], 'title' => $page['details']['name']]], 'skipped' => null],
            'failure' => null,
        ]);
        WriteListing::dispatch($listing);
    }
}
