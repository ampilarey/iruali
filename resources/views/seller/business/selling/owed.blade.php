@extends('layouts.app')

{{-- Business tools → Who owes me (part 5): customers, the most overdue first; remind or record a payment --}}
@section('title', __('Who owes me'))

@section('content')
@php
    $money = fn (int $laari) => \App\Support\Money::format($laari / 100);
    // Only what the signed-in person's role may do (an accountant sees who owes read-only)
    $can = fn (string $route) => \App\Support\CurrentShop::can('seller.business.'.$route);
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Who owes me')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <p class="text-xs text-gray-500">{{ __('Customers owe you') }}</p>
            <p class="text-2xl font-bold text-gray-900" data-owed-total="{{ $total }}">{{ $money($total) }}</p>
        </section>
        <section class="rounded-lg bg-white shadow">
            <ul class="divide-y divide-gray-100">
                @forelse($rows as $row)
                    <li class="space-y-2 px-4 py-3 sm:px-6" data-owed-row="{{ $row['party']->id }}">
                        <div class="flex items-center justify-between gap-2">
                            <a href="{{ route('seller.business.people.show', $row['party']) }}" class="min-w-0">
                                <span class="block font-medium text-gray-900">{{ $row['party']->name }}</span>
                                <span class="block text-xs {{ $row['late'] > 0 ? 'text-red-700' : 'text-gray-500' }}">{{ $row['late'] > 0 ? trans_choice('Oldest invoice :count day late|Oldest invoice :count days late', $row['late'], ['count' => $row['late']]) : ($row['open'] > 0 ? trans_choice(':count invoice not paid|:count invoices not paid', $row['open'], ['count' => $row['open']]) : __('From the opening balance')) }}@if($row['party']->reminded_at) · {{ __('reminded :date', ['date' => $row['party']->reminded_at->format('j M')]) }}@endif</span>
                            </a>
                            <span class="shrink-0 font-semibold text-gray-900">{{ $money($row['owed']) }}</span>
                        </div>
                        {{-- iruali's payouts clear what it owes (OnlineSales::clear): nothing to record or remind by hand --}}
                        @if($row['party']->isOnlineSales())
                            <p class="text-xs text-gray-500" data-owed-by-iruali>{{ __(':amount owed by iruali until your payout', ['amount' => $money($row['owed'])]) }}</p>
                        @else
                        @if($can('customer-payments.create') || $can('owed.remind'))
                            <div class="flex flex-wrap gap-2">
                                @if($can('customer-payments.create'))<a href="{{ route('seller.business.customer-payments.create', ['party' => $row['party']->id]) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Record a payment') }}</a>@endif
                                @if($row['late'] > 0 && $row['party']->phone && $can('owed.remind'))
                                    <form method="POST" action="{{ route('seller.business.owed.remind', $row['party']) }}">@csrf
                                        <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Remind by SMS') }}</button>
                                    </form>
                                @endif
                            </div>
                        @endif
                        @endif
                    </li>
                @empty
                    <li class="px-4 py-6 text-sm text-gray-600 sm:px-6">{{ __('No customer owes you anything.') }}</li>
                @endforelse
            </ul>
        </section>
        @if($can('owed.auto'))
            <form method="POST" action="{{ route('seller.business.owed.auto') }}" class="rounded-lg bg-white p-4 shadow sm:p-6" data-auto-remind>
                @csrf
                <label class="flex min-h-11 items-start gap-3 text-sm text-gray-700">
                    <input type="hidden" name="auto_remind" value="0">
                    <input type="checkbox" name="auto_remind" value="1" @checked($settings->auto_remind) class="mt-0.5 h-5 w-5 rounded border-gray-300">
                    <span>{{ __('Remind customers by SMS when an invoice is overdue, at most once a week each.') }}</span>
                </label>
                <button type="submit" class="mt-2 min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Save') }}</button>
            </form>
        @endif
    </div>
</div>
@endsection
