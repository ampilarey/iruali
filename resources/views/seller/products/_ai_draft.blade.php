{{-- Seller product form, filled in from photos by the listing helper (docs/AI_LISTING_BUILD.md): what to check, the photos
     to keep, and a notice for goods iruali may not sell. Needs $aiListing (a ready App\Models\AiListing). --}}
@php
    $aiRead = (array) ($aiListing->read ?? []);
    $aiPhotoCount = count((array) $aiListing->photos);
    $aiKept = array_map('intval', (array) old('ai_photos', range(0, max(0, $aiPhotoCount - 1))));
    $aiRestricted = match ($aiRead['restricted'] ?? '') {
        'medicine' => __('medicine'), 'tobacco' => __('tobacco'), 'alcohol' => __('alcohol'),
        'pork' => __('pork'), 'weapon' => __('weapons'), 'adult' => __('adult goods'), default => '',
    };
@endphp
<section class="space-y-3 rounded-lg border border-primary-200 bg-primary-50 p-4 text-sm" data-ai-draft>
    <input type="hidden" name="ai_listing" value="{{ $aiListing->id }}">
    @if($aiRestricted !== '')
        <p class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-amber-900" data-restricted>{{ __('This may be a product iruali does not sell or must check first (:what). Read the Prohibited & Restricted Items list before you save it.', ['what' => $aiRestricted]) }}</p>
    @endif
    <div>
        <h2 class="font-semibold text-gray-900">{{ __('Filled in from your photos') }}</h2>
        <p class="mt-1 text-xs text-gray-600">{{ __('Check every field against the product: the helper can misread. Boxes it filled carry a mark. Add the price and stock yourself.') }}</p>
    </div>
    @if($aiPhotoCount > 0)
        <fieldset>
            <legend class="font-medium text-gray-900">{{ __('Your photos') }}</legend>
            <p class="text-xs text-gray-600">{{ __('Untick any you do not want on the product. The first one ticked becomes the main image, unless you upload one below.') }}</p>
            <div class="mt-2 grid grid-cols-3 gap-2 sm:grid-cols-6">
                @for($n = 0; $n < $aiPhotoCount; $n++)
                    <label class="block cursor-pointer rounded-lg border border-gray-200 bg-white p-1">
                        <img src="{{ route('seller.products.from-photos.photo', [$aiListing, $n]) }}" alt="" class="aspect-square w-full rounded object-cover">
                        <span class="mt-1 flex items-center justify-center"><input type="checkbox" name="ai_photos[]" value="{{ $n }}" @checked(in_array($n, $aiKept, true)) class="h-5 w-5 rounded border-gray-300 text-primary-600 focus:ring-primary-500" aria-label="{{ __('Keep this photo') }}"></span>
                    </label>
                @endfor
            </div>
        </fieldset>
    @endif
</section>
