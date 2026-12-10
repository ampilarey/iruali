@extends('layouts.app')

{{-- Business tools → get paid by a customer (part 5): oldest invoices first unless some are picked --}}
@section('title', __('Payment from :name', ['name' => $party->name]))

@section('content')
@php
    $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm';
    $money = fn (int $laari) => \App\Support\Money::format($laari / 100);
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Payment from :name', ['name' => $party->name])])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @if($errors->any())<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</p>@endif
        <p class="rounded-lg bg-white p-4 text-sm shadow" data-owed>{{ $owed > 0 ? __(':name owes you :amount.', ['name' => $party->name, 'amount' => $money($owed)]) : ($owed < 0 ? __('You hold :amount of :name\'s money as credit.', ['name' => $party->name, 'amount' => $money(-$owed)]) : __(':name owes you nothing.', ['name' => $party->name])) }}</p>
        <form method="POST" action="{{ route('seller.business.customer-payments.store') }}" class="grid grid-cols-1 gap-3 rounded-lg bg-white p-4 shadow sm:grid-cols-2 sm:p-6" data-receive-form>
            @csrf
            <input type="hidden" name="party_id" value="{{ $party->id }}">
            <div><label for="amount" class="block text-sm font-medium text-gray-700">{{ __('Amount (MVR)') }}</label><input id="amount" name="amount" type="number" min="0.01" step="0.01" inputmode="decimal" required value="{{ old('amount', $owed > 0 ? \App\Business\Support\Num::toDecimal($owed, 2) : '') }}" class="{{ $field }}"></div>
            <div><label for="date" class="block text-sm font-medium text-gray-700">{{ __('Date') }}</label><input id="date" name="date" type="date" required value="{{ old('date', now()->toDateString()) }}" max="{{ now()->toDateString() }}" class="{{ $field }}"></div>
            <div><label for="account_id" class="block text-sm font-medium text-gray-700">{{ __('Paid into') }}</label>
                <select id="account_id" name="account_id" class="{{ $field }}">@foreach($accounts as $account)<option value="{{ $account->id }}">{{ $account->label() }}</option>@endforeach</select></div>
            <div><label for="method" class="block text-sm font-medium text-gray-700">{{ __('How') }}</label>
                <select id="method" name="method" class="{{ $field }}">@foreach(['cash' => __('Cash'), 'transfer' => __('Bank transfer'), 'cheque' => __('Cheque'), 'other' => __('Other')] as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></div>
            <div class="sm:col-span-2"><label for="reference" class="block text-sm font-medium text-gray-700">{{ __('Reference (optional)') }}</label><input id="reference" name="reference" maxlength="60" value="{{ old('reference') }}" class="{{ $field }}"></div>
            @if($open->isNotEmpty())
                <fieldset class="sm:col-span-2">
                    <legend class="text-sm font-medium text-gray-700">{{ __('Pay these first (optional; otherwise the oldest first)') }}</legend>
                    @foreach($open as $doc)
                        <label class="flex min-h-11 items-center gap-2 text-sm"><input type="checkbox" name="docs[]" value="{{ $doc->id }}" class="h-5 w-5 rounded border-gray-300"> {{ $doc->number }} · {{ $doc->date->format('j M Y') }} · {{ __(':amount to pay', ['amount' => $money($doc->openLaari())]) }}</label>
                    @endforeach
                </fieldset>
            @endif
            <div class="sm:col-span-2"><button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Save the payment') }}</button></div>
        </form>
    </div>
</div>
@endsection
