@extends('layouts.admin')

@section('title', 'Made with the listing helper')

@section('content')
@php
    $read = (array) ($listing->read ?? []);
    $found = (array) ($listing->found ?? []);
    $photoCount = count((array) $listing->photos);
    $labels = ['name' => 'Name', 'brand' => 'Brand', 'model' => 'Model', 'size' => 'Size', 'variant' => 'Variety', 'barcode' => 'Barcode', 'origin' => 'Made in', 'ingredients' => 'Ingredients', 'specifications' => 'Specifications', 'warnings' => 'Warnings', 'expiry' => 'Expiry'];
    $fieldNames = \App\Services\Ai\ListingLookup::FIELDS;
    $differences = \App\Services\Ai\ListingDrafts::differences($listing);
    $specRows = \App\Services\Ai\ListingDrafts::specRows($listing);
    $draftFields = (array) ($listing->draft['fields'] ?? []);
    $draftMarks = (array) ($listing->draft['marks'] ?? []);
    $fromNames = ['label' => 'From the label', 'web' => 'From the web', 'unsure' => 'Not sure', 'written' => 'Written by the helper', 'dv' => 'Dhivehi draft'];
@endphp
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    @include('admin.payouts._header', ['title' => 'Made with the listing helper', 'back' => route('admin.products')])

    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8" data-helper-panel>
        <div class="rounded-lg bg-white p-4 shadow sm:p-6">
            <p class="text-base font-semibold text-gray-900">{{ $product->getTranslation('name', 'en', false) }}</p>
            <p class="text-sm text-gray-600">{{ $product->seller?->shopName() }} · {{ $product->is_active ? 'Live' : 'Waiting for approval' }}</p>
            @if($listing->source_url)<p class="mt-2 break-all text-xs text-gray-700" data-helper-source>Made from a link, not from photos: <a href="{{ $listing->source_url }}" target="_blank" rel="noopener noreferrer nofollow" class="text-primary-700 underline">{{ $listing->source_url }}</a></p>@endif
            <p class="mt-2 text-xs text-gray-500">The shop uploaded photos and the listing helper filled in the form; the shop checked it and added the price and stock. Compare the listing with what was read and found below before you approve it.</p>
        </div>

        @if(($read['restricted'] ?? '') !== '')
            <p class="rounded-lg border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-900" data-restricted><strong>Restricted: {{ $read['restricted'] }}.</strong> {{ $read['restricted_reason'] ?? '' }} Check it against the Prohibited &amp; Restricted Items list before approving.</p>
        @endif
        @if($differences !== [])
            <div class="rounded-lg border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-differences>
                <p class="font-semibold">The web says something different from the label (the label was kept):</p>
                <ul class="mt-1 list-disc space-y-1 ps-5">
                    @foreach($differences as $diff)
                        <li>{{ $diff['name'] ?? ($fieldNames[$diff['field']] ?? 'Details') }}: label "{{ $diff['label'] }}", web "{{ $diff['web'] }}" <a href="{{ $diff['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="break-all underline">{{ parse_url($diff['url'], PHP_URL_HOST) }}</a></li>
                    @endforeach
                </ul>
            </div>
        @endif

        <x-admin.fold title="The shop's photos" id="helper-shop-photos" :open="true">
            @if($photoCount > 0)
                <div class="grid grid-cols-3 gap-2 sm:grid-cols-6">
                    @for($n = 0; $n < $photoCount; $n++)
                        <a href="{{ route('admin.listing-helper.photo', [$listing, $n]) }}" target="_blank"><img src="{{ route('admin.listing-helper.photo', [$listing, $n]) }}" alt="" class="aspect-square w-full rounded-lg object-cover"></a>
                    @endfor
                </div>
            @else
                <p class="text-sm text-gray-500">The original photos are kept for 30 days and have been cleared. The ones the shop kept are on the product below.</p>
            @endif
        </x-admin.fold>

        <x-admin.fold title="Where the product's photos came from" id="helper-product-photos" :open="true">
            @if($images->isNotEmpty())
                <div class="grid grid-cols-3 gap-2 sm:grid-cols-6">
                    @foreach($images as $image)
                        <figure>
                            <img src="{{ $image['url'] }}" alt="" class="aspect-square w-full rounded-lg object-cover">
                            <figcaption class="mt-1 text-center text-xs {{ $image['from'] === 'maker' ? 'font-semibold text-violet-800' : 'text-gray-600' }}" data-photo-from="{{ $image['from'] }}">{{ $image['from'] === 'maker' ? 'Maker\'s page' : 'Shop\'s photo' }}</figcaption>
                        </figure>
                    @endforeach
                </div>
                @if(($found['used_maker_photos'] ?? []) !== [])
                    <p class="mt-2 text-xs text-gray-600">The shop confirmed it may use the photos from the maker's page (<a href="{{ $found['maker_url'] ?? '#' }}" target="_blank" rel="noopener noreferrer nofollow" class="break-all underline">{{ parse_url((string) ($found['maker_url'] ?? ''), PHP_URL_HOST) }}</a>).</p>
                @endif
            @else
                <p class="text-sm text-gray-500">No photos on the product.</p>
            @endif
        </x-admin.fold>

        <x-admin.fold title="What was read from the label" id="helper-read" :open="true">
            <dl class="space-y-1 text-sm">
                @foreach($labels as $key => $label)
                    @if(($read[$key] ?? '') !== '')
                        <div><dt class="inline font-medium text-gray-700">{{ $label }}:</dt> <dd class="inline break-words text-gray-900">{{ $read[$key] }}</dd>
                            @if(in_array($key, (array) ($read['unsure'] ?? []), true))<span class="ms-1 rounded bg-amber-100 px-1.5 py-0.5 text-xs text-amber-900">hard to read</span>@endif</div>
                    @endif
                @endforeach
            </dl>
        </x-admin.fold>

        <x-admin.fold title="Found online" id="helper-found" :open="true">
            @if(($found['facts'] ?? []) !== [])
                <ul class="space-y-2 text-sm" data-web-facts>
                    @foreach($found['facts'] as $fact)
                        <li><span class="font-medium text-gray-700">{{ $fieldNames[$fact['field']] ?? 'Details' }}:</span> {{ $fact['value'] }}
                            <a href="{{ $fact['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="block break-all text-xs text-primary-700 underline">{{ $fact['url'] }}</a></li>
                    @endforeach
                </ul>
            @else
                <p class="text-sm text-gray-500">{{ $found === [] ? 'The product was not looked up online (no Claude key, or no brand or barcode on the label).' : 'Nothing was used from the web.' }}</p>
            @endif
        </x-admin.fold>

        @if($specRows !== [] || ($draftFields['highlights']['en'] ?? []) !== [] || ($draftFields['in_the_box']['en'] ?? []) !== [])
            <x-admin.fold title="What the helper put in the boxes" id="helper-boxes" :open="true">
                <div class="space-y-3 text-sm" data-helper-boxes>
                    @if(($draftFields['highlights']['en'] ?? []) !== [])
                        <div data-helper-highlights>
                            <p class="font-medium text-gray-700">Key points <span class="text-xs font-normal text-gray-500">({{ $fromNames[$draftMarks['highlights'] ?? 'written'] ?? 'Written by the helper' }})</span></p>
                            <ul class="mt-1 list-disc space-y-0.5 ps-5 text-gray-900">
                                @foreach($draftFields['highlights']['en'] as $point)<li class="break-words">{{ $point }}</li>@endforeach
                            </ul>
                        </div>
                    @endif
                    @if($specRows !== [])
                        <div>
                            <p class="font-medium text-gray-700">Specifications</p>
                            <ul class="mt-1 space-y-1" data-helper-specs>
                                @foreach($specRows as $row)
                                    <li class="break-words" data-spec-from="{{ $row['from'] }}"><span class="font-medium text-gray-700">{{ $row['label'] }}:</span> {{ $row['value'] }}
                                        <span class="ms-1 rounded px-1.5 py-0.5 text-xs {{ $row['from'] === 'web' ? 'bg-sky-100 text-sky-900' : ($row['from'] === 'unsure' ? 'bg-amber-100 text-amber-900' : 'bg-green-100 text-green-900') }}">{{ $fromNames[$row['from']] ?? $row['from'] }}</span>
                                        @if($row['url'] !== '')<a href="{{ $row['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="block break-all text-xs text-primary-700 underline">{{ $row['url'] }}</a>@endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    @if(($draftFields['in_the_box']['en'] ?? []) !== [])
                        <div data-helper-in-the-box>
                            <p class="font-medium text-gray-700">In the box <span class="text-xs font-normal text-gray-500">(From the web)</span></p>
                            <ul class="mt-1 list-disc space-y-0.5 ps-5 text-gray-900">
                                @foreach($draftFields['in_the_box']['en'] as $item)<li class="break-words">{{ $item }}</li>@endforeach
                            </ul>
                        </div>
                    @endif
                    <p class="text-xs text-gray-500">As the helper filled them; the shop may have changed them before saving.</p>
                </div>
            </x-admin.fold>
        @endif

        @if($product->getTranslation('name', 'dv', false) || $product->getTranslation('description', 'dv', false))
            <p class="rounded-lg bg-white px-4 py-3 text-sm text-gray-700 shadow">The Dhivehi name and description started as a draft by the helper. Have a Dhivehi speaker check them.</p>
        @endif
    </div>
</div>
@endsection
