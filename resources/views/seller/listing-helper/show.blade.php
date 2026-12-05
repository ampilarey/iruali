@extends('layouts.app')

{{-- One listing helper draft (docs/AI_LISTING_BUILD.md): reading, ready to check, or could not be read. --}}
@section('content')
@php
    $read = (array) ($listing->read ?? []);
    $photoCount = count((array) $listing->photos);
    $restrictedLabel = match ($read['restricted'] ?? '') {
        'medicine' => __('medicine'), 'tobacco' => __('tobacco'), 'alcohol' => __('alcohol'),
        'pork' => __('pork'), 'weapon' => __('weapons'), 'adult' => __('adult goods'), default => '',
    };
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => $listing->source_url ? __('Add from a web page') : __('Add from photos')])

    <div class="max-w-2xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8" data-listing-status="{{ $listing->status }}">
        @if($photoCount > 0)
            <div class="grid grid-cols-3 gap-2 sm:grid-cols-6">
                @for($n = 0; $n < $photoCount; $n++)
                    <img src="{{ route('seller.products.from-photos.photo', [$listing, $n]) }}" alt="" class="aspect-square w-full rounded-lg bg-white object-cover shadow-sm">
                @endfor
            </div>
        @endif

        @if($listing->status === \App\Models\AiListing::READING)
            <div class="rounded-lg bg-white p-6 text-center shadow" data-reading>
                <div class="mx-auto h-10 w-10 animate-spin rounded-full border-4 border-primary-200 border-t-primary-600" aria-hidden="true"></div>
                <p class="mt-3 font-semibold text-gray-900">{{ $listing->source_url ? __('Reading the page…') : __('Reading your photos…') }}</p>
                @if($listing->source_url)<p class="mt-1 break-all text-xs text-gray-500" dir="ltr">{{ $listing->source_url }}</p>@endif
                <p class="mt-1 text-sm text-gray-600">{{ __('This usually takes under a minute. You can leave this page: we email you when the draft is ready.') }}</p>
            </div>
            <script @nonce>
                (function () {
                    var url = @json(route('seller.products.from-photos.status', $listing)), tries = 0;
                    function check() {
                        if (++tries > 60) { return; }
                        fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                            .then(function (r) { return r.ok ? r.json() : null; })
                            .then(function (d) { if (d && d.status !== 'reading') { window.location.reload(); } else { setTimeout(check, 5000); } })
                            .catch(function () { setTimeout(check, 10000); });
                    }
                    setTimeout(check, 4000);
                })();
            </script>
        @elseif($listing->status === \App\Models\AiListing::READY)
            <div class="space-y-3 rounded-lg bg-white p-4 shadow sm:p-6" data-ready>
                <h2 class="text-lg font-semibold text-gray-900">{{ $listing->title() }}</h2>
                @if(($read['restricted'] ?? '') !== '')
                    <p class="rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900" data-restricted>{{ __('This may be a product iruali does not sell or must check first (:what). Read the Prohibited & Restricted Items list before you save it.', ['what' => $restrictedLabel]) }} <a href="{{ route('policies.prohibited') }}" target="_blank" rel="noopener" class="font-medium underline">{{ __('Check the list') }} ↗</a></p>
                @endif
                <dl class="grid grid-cols-1 gap-x-4 gap-y-1 text-sm sm:grid-cols-2">
                    @foreach(['brand' => __('Brand'), 'size' => __('Size'), 'variant' => __('Variety'), 'barcode' => __('Barcode'), 'origin' => __('Made in')] as $key => $label)
                        @if(($read[$key] ?? '') !== '')
                            <div class="flex gap-2"><dt class="text-gray-500">{{ $label }}:</dt><dd class="min-w-0 break-words text-gray-900">{{ $read[$key] }}</dd></div>
                        @endif
                    @endforeach
                </dl>
                @if(($read['unsure'] ?? []) !== [])
                    <p class="text-xs text-amber-800">{{ __('Some details were hard to read. They are marked "Not sure" on the form: check them against the product.') }}</p>
                @endif
                <p class="text-sm text-gray-600">{{ __('Next: check every field, add the price and stock, and save. An admin approves the product before shoppers see it.') }}</p>
                <div class="flex flex-wrap items-center gap-3">
                    <a href="{{ route('seller.products.create', ['ai_listing' => $listing->id]) }}" class="inline-flex min-h-11 items-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700" data-use-draft>{{ __('Use this draft') }}</a>
                    <form method="POST" action="{{ route('seller.products.from-photos.discard', $listing) }}">@csrf @method('DELETE')
                        <button class="min-h-11 rounded-lg px-3 py-2 text-sm font-medium text-red-700 hover:underline">{{ __('Delete draft') }}</button></form>
                </div>
            </div>
        @elseif($listing->status === \App\Models\AiListing::USED)
            <div class="rounded-lg bg-white p-4 shadow sm:p-6">
                <p class="text-sm text-gray-700">{{ __('This draft is now a product.') }}</p>
                @if($listing->product)
                    <a href="{{ route('seller.products.edit', $listing->product) }}" class="mt-2 inline-flex min-h-11 items-center text-sm font-semibold text-primary-700 hover:underline">{{ __('Open the product') }}</a>
                @endif
            </div>
        @else
            <div class="space-y-3 rounded-lg bg-white p-4 shadow sm:p-6" data-failed>
                @if($listing->source_url)
                    <h2 class="text-lg font-semibold text-gray-900" data-failed-page>{{ __('This page could not be read') }}</h2>
                    <p class="break-all text-xs text-gray-500" dir="ltr">{{ $listing->source_url }}</p>
                    <p class="text-sm text-gray-700">{{ $listing->failure ?: __('Try another page for the same product, or add it from photos.') }}</p>
                @else
                    <h2 class="text-lg font-semibold text-gray-900">{{ __('These photos could not be read') }}</h2>
                    <p class="text-sm text-gray-700">{{ $listing->failure ?: __('Try again with clearer photos.') }}</p>
                @endif
                <div class="flex flex-wrap items-center gap-3">
                    <a href="{{ route($listing->source_url ? 'seller.products.from-page' : 'seller.products.from-photos') }}" class="inline-flex min-h-11 items-center rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ $listing->source_url ? __('Try another link') : __('Try again') }}</a>
                    @if($listing->source_url)<a href="{{ route('seller.products.from-photos') }}" class="inline-flex min-h-11 items-center rounded-lg border border-primary-300 bg-white px-4 py-2 text-sm font-semibold text-primary-700 hover:bg-primary-50">{{ __('Add from photos') }}</a>@endif
                    <a href="{{ route('seller.products.create') }}" class="text-sm text-gray-600 hover:underline">{{ __('Add the product yourself') }}</a>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection
