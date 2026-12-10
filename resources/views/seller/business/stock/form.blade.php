@extends('layouts.app')

{{-- Business tools → Stock → add or edit an item (part 3) --}}
@section('title', $item->exists ? $item->name : __('Add an item'))

@section('content')
@php $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm'; $locked = $item->exists && $item->moves()->exists(); @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => $item->exists ? __('Edit :name', ['name' => $item->name]) : __('Add an item')])
    <div class="max-w-2xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        <form method="POST" action="{{ $item->exists ? route('seller.business.items.update', $item) : route('seller.business.items.store') }}" class="space-y-4 rounded-lg bg-white p-4 shadow sm:p-6" data-item-form>
            @csrf
            @if($item->exists) @method('PUT') @endif
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div><label for="name" class="block text-sm font-medium text-gray-700">{{ __('Name') }}</label>
                    <input id="name" name="name" required maxlength="150" value="{{ old('name', $item->name) }}" class="{{ $field }}" @if($examples) placeholder="{{ __('For example: :example', ['example' => $examples[0]]) }}" @endif>
                    @error('name')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror</div>
                <div><label for="name_dv" class="block text-sm font-medium text-gray-700">{{ __('Name in Dhivehi') }}</label>
                    <input id="name_dv" name="name_dv" maxlength="150" dir="rtl" lang="dv" value="{{ old('name_dv', $item->name_dv) }}" class="{{ $field }}"></div>
            </div>
            <div class="grid grid-cols-2 gap-4 sm:grid-cols-3">
                <div><label for="unit" class="block text-sm font-medium text-gray-700">{{ __('Unit') }}</label>
                    <select id="unit" name="unit" class="{{ $field }}" @disabled($locked)>
                        @foreach($units as $unit)<option value="{{ $unit }}" @selected(old('unit', $item->unit) === $unit)>{{ $unit }}</option>@endforeach
                    </select>
                    @if($locked)<input type="hidden" name="unit" value="{{ $item->unit }}"><p class="mt-1 text-xs text-gray-500">{{ __('Fixed once stock has moved.') }}</p>@endif</div>
                <div><label for="kind" class="block text-sm font-medium text-gray-700">{{ __('Kind') }}</label>
                    <select id="kind" name="kind" class="{{ $field }}">
                        @foreach(['goods' => __('Goods to sell'), 'raw' => __('Raw material'), 'supply' => __('Supply')] as $value => $label)<option value="{{ $value }}" @selected(old('kind', $item->kind) === $value)>{{ $label }}</option>@endforeach
                    </select></div>
                <div><label for="code" class="block text-sm font-medium text-gray-700">{{ __('Code (optional)') }}</label>
                    <input id="code" name="code" maxlength="60" dir="ltr" value="{{ old('code', $item->code) }}" class="{{ $field }}"></div>
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div><label for="reorder_level" class="block text-sm font-medium text-gray-700">{{ __('Warn me when stock is at or below') }}</label>
                    <input id="reorder_level" name="reorder_level" type="number" min="0" step="0.001" inputmode="decimal" value="{{ old('reorder_level', $item->reorder_level !== null ? (float) $item->reorder_level : null) }}" class="{{ $field }}"></div>
                <div><label for="sale_price" class="block text-sm font-medium text-gray-700">{{ __('Usual sale price (MVR)') }}</label>
                    <input id="sale_price" name="sale_price" type="number" min="0" step="0.01" inputmode="decimal" value="{{ old('sale_price', $item->sale_price) }}" class="{{ $field }}"></div>
            </div>
            <div class="flex flex-wrap gap-2">
                <label class="flex min-h-11 items-center gap-2 rounded-lg border border-gray-200 px-3 text-sm"><input type="checkbox" name="tracks_stock" value="1" @checked(old('tracks_stock', $item->tracks_stock)) @disabled($locked) class="h-5 w-5 rounded border-gray-300">{{ __('Keep count of its stock') }}</label>
                @if($locked)<input type="hidden" name="tracks_stock" value="1">@endif
                @if(($gst ?? 0) > 0)
                    <label class="flex min-h-11 items-center gap-2 rounded-lg border border-gray-200 px-3 text-sm"><input type="checkbox" name="gst_applies" value="1" @checked(session()->hasOldInput() ? old('gst_applies') : $item->gst_applies) class="h-5 w-5 rounded border-gray-300">{{ __('GST applies') }}</label>
                @elseif($item->gst_applies)
                    <input type="hidden" name="gst_applies" value="1">{{-- not registered for GST: kept as it is for when the shop is --}}
                @endif
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Save') }}</button>
                <a href="{{ $item->exists ? route('seller.business.items.show', $item) : route('seller.business.items.index') }}" class="inline-flex min-h-11 items-center text-sm text-gray-600 hover:underline">{{ __('Cancel') }}</a>
            </div>
        </form>
    </div>
</div>
@endsection
