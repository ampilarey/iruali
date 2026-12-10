@extends('layouts.app')

{{-- Seller Centre → Business tools (docs/BUSINESS_TOOLS_BUILD.md, part 1): what each feature does, whether this
     shop has it, its price, "Ask iruali to switch this on", and the shop's charges and receipts. --}}
@section('title', __('Business tools'))

@section('content')
@php $isOwner = auth()->user()?->is(\App\Support\CurrentShop::get()); /* fees, receipts and asking are the owner's */ @endphp
@php
    $stateLabel = fn (string $state) => match ($state) { 'on' => __('On'), 'read_only' => __('Read-only'), default => __('Off') };
    $stateClass = fn (string $state) => match ($state) { 'on' => 'bg-green-100 text-green-800', 'read_only' => 'bg-amber-100 text-amber-900', default => 'bg-gray-100 text-gray-700' };
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Business tools')])

    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        {{-- Set-up is the owner's (owner_only): staff are told the owner must do it first --}}
        @if($needsSetup && \App\Support\CurrentShop::can('seller.business.setup'))
            <a href="{{ route('seller.business.setup') }}" class="block rounded-lg border border-primary-300 bg-primary-50 p-4 text-sm text-primary-900 shadow-sm hover:bg-primary-100" data-business-setup-prompt>
                <span class="font-semibold">{{ __('Start here: set up Business tools') }}</span>
                <span class="mt-1 block">{{ __('Tell iruali what kind of business this is, then add your suppliers, customers and workers.') }}</span>
            </a>
        @elseif($needsSetup)
            <p class="rounded-lg border border-primary-300 bg-primary-50 p-4 text-sm text-primary-900 shadow-sm" data-business-setup-waiting>{{ __('Your shop\'s owner needs to set up Business tools first.') }}</p>
        @endif
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <p class="text-sm text-gray-700">{{ __('Run your whole business on iruali: stock, buying, selling on invoice, money and reports, workers, and more. Each tool is switched on for your shop by iruali.') }}</p>
            <a href="{{ route('seller.help.business') }}" class="mt-2 inline-flex min-h-11 items-center gap-1.5 text-sm font-semibold text-primary-700 underline" data-business-help-link><x-icon name="help" class="h-4 w-4" />{{ __('How each tool works, with examples') }}</a>
            @if($ownShop)
                <p class="mt-2 text-sm text-gray-600" data-own-shop>{{ __('Every tool is on for iruali\'s own shop, free.') }}</p>
            @endif
            @if($isOwner && $due > 0)
                <p class="mt-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900" data-business-due>{{ __('Fees not paid yet: :amount. They come off your next payout.', ['amount' => \App\Support\Money::format($due)]) }}</p>
            @endif
        </section>

        <section class="rounded-lg bg-white shadow" data-business-features>
            <h2 class="border-b border-gray-100 px-4 py-3 text-base font-semibold text-gray-900 sm:px-6">{{ __('Tools') }}</h2>
            <ul class="divide-y divide-gray-100">
                @foreach($features as $feature)
                    @php $row = $feature['row']; $state = $feature['state']; @endphp
                    <li class="px-4 py-4 sm:px-6" data-business-feature="{{ $feature['key'] }}" data-state="{{ $state }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="font-semibold text-gray-900">{{ __($feature['info']['name']) }}
                                    @if($feature['info']['addon'])<span class="ms-1 rounded-full bg-primary-50 px-2 py-0.5 text-xs font-medium text-primary-700">{{ __('Add-on') }}</span>@endif</p>
                                <p class="mt-1 text-sm text-gray-600">{{ __($feature['info']['summary']) }}</p>
                            </div>
                            <span class="shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold {{ $stateClass($state) }}">{{ $stateLabel($state) }}</span>
                        </div>
                        {{-- A price and next charge only for a tool being charged: not one off, read-only, or read-only for an unpaid fee --}}
                        @if(! $ownShop && $isOwner && $row && $state === 'on' && $row->chargeable())
                            <p class="mt-2 text-xs text-gray-600" data-feature-price>
                                {{ $row->billing === 'monthly' ? __(':amount a month', ['amount' => \App\Support\Money::format((float) $row->price)]) : __(':amount once', ['amount' => \App\Support\Money::format((float) $row->price)]) }}
                                @if($row->onTrial()) · {{ __('free until :date', ['date' => $row->trial_until->format('j M Y')]) }}@endif
                                {{-- The day BusinessBilling charges next (after a trial, or from the day it came back on), never a day already past --}}
                                @if($row->billing === 'monthly' && $row->billed_until) · {{ __('next charge :date', ['date' => max($row->nextChargeOn(), today())->format('j M Y')]) }}@endif
                            </p>
                        @endif
                        @if(! $ownShop && $row && $row->held_at)
                            <p class="mt-2 text-xs font-medium text-amber-900" data-feature-held>{{ __('Read-only until its fee is paid. Nothing has been deleted.') }}</p>
                        @elseif(! $ownShop && $row && $state === 'read_only' && $row->readableUntil())
                            <p class="mt-2 text-xs text-gray-600" data-feature-readable>{{ __('Switched off. You can still see and download everything in it until :date.', ['date' => $row->readableUntil()->format('j M Y')]) }}</p>
                        @endif
                        @if($state !== 'on' && ! ($row && $row->held_at) && $feature['key'] !== 'people' && $isOwner)
                            @if($row && $row->asked_at && $row->asked_at->gt(now()->subWeek()))
                                <p class="mt-2 text-xs text-gray-600" data-feature-asked>{{ __('You asked on :date. iruali will let you know.', ['date' => $row->asked_at->format('j M')]) }}</p>
                            @else
                                <form method="POST" action="{{ route('seller.business.ask', $feature['key']) }}" class="mt-2">
                                    @csrf
                                    <button type="submit" class="inline-flex min-h-11 items-center rounded-lg border border-primary-300 px-4 py-2 text-sm font-semibold text-primary-700 hover:bg-primary-50">{{ __('Ask iruali to switch this on') }}</button>
                                </form>
                            @endif
                        @elseif($feature['key'] === 'people' && $state === 'off')
                            <p class="mt-2 text-xs text-gray-500">{{ __('Comes with any other tool.') }}</p>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>

        @if($isOwner && $charges->isNotEmpty())
            <section class="rounded-lg bg-white shadow" data-business-charges>
                <h2 class="border-b border-gray-100 px-4 py-3 text-base font-semibold text-gray-900 sm:px-6">{{ __('Fees') }}</h2>
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50"><tr>
                        <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Tool') }}</th>
                        <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Period') }}</th>
                        <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Amount') }}</th>
                        <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Status') }}</th>
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($charges as $charge)
                            <tr data-charge="{{ $charge->id }}" data-charge-status="{{ $charge->status }}">
                                <td class="px-4 py-2">{{ __($charge->name()) }}</td>
                                <td class="px-4 py-2">{{ $charge->periodLabel() }}</td>
                                <td class="px-4 py-2 text-end">{{ \App\Support\Money::format((float) $charge->amount) }}</td>
                                <td class="px-4 py-2">
                                    @switch($charge->status)
                                        @case('paid')
                                            {{ __('Paid :date', ['date' => $charge->paid_on?->format('j M Y')]) }}
                                            · <a href="{{ route('seller.business.receipt', $charge->id) }}" class="inline-flex min-h-11 items-center text-primary-700 underline">{{ __('Receipt') }}</a>
                                            @break
                                        @case('due')
                                            {{ __('Due: from your next payout, by :date', ['date' => $charge->lastDay()->format('j M Y')]) }}
                                            @break
                                        @case('waived')
                                            {{ __('Waived') }}
                                            @break
                                        @default
                                            {{ __('Cancelled') }}
                                    @endswitch
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif
    </div>
</div>
@endsection
