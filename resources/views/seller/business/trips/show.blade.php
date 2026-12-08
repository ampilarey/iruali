@extends('layouts.app')

{{-- Business tools → a trip (harvest, job): who went, expenses, what came back, the settlement (part 8) --}}
@php
    $money = fn (int $laari) => \App\Support\Money::format($laari / 100);
    $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm';
    $open = $trip->isOpen();
    $output = __($settings->word('output'));
@endphp
@section('title', $trip->name)

@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __($settings->word('trip')).' · '.$trip->name])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @if($errors->any())<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</p>@endif

        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-trip-card>
            <p class="font-semibold text-gray-900">{{ $trip->asset?->name }} · {{ $trip->started_on->format('j M Y') }}</p>
            <p class="text-sm text-gray-600">{{ $trip->loss_rule === 'carry' ? __('A loss is carried into the next one.') : __('The owner carries a loss.') }}@if($trip->owner_cut_pct) · {{ __('Owner\'s cut :pct% before shares', ['pct' => (float) $trip->owner_cut_pct]) }}@endif</p>
            @unless($open)<p class="mt-1 text-sm font-semibold text-green-700" data-settled>{{ __('Settled :date. It cannot be changed.', ['date' => $trip->settled_at?->format('j M Y')]) }}</p>@endunless
        </section>

        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-members>
            <h2 class="text-base font-semibold text-gray-900">{{ __($settings->word('members')) }}</h2>
            <ul class="mt-2 divide-y divide-gray-100 text-sm">
                @foreach($trip->members as $member)
                    <li class="flex flex-wrap items-center justify-between gap-2 py-2" data-member="{{ $member->id }}">
                        <span>{{ $member->party?->name ?? $trip->asset?->name }} <span class="text-xs text-gray-500">{{ $member->party ? __(ucfirst($member->role)) : __($settings->word('asset')) }} · {{ trans_choice(':count unit|:count units', (float) $member->units, ['count' => (float) $member->units]) }}</span></span>
                        <span class="flex items-center gap-2">
                            <span class="font-semibold" data-share="{{ $figures['shares'][$member->id] ?? 0 }}">{{ $money($figures['shares'][$member->id] ?? 0) }}</span>
                            @if($open)
                                <form method="POST" action="{{ route('seller.business.trips.members', $trip) }}" class="flex items-center gap-1">@csrf
                                    @if($member->party_id)<input type="hidden" name="party_id" value="{{ $member->party_id }}"><input type="hidden" name="role" value="{{ $member->role }}">@endif
                                    <label class="sr-only" for="u{{ $member->id }}">{{ __('Units') }}</label>
                                    <input id="u{{ $member->id }}" name="{{ $member->party_id ? 'units' : 'asset_units' }}" type="number" min="0" step="0.5" value="{{ (float) $member->units }}" class="min-h-11 w-20 rounded-lg border border-gray-300 px-2 text-sm">
                                    <button type="submit" class="min-h-11 px-2 text-sm font-semibold text-primary-700">{{ __('Set') }}</button>
                                </form>
                                @if($member->party_id)
                                    <form method="POST" action="{{ route('seller.business.trips.members', $trip) }}">@csrf<input type="hidden" name="remove" value="{{ $member->id }}"><button type="submit" class="min-h-11 px-2 text-sm font-semibold text-red-700">{{ __('Remove') }}</button></form>
                                @endif
                            @endif
                        </span>
                    </li>
                @endforeach
            </ul>
            @if($open && $workers->isNotEmpty())
                <form method="POST" action="{{ route('seller.business.trips.members', $trip) }}" class="mt-2 flex flex-wrap items-end gap-2">@csrf
                    <div><label for="add-party" class="block text-xs text-gray-600">{{ __('Add') }}</label><select id="add-party" name="party_id" class="min-h-11 rounded-lg border border-gray-300 px-2 text-sm">@foreach($workers as $worker)<option value="{{ $worker->id }}">{{ $worker->name }}</option>@endforeach</select></div>
                    <div><label for="add-role" class="block text-xs text-gray-600">{{ __('Role') }}</label><select id="add-role" name="role" class="min-h-11 rounded-lg border border-gray-300 px-2 text-sm"><option value="crew">{{ __('Crew / worker') }}</option><option value="captain">{{ __('Captain / lead') }}</option></select></div>
                    <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Add') }}</button>
                </form>
            @endif
        </section>

        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-outputs>
            <h2 class="text-base font-semibold text-gray-900">{{ __('What came back (:output)', ['output' => mb_strtolower($output)]) }}</h2>
            <ul class="mt-2 divide-y divide-gray-100 text-sm">
                @forelse($trip->outputs as $out)
                    <li class="flex justify-between gap-2 py-2"><span>{{ $out->description }} · {{ \App\Business\Support\Num::plain(\App\Business\Support\Num::toInt((string) $out->quantity, 3), 3) }} × {{ \App\Support\Money::format((float) $out->price) }} <span class="text-xs text-gray-500">{{ $out->destination === 'sold' ? __('sold to :name', ['name' => $out->party?->name]) : __('into stock') }}</span></span><span class="font-semibold">{{ \App\Support\Money::format((float) $out->total) }}</span></li>
                @empty
                    <li class="py-2 text-gray-500">{{ __('Nothing yet.') }}</li>
                @endforelse
            </ul>
            @if($open)
                <form method="POST" action="{{ route('seller.business.trips.outputs', $trip) }}" class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4" data-output-form>@csrf
                    <div class="col-span-2"><label for="o-dest" class="block text-xs text-gray-600">{{ __('Where it went') }}</label><select id="o-dest" name="destination" class="{{ $field }}"><option value="stock">{{ __('Into my stock') }}</option><option value="sold">{{ __('Sold to someone') }}</option></select></div>
                    <div class="col-span-2"><label for="o-item" class="block text-xs text-gray-600">{{ __('Item') }}</label><select id="o-item" name="item_id" class="{{ $field }}"><option value="">—</option>@foreach($items as $item)<option value="{{ $item->id }}">{{ $item->name }} ({{ $item->unit }})</option>@endforeach</select></div>
                    <div class="col-span-2"><label for="o-buyer" class="block text-xs text-gray-600">{{ __('Bought by (if sold)') }}</label><select id="o-buyer" name="party_id" class="{{ $field }}"><option value="">—</option>@foreach($buyers as $buyer)<option value="{{ $buyer->id }}">{{ $buyer->name }}</option>@endforeach</select></div>
                    <div class="col-span-2"><label for="o-desc" class="block text-xs text-gray-600">{{ __('Description (optional)') }}</label><input id="o-desc" name="description" maxlength="200" class="{{ $field }}"></div>
                    <div><label for="o-qty" class="block text-xs text-gray-600">{{ __('Quantity') }}</label><input id="o-qty" name="quantity" type="number" min="0.001" step="0.001" inputmode="decimal" required class="{{ $field }}"></div>
                    <div><label for="o-price" class="block text-xs text-gray-600">{{ __('Price this time (MVR)') }}</label><input id="o-price" name="price" type="number" min="0" step="0.01" inputmode="decimal" required class="{{ $field }}"></div>
                    <div class="col-span-2 flex items-end"><button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Add') }}</button></div>
                </form>
            @endif
        </section>

        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-trip-expenses>
            <h2 class="text-base font-semibold text-gray-900">{{ __('Expenses') }}</h2>
            <ul class="mt-2 divide-y divide-gray-100 text-sm">
                @forelse($trip->expenseRows as $expense)
                    <li class="flex justify-between gap-2 py-2"><span>{{ $expense->account?->label() }}@if($expense->note) · {{ $expense->note }}@endif</span><span class="font-semibold">{{ \App\Support\Money::format((float) $expense->amount) }}</span></li>
                @empty
                    <li class="py-2 text-gray-500">{{ __('Nothing yet.') }}</li>
                @endforelse
            </ul>
            @if($open)
                <form method="POST" action="{{ route('seller.business.trips.expenses', $trip) }}" class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4" data-trip-expense-form>@csrf
                    <div class="col-span-2"><label for="e-cat" class="block text-xs text-gray-600">{{ __('Spent on') }}</label><select id="e-cat" name="account_id" class="{{ $field }}">@foreach($categories as $category)<option value="{{ $category->id }}">{{ $category->label() }}</option>@endforeach</select></div>
                    <div><label for="e-amount" class="block text-xs text-gray-600">{{ __('Amount (MVR)') }}</label><input id="e-amount" name="amount" type="number" min="0.01" step="0.01" inputmode="decimal" required class="{{ $field }}"></div>
                    <div><label for="e-from" class="block text-xs text-gray-600">{{ __('Paid from') }}</label><select id="e-from" name="paid_from_id" class="{{ $field }}">@foreach($accounts as $account)<option value="{{ $account->id }}">{{ $account->label() }}</option>@endforeach</select></div>
                    <input type="hidden" name="date" value="{{ now()->toDateString() }}">
                    <div class="col-span-2"><label for="e-note" class="block text-xs text-gray-600">{{ __('Note (optional)') }}</label><input id="e-note" name="note" maxlength="300" class="{{ $field }}"></div>
                    <div class="col-span-2 flex items-end"><button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Add') }}</button></div>
                </form>
            @endif
        </section>

        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-settlement>
            <h2 class="text-base font-semibold text-gray-900">{{ $open ? __('If you settle now') : __('Settlement') }}</h2>
            <dl class="mt-2 space-y-1 text-sm">
                <div class="flex justify-between"><dt>{{ __('Income') }}</dt><dd>{{ $money($figures['income']) }}</dd></div>
                <div class="flex justify-between"><dt>{{ __('Expenses') }}</dt><dd>−{{ $money($figures['expenses']) }}</dd></div>
                @if($figures['carried_in'] > 0)<div class="flex justify-between"><dt>{{ __('Loss carried in') }}</dt><dd>−{{ $money($figures['carried_in']) }}</dd></div>@endif
                <div class="flex justify-between font-semibold"><dt>{{ __('Profit') }}</dt><dd class="{{ $figures['profit'] < 0 ? 'text-red-700' : '' }}" data-profit="{{ $figures['profit'] }}">{{ $money($figures['profit']) }}</dd></div>
                @if($figures['owner_cut'] > 0)<div class="flex justify-between"><dt>{{ __('Owner\'s cut') }}</dt><dd>−{{ $money($figures['owner_cut']) }}</dd></div>@endif
                @if($figures['profit'] > 0)<div class="flex justify-between"><dt>{{ __('Shared by units') }}</dt><dd>{{ $money($figures['to_share']) }}</dd></div>@endif
                @if($figures['profit'] < 0)<p class="text-gray-600">{{ $trip->loss_rule === 'carry' ? __('No shares. The loss goes into the next one as an expense.') : __('No shares. The owner carries the loss.') }}</p>@endif
            </dl>
            <div class="mt-3 flex flex-wrap gap-2">
                @if($open && auth()->user()?->is(\App\Support\CurrentShop::get()))
                    <form method="POST" action="{{ route('seller.business.trips.settle', $trip) }}">@csrf
                        <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700" onclick="return confirm(@js(__('Settle with these figures? It cannot be changed afterwards.')))">{{ __('Settle') }}</button>
                    </form>
                @endif
                <a href="{{ route('seller.business.trips.sheet', $trip) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Settlement sheet') }}</a>
                <button type="button" data-copy="{{ $shareUrl }}" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Copy the link for the crew') }}</button>
            </div>
        </section>

        @if(! $open && collect($owed)->filter()->isNotEmpty())
            <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-pay-shares>
                <h2 class="text-base font-semibold text-gray-900">{{ __('Pay shares') }}</h2>
                @foreach($trip->members->filter(fn ($m) => $m->party && ($owed[$m->party_id] ?? 0) > 0) as $member)
                    <form method="POST" action="{{ route('seller.business.trips.pay', $trip) }}" class="mt-2 flex flex-wrap items-end gap-2 border-t border-gray-100 pt-2">@csrf
                        <input type="hidden" name="party_id" value="{{ $member->party_id }}"><input type="hidden" name="date" value="{{ now()->toDateString() }}">
                        <span class="w-full text-sm">{{ $member->party?->name }}: {{ __(':amount owed in shares', ['amount' => $money($owed[$member->party_id])]) }}</span>
                        <label class="sr-only" for="p{{ $member->id }}">{{ __('Amount (MVR)') }}</label>
                        <input id="p{{ $member->id }}" name="amount" type="number" min="0.01" step="0.01" value="{{ \App\Business\Support\Num::toDecimal($owed[$member->party_id], 2) }}" class="min-h-11 w-32 rounded-lg border border-gray-300 px-2 text-sm">
                        <select name="account_id" aria-label="{{ __('Paid from') }}" class="min-h-11 rounded-lg border border-gray-300 px-2 text-sm">@foreach($accounts as $account)<option value="{{ $account->id }}">{{ $account->label() }}</option>@endforeach</select>
                        <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Pay') }}</button>
                    </form>
                @endforeach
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
