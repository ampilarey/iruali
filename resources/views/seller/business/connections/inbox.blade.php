@extends('layouts.app')

{{-- Business tools → inbox (part 12): bills and payments linked businesses sent, to confirm or question --}}
@section('title', __('Inbox'))

@section('content')
@php $field = 'min-h-11 rounded-lg border border-gray-300 px-2 text-sm'; @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Inbox')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @error('inbox')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror
        @forelse($items as $item)
            @php $p = $item->payload; @endphp
            <section class="space-y-2 rounded-lg bg-white p-4 shadow sm:p-6" data-inbox="{{ $item->id }}">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <p class="font-semibold text-gray-900">{{ $item->kind === 'bill' ? __('Bill from :shop', ['shop' => $item->fromShop?->shopName()]) : __('Payment recorded by :shop', ['shop' => $item->fromShop?->shopName()]) }}</p>
                    <span class="text-xs {{ $item->status === 'waiting' ? 'text-amber-800' : ($item->status === 'confirmed' ? 'text-green-700' : 'text-red-700') }}">{{ ['waiting' => __('Waiting for you'), 'confirmed' => __('Confirmed'), 'questioned' => __('Questioned')][$item->status] ?? $item->status }}</span>
                </div>
                @if($item->kind === 'bill')
                    <p class="text-sm text-gray-600">{{ $p['number'] ?? '' }} · {{ $p['date'] ?? '' }}@if(! empty($p['due'])) · {{ __('Due :date', ['date' => $p['due']]) }}@endif · <strong>{{ \App\Support\Money::format((float) ($p['total'] ?? 0)) }}</strong></p>
                @else
                    <p class="text-sm text-gray-600">{{ ($p['direction'] ?? '') === 'in' ? __('They say they received from you') : __('They say they paid you') }}: <strong>{{ \App\Support\Money::format((float) ($p['amount'] ?? 0)) }}</strong> · {{ $p['date'] ?? '' }}</p>
                @endif
                @if($item->note)<p class="text-sm text-red-700">{{ $item->note }}</p>@endif
                @if($item->status !== 'confirmed')
                    <form method="POST" action="{{ route('seller.business.inbox.confirm', $item) }}" class="space-y-2">@csrf
                        @if($item->kind === 'bill')
                            @foreach((array) ($p['lines'] ?? []) as $i => $line)
                                <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-2 text-sm">
                                    <span>{{ $line['description'] }} · {{ (float) $line['quantity'] }} {{ $line['unit'] }} × {{ \App\Support\Money::format((float) $line['unit_price']) }}</span>
                                    <select name="items[{{ $i }}]" aria-label="{{ __('Your item for :line', ['line' => $line['description']]) }}" class="{{ $field }}"><option value="">{{ __('No item (words only)') }}</option>@foreach($myItems as $mine)<option value="{{ $mine->id }}">{{ $mine->name }}</option>@endforeach</select>
                                </div>
                            @endforeach
                            @if($canBuy)<button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white">{{ __('Confirm: add it as my purchase') }}</button>@else<p class="text-sm text-gray-600">{{ __('Buying is not on for your shop: it cannot be added as a purchase yet.') }}</p>@endif
                        @else
                            <select name="account_id" aria-label="{{ __('Account') }}" class="{{ $field }}">@foreach($accounts as $account)<option value="{{ $account->id }}">{{ $account->label() }}</option>@endforeach</select>
                            <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white">{{ __('Confirm') }}</button>
                        @endif
                    </form>
                    <form method="POST" action="{{ route('seller.business.inbox.question', $item) }}" class="flex flex-wrap gap-2">@csrf
                        <input name="note" required maxlength="500" aria-label="{{ __('What is wrong') }}" placeholder="{{ __('What is wrong?') }}" class="{{ $field }} min-w-0 flex-1">
                        <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Question it') }}</button>
                    </form>
                @endif
            </section>
        @empty
            <p class="rounded-lg bg-white p-4 text-sm text-gray-600 shadow">{{ __('Nothing here. Bills and payments from linked businesses arrive here.') }}</p>
        @endforelse
        {{ $items->links() }}
    </div>
</div>
@endsection
