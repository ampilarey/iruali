@extends('layouts.app')

{{-- My Account → Business records: a shop that closed (for 90 days) or is suspended sees what its Business tools
     records say, read-only, and downloads everything (docs/BUSINESS_TOOLS_TERMS_DRAFT.md, item 7). No forms. --}}
@section('title', __('Business records'))

@section('content')
@php
    $money = fn (int $laari) => \App\Support\Money::format(abs($laari) / 100);
    /* each account apart: a customer who is also owed wages shows both */
    $kinds = ['receivable' => __('Customer'), 'payable' => __('Supplier'), 'wages_owed' => __('Wages'), 'shares_owed' => __('Shares')];
@endphp
<div class="mx-auto max-w-3xl space-y-4 px-4 py-6 sm:px-6 lg:px-8" data-business-records>
    <div>@include('account._nav', ['mode' => 'button'])</div>
    <div>
        <a href="{{ route('account') }}" class="inline-flex min-h-11 items-center text-sm text-gray-600 underline">{{ __('My Account') }}</a>
        <h1 class="text-xl font-bold text-gray-900">{{ __('Business records') }}</h1>
        <p class="text-sm text-gray-600">{{ $shop->shopName() }}</p>
    </div>

    <section class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-sm text-gray-800" data-records-status>
        @if($until)
            <p>{{ __('Your shop is closed. You can see your Business tools records here and download everything until :date.', ['date' => $until->format('j M Y')]) }}</p>
            <p class="mt-1 text-gray-600">{{ __('After that iruali may delete them, except what the law requires iruali to keep.') }}</p>
        @else
            <p>{{ __('Your shop is suspended. You can see and download your Business tools records for as long as it is suspended.') }}</p>
        @endif
        <p class="mt-1 text-gray-600">{{ __('Nothing can be added or changed here.') }}</p>
        <a href="{{ route('account.business.export') }}" class="mt-3 inline-flex min-h-11 items-center rounded-lg bg-primary-600 px-4 font-semibold text-white">{{ __('Download everything (CSV files)') }}</a>
    </section>

    <dl class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <div class="rounded-lg bg-white p-4 shadow" data-stock-value="{{ $stock }}">
            <dt class="text-xs font-medium text-gray-500">{{ __('Stock value') }}</dt>
            <dd class="mt-1 text-lg font-semibold text-gray-900">{{ \App\Support\Money::format($stock / 100) }}</dd>
        </div>
        <div class="rounded-lg bg-white p-4 shadow" data-profit="{{ $profit }}">
            <dt class="text-xs font-medium text-gray-500">{{ __('Profit this year (:year)', ['year' => today()->format('Y')]) }}</dt>
            <dd class="mt-1 text-lg font-semibold {{ $profit < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $profit < 0 ? __('Loss of :amount', ['amount' => $money($profit)]) : $money($profit) }}</dd>
        </div>
        <div class="rounded-lg bg-white p-4 shadow" data-closed-through="{{ $settings?->closed_through?->toDateString() }}">
            <dt class="text-xs font-medium text-gray-500">{{ __('Books closed through') }}</dt>
            <dd class="mt-1 text-lg font-semibold text-gray-900">{{ $settings?->closed_through?->format('j M Y') ?? __('Not closed yet') }}</dd>
        </div>
    </dl>

    <section class="rounded-lg bg-white shadow" data-records-people>
        <h2 class="border-b border-gray-100 px-4 py-3 text-base font-semibold text-gray-900 sm:px-6">{{ __('What is owed, person by person') }}</h2>
        <ul class="divide-y divide-gray-100">
            @forelse($people as $row)
                <li class="px-4 py-3 text-sm sm:px-6" data-records-person="{{ $row['party']->id }}">
                    <span class="block min-w-0 break-words font-medium text-gray-900">{{ $row['party']->name }}</span>
                    @foreach($row['balances'] as $account => $balance)
                        <div class="mt-1 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1" data-records-balance="{{ $account }}">
                            <span class="text-gray-600">{{ $kinds[$account] ?? '' }}</span>
                            @if($balance > 0)
                                <span class="font-semibold text-green-700">{{ __('Owes you :amount', ['amount' => $money($balance)]) }}</span>
                            @else
                                <span class="font-semibold text-red-700">{{ __('You owe :amount', ['amount' => $money($balance)]) }}</span>
                            @endif
                        </div>
                    @endforeach
                </li>
            @empty
                <li class="px-4 py-4 text-sm text-gray-600 sm:px-6">{{ __('Nobody owes you anything, and you owe nobody.') }}</li>
            @endforelse
        </ul>
    </section>
</div>
@endsection
