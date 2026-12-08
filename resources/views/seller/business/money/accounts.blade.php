@extends('layouts.app')

{{-- Business tools → cash and bank (part 6): balances, history, moving money, the owner's money in and out --}}
@section('title', __('Cash and bank'))

@section('content')
@php
    $money = fn (int $laari) => \App\Support\Money::format($laari / 100);
    $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm';
    $isOwner = auth()->user()?->is(\App\Support\CurrentShop::get()); /* the owner's own money in and out is the owner's to record and undo */
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Cash and bank')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @include('seller.business.money._links')
        @error('transfer')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3">
            @foreach($accounts as $row)
                <a href="{{ route('seller.business.money.accounts', ['account' => $row['account']->id]) }}" class="rounded-lg p-4 shadow {{ $chosen?->is($row['account']) ? 'bg-primary-50 ring-2 ring-primary-600' : 'bg-white' }}" data-account="{{ $row['account']->id }}" data-balance="{{ $row['balance'] }}">
                    <span class="block text-xs text-gray-500">{{ $row['account']->label() }}</span>
                    <span class="block text-lg font-bold {{ $row['balance'] < 0 ? 'text-red-700' : 'text-gray-900' }}">{{ $money($row['balance']) }}</span>
                </a>
            @endforeach
        </div>

        <form method="POST" action="{{ route('seller.business.money.transfers.store') }}" class="grid grid-cols-1 gap-3 rounded-lg bg-white p-4 shadow sm:grid-cols-2 sm:p-6" data-transfer-form>
            @csrf
            <h2 class="text-base font-semibold text-gray-900 sm:col-span-2">{{ __('Move money') }}</h2>
            <div class="sm:col-span-2"><label for="kind" class="block text-sm font-medium text-gray-700">{{ __('What') }}</label>
                <select id="kind" name="kind" class="{{ $field }}">
                    <option value="transfer">{{ __('From one account to another (e.g. cash into the bank)') }}</option>
                    @if($isOwner)
                        <option value="owner_in">{{ __('The owner put own money in') }}</option>
                        <option value="owner_out">{{ __('The owner took money out for themselves') }}</option>
                    @endif
                </select></div>
            <div><label for="from_account_id" class="block text-sm font-medium text-gray-700">{{ __('From (not for money put in)') }}</label>
                <select id="from_account_id" name="from_account_id" class="{{ $field }}">@foreach($accounts as $row)<option value="{{ $row['account']->id }}">{{ $row['account']->label() }}</option>@endforeach</select></div>
            <div><label for="to_account_id" class="block text-sm font-medium text-gray-700">{{ __('Into (not for money taken out)') }}</label>
                <select id="to_account_id" name="to_account_id" class="{{ $field }}">@foreach($accounts as $row)<option value="{{ $row['account']->id }}" @selected($loop->index === 1)>{{ $row['account']->label() }}</option>@endforeach</select></div>
            <div><label for="t-amount" class="block text-sm font-medium text-gray-700">{{ __('Amount (MVR)') }}</label><input id="t-amount" name="amount" type="number" min="0.01" step="0.01" inputmode="decimal" required class="{{ $field }}"></div>
            <div><label for="t-date" class="block text-sm font-medium text-gray-700">{{ __('Date') }}</label><input id="t-date" name="date" type="date" required value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="{{ $field }}"></div>
            <div class="sm:col-span-2"><label for="t-note" class="block text-sm font-medium text-gray-700">{{ __('Note (optional)') }}</label><input id="t-note" name="note" maxlength="300" class="{{ $field }}"></div>
            <div class="sm:col-span-2"><button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Save') }}</button></div>
        </form>

        @if($transfers->isNotEmpty())
            <section class="rounded-lg bg-white p-4 shadow sm:p-6">
                <h2 class="text-base font-semibold text-gray-900">{{ __('Money moved lately') }}</h2>
                <ul class="mt-2 divide-y divide-gray-100 text-sm">
                    @foreach($transfers as $transfer)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2 {{ $transfer->voided_at ? 'text-gray-400 line-through' : '' }}" data-transfer="{{ $transfer->id }}">
                            <span>{{ $transfer->date->format('j M') }} · {{ match ($transfer->kind) { 'owner_in' => __('Owner put in → :to', ['to' => $transfer->to?->name]), 'owner_out' => __('Owner took out of :from', ['from' => $transfer->from?->name]), default => $transfer->from?->name.' → '.$transfer->to?->name } }} · {{ \App\Support\Money::format((float) $transfer->amount) }}</span>
                            @if(! $transfer->voided_at && ($isOwner || ! in_array($transfer->kind, \App\Business\Models\Transfer::OWNERS, true)))
                                <form method="POST" action="{{ route('seller.business.money.transfers.void', $transfer) }}">@csrf<button type="submit" class="min-h-11 px-2 font-semibold text-red-700">{{ __('Undo') }}</button></form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        @if($chosen && $history)
            <section class="rounded-lg bg-white shadow" data-history>
                <h2 class="border-b border-gray-100 px-4 py-3 text-base font-semibold text-gray-900 sm:px-6">{{ __('History of :account', ['account' => $chosen->label()]) }}</h2>
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50"><tr>
                        <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Date') }}</th>
                        <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('What') }}</th>
                        <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('In') }}</th>
                        <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Out') }}</th>
                    </tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($history as $line)
                            <tr>
                                <td class="px-4 py-2">{{ $line->entry?->date->format('j M Y') }}</td>
                                <td class="px-4 py-2">{{ $line->memo ?: $line->entry?->description }}</td>
                                <td class="px-4 py-2 text-end text-green-700">{{ (float) $line->debit > 0 ? \App\Support\Money::format((float) $line->debit) : '' }}</td>
                                <td class="px-4 py-2 text-end text-red-700">{{ (float) $line->credit > 0 ? \App\Support\Money::format((float) $line->credit) : '' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-4 py-3 text-gray-500">{{ __('No money has moved here yet.') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
            {{ $history->links() }}
        @endif
    </div>
</div>
@endsection
