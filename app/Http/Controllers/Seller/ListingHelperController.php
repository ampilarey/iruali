<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Jobs\ReadListingPhotos;
use App\Models\AiListing;
use App\Models\User;
use App\Services\Ai\AiAccess;
use App\Services\Ai\AiBudget;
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

    public function create(AiSettings $settings): View
    {
        $this->mustBeAllowed();

        return view('seller.listing-helper.create', [
            'maxPhotos' => $settings->photosPerListing(),
            'recent' => AiListing::where('seller_id', $this->shop()->id)->whereIn('status', [AiListing::READING, AiListing::READY, AiListing::FAILED])->latest('id')->limit(10)->get(),
        ]);
    }

    public function store(Request $request, AiSettings $settings, AiBudget $budget, ListingPhotos $photos): RedirectResponse
    {
        $this->mustBeAllowed();
        $max = $settings->photosPerListing();
        $request->validate([
            'photos' => ['required', 'array', 'min:1', 'max:'.$max],
            'photos.*' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:'.ListingPhotos::MAX_KB],
            'note' => ['nullable', 'string', 'max:200'],
        ], [
            'photos.required' => __('Choose at least one photo of the product.'),
            'photos.max' => __('Up to :count photos for one product.', ['count' => $max]),
            'photos.*.image' => __('Each file must be a photo (JPEG, PNG or WebP).'),
            'photos.*.mimes' => __('Each file must be a photo (JPEG, PNG or WebP).'),
            'photos.*.max' => __('Each photo can be up to 8 MB.'),
        ]);

        $shop = $this->shop();
        $today = AiListing::where('seller_id', $shop->id)->where('created_at', '>=', now()->startOfDay())->count();
        if ($today >= $settings->dailyPerShop()) {
            return back()->withErrors(['photos' => __('Your shop has used the listing helper :count times today, the most for one day. Try again tomorrow, or add the product yourself.', ['count' => $settings->dailyPerShop()])]);
        }
        if (! $budget->allows($shop)) {
            return back()->withErrors(['photos' => __('The listing helper has reached its limit for this month. It works again on the 1st; meanwhile, add the product yourself.')]);
        }

        $listing = AiListing::create([
            'seller_id' => $shop->id,
            'user_id' => $request->user()->id,
            'status' => AiListing::READING,
            'note' => trim((string) $request->input('note')) ?: null,
        ]);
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

    public function show(AiListing $listing): View
    {
        $this->own($listing);

        return view('seller.listing-helper.show', ['listing' => $listing]);
    }

    /** For the waiting page's check every few seconds. */
    public function status(AiListing $listing): JsonResponse
    {
        $this->own($listing);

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
