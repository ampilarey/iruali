<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Jobs\ReadListingLink;
use App\Jobs\ReadListingPhotos;
use App\Models\AiListing;
use App\Models\User;
use App\Services\Ai\AiAccess;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiFees;
use App\Services\Ai\AiSettings;
use App\Services\Ai\ListingPhotos;
use App\Support\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Seller Centre → Products → "Add from photos" (docs/AI_LISTING_BUILD.md, Part 2): the shop uploads photos of
 * one product, the helper reads them in the queue, and the product form opens filled in for the shop to check,
 * price and save. Every route is a 404 for a shop that may not use the helper (AiAccess), so with the helper
 * off nothing of it shows.
 */
class ListingHelperController extends Controller
{
    protected function shop(): User
    {
        return CurrentShop::get();
    }

    protected function mustBeAllowed(): void
    {
        abort_unless(AiAccess::allowed($this->shop()), 404);
    }

    protected function own(AiListing $listing): void
    {
        $this->mustBeAllowed();
        abort_unless((int) $listing->seller_id === (int) $this->shop()->id, 404);
    }

    /** "Add from a web page": the same form with a link box instead of the photo chooser. */
    public function createFromPage(AiSettings $settings): View
    {
        return $this->create($settings, 'link');
    }

    public function create(AiSettings $settings, string $mode = 'photos'): View
    {
        $this->mustBeAllowed();

        $shop = $this->shop();

        return view('seller.listing-helper.create', [
            'mode' => $mode,
            'maxPhotos' => $settings->photosFor($shop),
            // A shop that pays is shown the cost once, and agrees, before its first upload
            'mustAgree' => ! \App\Support\OwnShop::is($shop) && $shop->ai_listings_agreed_at === null,
            'isOwner' => (int) auth()->id() === (int) $shop->id,
            'fee' => $settings->feeFor($shop),
            'freeLeft' => (int) $shop->ai_listing_free_left,
            'isOwnShop' => \App\Support\OwnShop::is($shop),
            'recent' => AiListing::where('seller_id', $this->shop()->id)->whereIn('status', [AiListing::READING, AiListing::READY, AiListing::FAILED])->latest('id')->limit(10)->get(),
        ]);
    }

    public function store(Request $request, AiSettings $settings, AiBudget $budget, ListingPhotos $photos, AiFees $fees): RedirectResponse
    {
        $this->mustBeAllowed();
        $max = $settings->photosFor($this->shop());
        $mustAgree = ! \App\Support\OwnShop::is($this->shop()) && $this->shop()->ai_listings_agreed_at === null;
        // Only the shop's owner agrees to what it costs; staff can use it once the owner has
        if ($mustAgree && (int) $request->user()->id !== (int) $this->shop()->id) {
            return back()->withErrors(['agree' => __('The shop\'s owner has to open this page once and agree to what the listing helper costs.')]);
        }
        if ($mustAgree && ! $request->boolean('agree')) {
            return back()->withInput()->withErrors(['agree' => __('Please read what the listing helper costs and tick that you agree.')]);
        }
        // Photos of the product ("Add from photos"), or the address of its page ("Add from a web page": the page is
        // read instead, ReadListingLink). Each has a page of its own; the form says which it is.
        $link = trim((string) $request->input('link'));
        $byLink = $request->input('mode') === 'link' || ($link !== '' && ! $request->hasFile('photos'));
        $request->validate([
            'link' => [$byLink ? 'required' : 'nullable', 'string', 'max:500', 'url:http,https'],
            'photos' => [$byLink ? 'nullable' : 'required', 'array', 'min:1', 'max:'.$max],
            'photos.*' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:'.ListingPhotos::MAX_KB],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'photos.required' => __('Choose at least one photo of the product, or paste a link to its page.'),
            'link.url' => __('Paste the full address of the product\'s page, starting with https://'),
            'link.required' => __('Paste the full address of the product\'s page, starting with https://'),
            'photos.max' => __('Up to :count photos for one product.', ['count' => $max]),
            'photos.*.image' => __('Each file must be a photo (JPEG, PNG or WebP).'),
            'photos.*.mimes' => __('Each file must be a photo (JPEG, PNG or WebP).'),
            'photos.*.max' => __('Each photo can be up to 8 MB.'),
        ]);

        $shop = $this->shop();
        $today = AiListing::where('seller_id', $shop->id)->where('created_at', '>=', now()->startOfDay())->count();
        if ($today >= $settings->dailyFor($shop)) {
            return back()->withErrors(['photos' => __('Your shop has used the listing helper :count times today, the most for one day. Try again tomorrow, or add the product yourself.', ['count' => $settings->dailyFor($shop)])]);
        }
        $monthly = $settings->monthlyListingsFor($shop);
        if ($monthly > 0 && AiListing::where('seller_id', $shop->id)->where('created_at', '>=', now()->startOfMonth())->count() >= $monthly) {
            return back()->withErrors(['photos' => __('Your shop has used the listing helper :count times this month, the most for one month. It works again on the 1st; meanwhile, add the product yourself.', ['count' => $monthly])]);
        }
        if ($fees->overUnpaidLimit($shop)) {
            return back()->withErrors(['photos' => __('Your listing helper fees not yet taken from a payout have reached :limit. It works again after your next payout.', ['limit' => \App\Support\Money::format($settings->unpaidLimitFor($shop))])]);
        }
        if (! $budget->allows($shop)) {
            return back()->withErrors(['photos' => __('The listing helper has reached its limit for this month. It works again on the 1st; meanwhile, add the product yourself.')]);
        }

        if ($mustAgree) {
            $shop->forceFill(['ai_listings_agreed_at' => now()])->save();
        }
        $listing = AiListing::create([
            'seller_id' => $shop->id,
            'user_id' => $request->user()->id,
            'status' => AiListing::READING,
            'note' => trim((string) $request->input('note')) ?: null,
            'source_url' => $byLink ? $link : null,
        ]);
        if ($byLink) {
            $listing->update(['photos' => []]);
            ReadListingLink::dispatch($listing);

            return redirect()->route('seller.products.from-photos.show', $listing);
        }
        $paths = $photos->store($listing, array_values((array) $request->file('photos')));
        if ($paths === []) {
            $photos->deleteAll($listing);
            $listing->delete();

            return back()->withErrors(['photos' => __('These photos could not be opened. Try taking them again.')]);
        }
        $listing->update(['photos' => $paths]);
        ReadListingPhotos::dispatch($listing);

        return redirect()->route('seller.products.from-photos.show', $listing);
    }

