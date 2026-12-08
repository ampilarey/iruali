@extends('layouts.app')

{{-- Business tools → a worker (part 11): their statement (wages, shares from trips, advances, paid, balance),
     wages, bonuses, deductions and payments, each undone here --}}
@section('title', $worker->name)

@section('content')
@php
    $money = fn (int $laari) => \App\Support\Money::format(abs($laari) / 100);
    $side = fn (int $laari) => $laari > 0 ? __('owed to them') : ($laari < 0 ? __('they owe back') : '');
    $canUndoEntry = \App\Support\CurrentShop::can('seller.business.workers.entries.undo');
    $figures = [
        ['wages', __('Wages (after bonuses and deductions)'), $statement['wages']],
        ['shares', __('Shares from trips'), $statement['shares']],
        ['paid', __('Paid'), $statement['paid']],
        ['advances', __('Advances paid'), $statement['advances']],
    ];
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => $worker->name])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8" data-worker-page="{{ $worker->id }}">
        @include('seller.business._nav')
        @error('worker')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror

        <section class="space-y-3 rounded-lg bg-white p-4 shadow sm:p-6">
            <div class="flex flex-wrap items-baseline justify-between gap-2">
                <a href="{{ route('seller.business.workers.index') }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary-700">{{ __('All workers') }}</a>
                @if(\App\Support\CurrentShop::can('seller.business.people.show'))<a href="{{ route('seller.business.people.show', $worker) }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary-700">{{ __('Their details') }}</a>@endif
            </div>
            @if($wages < 0)<p class="text-sm text-amber-800">{{ __(':name owes back :amount of an advance.', ['name' => $worker->name, 'amount' => $money($wages)]) }}</p>@endif
            @include('seller.business.workers._forms', ['worker' => $worker, 'wages' => $wages])
        </section>

        <section class="rounded-lg bg-white shadow" data-worker-statement>
            <div class="flex flex-wrap items-end justify-between gap-2 border-b border-gray-100 px-4 py-3 sm:px-6">
                <h2 class="text-base font-semibold text-gray-900">{{ __('Statement') }}</h2>
                <form method="GET" class="flex flex-wrap items-end gap-2">
                    <div><label for="from" class="block text-xs text-gray-600">{{ __('From') }}</label><input id="from" type="date" name="from" value="{{ $from->toDateString() }}" class="min-h-11 rounded-lg border border-gray-300 px-2 text-sm"></div>
                    <div><label for="to" class="block text-xs text-gray-600">{{ __('To') }}</label><input id="to" type="date" name="to" value="{{ $to->toDateString() }}" class="min-h-11 rounded-lg border border-gray-300 px-2 text-sm"></div>
                    <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold">{{ __('Show') }}</button>
                </form>
            </div>
            <dl class="grid grid-cols-2 gap-3 px-4 py-3 text-sm sm:grid-cols-3 sm:px-6" data-worker-figures>
                <div><dt class="text-xs text-gray-500">{{ __('Brought forward') }}</dt><dd class="font-semibold">{{ $money($statement['opening']) }} {{ $side($statement['opening']) }}</dd></div>
                @foreach($figures as [$key, $label, $amount])
                    <div><dt class="text-xs text-gray-500">{{ $label }}</dt><dd class="font-semibold" data-worker-{{ $key }}="{{ $amount }}">{{ $money($amount) }}</dd></div>
                @endforeach
                @if($statement['other'] !== 0)
                    <div><dt class="text-xs text-gray-500">{{ __('Opening balance and other') }}</dt><dd class="font-semibold">{{ $money($statement['other']) }} {{ $side($statement['other']) }}</dd></div>
                @endif
                <div><dt class="text-xs text-gray-500">{{ __('Balance') }}</dt><dd class="font-bold" data-worker-balance="{{ $statement['closing'] }}">{{ $money($statement['closing']) }} {{ $side($statement['closing']) }}</dd></div>
            </dl>
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50"><tr>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Date') }}</th>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Details') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Added') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Paid or taken off') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Balance') }}</th>
                    <th class="px-4 py-2"><span class="sr-only">{{ __('Undo') }}</span></th>
                </tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($statement['rows'] as $row)
                        <tr class="{{ $row['undone'] ? 'text-gray-400' : '' }}" data-worker-row="{{ $row['kind'] }}" @if($row['advance'] > 0) data-worker-advance="{{ $row['advance'] }}" @endif>
                            <td class="px-4 py-2">{{ $row['date']->format('j M Y') }}</td>
                            <td class="px-4 py-2">
                                <span class="{{ $row['undone'] ? 'line-through' : '' }}">{{ $row['description'] }}</span>
                                @if($row['undone']) · {{ __('undone') }}
                                @elseif($row['advance'] > 0 && $row['advance'] === -$row['amount']) · <span class="font-semibold text-amber-800">{{ __('Advance') }}</span>
                                @elseif($row['advance'] > 0) · <span class="font-semibold text-amber-800">{{ __(':amount of it an advance', ['amount' => $money($row['advance'])]) }}</span>@endif
                            </td>
                            <td class="px-4 py-2 text-end">{{ $row['amount'] > 0 ? $money($row['amount']) : '' }}</td>
                            <td class="px-4 py-2 text-end">{{ $row['amount'] < 0 ? $money($row['amount']) : '' }}</td>
                            <td class="px-4 py-2 text-end">@unless($row['undone']){{ $money($row['balance']) }} {{ $side($row['balance']) }}@endunless</td>
                            <td class="px-4 py-2 text-end" data-label="">
                                @if(! $row['undone'] && in_array($row['kind'], \App\Business\Services\WorkerService::KINDS, true) && $canUndoEntry)
                                    <form method="POST" action="{{ route('seller.business.workers.entries.undo', [$worker, $row['entry_id']]) }}">@csrf<button type="submit" class="min-h-11 px-2 font-semibold text-red-700">{{ __('Undo') }}</button></form>
                                @elseif(! $row['undone'] && $row['kind'] === 'payment' && $row['source_id'] && \App\Business\Http\Controllers\WorkersController::mayUndoPayment($row['against']))
                                    <form method="POST" action="{{ route('seller.business.workers.payments.void', [$worker, $row['source_id']]) }}">@csrf<button type="submit" class="min-h-11 px-2 font-semibold text-red-700">{{ __('Undo') }}</button></form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-3 text-gray-500">{{ __('Nothing in these days.') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </div>
</div>
@endsection
