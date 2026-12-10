@extends('layouts.app')

@php
    $editing = $product->exists;
    $field = 'mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500';
@endphp

@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => $editing ? 'Edit product' : 'Add product'])

    <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8">
        @if($errors->any())
            <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                <ul class="list-disc pl-5">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @include('seller.products._review_status', ['product' => $product, 'pendingChange' => $pendingChange ?? null, 'lastReview' => $lastReview ?? null])

        <form method="POST" enctype="multipart/form-data"
              action="{{ $editing ? route('seller.products.update', $product) : route('seller.products.store') }}"
              class="space-y-6 rounded-lg bg-white p-6 shadow max-lg:pb-28">
            @csrf
            <p class="text-sm text-gray-600" data-prohibited-note>{{ __('Some items may not be sold on iruali, and some need a permit.') }} <a href="{{ route('policies.prohibited') }}" target="_blank" rel="noopener" class="font-medium text-primary-600 hover:underline">{{ __('Check the Prohibited & Restricted Items list') }} ↗</a></p>
            @if(! $editing && ! empty($imported))
                @include('seller.products._imported', ['imported' => $imported])
            @endif
            @if(! $editing && ! empty($aiListing))
                @include('seller.products._ai_draft', ['aiListing' => $aiListing])
            @endif
            @if($editing)
                @method('PUT')
            @endif

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <label for="name_en" class="block text-sm font-medium text-gray-700">Name (English) * @include('seller.products._ai_mark', ['field' => 'name_en'])</label>
                    <input id="name_en" name="name_en" required class="{{ $field }}"
                           value="{{ old('name_en', $product->getTranslation('name', 'en', false)) }}">
                </div>
                <div>
                    <label for="name_dv" class="block text-sm font-medium text-gray-700">Name (Dhivehi) @include('seller.products._ai_mark', ['field' => 'name_dv'])</label>
                    <input id="name_dv" name="name_dv" dir="rtl" class="{{ $field }}"
                           value="{{ old('name_dv', $product->getTranslation('name', 'dv', false)) }}">
                </div>
                <div>
                    <label for="description_en" class="block text-sm font-medium text-gray-700">Description (English) @include('seller.products._ai_mark', ['field' => 'description_en'])</label>
                    <textarea id="description_en" name="description_en" rows="4" class="{{ $field }}">{{ old('description_en', $product->getTranslation('description', 'en', false)) }}</textarea>
                    <p class="mt-1 text-xs text-gray-500" data-description-help>{{ __('Start a line with ## for a heading, or - for a bullet point.') }}</p>
                </div>
                <div>
                    <label for="description_dv" class="block text-sm font-medium text-gray-700">Description (Dhivehi) @include('seller.products._ai_mark', ['field' => 'description_dv'])</label>
                    <textarea id="description_dv" name="description_dv" rows="4" dir="rtl" class="{{ $field }}">{{ old('description_dv', $product->getTranslation('description', 'dv', false)) }}</textarea>
                </div>
            </div>

            @include('seller.products._lists', ['product' => $product])

            @include('seller.products._translate')

            @include('seller.products._specs', ['product' => $product])

            {{-- A listing made from a link: the page's photos, here where the shop looks for the product's photo --}}
            @if(! empty($aiListing) && $aiListing->source_url && (array) $aiListing->photos === [])
                <div class="rounded-lg border border-primary-200 bg-primary-50 p-4 text-sm" data-ai-page-photos>
                    @include('seller.products._ai_web_photos')
                </div>
            @endif

            {{-- The photo first: it is what shoppers see --}}
            <div>
                <label for="main_image" class="block text-sm font-medium text-gray-700">Main image</label>
                @if($product->mainImage)
                    <img src="{{ $product->mainImage->url }}" alt="" class="mt-2 h-24 w-24 rounded-lg object-cover">
                    @if(! empty($pendingChange) && ($pendingChange->payload['main_image'] ?? null) && in_array($pendingChange->payload['main_image'], $pendingChange->stagedFiles(), true))
                        <p class="mt-1 text-xs text-amber-700">{{ __('New image, waiting for review.') }}</p>
                    @endif
                @endif
                <input id="main_image" name="main_image" type="file" accept="image/jpeg,image/png,image/gif" class="mt-2 block w-full text-sm text-gray-700">
                <p class="mt-1 text-xs text-gray-500">JPEG, PNG or GIF, up to 2 MB.</p>
            </div>

            {{-- More photos after the main one (ProductEditService::MAX_GALLERY); on a live product of a shop that is reviewed they wait for an admin --}}
            @php
                $galleryPaths = ! empty($pendingChange) && isset($pendingChange->payload['gallery'])
                    ? (array) $pendingChange->payload['gallery']
                    : ($product->exists ? app(\App\Services\ProductEditService::class)->galleryPaths($product) : []);
                $galleryWaiting = ! empty($pendingChange) ? $pendingChange->stagedFiles() : [];
                $galleryRemoved = (array) old('gallery_remove', []);
            @endphp
            <div data-more-photos>
                <input type="hidden" name="gallery_form" value="1">
                <label for="more_images" class="block text-sm font-medium text-gray-700">{{ __('More photos') }} <span class="font-normal text-gray-500">{{ __('(optional, up to :max)', ['max' => \App\Services\ProductEditService::MAX_GALLERY]) }}</span></label>
                @if($galleryPaths !== [])
                    <div class="mt-2 grid grid-cols-3 gap-2 sm:grid-cols-6">
                        @foreach($galleryPaths as $path)
                            <label class="block cursor-pointer rounded-lg border border-gray-200 bg-white p-1 text-center" data-gallery-photo>
                                <img src="{{ \Illuminate\Support\Facades\Storage::url($path) }}" alt="" class="aspect-square w-full rounded object-cover">
                                @if(in_array($path, $galleryWaiting, true))
                                    <span class="mt-1 block text-[11px] text-amber-700">{{ __('Waiting for review') }}</span>
                                @endif
                                <span class="mt-1 flex min-h-[44px] items-center justify-center gap-1 text-xs text-red-700"><input type="checkbox" name="gallery_remove[]" value="{{ $path }}" @checked(in_array($path, $galleryRemoved, true)) class="h-5 w-5 rounded border-gray-300 text-red-600 focus:ring-red-500"> {{ __('Remove') }}</span>
                            </label>
                        @endforeach
                    </div>
                @endif
                <input id="more_images" name="more_images[]" type="file" multiple accept="image/jpeg,image/png,image/gif" class="mt-2 block w-full text-sm text-gray-700" aria-describedby="more-images-hint">
                <p id="more-images-hint" class="mt-1 text-xs text-gray-500">{{ __('Choose several at once. Shoppers see them after the main image. JPEG, PNG or GIF, up to 2 MB each.') }}</p>
                @error('more_images')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                @error('more_images.*')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
            </div>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                <div>
                    <label for="sku" class="block text-sm font-medium text-gray-700">SKU <span class="font-normal text-gray-500">(your product code)</span></label>
                    <input id="sku" name="sku" maxlength="100" placeholder="Leave empty to make one" class="{{ $field }}" value="{{ old('sku', $product->sku) }}" aria-describedby="sku-hint">
                    <p id="sku-hint" class="mt-1 text-xs text-gray-500">Leave it empty and we make one, e.g. IRU-7K3F9Q.</p>
                </div>
                <div class="sm:col-span-2">
                    <label for="category_id" class="block text-sm font-medium text-gray-700">Category * @include('seller.products._ai_mark', ['field' => 'category_id'])</label>
                    <select id="category_id" name="category_id" required class="{{ $field }}">
                        <option value="">Choose a category</option>
                        {{-- Departments, each with its sub-categories under it; a product may sit on the department itself --}}
                        @foreach($categories as $department)
                            @if($department->children->isEmpty())
                                <option value="{{ $department->id }}" @selected(old('category_id', $product->category_id) == $department->id)>{{ $department->localized_name }}</option>
                            @else
                                <optgroup label="{{ $department->localized_name }}">
                                    <option value="{{ $department->id }}" @selected(old('category_id', $product->category_id) == $department->id)>{{ $department->localized_name }} ({{ __('general') }})</option>
                                    @foreach($department->children as $sub)
                                        <option value="{{ $sub->id }}" @selected(old('category_id', $product->category_id) == $sub->id)>{{ $sub->localized_name }}</option>
                                    @endforeach
                                </optgroup>
                            @endif
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="price" class="block text-sm font-medium text-gray-700">Price (MVR) *</label>
                    <input id="price" name="price" type="number" step="0.01" min="0" required class="{{ $field }}" value="{{ old('price', $product->price) }}">
                </div>
                <div>
                    <label for="compare_price" class="block text-sm font-medium text-gray-700">Compare-at price <span class="font-normal text-gray-500">(the usual price, shown crossed out)</span></label>
                    <input id="compare_price" name="compare_price" type="number" step="0.01" min="0" class="{{ $field }}" value="{{ old('compare_price', $product->compare_price) }}">
                    {{-- A % off box: with a compare-at price, typing a percentage sets the Price; it is not saved itself --}}
                    <div class="mt-2 flex items-center gap-2 text-sm text-gray-700" data-discount>
                        <label for="discount_percent" class="shrink-0">{{ __('or % off') }}</label>
                        <input id="discount_percent" type="number" inputmode="numeric" min="1" max="99" step="1" class="w-20 rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500" dir="ltr" data-discount-percent>
                        <span class="text-xs text-gray-500" data-discount-note>{{ __('Type the usual price in Price, then the % off: the sale price is worked out.') }}</span>
                    </div>
                </div>
                <div>
                    <label for="flash_sale_ends_at" class="block text-sm font-medium text-gray-700">Sale ends <span class="font-normal text-gray-500">(optional, shows a countdown)</span></label>
                    {{-- min-w-0 and no native appearance: an iPhone draws a date box wider than its column otherwise --}}
                    <input id="flash_sale_ends_at" name="flash_sale_ends_at" type="datetime-local" class="{{ $field }} min-w-0 max-w-full appearance-none" style="-webkit-appearance: none; min-width: 0; box-sizing: border-box;" value="{{ old('flash_sale_ends_at', $product->flash_sale_ends_at?->format('Y-m-d\TH:i')) }}">
                    <p class="mt-1 text-xs text-gray-500">Only used when a compare-at price is set.</p>
                </div>
                <div>
                    <label for="brand" class="block text-sm font-medium text-gray-700">Brand @include('seller.products._ai_mark', ['field' => 'brand'])</label>
                    <input id="brand" name="brand" list="brand-options" autocomplete="off" maxlength="120" class="{{ $field }}" value="{{ old('brand', $product->brand) }}" aria-describedby="brand-hint">
                    <datalist id="brand-options">
                        @foreach($brandOptions ?? [] as $brandOption)
                            <option value="{{ $brandOption }}"></option>
                        @endforeach
                    </datalist>
                    <p id="brand-hint" class="mt-1 text-xs text-gray-500">Pick the brand from the list so the product shows on that brand's page. If it isn't listed, type it and it will be added. Leave empty if the product has no brand.</p>
                </div>
                @php
                    $hasVariants = (bool) old('has_variants', $product->has_variants) && ! old('shared_stock', $product->shared_stock);
                    // A listing that follows a Business tools stock item (part 10): its stock is set there only
                    $followsItem = $product->exists ? \App\Services\StockEdits::followedItem((int) $product->id) : null;
                @endphp
                <div data-product-stock class="{{ $hasVariants ? 'hidden' : '' }}">
                    <label for="stock_quantity" class="block text-sm font-medium text-gray-700">Stock *</label>
                    <input id="stock_quantity" name="stock_quantity" type="number" min="0" @disabled($hasVariants) @readonly($followsItem !== null) @if($followsItem !== null) data-follows-item @endif class="{{ $field }} {{ $followsItem !== null ? 'bg-gray-100' : '' }}" value="{{ $followsItem !== null ? $product->stock_quantity : old('stock_quantity', $product->stock_quantity) }}">
                    @if($followsItem !== null)<a href="{{ route('seller.business.items.show', $followsItem) }}" class="mt-1 inline-flex min-h-11 items-center text-xs text-primary-700 underline">{{ __('Set by Business tools stock') }}</a>@endif
                    @error('stock_quantity')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    @if($product->exists)<input type="hidden" name="stock_token" value="{{ \Illuminate\Support\Str::uuid() }}"><input type="hidden" name="original[products][{{ $product->id }}]" value="{{ old('original.products.'.$product->id, $product->stock_quantity) }}">@endif
                    <p class="mt-1 text-xs text-gray-500 {{ $hasVariants ? '' : 'hidden' }}" data-stock-derived>{{ __('With variants, stock is the total of the variants below.') }}</p>
                </div>
                <div>
                    <label for="reorder_point" class="block text-sm font-medium text-gray-700">Low-stock alert at</label>
                    <input id="reorder_point" name="reorder_point" type="number" min="0" class="{{ $field }}" value="{{ old('reorder_point', $product->reorder_point) }}">
                </div>
            </div>

            {{-- "Coming soon" and pre-orders: only for a shop an admin allowed each of them (User::allowsComingSoon(), allowsPreorders()) --}}
            @php $currentShop = \App\Support\CurrentShop::get(); @endphp
            @if($currentShop->allowsComingSoon())
                @include('seller.products._coming_soon', ['product' => $product, 'preorders' => $currentShop->allowsPreorders()])
            @endif
            @if($currentShop->allowsPreorders())
                @include('seller.products._preorder', ['product' => $product])
            @endif




            {{-- Optional extras, folded so the form stays short on a phone (open again when something in them needs fixing) --}}
            <details class="rounded-lg border border-gray-200 p-4" data-more-options @if($errors->hasAny(['weight', 'delivery_surcharge', 'video_url', 'quote_min_quantity']) || collect($errors->keys())->contains(fn ($k) => str_starts_with($k, 'multibuy') || str_starts_with($k, 'extra_video_urls')) || isset(($aiMarks ?? [])['weight'])) open @endif>
                <summary class="cursor-pointer text-sm font-semibold text-gray-900">{{ __('More options') }} <span class="font-normal text-gray-500">({{ __('multi-buy offer, weight, extra delivery charge, video, bulk quotes') }})</span></summary>
                <div class="mt-4 space-y-6">
                    @include('seller.products._multibuy', ['product' => $product])

                    <div>
                        <label for="weight" class="block text-sm font-medium text-gray-700">Weight (kg) @include('seller.products._ai_mark', ['field' => 'weight'])</label>
                        <input id="weight" name="weight" type="number" step="0.01" min="0" class="{{ $field }}" value="{{ old('weight', $product->weight) }}">
                    </div>

                    @include('seller.products._delivery', ['product' => $product])

                    @include('seller.products._video', ['product' => $product])

                    @include('seller.products._quotes', ['product' => $product])
                </div>
            </details>

            {{-- A product without variants: wholesale, a minimum quantity and quantity prices (App\Support\QuantityPrices); a variant has its own in its row --}}
            @php $small = 'block w-full rounded-md border border-gray-300 px-2 py-1.5 text-sm focus:border-primary-500 focus:ring-primary-500'; $plainSteps = \App\Support\QuantityPrices::clean($product->wholesale_pricing); @endphp
            <fieldset class="rounded-lg border border-gray-200 p-4 space-y-3 {{ old('has_variants', $product->has_variants) ? 'hidden' : '' }}" data-quantity-fieldset>
                <input type="hidden" name="quantity_form" value="1">
                <legend class="px-1 text-base font-semibold text-gray-900">{{ __('Wholesale and quantity prices') }}</legend>
                <p class="text-xs text-gray-500">{{ __('For a product without variants. With variants, set these on each option below.') }}</p>
                <label class="flex items-center gap-2 text-sm text-gray-800">
                    <input type="hidden" name="wholesale" value="0">
                    <input type="checkbox" name="wholesale" value="1" class="h-5 w-5 rounded border-gray-300 text-primary-600 focus:ring-primary-500" @checked(old('wholesale', $product->wholesale))>
                    {{ __('This is a wholesale product') }}
                </label>
                <label class="block text-sm text-gray-700">{{ __('Sold from (quantity)') }}
                    <input type="number" name="min_quantity" value="{{ old('min_quantity', (int) $product->min_quantity > 1 ? $product->min_quantity : '') }}" min="1" max="999" placeholder="1" class="{{ $small }} mt-1 w-24" dir="ltr">
                </label>
                @error('min_quantity')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                <div class="text-sm text-gray-700">
                    <p class="font-medium">{{ __('Quantity prices') }}</p>
                    <p class="text-xs text-gray-500">{{ __('A lower price each from a quantity up, for example from 12, MVR 42. Up to three.') }}</p>
                    <div class="mt-1 space-y-1">
                                        <div class="flex items-center gap-1">
                                            <span class="shrink-0">{{ __('From') }}</span>
                                            <input type="number" name="quantity_prices[0][min_qty]" value="{{ old('quantity_prices.0.min_qty', $plainSteps[0]['min_qty'] ?? '') }}" min="2" max="999" aria-label="{{ __('From quantity') }}" class="{{ $small }} w-16" dir="ltr">
                                            <span class="shrink-0">{{ __('MVR') }}</span>
                                            <input type="number" name="quantity_prices[0][price]" value="{{ old('quantity_prices.0.price', $plainSteps[0]['price'] ?? '') }}" step="0.01" min="0.01" aria-label="{{ __('Price each') }}" class="{{ $small }} w-24" dir="ltr">
                                        </div>
                                        <div class="flex items-center gap-1">
                                            <span class="shrink-0">{{ __('From') }}</span>
                                            <input type="number" name="quantity_prices[1][min_qty]" value="{{ old('quantity_prices.1.min_qty', $plainSteps[1]['min_qty'] ?? '') }}" min="2" max="999" aria-label="{{ __('From quantity') }}" class="{{ $small }} w-16" dir="ltr">
                                            <span class="shrink-0">{{ __('MVR') }}</span>
                                            <input type="number" name="quantity_prices[1][price]" value="{{ old('quantity_prices.1.price', $plainSteps[1]['price'] ?? '') }}" step="0.01" min="0.01" aria-label="{{ __('Price each') }}" class="{{ $small }} w-24" dir="ltr">
                                        </div>
                                        <div class="flex items-center gap-1">
                                            <span class="shrink-0">{{ __('From') }}</span>
                                            <input type="number" name="quantity_prices[2][min_qty]" value="{{ old('quantity_prices.2.min_qty', $plainSteps[2]['min_qty'] ?? '') }}" min="2" max="999" aria-label="{{ __('From quantity') }}" class="{{ $small }} w-16" dir="ltr">
                                            <span class="shrink-0">{{ __('MVR') }}</span>
                                            <input type="number" name="quantity_prices[2][price]" value="{{ old('quantity_prices.2.price', $plainSteps[2]['price'] ?? '') }}" step="0.01" min="0.01" aria-label="{{ __('Price each') }}" class="{{ $small }} w-24" dir="ltr">
                                        </div>
                    </div>
                    @error('quantity_prices.*.price')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
            </fieldset>


            @include('seller.products._variants', ['product' => $product, 'variants' => $variants])

            @include('seller.products._accessories', ['product' => $product])

            <div class="fixed inset-x-0 z-40 flex items-center justify-end gap-3 border-t border-gray-200 bg-white px-4 py-3 shadow-[0_-4px_16px_rgba(15,42,58,0.12)] lg:static lg:z-auto lg:border-gray-100 lg:bg-transparent lg:px-0 lg:pb-0 lg:pt-4 lg:shadow-none max-lg:bottom-[calc(4rem+env(safe-area-inset-bottom))]" data-product-save-bar>
                <a href="{{ route('seller.products.index') }}" class="inline-flex min-h-11 items-center rounded-lg px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100">Cancel</a>
                <button class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">
                    {{ $editing ? 'Save changes' : 'Submit for approval' }}
                </button>
            </div>
        </form>
    </div>
