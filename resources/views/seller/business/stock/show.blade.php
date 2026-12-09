@extends('layouts.app')

{{-- Business tools → an item: its stock, value, history; opening stock, adjust, waste (part 3) --}}
@section('title', $item->name)

@section('content')
@php
    $qty = fn ($value) => \App\Business\Support\Num::plain(\App\Business\Support\Num::toInt((string) $value, 3), 3);
    $money = fn ($value) => \App\Support\Money::format(\App\Business\Support\Num::toInt((string) $value, 2) / 100);
    $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm';
    $mayOpen = \App\Business\Http\Controllers\PeopleController::maySetOpenings();
    $kinds = ['opening' => __('Opening stock'), 'receipt' => __('Bought'), 'issue' => __('Sold'), 'adjust' => __('Adjusted'), 'waste' => __('Waste'), 'count' => __('Stock count'), 'process_in' => __('Made'), 'process_out' => __('Used'), 'trip' => __('From a :trip', ['trip' => mb_strtolower(__(\App\Business\Models\Setting::current()?->word('trip') ?? 'Trip'))]), 'revalue' => __('Value corrected')];
    // Only what the signed-in person's role may do (an accountant sees stock read-only)
    $can = fn (string $route) => \App\Support\CurrentShop::can('seller.business.'.$route);
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => $item->label()])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @error('stock')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror
        @error('units')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror

        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-item-card>
            <dl class="grid grid-cols-3 gap-3 text-center">
                <div class="rounded-lg bg-gray-50 p-3"><dt class="text-xs text-gray-500">{{ __('In stock') }}</dt><dd class="text-lg font-bold {{ $item->isLow() ? 'text-red-700' : 'text-gray-900' }}" data-item-qty="{{ $item->stock_qty }}">{{ $qty($item->stock_qty) }} {{ $item->unit }}</dd></div>
                <div class="rounded-lg bg-gray-50 p-3"><dt class="text-xs text-gray-500">{{ __('Value') }}</dt><dd class="text-lg font-bold text-gray-900">{{ $money($item->stock_value) }}</dd></div>
                <div class="rounded-lg bg-gray-50 p-3"><dt class="text-xs text-gray-500">{{ __('Average cost') }}</dt><dd class="text-lg font-bold text-gray-900">{{ \App\Support\Money::format((float) $item->avg_cost) }}</dd><dd class="text-xs text-gray-500">{{ __('per :unit', ['unit' => $item->unit]) }}</dd></div>
            </dl>
            @if($can('items.edit') || $can('items.archive'))
                <div class="mt-3 flex flex-wrap gap-2">
                    @if($can('items.edit'))<a href="{{ route('seller.business.items.edit', $item) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Edit') }}</a>@endif
                    @if($can('items.archive'))<form method="POST" action="{{ route('seller.business.items.archive', $item) }}">@csrf<button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700" data-archive>{{ $item->archived ? __('Put back on the list') : __('Archive (no longer used)') }}</button></form>@endif
                </div>
            @endif
        </section>

        @if($item->tracks_stock)
            @if(! $hasOpening && $mayOpen){{-- booked against the owner's money: the owner or a manager --}}
                <form method="POST" action="{{ route('seller.business.items.opening', $item) }}" class="grid grid-cols-1 gap-3 rounded-lg bg-white p-4 shadow sm:grid-cols-3 sm:p-6" data-opening-stock>
                    @csrf
                    <h2 class="text-base font-semibold text-gray-900 sm:col-span-3">{{ __('Opening stock') }}</h2>
                    <p class="text-sm text-gray-600 sm:col-span-3">{{ __('What you had before you started Business tools, and what it cost you.') }}</p>
                    <div><label for="o-qty" class="block text-sm font-medium text-gray-700">{{ __('Quantity (:unit)', ['unit' => $item->unit]) }}</label><input id="o-qty" name="quantity" type="number" min="0.001" step="0.001" inputmode="decimal" required class="{{ $field }}"></div>
                    <div><label for="o-cost" class="block text-sm font-medium text-gray-700">{{ __('Cost per :unit (MVR)', ['unit' => $item->unit]) }}</label><input id="o-cost" name="unit_cost" type="number" min="0" step="0.0001" inputmode="decimal" required class="{{ $field }}"></div>
                    <div><label for="o-date" class="block text-sm font-medium text-gray-700">{{ __('As of') }}</label><input id="o-date" name="date" type="date" required value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="{{ $field }}"></div>
                    <div class="sm:col-span-3"><button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Save opening stock') }}</button></div>
                </form>
            @endif

            @if($can('items.adjust'))
            <form method="POST" action="{{ route('seller.business.items.adjust', $item) }}" class="grid grid-cols-1 gap-3 rounded-lg bg-white p-4 shadow sm:grid-cols-2 sm:p-6" data-adjust-stock>
                @csrf
                <h2 class="text-base font-semibold text-gray-900 sm:col-span-2">{{ __('Change the stock') }}</h2>
                <p class="text-sm text-gray-600 sm:col-span-2">{{ __('Damaged, given away, missing or found: say what happened and why.') }}</p>
                <div><label for="a-direction" class="block text-sm font-medium text-gray-700">{{ __('What happened') }}</label>
                    <select id="a-direction" name="direction" class="{{ $field }}">
                        <option value="remove">{{ __('Less than the books say') }}</option>
                        <option value="add">{{ __('More than the books say') }}</option>
                        <option value="waste">{{ __('Thrown away or spoiled') }}</option>
                    </select></div>
                <div><label for="a-qty" class="block text-sm font-medium text-gray-700">{{ __('Quantity (:unit)', ['unit' => $item->unit]) }}</label><input id="a-qty" name="quantity" type="number" min="0.001" step="0.001" inputmode="decimal" required class="{{ $field }}"></div>
                <div class="sm:col-span-2"><label for="a-reason" class="block text-sm font-medium text-gray-700">{{ __('Why') }}</label><input id="a-reason" name="reason" maxlength="200" required class="{{ $field }}"></div>
                <div><label for="a-date" class="block text-sm font-medium text-gray-700">{{ __('Date') }}</label><input id="a-date" name="date" type="date" required value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="{{ $field }}"></div>
                <div class="sm:col-span-2"><button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Save') }}</button></div>
            </form>
            @endif
        @endif

        @if($item->tracks_stock)
            <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-item-listings>
                <h2 class="text-base font-semibold text-gray-900">{{ __('Listed on iruali') }}</h2>
                <p class="text-sm text-gray-600">{{ __('A linked listing shows as many as this stock allows, and online orders take from this stock.') }}</p>
                @unless(\App\Business\Billing\BusinessAccess::on(\App\Support\CurrentShop::get(), 'stock'))
                    <p class="mt-1 text-sm text-amber-800" data-links-paused>{{ __('Stock is read-only now, so these listings do not follow this item: their stock is set in Seller Centre as before.') }}</p>
                @endunless
                <ul class="mt-2 divide-y divide-gray-100 text-sm">
                    @foreach($listings as $listing)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2" data-listing="{{ $listing->id }}">
                            <span>{{ $listing->product?->getTranslation('name', 'en') }}@if($listing->variant) · {{ $listing->variant->displayName() }}@endif <span class="text-xs text-gray-500">{{ __(':units :unit each', ['units' => $qty($listing->units), 'unit' => $item->unit]) }} · {{ __(':count shown', ['count' => \App\Business\Jobs\SyncListingStock::fits($listing->setRelation('item', $item))]) }}</span></span>
                            @if($can('items.listings.destroy'))<form method="POST" action="{{ route('seller.business.items.listings.destroy', [$item, $listing]) }}">@csrf<button type="submit" class="min-h-11 px-2 font-semibold text-red-700">{{ __('Unlink') }}</button></form>@endif
                        </li>
                    @endforeach
                </ul>
                @if($products->isNotEmpty() && $can('items.listings.store'))
                    <form method="POST" action="{{ route('seller.business.items.listings.store', $item) }}" class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-3">@csrf
                        <div class="sm:col-span-2"><label for="listing" class="block text-xs text-gray-600">{{ __('Listing') }}</label>
                            <select id="listing" name="listing" class="{{ $field }}">
                                @foreach($products as $product)
                                    @if($product->has_variants && ! $product->sharesStock())
                                        @foreach($product->variants as $variant)<option value="v:{{ $variant->id }}">{{ $product->getTranslation('name', 'en') }} · {{ $variant->displayName() }}</option>@endforeach
                                    @else
                                        <option value="p:{{ $product->id }}">{{ $product->getTranslation('name', 'en') }}</option>
                                    @endif
                                @endforeach
                            </select></div>
                        <div><label for="l-units" class="block text-xs text-gray-600">{{ __(':unit in one listing unit', ['unit' => $item->unit]) }}</label><input id="l-units" name="units" type="number" min="0.001" step="0.001" value="1" class="{{ $field }}"></div>
                        <div class="sm:col-span-3"><button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Link') }}</button></div>
                    </form>
                @endif
            </section>
        @endif

        <section class="rounded-lg bg-white shadow" data-item-history>
            <h2 class="border-b border-gray-100 px-4 py-3 text-base font-semibold text-gray-900 sm:px-6">{{ __('History') }}</h2>
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50"><tr>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Date') }}</th>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('What') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Quantity') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Value') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('After') }}</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($moves as $move)
                        <tr data-move="{{ $move->id }}">
                            <td class="px-4 py-2">{{ $move->date->format('j M Y') }}</td>
                            <td class="px-4 py-2">{{ $kinds[$move->kind] ?? $move->kind }}@if($move->reason)<span class="block text-xs text-gray-500">{{ $move->reason }}</span>@endif</td>
                            <td class="px-4 py-2 text-end {{ (float) $move->quantity < 0 ? 'text-red-700' : 'text-green-700' }}">{{ (float) $move->quantity > 0 ? '+' : '' }}{{ $qty($move->quantity) }}</td>
                            <td class="px-4 py-2 text-end">{{ $money($move->value) }}</td>
                            <td class="px-4 py-2 text-end">{{ $qty($move->balance_after) }}
                                @if(in_array($move->kind, \App\Business\Services\StockService::UNDOABLE, true) && ! str_starts_with((string) $move->key, 'undo:'))
                                    @if(in_array($move->id, $undone, true))
                                        <span class="block text-xs text-gray-500">{{ __('Undone') }}</span>
                                    @elseif($can('items.undo') && ($move->kind !== 'opening' || $mayOpen)){{-- opening stock: the owner's or a manager's to undo --}}
                                        <form method="POST" action="{{ route('seller.business.items.undo', $move->id) }}" class="inline" data-undo-move="{{ $move->id }}">@csrf<button type="submit" class="min-h-11 px-2 text-sm font-semibold text-red-700" onclick="return confirm(@js(__('Undo this? The stock and the books go back.')))">{{ __('Undo') }}</button></form>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-3 text-gray-500">{{ __('No stock has moved yet.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
        {{ $moves->links() }}
    </div>
</div>
@endsection
