@extends('layouts.app')

@section('title', __('Cart'))

@php
    $items = $cart->items->filter(fn ($i) => $i->product);
    $subtotal = (float) $cart->total;
    $total = max(0, $subtotal - (float) ($shopDeals['amount'] ?? 0) - (float) $discount);
    $units = (int) $items->sum(fn ($i) => $i->isTypedAmount() ? 1 : $i->quantity); // a typed amount is one item
    $undeliverable = $deliveryIsland ? $items->filter(fn ($i) => $i->product->seller_id && in_array((int) $i->product->seller_id, $blockedSellers, true)) : collect();
@endphp

@section('content')
<div class="bg-gray-50">
    <div class="max-w-7xl mx-auto px-4 lg:px-6 py-5 pb-28 lg:py-8">
        <h1 class="font-display text-2xl lg:text-3xl font-bold text-dark mb-4">{{ __('Cart') }}@if($units)<span class="text-gray-500 font-sans font-normal text-base ms-2">({{ trans_choice(':count item|:count items', $units, ['count' => $units]) }})</span>@endif</h1>
        @include('quotes._cart_notices')
        {{-- Why the order was refused (stock, prices, a shop away) stays on the page, not only in a toast --}}
        @if(is_array(session('notification')) && (session('notification')['type'] ?? '') === 'error')
            <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert" data-cart-error>{{ session('notification')['message'] ?? '' }}</div>
        @endif

        @if($items->isEmpty())
            <div class="bg-white border border-gray-200 rounded-xl p-10 text-center">
                <span class="mx-auto w-14 h-14 rounded-full bg-primary-50 text-primary flex items-center justify-center mb-4"><x-icon name="cart" class="w-7 h-7" /></span>
                <p class="font-semibold text-lg">{{ __('Your cart is empty') }}</p>
                <p class="text-gray-600 text-sm mt-1">{{ __('Looks like you haven\'t added any items to your cart yet.') }}</p>
                <div class="mt-5 flex flex-wrap justify-center gap-3">
                    <a href="{{ route('shop') }}" class="px-5 py-2.5 rounded-lg bg-primary text-white font-semibold">{{ __('Start shopping') }}</a>
                    <a href="{{ route('deals') }}" class="px-5 py-2.5 rounded-lg border border-gray-300 font-semibold">{{ __('Today\'s deals') }}</a>
                </div>
                @guest
                    <p class="mt-5 text-sm text-gray-600"><a href="{{ route('login') }}" class="font-semibold text-primary hover:underline">{{ __('Sign in') }}</a> {{ __('to see items you added before.') }}</p>
                @endguest
            </div>
        @else
            @include('cart._holiday_notice', ['cart' => $cart])
            @include('cart._booking_fee_notice', ['cart' => $cart])
            @if($undeliverable->isNotEmpty())
                <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-island-cart-notice>
                    {{ trans_choice(':count item in your cart can\'t be delivered to :island. Collect it from the shop if it offers pickup, remove it, or change the island you\'re delivering to.|:count items in your cart can\'t be delivered to :island. Collect them from the shop if it offers pickup, remove them, or change the island you\'re delivering to.', $undeliverable->count(), ['count' => $undeliverable->count(), 'island' => $deliveryIsland->localized_name]) }}
                </div>
            @endif
            <div class="grid grid-cols-1 lg:grid-cols-[1fr_22rem] gap-5 lg:gap-6 items-start">
                <section class="bg-white border border-gray-200 rounded-xl divide-y divide-gray-200" aria-label="{{ __('Items in your cart') }}">
                    @foreach($items as $item)
                        @if($item->quote_request_id) @include('quotes._cart_item', ['item' => $item]) @continue @endif
                        @if($item->product?->item_request_id) @include('item-requests._cart_item', ['item' => $item]) @continue @endif
                        @php $product = $item->product; $seller = $product->seller; @endphp
                        <div class="p-4 flex gap-3 sm:gap-4">
                            <a href="{{ route('products.show', $product) }}" class="shrink-0 w-20 h-20 sm:w-28 sm:h-28 rounded-lg overflow-hidden bg-primary-50">
                                <img src="{{ $product->mainImage?->url ?? '/images/product-placeholder.svg' }}" alt="{{ $product->name }}" class="w-full h-full object-cover">
                            </a>
                            <div class="flex-1 min-w-0 grid grid-cols-1 sm:grid-cols-[1fr_auto] gap-x-4 gap-y-2">
                                <div class="min-w-0">
                                    <a href="{{ route('products.show', $product) }}" class="font-semibold text-dark leading-snug hover:text-primary hover:underline line-clamp-2">{{ $product->name }}</a>
                                    @php
                                        // An amount the shopper typed: shown as the amount ("350 g"), changed as one, priced per kg or litre
                                        $typedLine = $item->isTypedAmount();
                                        $typedStep = $typedLine ? max(1, (int) $item->variant->units) : 1;
                                        $typedPer = $typedLine ? \App\Support\StockUnits::largePrice((float) $item->unit_price, $typedStep, $product->stock_unit) : null;
                                    @endphp
                                    @if($typedLine)<p class="text-sm font-medium text-gray-800" data-typed-line>{{ \App\Support\StockUnits::amount($item->typedAmount(), $product->stock_unit) }}@if($typedPer) <span class="font-normal text-gray-500">· {{ \App\Support\Money::format($typedPer['price']) }} {{ $typedPer['per'] }}</span>@endif</p>
                                    @elseif($item->variant)<p class="text-sm text-gray-600">{{ $item->variant->displayNameWithKeys() }}@if($item->variant->sku) <span class="text-xs text-gray-400" dir="ltr">({{ $item->variant->sku }})</span>@endif</p>@endif
                                    @if($seller)<p class="text-xs text-gray-500 mt-0.5">{{ __('Sold by') }} {{ $seller->business_name ?: $seller->name }}</p>@endif
                                    @include('cart._holiday_item', ['seller' => $seller])
                                    @if($undeliverable->contains($item))
                                        <p class="mt-1 inline-flex items-center gap-1 rounded-full bg-amber-50 px-2 py-0.5 text-xs font-semibold text-amber-800" data-island-item>{{ __('Doesn\'t deliver to :island', ['island' => $deliveryIsland->localized_name]) }}</p>
                                    @endif
                                    @include('cart._delivery_surcharge', ['product' => $product])
                                    @include('cart._preorder_item', ['item' => $item])
                                    <div class="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2 text-sm">
                                        <form action="{{ route('cart.update', $item) }}" method="POST" class="flex items-center gap-2">
                                            @csrf
                                            @method('PUT')
                                            @if($typedLine)
                                                <label for="qty-{{ $item->id }}" class="text-gray-600">{{ __('Amount') }} ({{ $product->stock_unit }})</label>
                                                <input id="qty-{{ $item->id }}" type="number" inputmode="numeric" name="amount" value="{{ $item->typedAmount() }}" dir="ltr"
                                                       min="{{ $item->variant->minimumQuantity() * $typedStep }}" max="{{ max($item->typedAmount(), $item->availableStock() * $typedStep) }}" step="{{ $typedStep }}"
                                                       class="w-24 rounded-lg border border-gray-300 bg-white px-3 py-1.5 min-h-11 text-sm font-semibold focus:border-primary focus:ring-primary" data-typed-cart-amount>
                                                <button type="submit" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 px-3 text-sm font-semibold text-primary hover:bg-gray-50">{{ __('Update') }}</button>
                                            @else
                                            <label for="qty-{{ $item->id }}" class="text-gray-600">{{ __('Qty') }}</label>
                                            <select id="qty-{{ $item->id }}" name="quantity" onchange="this.form.submit()" class="rounded-lg border border-gray-300 bg-white ps-3 pe-8 py-1.5 min-h-11 text-sm focus:border-primary focus:ring-primary">
                                                @for($q = 1; $q <= max($item->quantity, min(20, $item->availableStock())); $q++)
                                                    <option value="{{ $q }}" @selected($q === (int) $item->quantity)>{{ $q }}</option>
                                                @endfor
                                            </select>
                                            <noscript><button type="submit" class="text-primary font-semibold">{{ __('Update') }}</button></noscript>
                                            @endif
                                        </form>
                                        @auth
                                            <form action="{{ route('cart.saveForLater', $item) }}" method="POST">
                                                @csrf
                                                <button type="submit" class="text-primary font-semibold hover:underline">{{ __('Save for later') }}</button>
                                            </form>
                                        @endauth
                                        <form action="{{ route('cart.remove', $item) }}" method="POST">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="inline-flex items-center min-h-11 px-1 text-gray-600 hover:text-danger hover:underline">{{ __('Remove') }}</button>
                                        </form>
                                    </div>
                                </div>
                                <div class="sm:text-end">
                                    <p class="font-bold text-dark text-lg">{{ \App\Support\Money::format($item->subtotal) }}</p>
                                    @if($typedLine && $typedPer)<p class="text-xs text-gray-500">{{ \App\Support\Money::format($typedPer['price']) }} {{ $typedPer['per'] }}</p>
                                    @elseif($item->quantity > 1)<p class="text-xs text-gray-500">{{ \App\Support\Money::format($item->unit_price) }} {{ __('each') }}</p>@endif
                                    @if($product->was_price && ! $item->variant)<p class="text-xs font-semibold text-coral">{{ __('Save :amount', ['amount' => \App\Support\Money::format($product->savings * $item->quantity)]) }}</p>@endif
                                    @include('cart._shop_deals_line', ['deal' => $shopDeals['lines'][$item->id] ?? null])
                                </div>
                            </div>
                        </div>
                    @endforeach
                    <div class="p-4 flex items-center justify-between text-sm">
                        <a href="{{ route('shop') }}" class="font-semibold text-primary hover:underline">{{ __('Continue shopping') }}</a>
                        <form action="{{ route('cart.clear') }}" method="POST">
                            @csrf
                            <button type="submit" class="inline-flex items-center min-h-11 px-1 text-gray-600 hover:text-danger hover:underline">{{ __('Clear cart') }}</button>
                        </form>
                    </div>
                </section>

                <!-- Summary -->
                <aside class="lg:sticky lg:top-[132px] bg-white border border-gray-200 rounded-xl p-5 space-y-4">
                    <h2 class="font-semibold text-lg">{{ __('Order Summary') }}</h2>

                    @if($freeOver > 0)
                        @php $left = max(0, $freeOver - $total); /* the same goods total the delivery fee uses: after discounts */ @endphp
                        <div class="rounded-lg bg-primary-50 p-3 text-sm">
                            @if($left > 0)
                                <p>{{ __('Add :amount more for free delivery.', ['amount' => \App\Support\Money::format($left)]) }}</p>
                            @else
                                <p class="font-semibold text-success flex items-center gap-1.5"><x-icon name="check" class="w-4 h-4" />{{ __('Your order gets free delivery.') }}</p>
                            @endif
                            <div class="mt-2 h-2 rounded-full bg-white overflow-hidden" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ (int) min(100, $total / $freeOver * 100) }}">
                                <div class="h-full bg-primary rounded-full" style="width: {{ min(100, $total / $freeOver * 100) }}%"></div>
                            </div>
                        </div>
                    @endif

                    <dl class="space-y-2 text-sm">
                        <div class="flex justify-between"><dt class="text-gray-600">{{ __('Subtotal') }}</dt><dd class="font-medium">{{ \App\Support\Money::format($subtotal) }}</dd></div>
                        @include('cart._shop_deals_summary')
                        @if($voucher && $discount > 0)
                            <div class="flex justify-between text-success"><dt>{{ $voucher->is_automatic ? __('Offer') : __('Voucher') }} ({{ $voucher->code }})</dt><dd class="font-medium">&minus;{{ \App\Support\Money::format($discount) }}</dd></div>
                        @endif
                        <div class="flex justify-between"><dt class="text-gray-600">{{ __('Delivery') }}</dt><dd class="text-gray-600">{{ __('Calculated at checkout') }}</dd></div>
                        <div class="flex justify-between border-t border-gray-200 pt-3 text-base"><dt class="font-semibold">{{ __('Estimated total') }}</dt><dd class="font-bold">{{ \App\Support\Money::format($total) }}</dd></div>
                    </dl>

                    @if($voucher && ! $voucher->is_automatic)
                        <form action="{{ route('cart.removeVoucher') }}" method="POST" class="text-sm">
                            @csrf
                            <button type="submit" class="text-danger hover:underline">{{ __('Remove voucher') }}</button>
                        </form>
                    @else
                        <form action="{{ route('cart.applyVoucher') }}" method="POST">
                            @csrf
                            <label for="voucher_code" class="text-sm font-medium text-gray-700">{{ __('Voucher code') }}</label>
                            <div class="mt-1 flex gap-2">
                                <input id="voucher_code" type="text" name="voucher_code" class="flex-1 min-w-0 rounded-lg border border-gray-300 px-3 py-2 text-sm uppercase focus:border-primary focus:ring-primary" required>
                                <button type="submit" class="px-4 rounded-lg border border-gray-300 font-semibold text-sm hover:bg-gray-50">{{ __('Apply') }}</button>
                            </div>
                            @error('voucher_code')<p class="text-danger text-sm mt-1">{{ $message }}</p>@enderror
                        </form>
                    @endif
                    @include('cart._shop_code_form')

                    @if($minimumProblem = \App\Support\OrderRules::minimumProblem($cart, (float) $total))
                        <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900" data-minimum-order>{{ $minimumProblem }}</p>
                    @elseif(($smallFee = \App\Support\OrderRules::smallOrderFee((float) $total)) > 0)
                        <p class="rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-600" data-small-order-note>{{ __('A small order fee of :fee applies to orders under :amount.', ['fee' => \App\Support\Money::format($smallFee), 'amount' => \App\Support\Money::format((float) \App\Models\Setting::get('small_order_threshold'))]) }}</p>
                    @endif

                    @auth
                        <a href="{{ route('checkout') }}" class="flex items-center justify-center gap-2 w-full h-12 rounded-lg bg-primary hover:bg-primary-hover text-white font-semibold">{{ __('Proceed to checkout') }}</a>
                    @else
                        <a href="{{ route('checkout') }}" class="flex items-center justify-center gap-2 w-full h-12 rounded-lg bg-primary hover:bg-primary-hover text-white font-semibold">{{ __('Proceed to checkout') }}</a>
                        <p class="text-xs text-gray-500 text-center">{{ __('You sign in at checkout with your mobile number or email. Your cart comes with you.') }}</p>
                    @endauth
                    @unless($minimumProblem)
                        {{-- Phones: the total and the way to checkout stay in view, above the tab bar (as on checkout) --}}
                        <div class="lg:hidden fixed inset-x-0 z-40 border-t border-gray-200 bg-white px-4 py-3 shadow-[0_-4px_16px_rgba(15,42,58,0.12)]" style="bottom: calc(4rem + env(safe-area-inset-bottom));" data-cart-bar data-sticky-bar>
                            <a href="{{ route('checkout') }}" class="flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-primary font-semibold text-white hover:bg-primary-hover">{{ __('Checkout · :amount', ['amount' => \App\Support\Money::format($total)]) }}</a>
                        </div>
                    @endunless
                    <ul class="text-xs text-gray-600 space-y-1.5">
                        <li class="flex items-center gap-2"><x-icon name="shield" class="w-4 h-4 text-primary" />{{ __('Reviewed local sellers') }}</li>
                        <li class="flex items-center gap-2"><x-icon name="bank" class="w-4 h-4 text-primary" />{{ __('Secure card payment via Bank of Maldives') }}</li>
                    </ul>
                </aside>
            </div>
        @endif

        @if(($suggestions ?? collect())->isNotEmpty())
            <section class="mt-8" aria-labelledby="cart-suggestions" data-cart-suggestions>
                <h2 id="cart-suggestions" class="font-display text-xl font-bold text-dark mb-3">{{ __('Customers also bought') }}</h2>
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    @foreach($suggestions as $suggested)
                        <div class="rounded-xl border border-gray-200 bg-white p-3 text-sm">
                            <a href="{{ route('products.show', $suggested) }}" class="block">
                                <img src="{{ $suggested->mainImage?->url ?? '/images/product-placeholder.svg' }}" alt="" class="aspect-square w-full rounded-lg object-cover bg-primary-50" loading="lazy">
                                <span class="mt-2 block line-clamp-2 font-medium text-dark">{{ $suggested->name }}</span>
                            </a>
                            <span class="block font-semibold" dir="ltr">{{ \App\Support\Money::format($suggested->final_price) }}</span>
                            <form method="POST" action="{{ route('cart.add') }}" class="mt-2">
                                @csrf
                                <input type="hidden" name="product_id" value="{{ $suggested->id }}">
                                <input type="hidden" name="quantity" value="1">
                                <input type="hidden" name="suggested" value="cart">
                                <button class="w-full rounded-lg border border-primary-300 px-3 py-1.5 font-semibold text-primary-700 hover:bg-primary-50">{{ __('Add to cart') }}</button>
                            </form>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        @if($saved->isNotEmpty())
            <section class="mt-8">
                <h2 class="font-display text-xl font-bold text-dark mb-3">{{ __('Saved for later') }} <span class="text-gray-500 font-sans font-normal text-base">({{ $saved->count() }})</span></h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                    @foreach($saved as $s)
                        <div class="bg-white border border-gray-200 rounded-xl p-3 flex gap-3">
                            <a href="{{ route('products.show', $s->product) }}" class="shrink-0 w-20 h-20 rounded-lg overflow-hidden bg-primary-50"><img src="{{ $s->product->mainImage?->url ?? '/images/product-placeholder.svg' }}" alt="{{ $s->product->name }}" class="w-full h-full object-cover"></a>
                            <div class="min-w-0 flex-1 text-sm">
                                <a href="{{ route('products.show', $s->product) }}" class="font-semibold line-clamp-2 hover:text-primary hover:underline">{{ $s->product->name }}</a>
                                @php $savedVariant = $s->variant?->setRelation('product', $s->product); $savedStock = $savedVariant ? ($savedVariant->is_active ? (int) $savedVariant->stock_quantity : 0) : (int) $s->product->stock_quantity; @endphp
                                @if($savedVariant)<p class="text-xs text-gray-600">{{ $savedVariant->displayName() }}</p>@endif
                                <p class="font-bold mt-0.5">{{ \App\Support\Money::format($savedVariant ? $savedVariant->effectivePrice() : $s->product->final_price) }}</p>
                                <x-stock :quantity="$savedStock" />
                                <div class="mt-2 flex gap-3">
                                    @if($savedStock > 0 && $s->product->is_active)
                                        <form action="{{ route('saved.moveToCart', $s) }}" method="POST">@csrf<button type="submit" class="font-semibold text-primary hover:underline">{{ __('Move to cart') }}</button></form>
                                    @endif
                                    <form action="{{ route('saved.remove', $s) }}" method="POST">@csrf @method('DELETE')<button type="submit" class="inline-flex items-center min-h-11 px-1 text-gray-600 hover:text-danger hover:underline">{{ __('Remove') }}</button></form>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
</div>
@endsection
