@extends('layouts.app')

{{-- Business tools → Books (docs/BUSINESS_TOOLS_BUILD.md, part 2): money accounts, expense categories, closing the books --}}
@section('title', __('Books'))

@section('content')
@php
    // $money is the controller's list of cash and bank accounts: the amount formatter has its own name
    $mvr = fn (int $laari) => ($laari < 0 ? '−' : '').\App\Support\Money::format(abs($laari) / 100);
    $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm';
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Books')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        <div class="flex flex-wrap gap-2">
            <a href="{{ route('seller.business.export') }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700" data-export>{{ __('Download everything (CSV files)') }}</a>
            <a href="{{ route('seller.help.business') }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700">{{ __('Help') }}</a>
        </div>

        <section class="rounded-lg bg-white shadow" data-money-accounts>
            <h2 class="border-b border-gray-100 px-4 py-3 text-base font-semibold text-gray-900 sm:px-6">{{ __('Cash and bank') }}</h2>
            <ul class="divide-y divide-gray-100">
                @foreach($money as $account)
                    <li class="flex items-center justify-between gap-3 px-4 py-3 sm:px-6"><span>{{ $account->label() }}</span><span class="font-semibold" data-money-account="{{ $account->id }}">{{ $mvr($balances[$account->id] ?? 0) }}</span></li>
                @endforeach
            </ul>
        </section>

        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-expense-categories>
            <h2 class="text-base font-semibold text-gray-900">{{ __('Expense categories') }}</h2>
            <p class="mt-2 flex flex-wrap gap-1.5">
                @foreach($expenses as $account)
                    <span class="rounded-full bg-gray-100 px-2.5 py-1 text-xs text-gray-800">{{ $account->label() }}</span>
                @endforeach
            </p>
        </section>

        @if(\App\Support\CurrentShop::can('seller.business.books.accounts.store'))
        <form method="POST" action="{{ route('seller.business.books.accounts.store') }}" class="grid grid-cols-1 gap-3 rounded-lg bg-white p-4 shadow sm:grid-cols-3 sm:p-6" data-add-account>
            @csrf
            <h2 class="text-base font-semibold text-gray-900 sm:col-span-3">{{ __('Add an account') }}</h2>
            <div><label for="kind" class="block text-sm font-medium text-gray-700">{{ __('Kind') }}</label>
                <select id="kind" name="kind" class="{{ $field }}">
                    <option value="money" @selected(old('kind') === 'money')>{{ __('Cash or bank account') }}</option>
                    <option value="expense" @selected(old('kind') === 'expense')>{{ __('Expense category') }}</option>
                </select></div>
            <div class="sm:col-span-2"><label for="account-name" class="block text-sm font-medium text-gray-700">{{ __('Name') }}</label>
                <input id="account-name" name="name" maxlength="100" required value="{{ old('name') }}" placeholder="{{ __('For example: MIB account, or Boat insurance') }}" class="{{ $field }}"></div>
            @error('name')<p class="text-sm text-red-600 sm:col-span-3">{{ $message }}</p>@enderror
            <div class="sm:col-span-3"><button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Add') }}</button></div>
        </form>
        @endif

        {{-- Closing the books is the owner's (owner_only in config/shop_staff.php); staff only see how far they are closed --}}
        @unless(\App\Support\CurrentShop::can('seller.business.books.close'))
            <p class="rounded-lg bg-white p-4 text-sm text-gray-600 shadow" data-closed-through>{{ $settings->closed_through ? __('Closed through :date: nothing on or before that day can be entered or undone.', ['date' => $settings->closed_through->format('j M Y')]) : __('The books are not closed yet. Only the owner closes them.') }}</p>
        @else
        <form method="POST" action="{{ route('seller.business.books.close') }}" class="space-y-3 rounded-lg bg-white p-4 shadow sm:p-6" data-close-books>
            @csrf
            <h2 class="text-base font-semibold text-gray-900">{{ __('Close the books') }}</h2>
            <p class="text-sm text-gray-600">{{ $settings->closed_through ? __('Closed through :date: nothing on or before that day can be entered or undone.', ['date' => $settings->closed_through->format('j M Y')]) : __('Not closed yet. Closing a month stops anyone entering or undoing anything in it, for example once your accountant has checked it.') }}</p>
            <div><label for="closed_through" class="block text-sm font-medium text-gray-700">{{ __('Close through') }}</label>
                <input id="closed_through" name="closed_through" type="date" required max="{{ now()->toDateString() }}" value="{{ old('closed_through', now()->subMonthNoOverflow()->endOfMonth()->toDateString()) }}" class="{{ $field }}"></div>
            @error('closed_through')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
            <button type="submit" class="min-h-11 rounded-lg border border-red-300 px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50" onclick="return confirm(@js(__('Close the books through this day? This cannot be undone.')))">{{ __('Close the books') }}</button>
        </form>
        @endunless
    </div>
</div>
@endsection
