@extends('layouts.app')

{{-- Business tools → a person: what they owe or are owed, their statement, their opening balance (part 2) --}}
@section('title', $party->name)

@section('content')
@php
    $money = fn (int $laari) => \App\Support\Money::format(abs($laari) / 100);
    $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm';
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => $party->name])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @error('void')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" data-void-error>{{ $message }}</p>@enderror

        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-person-card>
            <div class="flex flex-wrap items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-sm text-gray-500">{{ $party->roles() ?: __('No role') }}@if($party->archived) · {{ __('Archived') }}@endif</p>
                    @if($party->phone)<p class="text-sm"><a href="tel:{{ $party->phone }}" class="inline-flex min-h-11 items-center text-primary-700" dir="ltr">{{ $party->phone }}</a></p>@endif
                    @if($party->address)<p class="text-sm text-gray-700">{{ $party->address }}</p>@endif
                    @if($party->terms_days !== null)<p class="text-xs text-gray-500">{{ __(':days days to pay', ['days' => $party->terms_days]) }}</p>@endif
                </div>
                <div class="text-end" data-person-balance="{{ $balance }}">
                    @if($balance > 0)
                        <p class="text-xs text-gray-500">{{ __('Owes you') }}</p><p class="text-2xl font-bold text-green-700">{{ $money($balance) }}</p>
                    @elseif($balance < 0)
                        <p class="text-xs text-gray-500">{{ __('You owe') }}</p><p class="text-2xl font-bold text-red-700">{{ $money($balance) }}</p>
                    @else
                        <p class="text-2xl font-bold text-gray-500">{{ __('Settled') }}</p>
                    @endif
                </div>
            </div>
            <div class="mt-3 flex flex-wrap gap-2">
                @if(\App\Support\CurrentShop::can('seller.business.people.edit'))
                    <a href="{{ route('seller.business.people.edit', $party) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Edit') }}</a>
                @endif
                @if(\App\Support\CurrentShop::can('seller.business.people.archive'))
                    <form method="POST" action="{{ route('seller.business.people.archive', $party) }}">@csrf
                        <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ $party->archived ? __('Bring back') : __('Archive') }}</button>
                    </form>
                @endif
                @if($only === null && \App\Support\CurrentShop::can('seller.business.workers.show') && \App\Business\Billing\BusinessAccess::readable(\App\Support\CurrentShop::get(), 'staff') && $party->is_worker)
                    <a href="{{ route('seller.business.workers.show', $party) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Pay and statement') }}</a>
                @endif
            </div>
            @if($party->notes)<p class="mt-3 whitespace-pre-line text-sm text-gray-700">{{ $party->notes }}</p>@endif
        </section>

        <section class="rounded-lg bg-white shadow" data-statement>
            <div class="flex flex-wrap items-end justify-between gap-2 border-b border-gray-100 px-4 py-3 sm:px-6">
                <h2 class="text-base font-semibold text-gray-900">{{ __('Statement') }}</h2>
                <form method="GET" class="flex flex-wrap items-end gap-2">
                    <div><label for="from" class="block text-xs text-gray-600">{{ __('From') }}</label><input id="from" type="date" name="from" value="{{ $from->toDateString() }}" class="min-h-11 rounded-lg border border-gray-300 px-2 text-sm"></div>
                    <div><label for="to" class="block text-xs text-gray-600">{{ __('To') }}</label><input id="to" type="date" name="to" value="{{ $to->toDateString() }}" class="min-h-11 rounded-lg border border-gray-300 px-2 text-sm"></div>
                    <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold">{{ __('Show') }}</button>
                </form>
            </div>
            @include('seller.business.people._statement_table', ['statement' => $statement, 'from' => $from])
            <div class="flex flex-wrap gap-2 px-4 py-3 sm:px-6">
                <a href="{{ route('seller.business.people.statement', ['party' => $party, 'from' => $from->toDateString(), 'to' => $to->toDateString()]) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Print') }}</a>
                <a href="https://wa.me/?text={{ urlencode(__('Statement from :shop', ['shop' => \App\Support\CurrentShop::get()->shopName()]).' '.$shareUrl) }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Send by WhatsApp') }}</a>
                <button type="button" data-copy="{{ $shareUrl }}" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Copy link') }}</button>
            </div>
            <p class="px-4 pb-3 text-xs text-gray-500 sm:px-6">{{ __('The link opens this statement without signing in, for 30 days.') }}</p>
        </section>

        {{-- Their payments: one that paid nothing (credit, or credit left after a void) is undone here --}}
        @if($payments->isNotEmpty())
        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-person-payments>
            <h2 class="text-base font-semibold text-gray-900">{{ __('Payments') }}</h2>
            <ul class="mt-2 divide-y divide-gray-100 text-sm">
                @foreach($payments as $payment)
                    @php $unused = $payment->amountLaari() - \App\Business\Support\Num::toInt((string) ($payment->getAttribute('docs_sum_amount') ?? '0'), 2); @endphp
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2 {{ $payment->voided_at ? 'opacity-50' : '' }}" data-payment="{{ $payment->id }}">
                        <span class="min-w-0">
                            <span class="block {{ $payment->voided_at ? 'line-through' : '' }}">{{ $payment->date->format('j M Y') }} · {{ $payment->direction === 'out' ? __('You paid them') : __('They paid you') }} {{ $money($payment->amountLaari()) }}</span>
                            <span class="block text-xs text-gray-500">{{ $payment->account?->label() }}@if($payment->voided_at) · {{ __('undone') }}@elseif($unused > 0) · {{ __(':amount of it is still credit', ['amount' => $money($unused)]) }}@endif</span>
                        </span>
                        @if(! $payment->voided_at && $undoPayment[$payment->direction])
                            <form method="POST" action="{{ route($payment->direction === 'out' ? 'seller.business.supplier-payments.void' : 'seller.business.customer-payments.void', $payment->id) }}">@csrf
                                <button type="submit" class="min-h-11 px-2 text-sm font-semibold text-red-700" onclick="return confirm(@js(__('Undo this payment?')))">{{ __('Undo') }}</button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
        @endif

        @if(\App\Support\CurrentShop::can('seller.business.people.account-link'))
        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-account-link>
            <h2 class="text-base font-semibold text-gray-900">{{ __('Their own iruali account') }}</h2>
            @error('account_link')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
            @if($party->user_id)
                <p class="mt-1 text-sm text-green-700">{{ __('Linked: they see what is about them (pay, shares, bills) in their iruali account and on Telegram.') }}</p>
                <form method="POST" action="{{ route('seller.business.people.account-unlink', $party) }}" class="mt-2">@csrf<button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700" onclick="return confirm(@js(__('Unlink their account? They will no longer see anything from your shop.')))">{{ __('Unlink') }}</button></form>
            @else
                <p class="mt-1 text-sm text-gray-600">{{ __('Send them a link: signed in to their own iruali account, they see their pay and shares, or the bills you send them, and can confirm them.') }}</p>
                @if(session('account_link'))<p class="mt-2 break-all rounded bg-gray-50 p-2 text-sm" dir="ltr" data-account-link-url>{{ session('account_link') }}</p>@endif
                <form method="POST" action="{{ route('seller.business.people.account-link', $party) }}" class="mt-2">@csrf<button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Make the link') }}</button></form>
            @endif
        </section>
        @endif

        {{-- Opening balances are booked against the owner's money: entered and undone by the owner or a manager --}}
        @php $canOpen = \App\Business\Http\Controllers\PeopleController::maySetOpenings(); @endphp
        @if($only === null)
        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-opening>
            <h2 class="text-base font-semibold text-gray-900">{{ __('Opening balance') }}</h2>
            <p class="mt-1 text-sm text-gray-600">{{ __('What was owed before you started Business tools.') }}</p>
            @foreach($openings as $opening)
                @php $line = $opening->lines->first(fn ($l) => $l->party_id === $party->id); $owes = $line && (float) $line->debit > 0; $amount = $line ? \App\Business\Support\Num::toInt((string) ($owes ? $line->debit : $line->credit), 2) : 0; @endphp
                <div class="mt-2 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-gray-50 px-3 py-2 text-sm" data-opening-entry="{{ $opening->id }}">
                    <span>{{ $opening->date->format('j M Y') }}: {{ $owes ? __('they owed you :amount', ['amount' => $money($amount)]) : __('you owed them :amount', ['amount' => $money($amount)]) }}@if($opening->reversed_by_id) · {{ __('undone') }}@endif</span>
                    @if(! $opening->reversed_by_id && $canOpen)
                        <form method="POST" action="{{ route('seller.business.people.opening.undo', [$party, $opening->id]) }}">@csrf
                            <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm">{{ __('Undo') }}</button>
                        </form>
                    @endif
                </div>
            @endforeach
            @if($canOpen)
            <form method="POST" action="{{ route('seller.business.people.opening', $party) }}" class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-3">
                @csrf
                <div><label for="direction" class="block text-sm font-medium text-gray-700">{{ __('Who owed whom') }}</label>
                    <select id="direction" name="direction" class="{{ $field }}">
                        <option value="they_owe">{{ __('They owed you') }}</option>
                        <option value="we_owe">{{ __('You owed them') }}</option>
                    </select></div>
                <div><label for="amount" class="block text-sm font-medium text-gray-700">{{ __('Amount (MVR)') }}</label>
                    <input id="amount" name="amount" type="number" min="0.01" step="0.01" inputmode="decimal" required value="{{ old('amount') }}" class="{{ $field }}"></div>
                <div><label for="date" class="block text-sm font-medium text-gray-700">{{ __('As of') }}</label>
                    <input id="date" name="date" type="date" required value="{{ old('date', now()->toDateString()) }}" max="{{ now()->toDateString() }}" class="{{ $field }}"></div>
                @foreach(['direction', 'amount', 'date'] as $openingField)
                    @error($openingField)<p class="text-sm text-red-600 sm:col-span-3" data-opening-error="{{ $openingField }}">{{ $message }}</p>@enderror
                @endforeach
                <div class="sm:col-span-3"><button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Save opening balance') }}</button></div>
            </form>
            @endif
        </section>
        @endif
    </div>
</div>
<script @nonce>
    document.querySelectorAll('[data-copy]').forEach(function (b) {
        b.addEventListener('click', function () {
            if (navigator.clipboard) { navigator.clipboard.writeText(b.dataset.copy).then(function () { b.textContent = @json(__('Copied')); }); }
        });
    });
</script>
@endsection
