<?php

namespace App\Jobs;

use App\Models\AiListing;
use App\Notifications\ListingDraftReady;
use App\Services\Ai\ListingLookup;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * The second step after a listing's label was read (docs/AI_LISTING_BUILD.md, Part 3): looking the product
 * up online. Whatever happens, the draft from the label then becomes ready: a look-up that fails or finds
 * nothing only adds a line saying so. Kept under the queue's 90-second retry time like ReadListingPhotos.
 */
class LookUpListing implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 85;

    public function __construct(public AiListing $listing) {}

    public function handle(ListingLookup $lookup): void
    {
        $listing = $this->listing->fresh();
        if (! $listing || $listing->status !== AiListing::READING || $listing->read === null) {
            return;
        }
        $found = $lookup->run($listing);
        $this->ready($listing, $found, $lookup->addToDraft((array) $listing->draft, $found));
    }

    public function failed(?Throwable $e): void
    {
        $listing = $this->listing->fresh();
        if ($listing && $listing->status === AiListing::READING && $listing->read !== null) {
            $this->ready($listing, ['facts' => [], 'maker_url' => '', 'maker_photos' => [], 'differences' => [], 'sources' => [], 'skipped' => 'failed'], (array) $listing->draft);
        }
    }

    /** @param array<string, mixed> $found  @param array<string, mixed> $draft */
    protected function ready(AiListing $listing, array $found, array $draft): void
    {
        $listing->update(['found' => $found, 'draft' => $draft, 'status' => AiListing::READY]);
        try {
            $listing->startedBy?->notify(new ListingDraftReady($listing));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
