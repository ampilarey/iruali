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
                [__('Cash and bank'), $cash, $links['cash'], 'cash'],
                [__('Who owes me'), $owedToMe, $links['owed'], 'owed'],
                [__('What I owe'), $iOwe, $links['position'], 'owe'],
                [__('Stock value'), $stock, $links['stock'], 'stock'],
                [__('Profit this month'), $profit, $links['profit'], 'profit'],
            ] as [$label, $value, $url, $key])
                @php $parts = $key === 'owe' ? $owing : []; @endphp
                <div class="rounded-lg bg-white p-4 shadow {{ $parts !== [] ? 'col-span-2 sm:col-span-1' : '' }}" data-tile="{{ $key }}" data-value="{{ $value }}">
                    <dt class="text-xs text-gray-500">{{ $label }}</dt>
                    <dd class="mt-1 text-lg font-bold {{ $value < 0 ? 'text-red-700' : 'text-gray-900' }}">@if($url)<a href="{{ $url }}">{{ $money($value) }}</a>@else{{ $money($value) }}@endif</dd>
                    @if($parts !== [])
                        {{-- What it is made of, as "What I own and owe" shows it --}}
                        <dd class="mt-2 space-y-1 text-xs text-gray-600" data-owing>
                            @foreach($parts as $row)
                                <span class="flex justify-between gap-2"><span class="min-w-0 break-words">{{ $row['name'] }}</span><span class="shrink-0">{{ $money($row['amount']) }}</span></span>
                            @endforeach
                            @if($links['owe'])<a href="{{ $links['owe'] }}" class="inline-flex min-h-11 items-center font-semibold text-primary-700 underline">{{ __('Suppliers I owe') }}</a>@endif
                        </dd>
                    @endif
                </div>
            @endforeach
        </dl>
        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-attention>
            <h2 class="text-base font-semibold text-gray-900">{{ __('Needs attention') }}</h2>
            <ul class="mt-2 space-y-1 text-sm">
                @if($overdue > 0)<li class="text-red-700">@if($links['owed'])<a class="underline" href="{{ $links['owed'] }}">@endif{{ trans_choice(':count invoice is overdue|:count invoices are overdue', $overdue, ['count' => $overdue]) }}@if($links['owed'])</a>@endif</li>@endif
                @if($billsOverdue > 0)<li class="text-red-700">@if($links['owe'])<a class="underline" href="{{ $links['owe'] }}">@endif{{ trans_choice(':count bill is overdue|:count bills are overdue', $billsOverdue, ['count' => $billsOverdue]) }}@if($links['owe'])</a>@endif</li>@endif
                @if($billsDue > 0)<li class="text-amber-800">@if($links['owe'])<a class="underline" href="{{ $links['owe'] }}">@endif{{ trans_choice(':count bill is due within a week|:count bills are due within a week', $billsDue, ['count' => $billsDue]) }}@if($links['owe'])</a>@endif</li>@endif
                @if($low > 0)<li class="text-amber-800">@if($links['low'])<a class="underline" href="{{ $links['low'] }}">@endif{{ trans_choice(':count item is low on stock|:count items are low on stock', $low, ['count' => $low]) }}@if($links['low'])</a>@endif</li>@endif
                @if($overdue + $billsOverdue + $billsDue + $low === 0)<li class="text-gray-600">{{ __('Nothing needs you right now.') }}</li>@endif
            </ul>
        </section>
    </div>
</div>
@endsection
