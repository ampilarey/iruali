<?php

namespace App\Console\Commands;

use App\Models\AiListing;
use App\Services\Ai\ListingLookup;
use App\Services\Ai\ListingPhotos;
use Illuminate\Console\Command;

/**
 * Listing helper drafts that were not used within 30 days are deleted with their photos
 * (docs/AI_LISTING_BUILD.md, Part 2). A draft that became a product keeps its record (what was read and
 * found, for the admin) but its private photos go: the photos the shop kept are on the product. The maker's
 * photos a draft downloaded (Part 3) go with the draft.
 */
class PruneAiListings extends Command
{
    protected $signature = 'ai:prune-listings {--days=30}';

    protected $description = 'Delete listing helper drafts not used within 30 days, and their photos';

    public function handle(ListingPhotos $photos): int
    {
        $before = now()->subDays(max(1, (int) $this->option('days')));
        $deleted = 0;
        AiListing::whereIn('status', [AiListing::READY, AiListing::FAILED, AiListing::DISCARDED, AiListing::READING])
            ->where('updated_at', '<', $before)
            ->chunkById(100, function ($listings) use ($photos, &$deleted) {
                foreach ($listings as $listing) {
                    $photos->deleteAll($listing);
                    ListingLookup::deletePhotos((array) $listing->found);
                    $listing->delete();
                    $deleted++;
                }
            });

        $cleared = 0;
        AiListing::where('status', AiListing::USED)->where('updated_at', '<', $before)->whereNotNull('photos')
            ->chunkById(100, function ($listings) use ($photos, &$cleared) {
                foreach ($listings as $listing) {
                    if ((array) $listing->photos === []) {
                        continue;
                    }
                    $photos->deleteAll($listing);
                    $listing->forceFill(['photos' => []])->saveQuietly();
                    $cleared++;
                }
            });

        $this->info("Deleted {$deleted} old drafts; cleared the photos of {$cleared} used ones.");

        return self::SUCCESS;
    }
}
