<?php

namespace App\Jobs;

use App\Models\AiListing;
use App\Notifications\ListingDraftReady;
use App\Services\Ai\AiFees;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\ListingWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * The last step of a listing-helper draft (docs/AI_LISTING_BUILD.md, Part 4): the description, tags and the
 * Dhivehi draft are written, then the draft is ready for the shop. If writing fails, the draft from the label
 * (and the web) is ready as it is. Kept under the queue's 90-second retry time like the other steps.
 */
class WriteListing implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 85;

    public function __construct(public AiListing $listing) {}

    public function handle(ListingWriter $writer): void
    {
        $listing = $this->listing->fresh();
        if (! $listing || $listing->status !== AiListing::READING || $listing->read === null) {
            return;
        }
        try {
            $draft = $writer->write($listing);
        } catch (AiUnavailable) {
            $draft = (array) $listing->draft;
        }
        $this->ready($listing, $draft);
    }

    public function failed(?Throwable $e): void
    {
        $listing = $this->listing->fresh();
        if ($listing && $listing->status === AiListing::READING && $listing->read !== null) {
            $this->ready($listing, (array) $listing->draft);
        }
    }

    /** @param array<string, mixed> $draft */
    protected function ready(AiListing $listing, array $draft): void
    {
        $listing->update(['draft' => $draft, 'status' => AiListing::READY]);
        // A shop other than iruali's own pays for a ready draft (a free try first): never for a failed one
        app(AiFees::class)->charge($listing);
        try {
            $listing->startedBy?->notify(new ListingDraftReady($listing));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
