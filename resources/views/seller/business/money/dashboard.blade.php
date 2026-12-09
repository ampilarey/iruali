@extends('layouts.app')

{{-- Business tools → dashboard (part 6): the shop's money at a glance, and what needs attention --}}
@section('title', __('Business dashboard'))

@section('content')
@php $money = fn (int $laari) => \App\Support\Money::format($laari / 100); @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Business dashboard')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @include('seller.business.money._links')
        <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3" data-dashboard>
            @foreach([
                [__('Cash and bank'), $cash, route('seller.business.money.accounts'), 'cash'],
                [__('Who owes me'), $owedToMe, \App\Business\Billing\BusinessAccess::readable($shop, 'selling') ? route('seller.business.owed') : null, 'owed'],
                [__('What I owe'), $iOwe, \App\Business\Billing\BusinessAccess::readable($shop, 'buying') ? route('seller.business.owe') : null, 'owe'],
                [__('Stock value'), $stock, \App\Business\Billing\BusinessAccess::readable($shop, 'stock') ? route('seller.business.items.index') : null, 'stock'],
                [__('Profit this month'), $profit, route('seller.business.reports.show', 'profit'), 'profit'],
            ] as [$label, $value, $url, $key])
                <div class="rounded-lg bg-white p-4 shadow" data-tile="{{ $key }}" data-value="{{ $value }}">
                    <dt class="text-xs text-gray-500">{{ $label }}</dt>
                    <dd class="mt-1 text-lg font-bold {{ $value < 0 ? 'text-red-700' : 'text-gray-900' }}">@if($url)<a href="{{ $url }}">{{ $money($value) }}</a>@else{{ $money($value) }}@endif</dd>
                </div>
            @endforeach
        </dl>
        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-attention>
            <h2 class="text-base font-semibold text-gray-900">{{ __('Needs attention') }}</h2>
            <ul class="mt-2 space-y-1 text-sm">
                @if($overdue > 0)<li><a class="text-red-700 underline" href="{{ route('seller.business.owed') }}">{{ trans_choice(':count invoice is overdue|:count invoices are overdue', $overdue, ['count' => $overdue]) }}</a></li>@endif
                @if($billsOverdue > 0)<li><a class="text-red-700 underline" href="{{ route('seller.business.owe') }}">{{ trans_choice(':count bill is overdue|:count bills are overdue', $billsOverdue, ['count' => $billsOverdue]) }}</a></li>@endif
                @if($billsDue > 0)<li><a class="text-amber-800 underline" href="{{ route('seller.business.owe') }}">{{ trans_choice(':count bill is due within a week|:count bills are due within a week', $billsDue, ['count' => $billsDue]) }}</a></li>@endif
                @if($low > 0)<li><a class="text-amber-800 underline" href="{{ route('seller.business.items.index', ['low' => 1]) }}">{{ trans_choice(':count item is low on stock|:count items are low on stock', $low, ['count' => $low]) }}</a></li>@endif
                @if($overdue + $billsOverdue + $billsDue + $low === 0)<li class="text-gray-600">{{ __('Nothing needs you right now.') }}</li>@endif
            </ul>
        </section>
    </div>
</div>
@endsection
