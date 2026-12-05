@extends('layouts.app')

{{-- Seller Centre → Products → Add from photos (docs/AI_LISTING_BUILD.md): photos of one product in, a filled product form
     out, for the shop to check, price and save. Only for shops that may use the listing helper (App\Services\Ai\AiAccess). --}}
@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @php $byLink = ($mode ?? 'photos') === 'link'; @endphp
    @include('seller.partials.header', ['title' => $byLink ? __('Add from a web page') : __('Add from photos')])

    <div class="max-w-2xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        <form method="POST" action="{{ route('seller.products.from-photos.store') }}" enctype="multipart/form-data" class="space-y-4 rounded-lg bg-white p-4 shadow sm:p-6" data-from-photos-form>
            @csrf
            <input type="hidden" name="mode" value="{{ $byLink ? 'link' : 'photos' }}">
            @if($byLink)
                <p class="text-sm text-gray-700">{{ __('Paste the address of one product\'s page. The listing helper reads the page and fills in the product form for you to check. You add the price and stock.') }}</p>
                <div data-from-link>
                    <label for="link" class="block text-sm font-medium text-gray-700">{{ __('Link to the product\'s page') }}</label>
                    <input id="link" name="link" type="url" inputmode="url" dir="ltr" maxlength="500" required autocomplete="off" autocapitalize="off" spellcheck="false" value="{{ old('link') }}" placeholder="https://" class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500">
                    <p class="mt-1 text-xs text-gray-500">{{ __('The maker\'s page or a shop\'s page for this exact product: the same size and model.') }}</p>
                    @error('link')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
            @else
                <p class="text-sm text-gray-700">{{ __('Take or choose photos of one product. The listing helper reads the label and fills in the product form for you to check. You add the price and stock.') }}</p>
                <div>
                    <label for="photos" class="block text-sm font-medium text-gray-700">{{ __('Photos of the product') }}</label>
                    <input id="photos" name="photos[]" type="file" multiple required accept="image/jpeg,image/png,image/webp" class="mt-1 block w-full text-sm text-gray-700 file:me-3 file:min-h-11 file:rounded-lg file:border-0 file:bg-primary-50 file:px-4 file:py-2 file:font-semibold file:text-primary-700">
                    <p class="mt-1 text-xs text-gray-500">{{ __('Up to :count photos, 8 MB each.', ['count' => $maxPhotos]) }}</p>
                    <p class="mt-1 hidden text-xs text-gray-600" data-photos-busy role="status">{{ __('Getting your photos ready…') }}</p>
                    @error('photos')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                    @error('photos.*')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
            @endif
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
                    @if($isOwner)
                        <label class="flex items-start gap-2"><input type="checkbox" name="agree" value="1" @checked(old('agree')) class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary-600">
                            <span>{{ __('I agree') }}</span></label>
                    @else
                        <p class="font-medium" data-owner-must-agree>{{ __('The shop\'s owner has to open this page once and agree to what the listing helper costs.') }}</p>
                    @endif
                    @error('agree')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
            @elseif(! $isOwnShop)
                <p class="text-xs text-gray-600" data-helper-cost>{{ $freeLeft > 0 ? __(':count free listings left, then :fee each.', ['count' => $freeLeft, 'fee' => \App\Support\Money::format($fee)]) : __('Each listing costs :fee, taken from your next payout.', ['fee' => \App\Support\Money::format($fee)]) }}</p>
            @endif
            <ul class="list-disc space-y-1 ps-5 text-xs text-gray-600">
                @if($byLink)
                    <li>{{ __('The page\'s photos are offered to you. Use them only if you are allowed to (for example, the maker lets its sellers use them).') }}</li>
                    <li>{{ __('Some sites refuse to be read. If that happens, add the product from photos instead.') }}</li>
                    <li>{{ __('Check the result against the product in your hands: a page may be for another size or model.') }}</li>
                @else
                    <li>{{ __('Photograph the front, the back label and the barcode, in good light and close enough to read.') }}</li>
                    <li>{{ __('Your photos are sent to Anthropic or Google to be read, and are used for this product only.') }}</li>
                @endif
                <li>{{ __('Nothing is listed until you save the product and iruali approves it.') }}</li>
            </ul>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ $byLink ? __('Read the page') : __('Read the photos') }}</button>
                <a href="{{ route($byLink ? 'seller.products.from-photos' : 'seller.products.from-page') }}" class="inline-flex min-h-11 items-center text-sm font-medium text-primary-700 hover:underline" data-other-way>{{ $byLink ? __('Use photos instead') : __('Use a link instead') }}</a>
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
{{-- Phone photos are often bigger than a server takes in one form. They are made smaller here, in the browser, before
     they are sent (which also drops what is hidden in them). If that cannot be done, the form is sent as it is. --}}
<script @nonce>
    (function () {
        var form = document.querySelector('[data-from-photos-form]');
        var input = form && form.querySelector('#photos');
        if (!form || !input || !window.DataTransfer || !window.createImageBitmap || !HTMLCanvasElement.prototype.toBlob) { return; }
        var EDGE = 2000, done = false;

        function shrink(file) {
            return createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bitmap) {
                var k = Math.min(1, EDGE / Math.max(bitmap.width, bitmap.height));
                var canvas = document.createElement('canvas');
                canvas.width = Math.max(1, Math.round(bitmap.width * k));
                canvas.height = Math.max(1, Math.round(bitmap.height * k));
                var ctx = canvas.getContext('2d');
                ctx.fillStyle = '#fff';
                ctx.fillRect(0, 0, canvas.width, canvas.height);
                ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
                if (bitmap.close) { bitmap.close(); }
                return new Promise(function (resolve) { canvas.toBlob(resolve, 'image/jpeg', 0.85); });
            }).then(function (blob) {
                if (!blob || blob.size >= file.size) { return file; } // already small: keep the original
                return new File([blob], (file.name || 'photo').replace(/\.[^.]*$/, '') + '.jpg', { type: 'image/jpeg' });
            }).catch(function () { return file; });
        }

        form.addEventListener('submit', function (event) {
            if (done || !input.files || !input.files.length) { return; }
            event.preventDefault();
            var busy = form.querySelector('[data-photos-busy]'), button = form.querySelector('button[type=submit]');
            if (busy) { busy.classList.remove('hidden'); }
            if (button) { button.disabled = true; }
            Promise.all(Array.prototype.map.call(input.files, shrink)).then(function (files) {
                try {
                    var transfer = new DataTransfer();
                    files.forEach(function (f) { transfer.items.add(f); });
                    input.files = transfer.files;
                } catch (e) { /* sent as chosen */ }
            }).catch(function () {}).then(function () {
                done = true;
                if (button) { button.disabled = false; }
                form.submit();
            });
        });
    })();
</script>
@endsection
