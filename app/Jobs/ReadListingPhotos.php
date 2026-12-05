<?php

namespace App\Jobs;

use App\Models\AiListing;
use App\Notifications\ListingDraftReady;
use App\Services\Ai\AiSettings;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\ListingLookup;
use App\Services\Ai\ListingReader;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Reads a listing's photos in the queue (docs/AI_LISTING_BUILD.md, Part 2): reading takes 20 to 60 seconds,
 * too long for a page. The worker runs every minute (routes/console.php); this job's own time limit keeps it
 * under the database queue's 90-second retry time, so a second worker never picks it up while it runs.
 * Only a listing still "reading" is read, so a retry never reads it twice.
 */
class ReadListingPhotos implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 85;

    public function __construct(public AiListing $listing) {}

    public function handle(ListingReader $reader): void
    {
        $listing = $this->listing->fresh();
        if (! $listing || $listing->status !== AiListing::READING) {
            return;
        }

        try {
            $read = $reader->read($listing);
        } catch (AiUnavailable $e) {
            if ($e->retry && $this->attempts() < $this->tries) {
                $this->release(60);

                return;
            }
            $this->giveUp($listing, $e->getMessage());

            return;
        }

        if (! $read['is_product']) {
            $this->giveUp($listing, $read['problem'] !== '' ? $read['problem'] : __('No product could be read from these photos. Take a clear photo of the front and of the label.'), $read);

            return;
        }

        // Next: looked up online when it can be (Part 3), then written (Part 4); the shop sees the draft after that
        $listing->update(['read' => $read, 'draft' => $reader->draft($read), 'failure' => null]);
        // (the look-up can be switched off for every shop, or for this one: AiSettings::webLookupFor())
        app(ListingLookup::class)->canRun($read) && app(AiSettings::class)->webLookupFor($listing->shop)
            ? LookUpListing::dispatch($listing) : WriteListing::dispatch($listing);
    }

    public function failed(?Throwable $e): void
    {
        $listing = $this->listing->fresh();
        if ($listing && $listing->status === AiListing::READING) {
            $this->giveUp($listing, __('The helper could not finish reading these photos. Try again in a few minutes.'));
        }
    }

    /** @param array<string, mixed>|null $read */
    protected function giveUp(AiListing $listing, string $message, ?array $read = null): void
    {
        $listing->update(['status' => AiListing::FAILED, 'failure' => mb_substr($message, 0, 255), 'read' => $read]);
        $this->tell($listing);
    }

    protected function tell(AiListing $listing): void
    {
        try {
            $listing->startedBy?->notify(new ListingDraftReady($listing));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
