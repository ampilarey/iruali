{{-- Seller product form, filled in from photos by the listing helper (docs/AI_LISTING_BUILD.md): what to check, the photos
     to keep, and a notice for goods iruali may not sell. Needs $aiListing (a ready App\Models\AiListing). --}}
@php
    $aiRead = (array) ($aiListing->read ?? []);
    $aiPhotoCount = count((array) $aiListing->photos);
    $aiKept = array_map('intval', (array) old('ai_photos', range(0, max(0, $aiPhotoCount - 1))));
    $aiFound = (array) ($aiListing->found ?? []);
    $aiWebPhotos = array_values((array) ($aiFound['maker_photos'] ?? []));
    // From a link the page's photos are the only ones, so they start ticked (the shop still has to tick that it may
    // use them: saving without that says so); maker photos beside the shop's own start unticked
    $aiPageOnly = $aiListing->source_url && $aiPhotoCount === 0; // a link with the shop's own photos reads like "from photos"
    $aiWebKept = array_map('intval', (array) old('ai_web_photos', $aiPageOnly && ! $errors->any() && old('ai_listing') === null ? array_keys($aiWebPhotos) : []));
    $aiFieldNames = \App\Services\Ai\ListingLookup::FIELDS;
    $aiDifferences = \App\Services\Ai\ListingDrafts::differences($aiListing);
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
        <h2 class="font-semibold text-gray-900">{{ $aiPageOnly ? __('Filled in from the page you gave') : ($aiListing->source_url ? __('Filled in from your photos and the page you gave') : __('Filled in from your photos')) }}</h2>
        @if($aiListing->source_url)<p class="mt-1 break-all text-xs" data-ai-source-page><a href="{{ $aiListing->source_url }}" target="_blank" rel="noopener noreferrer nofollow" class="text-primary-700 underline" dir="ltr">{{ $aiListing->source_url }}</a></p>@endif
        @if(! empty($aiListing->read['mismatched_link']['url']))
            <div class="mt-1 rounded-lg border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-900" data-ai-mismatched-link>
                <p class="font-semibold">{{ __('The link is for a different product, so it was not used. Everything here comes from your photos.') }}</p>
                @if(! empty($aiListing->read['mismatched_link']['why']))<p>{{ $aiListing->read['mismatched_link']['why'] }}</p>@endif
                <p class="break-all" dir="ltr">{{ $aiListing->read['mismatched_link']['url'] }}</p>
                <p>{{ __('If you meant the product on the link, start again with the link alone.') }}</p>
            </div>
        @endif
        @if(! empty($aiListing->read['unread_link']))
            <p class="mt-1 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-ai-unread-link>{{ __('The link could not be opened (some sites refuse), so this was filled in from your photos alone.') }} <span class="break-all" dir="ltr">{{ $aiListing->read['unread_link'] }}</span></p>
        @endif
        <p class="mt-1 text-xs text-gray-600">{{ $aiListing->source_url ? __('Check every field against the product in your hands: the page may be for another size or model. Boxes the helper filled carry a mark. Add the price and stock yourself.') : __('Check every field against the product: the helper can misread. Boxes it filled carry a mark. Add the price and stock yourself.') }}</p>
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
    @if(($aiFound['facts'] ?? []) !== [] || $aiDifferences !== [])
        <div id="ai-sources" data-ai-web>
            <h3 class="font-medium text-gray-900">{{ __('Found online') }}</h3>
            <ul class="mt-1 space-y-1 text-xs text-gray-700">
                @foreach($aiFound['facts'] ?? [] as $fact)
                    <li><span class="font-medium">{{ __($aiFieldNames[$fact['field']] ?? 'Details') }}:</span> {{ \Illuminate\Support\Str::limit($fact['value'], 160) }}
                        <a href="{{ $fact['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="break-all text-primary-700 underline" dir="ltr">{{ parse_url($fact['url'], PHP_URL_HOST) }}</a></li>
                @endforeach
            </ul>
            @if($aiDifferences !== [])
                <p class="mt-2 text-xs font-medium text-amber-900">{{ __('The web says something different from the label. The label was kept; check which is right:') }}</p>
                <ul class="mt-1 space-y-1 text-xs text-amber-900" data-ai-differences>
                    @foreach($aiDifferences as $diff)
                        <li>{{ isset($diff['name']) ? \App\Support\ProductSpecs::label($diff['name']) : __($aiFieldNames[$diff['field']] ?? 'Details') }}: {{ __('label') }} "{{ \Illuminate\Support\Str::limit($diff['label'], 80) }}", {{ __('web') }} "{{ \Illuminate\Support\Str::limit($diff['web'], 80) }}"
                            <a href="{{ $diff['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="break-all underline" dir="ltr">{{ parse_url($diff['url'], PHP_URL_HOST) }}</a></li>
                    @endforeach
                </ul>
            @endif
        </div>
    @elseif(in_array($aiFound['skipped'] ?? null, ['failed', 'not found'], true))
        <p class="text-xs text-gray-600" data-ai-not-looked-up>{{ __('The product could not be looked up online, so everything here comes from the label.') }}</p>
    @endif
    {{-- The photos found online: here beside the shop's own; for a listing made from a link they are the product's
         only photos, so they sit with "Main image" further down (form.blade.php) --}}
    @unless($aiPageOnly)
        @include('seller.products._ai_web_photos')
    @else
        <p class="text-xs text-gray-700" data-ai-photos-pointer>{{ __('The page\'s photos are further down, at "Main image".') }}</p>
    @endunless
</section>
