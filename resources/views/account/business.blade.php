@extends('layouts.app')

{{-- My Account → Business with shops: what shops' Business tools say about this account (pay, shares, bills) --}}
@section('title', __('Business with shops'))

@section('content')
@php $money = fn (int $laari) => \App\Support\Money::format($laari / 100); @endphp
<div class="mx-auto max-w-3xl space-y-4 px-4 py-6 sm:px-6 lg:px-8" data-account-business>
    <h1 class="text-xl font-bold text-gray-900">{{ __('Business with shops') }}</h1>
    @forelse($rows as $row)
        <section class="space-y-2 rounded-lg bg-white p-4 shadow sm:p-6" data-business-shop="{{ $row['shop']->id }}">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <h2 class="text-base font-semibold text-gray-900">{{ $row['shop']->shopName() }}</h2>
                <a href="{{ $row['statement'] }}" class="text-sm font-semibold text-primary-700 underline">{{ __('Statement') }}</a>
            </div>
            @if($row['party']->is_worker)
                <p class="text-sm" data-my-pay>{{ __('Wages owed to you: :wages · shares owed to you: :shares', ['wages' => $money($row['wages']), 'shares' => $money($row['shares'])]) }}</p>
            @endif
            @if($row['balance'] > 0 && ! $row['party']->is_worker)<p class="text-sm font-semibold text-gray-900">{{ __('You owe :amount', ['amount' => $money($row['balance'])]) }}</p>@endif
            @if($row['docs']->isNotEmpty())
                <ul class="divide-y divide-gray-100 text-sm">
                    @foreach($row['docs'] as $doc)
                        <li class="space-y-1 py-2" data-my-bill="{{ $doc->id }}">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span>{{ $doc->number }} · {{ $doc->date->format('j M Y') }} · {{ \App\Support\Money::format((float) $doc->total) }}@if($doc->openLaari() > 0) · <span class="text-amber-800">{{ __(':amount to pay', ['amount' => $money($doc->openLaari())]) }}</span>@endif</span>
                                <span class="text-xs {{ $doc->customer_status === 'confirmed' ? 'text-green-700' : ($doc->customer_status === 'questioned' ? 'text-red-700' : 'text-gray-500') }}">{{ ['confirmed' => __('Confirmed'), 'questioned' => __('Questioned')][$doc->customer_status] ?? __('Not answered') }}</span>
                            </div>
                            @if($doc->customer_status === null)
                                <div class="flex flex-wrap gap-2">
                                    <form method="POST" action="{{ route('account.business.answer', [$row['shop']->id, $doc->id]) }}">@csrf<input type="hidden" name="status" value="confirmed"><button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-3 text-sm font-semibold text-white">{{ __('It is right') }}</button></form>
                                    <form method="POST" action="{{ route('account.business.answer', [$row['shop']->id, $doc->id]) }}" class="flex flex-wrap gap-2">@csrf<input type="hidden" name="status" value="questioned">
                                        <input name="note" required maxlength="500" aria-label="{{ __('What is wrong') }}" placeholder="{{ __('What is wrong?') }}" class="min-h-11 min-w-0 flex-1 rounded-lg border border-gray-300 px-2 text-sm">
                                        <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Question it') }}</button></form>
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    @empty
        <p class="rounded-lg bg-white p-4 text-sm text-gray-600 shadow">{{ __('No shop has linked you in its records yet. A shop you work for or buy from can send you a link.') }}</p>
    @endforelse
</div>
@endsection
