@extends('layouts.app')

{{-- Business tools → Stock (docs/BUSINESS_TOOLS_BUILD.md, part 3) --}}
@section('title', __('Stock'))

@section('content')
@php
    $qty = fn ($value) => \App\Business\Support\Num::plain(\App\Business\Support\Num::toInt((string) $value, 3), 3);
    $money = fn (int $laari) => \App\Support\Money::format($laari / 100);
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Stock')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')

        <section class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-white p-4 shadow sm:p-6">
            <div><p class="text-xs text-gray-500">{{ __('Stock value') }}</p><p class="text-2xl font-bold text-gray-900" data-stock-value="{{ $total }}">{{ $money($total) }}</p></div>
            <div class="flex flex-wrap gap-2">
                @if(\App\Support\CurrentShop::can('seller.business.items.create'))<a href="{{ route('seller.business.items.create') }}" class="inline-flex min-h-11 items-center rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Add an item') }}</a>@endif
                <a href="{{ route('seller.business.counts.index') }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Stock counts') }}</a>
            </div>
        </section>

        @if(auth()->id() === \App\Business\Support\BusinessContext::shopId())
            <form method="POST" action="{{ route('seller.business.items.below-zero') }}" class="rounded-lg bg-white p-4 text-sm shadow sm:p-6" data-below-zero>
                @csrf
                <label class="flex min-h-11 items-start gap-2"><input type="checkbox" name="allow" value="1" @checked($settings->allow_negative_stock) class="mt-0.5 h-5 w-5 rounded border-gray-300" onchange="this.form.submit()"> <span>{{ __('Let stock go below zero (you sell before you enter what you bought). When it comes back above zero, its value is corrected.') }}</span></label>
                <noscript><button type="submit" class="mt-2 min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Save') }}</button></noscript>
            </form>
        @endif

        <form method="GET" class="flex flex-wrap gap-2" role="search">
            <label for="stock-q" class="sr-only">{{ __('Search') }}</label>
            <input id="stock-q" name="q" value="{{ $search }}" placeholder="{{ __('Item name or code') }}" class="min-h-11 min-w-0 flex-1 rounded-lg border border-gray-300 px-3 text-sm">
            <label class="flex min-h-11 items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 text-sm"><input type="checkbox" name="low" value="1" @checked(request()->boolean('low')) class="h-5 w-5 rounded border-gray-300">{{ __('Low only') }}</label>
            <button type="submit" class="min-h-11 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700">{{ __('Search') }}</button>
        </form>

        <section class="rounded-lg bg-white shadow" data-items>
            <ul class="divide-y divide-gray-100">
                @forelse($items as $item)
                    <li>
                        <a href="{{ route('seller.business.items.show', $item) }}" class="flex min-h-11 items-center justify-between gap-3 px-4 py-3 hover:bg-gray-50 sm:px-6" data-item="{{ $item->id }}">
                            <span class="min-w-0">
                                <span class="block truncate font-medium text-gray-900">{{ $item->label() }}</span>
                                <span class="block text-xs text-gray-500">{{ $item->tracks_stock ? $money(\App\Business\Support\Num::toInt((string) $item->stock_value, 2)) : __('Does not keep stock') }}</span>
                            </span>
                            <span class="shrink-0 text-end text-sm">
                                @if($item->tracks_stock)
                                    <span class="font-semibold {{ $item->isLow() ? 'text-red-700' : 'text-gray-900' }}">{{ $qty($item->stock_qty) }} {{ $item->unit }}</span>
                                    @if($item->isLow())<span class="block text-xs font-semibold text-red-700">{{ __('Low') }}</span>@endif
                                @endif
                            </span>
                        </a>
                    </li>
                @empty
                    <li class="px-4 py-6 text-sm text-gray-600 sm:px-6">{{ $search !== '' ? __('No item matches.') : __('No items yet. Add what you buy, make and sell.') }}</li>
                @endforelse
            </ul>
        </section>
        {{ $items->links() }}

        @if(\App\Support\CurrentShop::can('seller.business.units.store'))
            <form method="POST" action="{{ route('seller.business.units.store') }}" class="flex flex-wrap items-end gap-2 rounded-lg bg-white p-4 shadow sm:p-6" data-add-unit>
                @csrf
                <div class="min-w-0 flex-1"><label for="unit" class="block text-sm font-medium text-gray-700">{{ __('Add a unit of your own') }}</label>
                    <input id="unit" name="unit" maxlength="20" required placeholder="{{ __('For example: crate') }}" class="mt-1 block min-h-11 w-full rounded-lg border border-gray-300 px-3 text-sm"></div>
                <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Add') }}</button>
                <p class="w-full text-xs text-gray-500">{{ __('Units:') }} {{ implode(', ', $settings->unitList()) }}</p>
                @error('unit')<p class="w-full text-sm text-red-600">{{ $message }}</p>@enderror
            </form>
        @endif
    </div>
</div>
@endsection
