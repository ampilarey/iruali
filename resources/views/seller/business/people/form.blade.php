@extends('layouts.app')

{{-- Business tools → People → add or edit (docs/BUSINESS_TOOLS_BUILD.md, part 2) --}}
@section('title', $party->exists ? $party->name : __('Add a person'))

@section('content')
@php $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm'; @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => $party->exists ? __('Edit :name', ['name' => $party->name]) : __('Add a person')])
    <div class="max-w-2xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        <form method="POST" action="{{ $party->exists ? route('seller.business.people.update', $party) : route('seller.business.people.store') }}" class="space-y-4 rounded-lg bg-white p-4 shadow sm:p-6" data-person-form>
            @csrf
            @if($party->exists) @method('PUT') @endif
            <div>
                <label for="name" class="block text-sm font-medium text-gray-700">{{ __('Name') }}</label>
                <input id="name" name="name" required maxlength="150" value="{{ old('name', $party->name) }}" class="{{ $field }}">
                @error('name')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </div>
            <fieldset>
                <legend class="block text-sm font-medium text-gray-700">{{ __('This is a') }}</legend>
                <div class="mt-1 flex flex-wrap gap-2">
                    @foreach(['is_supplier' => __('Supplier'), 'is_customer' => __('Customer'), 'is_worker' => __('Worker')] as $flag => $label)
                        {{-- A buyer adds suppliers and sales add customers (always ticked); neither adds a worker --}}
                        @continue(($only ?? null) !== null && $flag === 'is_worker')
                        @php $fixed = ($only ?? null) !== null && $flag === 'is_'.$only; @endphp
                        <label class="flex min-h-11 cursor-pointer items-center gap-2 rounded-lg border border-gray-200 px-3">
                            <input type="checkbox" name="{{ $flag }}" value="1" @checked($fixed || old($flag, $party->getAttribute($flag))) @disabled($fixed) class="h-5 w-5 rounded border-gray-300 text-primary-600">
                            <span class="text-sm">{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
            </fieldset>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <label for="phone" class="block text-sm font-medium text-gray-700">{{ __('Phone') }}</label>
                    <input id="phone" name="phone" type="tel" inputmode="tel" dir="ltr" maxlength="30" value="{{ old('phone', $party->phone) }}" class="{{ $field }}">
                </div>
                <div>
                    <label for="id_number" class="block text-sm font-medium text-gray-700">{{ __('ID card or registration number') }}</label>
                    <input id="id_number" name="id_number" dir="ltr" maxlength="60" value="{{ old('id_number', $party->id_number) }}" class="{{ $field }}">
                </div>
            </div>
            <div>
                <label for="address" class="block text-sm font-medium text-gray-700">{{ __('Address') }}</label>
                <input id="address" name="address" maxlength="255" value="{{ old('address', $party->address) }}" class="{{ $field }}">
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div>
                    <label for="terms_days" class="block text-sm font-medium text-gray-700">{{ __('Days to pay') }}</label>
                    <input id="terms_days" name="terms_days" type="number" min="0" max="365" inputmode="numeric" value="{{ old('terms_days', $party->terms_days) }}" class="{{ $field }}">
                    <p class="mt-1 text-xs text-gray-500">{{ __('For invoices and bills: how many days until payment is due.') }}</p>
                </div>
                <div>
                    <label for="credit_limit" class="block text-sm font-medium text-gray-700">{{ __('Credit limit (MVR)') }}</label>
                    <input id="credit_limit" name="credit_limit" type="number" min="0" step="0.01" inputmode="decimal" value="{{ old('credit_limit', $party->credit_limit) }}" class="{{ $field }}">
                    <p class="mt-1 text-xs text-gray-500">{{ __('The most a customer may owe you. Empty for no limit.') }}</p>
                </div>
            </div>
            <div>
                <label for="notes" class="block text-sm font-medium text-gray-700">{{ __('Notes') }}</label>
                <textarea id="notes" name="notes" rows="3" maxlength="2000" class="{{ $field }}">{{ old('notes', $party->notes) }}</textarea>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Save') }}</button>
                <a href="{{ $party->exists ? route('seller.business.people.show', $party) : route('seller.business.people.index') }}" class="inline-flex min-h-11 items-center text-sm text-gray-600 hover:underline">{{ __('Cancel') }}</a>
            </div>
        </form>
    </div>
</div>
@endsection
