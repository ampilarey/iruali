@extends('layouts.app')

{{-- Business tools → inbox (part 12): bills and payments linked businesses sent, to confirm or question --}}
@section('title', __('Inbox'))

@section('content')
@php
    $field = 'min-h-11 rounded-lg border border-gray-300 px-2 text-sm';
    $canWrite = \App\Support\CurrentShop::can('seller.business.inbox.confirm');
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Inbox')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @error('inbox')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror
        @forelse($items as $item)
            @php
                $p = $item->payload;
                $shop = $item->fromShop?->shopName();
                $statusText = ['waiting' => __('Waiting for you'), 'confirmed' => __('Confirmed'), 'questioned' => __('Questioned'), 'withdrawn' => __('Cancelled by :shop', ['shop' => $shop])][$item->status] ?? $item->status;
            @endphp
            <section class="space-y-2 rounded-lg bg-white p-4 shadow sm:p-6" data-inbox="{{ $item->id }}" data-status="{{ $item->status }}">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <p class="font-semibold text-gray-900">{{ $item->kind === 'bill' ? __('Bill from :shop', ['shop' => $shop]) : __('Payment recorded by :shop', ['shop' => $shop]) }}</p>
                    <span class="text-xs {{ $item->status === 'waiting' ? 'text-amber-800' : ($item->status === 'confirmed' ? 'text-green-700' : ($item->status === 'withdrawn' ? 'text-gray-500' : 'text-red-700')) }}">{{ $statusText }}</span>
                </div>
                @if($item->kind === 'bill')
                    <p class="text-sm text-gray-600">{{ $p['number'] ?? '' }} · {{ $p['date'] ?? '' }}@if(! empty($p['due'])) · {{ __('Due :date', ['date' => $p['due']]) }}@endif · <strong>{{ \App\Support\Money::format((float) ($p['total'] ?? 0)) }}</strong>@if((float) ($p['gst'] ?? 0) > 0) <span class="text-xs">({{ __('GST :amount', ['amount' => \App\Support\Money::format((float) $p['gst'])]) }})</span>@endif</p>
                @else
                    <p class="text-sm text-gray-600">{{ ($p['direction'] ?? '') === 'in' ? __('They say they received from you') : __('They say they paid you') }}: <strong>{{ \App\Support\Money::format((float) ($p['amount'] ?? 0)) }}</strong> · {{ $p['date'] ?? '' }}</p>
                @endif
                @if($item->note)<p class="text-sm text-red-700">{{ $item->note }}</p>@endif
                @if($item->status === 'confirmed' && $item->withdrawn_at && ($stands[$item->id] ?? false))
                    <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900" data-withdrawn-after>
                        {{ $item->kind === 'bill'
                            ? __(':shop cancelled this after you confirmed it. Void your purchase :number too.', ['shop' => $shop, 'number' => $results[$item->result_id] ?? ''])
                            : __(':shop cancelled this after you confirmed it. Undo your payment too.', ['shop' => $shop]) }}
                    </p>
                @endif
                @if($item->isOpen() && $canWrite)
                    <form method="POST" action="{{ route('seller.business.inbox.confirm', $item) }}" class="space-y-2">@csrf
                        @if($item->kind === 'bill')
                            @foreach((array) ($p['lines'] ?? []) as $i => $line)
                                @php $picked = $remembered[$item->from_shop_id.'|'.($line['ref'] ?? '')] ?? null; @endphp
                                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-2 text-sm">
                                    <span class="min-w-0">{{ $line['description'] }} · {{ (float) $line['quantity'] }} {{ $line['unit'] }} × {{ \App\Support\Money::format((float) $line['unit_price']) }}</span>
                                    <select name="items[{{ $i }}]" aria-label="{{ __('Your item for :line', ['line' => $line['description']]) }}" class="{{ $field }} max-w-full"><option value="">{{ __('No item (words only)') }}</option>@foreach($myItems as $mine)<option value="{{ $mine->id }}" @selected($picked === $mine->id)>{{ $mine->name }}</option>@endforeach</select>
                                </div>
                            @endforeach
                            @if($canBuy)<button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white">{{ __('Confirm: add it as my purchase') }}</button>@else<p class="text-sm text-gray-600">{{ __('Buying is not on for your shop: it cannot be added as a purchase yet.') }}</p>@endif
                        @else
                            @php $match = $same[$item->id] ?? null; $canPay = ($p['direction'] ?? '') === 'out' ? $canSell : $canBuy; @endphp
                            @if($match)
                                <p class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-900" data-same-payment>{{ __('You already have a payment of :amount on :date. If it is that one, do not record it again.', ['amount' => \App\Support\Money::format($match->amountLaari() / 100), 'date' => $match->date->translatedFormat('j M Y')]) }}</p>
                            @endif
                            @if($canPay)
                                <div class="flex flex-wrap items-center gap-2">
                                    <select name="account_id" aria-label="{{ __('Account') }}" class="{{ $field }}">@foreach($accounts as $account)<option value="{{ $account->id }}">{{ $account->label() }}</option>@endforeach</select>
                                    @if($match)<label class="inline-flex min-h-11 items-center gap-2 text-sm text-gray-700"><input type="checkbox" name="again" value="1" class="h-5 w-5 rounded border-gray-300">{{ __('Record it again') }}</label>@endif
                                    <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white">{{ __('Confirm') }}</button>
                                </div>
                            @else
                                <p class="text-sm text-gray-600">{{ ($p['direction'] ?? '') === 'out' ? __('Selling on invoice is not on for your shop: this payment cannot be added yet.') : __('Buying is not on for your shop: this payment cannot be added yet.') }}</p>
                            @endif
                        @endif
                    </form>
                    @if($item->kind === 'payment' && ($same[$item->id] ?? null))
                        <form method="POST" action="{{ route('seller.business.inbox.confirm', $item) }}">@csrf
                            <input type="hidden" name="existing_id" value="{{ $same[$item->id]->id }}">
                            <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('It is already in my books') }}</button>
                        </form>
                    @endif
                    @if($item->status === 'waiting')
                        <form method="POST" action="{{ route('seller.business.inbox.question', $item) }}" class="flex flex-wrap gap-2">@csrf
                            <input name="note" required maxlength="500" aria-label="{{ __('What is wrong') }}" placeholder="{{ __('What is wrong?') }}" class="{{ $field }} min-w-0 flex-1">
                            <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Question it') }}</button>
                        </form>
                    @endif
                @endif
            </section>
        @empty
            <p class="rounded-lg bg-white p-4 text-sm text-gray-600 shadow">{{ __('Nothing here. Bills and payments from linked businesses arrive here.') }}</p>
        @endforelse
        {{ $items->links() }}
    </div>
</div>
@endsection