</div>
<script @nonce>
    (function () {
        // "% off": the percentage comes off the usual price. With no compare-at price yet, the Price typed so far is the
        // usual price: it moves to Compare-at (shown crossed out) and the Price becomes the sale price. A Price typed by
        // hand shows its percentage. The note under the box says what customers will see.
        var price = document.getElementById('price'), compare = document.getElementById('compare_price'), percent = document.querySelector('[data-discount-percent]'), note = document.querySelector('[data-discount-note]');
        if (!price || !compare || !percent) return;
        var hint = note ? note.textContent : '';
        var money = function (n) { return 'MVR ' + n.toFixed(2); };
        function describe() {
            if (!note) return;
            var c = parseFloat(compare.value), p = parseFloat(price.value);
            if (c > 0 && p >= 0 && p < c) {
                note.textContent = @json(__('Customers see')) + ' ' + money(p) + ', ' + @json(__('was')) + ' ' + money(c) + ' (' + Math.round((1 - p / c) * 100) + '% ' + @json(__('off')) + ')';
                note.className = 'text-xs font-semibold text-green-700';
            } else {
                note.textContent = hint;
                note.className = 'text-xs text-gray-500';
            }
        }
        function show() {
            var c = parseFloat(compare.value), p = parseFloat(price.value);
            percent.value = c > 0 && p >= 0 && p < c ? String(Math.round((1 - p / c) * 100)) : '';
            describe();
        }
        percent.addEventListener('input', function () {
            var off = parseFloat(percent.value);
            if (percent.value === '') {
                // Box cleared: back to the usual price, no sale
                if (parseFloat(compare.value) > 0) { price.value = parseFloat(compare.value).toFixed(2); compare.value = ''; }
                describe();
                return;
            }
            if (!(off >= 1 && off <= 99)) return;
            if (!(parseFloat(compare.value) > 0)) {
                if (!(parseFloat(price.value) > 0)) return;
                compare.value = parseFloat(price.value).toFixed(2);
            }
            var c = parseFloat(compare.value);
            price.value = (Math.round(c * (1 - off / 100) * 100) / 100).toFixed(2);
            describe();
        });
        price.addEventListener('input', show);
        compare.addEventListener('input', show);
        show();
    })();
</script>
@endsection
