@extends('layouts.app')

{{-- Seller Centre → Products → Add from photos (docs/AI_LISTING_BUILD.md): photos of one product in, a filled product form
     out, for the shop to check, price and save. Only for shops that may use the listing helper (App\Services\Ai\AiAccess). --}}
@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Add from photos')])

    <div class="max-w-2xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        <form method="POST" action="{{ route('seller.products.from-photos.store') }}" enctype="multipart/form-data" class="space-y-4 rounded-lg bg-white p-4 shadow sm:p-6" data-from-photos-form>
            @csrf
            <p class="text-sm text-gray-700">{{ __('Take or choose photos of one product. The listing helper reads the label and fills in the product form for you to check. You add the price and stock.') }}</p>
            <div>
                <label for="photos" class="block text-sm font-medium text-gray-700">{{ __('Photos of the product') }}</label>
                <input id="photos" name="photos[]" type="file" multiple required accept="image/jpeg,image/png,image/webp" class="mt-1 block w-full text-sm text-gray-700 file:me-3 file:min-h-11 file:rounded-lg file:border-0 file:bg-primary-50 file:px-4 file:py-2 file:font-semibold file:text-primary-700">
                <p class="mt-1 text-xs text-gray-500">{{ __('Up to :count photos, 8 MB each.', ['count' => $maxPhotos]) }}</p>
                @error('photos')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                @error('photos.*')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>
            <div>
                <label for="note" class="block text-sm font-medium text-gray-700">{{ __('A note for the helper (optional)') }}</label>
                <input id="note" name="note" maxlength="200" value="{{ old('note') }}" placeholder="{{ __('For example: the 500 g one, blue only') }}" class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500">
                @error('note')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>
            @if($mustAgree)
                <div class="space-y-2 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950" data-helper-agree>
                    <p class="font-semibold">{{ __('Before you start') }}</p>
                    <p>{{ __('Each listing the helper makes costs :fee, taken from your next payout. Your first :count are free. Photos that cannot be read are not charged.', ['fee' => \App\Support\Money::format($fee), 'count' => $freeLeft]) }}</p>
                    <p>{{ __('Your photos are sent to Anthropic or Google to be read, and are used for this product only. You check and correct everything it fills in, as for any listing.') }}</p>
                    <label class="flex items-start gap-2"><input type="checkbox" name="agree" value="1" @checked(old('agree')) class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary-600">
                        <span>{{ __('I agree') }}</span></label>
                    @error('agree')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
            @elseif(! $isOwnShop)
                <p class="text-xs text-gray-600" data-helper-cost>{{ $freeLeft > 0 ? __(':count free listings left, then :fee each.', ['count' => $freeLeft, 'fee' => \App\Support\Money::format($fee)]) : __('Each listing costs :fee, taken from your next payout.', ['fee' => \App\Support\Money::format($fee)]) }}</p>
            @endif
            <ul class="list-disc space-y-1 ps-5 text-xs text-gray-600">
                <li>{{ __('Photograph the front, the back label and the barcode, in good light and close enough to read.') }}</li>
                <li>{{ __('Your photos are sent to Anthropic or Google to be read, and are used for this product only.') }}</li>
                <li>{{ __('Nothing is listed until you save the product and iruali approves it.') }}</li>
            </ul>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Read the photos') }}</button>
                <a href="{{ route('seller.products.index') }}" class="text-sm text-gray-600 hover:underline">{{ __('Cancel') }}</a>
            </div>
        </form>

        @if($recent->isNotEmpty())
            <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-recent-drafts>
                <h2 class="text-base font-semibold text-gray-900">{{ __('Recent drafts') }}</h2>
                <ul class="mt-2 divide-y divide-gray-100 text-sm">
                    @foreach($recent as $item)
                        <li class="flex items-center justify-between gap-3 py-2">
                            <a href="{{ route('seller.products.from-photos.show', $item) }}" class="min-w-0 truncate font-medium text-primary-700 hover:underline">{{ $item->title() }}</a>
                            <span class="shrink-0 text-xs text-gray-500">{{ match ($item->status) { 'ready' => __('Ready to check'), 'failed' => __('Could not be read'), default => __('Reading…') } }}</span>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>
</div>
@endsection
