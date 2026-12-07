@extends('layouts.app')

{{-- Seller Centre → Products → Add from photos or a link (docs/AI_LISTING_BUILD.md): photos of one product, its page's address, or both in, a filled product form
     out, for the shop to check, price and save. Only for shops that may use the listing helper (App\Services\Ai\AiAccess). --}}
@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Add from photos or a link')])

    <div class="max-w-2xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        <form method="POST" action="{{ route('seller.products.from-photos.store') }}" enctype="multipart/form-data" class="space-y-4 rounded-lg bg-white p-4 shadow sm:p-6" data-from-photos-form>
            @csrf
            <p class="text-sm text-gray-700">{{ __('Give photos of one product, a link to its page, or both. The listing helper reads them and fills in the product form for you to check. You add the price and stock.') }}</p>
            <div>
                <label for="photos" class="block text-sm font-medium text-gray-700">{{ __('Photos of the product') }}</label>
                <input id="photos" name="photos[]" type="file" multiple accept="image/jpeg,image/png,image/webp" class="mt-1 block w-full text-sm text-gray-700 file:me-3 file:min-h-11 file:rounded-lg file:border-0 file:bg-primary-50 file:px-4 file:py-2 file:font-semibold file:text-primary-700">
                <p class="mt-1 text-xs text-gray-500">{{ __('Up to :count photos, 8 MB each.', ['count' => $maxPhotos]) }}</p>
                {{-- The photos chosen, to pick the main one (shown by the script below) --}}
                <input type="hidden" name="key_photo" value="0" data-key-photo>
                <div class="mt-2 hidden" data-photo-previews data-max="{{ $maxPhotos }}">
                    <p class="text-xs font-medium text-gray-700">{{ __('Tap the photo shoppers should see first (the main photo). Choose files again to add more.') }}</p>
                    <div class="mt-2 grid grid-cols-3 gap-2 sm:grid-cols-5" data-photo-grid></div>
                    <p class="mt-1 hidden text-sm text-red-600" data-photos-too-many>{{ __('Up to :count photos for one product.', ['count' => $maxPhotos]) }}</p>
                </div>
                <template data-photo-template>
                    <div class="relative" data-photo-cell>
                        <button type="button" class="relative block w-full overflow-hidden rounded-lg border-2 border-gray-200 bg-white" data-photo-pick>
                            <img alt="" class="aspect-square w-full object-cover">
                            <span class="absolute inset-x-0 bottom-0 hidden bg-primary-600 px-1 py-0.5 text-center text-xs font-semibold text-white" data-photo-main>{{ __('Main photo') }}</span>
                        </button>
                        <button type="button" class="absolute end-1 top-1 flex h-8 w-8 items-center justify-center rounded-full bg-white/95 text-lg leading-none text-gray-800 shadow" data-photo-remove aria-label="{{ __('Remove this photo') }}">&times;</button>
                    </div>
                </template>
                <p class="mt-1 hidden text-xs text-gray-600" data-photos-busy role="status">{{ __('Getting your photos ready…') }}</p>
                @error('photos')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                @error('photos.*')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>
            <div data-from-link>
                <label for="link" class="block text-sm font-medium text-gray-700">{{ __('Link to the product\'s page') }}</label>
                <input id="link" name="link" type="url" inputmode="url" dir="ltr" maxlength="500" autocomplete="off" autocapitalize="off" spellcheck="false" value="{{ old('link') }}" placeholder="https://" class="mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500">
                <p class="mt-1 text-xs text-gray-500">{{ __('The maker\'s page or a shop\'s page for this exact product: the same size and model.') }}</p>
                @error('link')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>
            <ul class="space-y-1 rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-700" data-how-it-reads>
                <li><strong>{{ __('Photos only:') }}</strong> {{ __('read from the label, then looked up online.') }}</li>
                <li><strong>{{ __('Link only:') }}</strong> {{ __('read from the page, and the page\'s photos are offered to you.') }}</li>
                <li><strong>{{ __('Both:') }}</strong> {{ __('read from your photos and the page together. Your photos are the product\'s photos; the page\'s are offered too.') }}</li>
            </ul>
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
                <li>{{ __('Photograph the front, the back label and the barcode, in good light and close enough to read.') }}</li>
                <li>{{ __('Your photos are sent to Anthropic or Google to be read, and are used for this product only.') }}</li>
                <li>{{ __('The page\'s photos are offered to you. Use them only if you are allowed to (for example, the maker lets its sellers use them).') }}</li>
                <li>{{ __('Some sites refuse to be read. With photos too, the product is then read from your photos alone.') }}</li>
                <li>{{ __('Check the result against the product in your hands: a page may be for another size or model.') }}</li>
                <li>{{ __('Nothing is listed until you save the product and iruali approves it.') }}</li>
            </ul>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Read it') }}</button>
                <a href="{{ route('seller.products.index') }}" class="inline-flex min-h-11 items-center text-sm text-gray-600 hover:underline">{{ __('Cancel') }}</a>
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

        // The chosen photos as small pictures. Choosing again adds to them (a phone's camera gives one photo at a
        // time); a tap marks the main one (sent as its place in the list) and the cross takes a photo out
        var previews = form.querySelector('[data-photo-previews]'), grid = form.querySelector('[data-photo-grid]');
        var template = form.querySelector('[data-photo-template]'), keyInput = form.querySelector('[data-key-photo]');
        var chosen = [], key = 0;
        function same(a, b) { return a.name === b.name && a.size === b.size && a.lastModified === b.lastModified; }
        function show() {
            Array.prototype.forEach.call(grid.querySelectorAll('img'), function (img) { URL.revokeObjectURL(img.src); });
            grid.textContent = '';
            key = Math.max(0, Math.min(key, chosen.length - 1));
            keyInput.value = key;
            previews.classList.toggle('hidden', chosen.length === 0);
            form.querySelector('[data-photos-too-many]').classList.toggle('hidden', chosen.length <= parseInt(previews.dataset.max, 10));
            chosen.forEach(function (file, index) {
                var cell = template.content.firstElementChild.cloneNode(true), pick = cell.querySelector('[data-photo-pick]');
                cell.querySelector('img').src = URL.createObjectURL(file);
                pick.classList.toggle('border-primary-600', index === key);
                pick.classList.toggle('border-gray-200', index !== key);
                pick.setAttribute('aria-pressed', index === key ? 'true' : 'false');
                cell.querySelector('[data-photo-main]').classList.toggle('hidden', index !== key);
                pick.addEventListener('click', function () { key = index; show(); });
                cell.querySelector('[data-photo-remove]').addEventListener('click', function () {
                    chosen.splice(index, 1);
                    key = index < key ? key - 1 : (index === key ? 0 : key);
                    sync(); show();
                });
                grid.appendChild(cell);
            });
        }
        function sync() {
            try {
                var transfer = new DataTransfer();
                chosen.forEach(function (f) { transfer.items.add(f); });
                input.files = transfer.files;
            } catch (e) { /* the browser keeps its own list */ }
        }
        if (previews && grid && template && keyInput && window.URL && URL.createObjectURL) {
            input.addEventListener('change', function () {
                Array.prototype.forEach.call(input.files || [], function (file) {
                    if (!chosen.some(function (c) { return same(c, file); })) { chosen.push(file); }
                });
                sync(); show();
            });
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