    /**
     * "Translate to Dhivehi" on the product form: the English name, description, key points and box items as
     * typed there, back in Dhivehi for the form's Dhivehi boxes. Nothing is saved and no fee is taken; what
     * it costs iruali is recorded like every other request.
     */
    public function translate(Request $request, \App\Services\Ai\ListingTranslator $translator, AiBudget $budget): JsonResponse
    {
        $this->mustBeAllowed();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'highlights' => ['nullable', 'array', 'max:'.\App\Support\ProductLists::HIGHLIGHTS['items']],
            'highlights.*' => ['nullable', 'string', 'max:'.\App\Support\ProductLists::HIGHLIGHTS['length']],
            'in_the_box' => ['nullable', 'array', 'max:'.\App\Support\ProductLists::IN_THE_BOX['items']],
            'in_the_box.*' => ['nullable', 'string', 'max:'.\App\Support\ProductLists::IN_THE_BOX['length']],
        ], ['name.required' => __('Type the English name first: the translation is made from it.')]);
        if (! $budget->allows($this->shop())) {
            return response()->json(['message' => __('The listing helper has reached its limit for this month. It works again on the 1st.')], 503);
        }
        $clean = fn ($items) => array_values(array_filter(array_map(fn ($i) => trim((string) $i), (array) $items), fn ($i) => $i !== ''));

        try {
            $dhivehi = $translator->toDhivehi($this->shop(), [
                'name' => trim($data['name']),
                'description' => trim((string) ($data['description'] ?? '')),
                'highlights' => $clean($data['highlights'] ?? []),
                'in_the_box' => $clean($data['in_the_box'] ?? []),
            ]);
        } catch (\App\Services\Ai\AiUnavailable $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json($dhivehi);
    }

    /**
     * A shop that may not use the helper yet asks for it: the team sees it in the admin inbox. At most once a
     * week per shop.
     */
    public function ask(): RedirectResponse
    {
        $shop = $this->shop();
        abort_unless(AiAccess::canAsk($shop), 404);
        if ($shop->ai_listings_requested_at && $shop->ai_listings_requested_at->gt(now()->subWeek())) {
            return back()->with('success', __('You have already asked. We will let you know when the listing helper is on for your shop.'));
        }
        $shop->forceFill(['ai_listings_requested_at' => now()])->save();

        return back()->with('success', __('Thank you. iruali will look at your request and let you know.'));
    }

    /**
     * A draft still "reading" after 15 minutes: its queued step never finished (the worker was stopped). The
     * shop is not left waiting: with the label read it is ready as it is, otherwise it failed.
     */
    protected function unstick(AiListing $listing): void
    {
        if ($listing->status !== AiListing::READING || $listing->updated_at === null || $listing->updated_at->gt(now()->subMinutes(15))) {
            return;
        }
        if ($listing->read !== null && $listing->draft !== null) {
            $listing->update(['status' => AiListing::READY]);
            app(AiFees::class)->charge($listing);
        } else {
            $listing->update(['status' => AiListing::FAILED, 'failure' => __('The helper could not finish reading these photos. Try again in a few minutes.')]);
        }
    }

    public function show(AiListing $listing): View
    {
        $this->own($listing);
        $this->unstick($listing);

        return view('seller.listing-helper.show', ['listing' => $listing]);
    }

    /** For the waiting page's check every few seconds. */
    public function status(AiListing $listing): JsonResponse
    {
        $this->own($listing);
        $this->unstick($listing);

        return response()->json(['status' => $listing->status]);
    }

    /** One of the listing's private photos, for the shop's own pages. */
    public function photo(AiListing $listing, int $n, ListingPhotos $photos): Response
    {
        $this->own($listing);
        $list = (array) $listing->photos;
        $bytes = isset($list[$n]) ? $photos->bytes((string) $list[$n]) : null;
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function discard(AiListing $listing, ListingPhotos $photos): RedirectResponse
    {
        $this->own($listing);
        if ($listing->status !== AiListing::USED) {
            $photos->deleteAll($listing);
            \App\Services\Ai\ListingLookup::deletePhotos((array) $listing->found);
            $listing->update(['status' => AiListing::DISCARDED, 'photos' => [], 'found' => array_merge((array) $listing->found, ['maker_photos' => []])]);
        }

        return redirect()->route('seller.products.from-photos')->with('success', __('The draft was deleted.'));
    }
}
