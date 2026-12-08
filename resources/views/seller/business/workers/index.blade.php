@extends('layouts.app')

{{-- Business tools → workers and pay (part 11): what each worker is owed, wages, bonuses, deductions, payments --}}
@section('title', __('Workers and pay'))

@section('content')
@php $money = fn (int $laari) => \App\Support\Money::format($laari / 100); @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Workers and pay')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @error('worker')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <p class="text-xs text-gray-500">{{ __('Owed to all workers (wages and shares)') }}</p>
            <p class="text-2xl font-bold text-gray-900" data-workers-total="{{ $total }}">{{ $money($total) }}</p>
        </section>
        @forelse($rows as $row)
            <section class="space-y-2 rounded-lg bg-white p-4 shadow sm:p-6" data-worker="{{ $row['party']->id }}">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <a href="{{ route('seller.business.people.show', $row['party']) }}" class="font-semibold text-gray-900 underline">{{ $row['party']->name }}</a>
                    <span class="text-sm text-gray-700">{{ __('Wages :wages · shares :shares', ['wages' => $money($row['wages']), 'shares' => $money($row['shares'])]) }}</span>
                </div>
                @if($row['wages'] < 0)<p class="text-sm text-amber-800">{{ __(':name owes back :amount of an advance.', ['name' => $row['party']->name, 'amount' => $money(-$row['wages'])]) }}</p>@endif
                <form method="POST" action="{{ route('seller.business.workers.entry', $row['party']) }}" class="flex flex-wrap items-end gap-2">@csrf
                    <input type="hidden" name="date" value="{{ now()->toDateString() }}">
                    <select name="kind" aria-label="{{ __('What') }}" class="min-h-11 rounded-lg border border-gray-300 px-2 text-sm"><option value="wage">{{ __('Wages due') }}</option><option value="bonus">{{ __('Bonus') }}</option><option value="deduction">{{ __('Deduction') }}</option></select>
                    <input name="amount" type="number" min="0.01" step="0.01" inputmode="decimal" required aria-label="{{ __('Amount (MVR)') }}" placeholder="{{ __('MVR') }}" class="min-h-11 w-28 rounded-lg border border-gray-300 px-2 text-sm">
                    <input name="note" maxlength="100" aria-label="{{ __('For (optional)') }}" placeholder="{{ __('For, e.g. March') }}" class="min-h-11 w-32 rounded-lg border border-gray-300 px-2 text-sm">
                    <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Add') }}</button>
                </form>
                <form method="POST" action="{{ route('seller.business.workers.pay', $row['party']) }}" class="flex flex-wrap items-end gap-2">@csrf
                    <input type="hidden" name="date" value="{{ now()->toDateString() }}">
                    <input name="amount" type="number" min="0.01" step="0.01" inputmode="decimal" required value="{{ $row['wages'] > 0 ? \App\Business\Support\Num::toDecimal($row['wages'], 2) : '' }}" aria-label="{{ __('Pay (MVR)') }}" class="min-h-11 w-28 rounded-lg border border-gray-300 px-2 text-sm">
                    <select name="account_id" aria-label="{{ __('Paid from') }}" class="min-h-11 rounded-lg border border-gray-300 px-2 text-sm">@foreach($accounts as $account)<option value="{{ $account->id }}">{{ $account->label() }}</option>@endforeach</select>
                    <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-3 text-sm font-semibold text-white">{{ $row['wages'] > 0 ? __('Pay wages') : __('Pay an advance') }}</button>
                </form>
            </section>
        @empty
            <p class="rounded-lg bg-white p-4 text-sm text-gray-600 shadow">{{ __('Add your workers in People (tick "Worker").') }} <a class="font-semibold underline" href="{{ route('seller.business.people.create') }}">{{ __('Add a person') }}</a></p>
        @endforelse
    </div>
</div>
@endsection
