@extends('layouts.app')

{{-- Business tools → expenses (part 6): what was spent, paid now or owed, with a photo of the receipt --}}
@section('title', __('Expenses'))

@section('content')
@php $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm'; @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Expenses')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @include('seller.business.money._links')
        @if($errors->any())<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</p>@endif
        <form method="POST" action="{{ route('seller.business.expenses.store') }}" enctype="multipart/form-data" class="grid grid-cols-1 gap-3 rounded-lg bg-white p-4 shadow sm:grid-cols-2 sm:p-6" data-expense-form>
            @csrf
            <h2 class="text-base font-semibold text-gray-900 sm:col-span-2">{{ __('Add an expense') }}</h2>
            <div><label for="account_id" class="block text-sm font-medium text-gray-700">{{ __('Spent on') }}</label>
                <select id="account_id" name="account_id" class="{{ $field }}">@foreach($categories as $category)<option value="{{ $category->id }}" @selected((int) old('account_id') === $category->id)>{{ $category->label() }}</option>@endforeach</select></div>
            <div><label for="amount" class="block text-sm font-medium text-gray-700">{{ $gst > 0 ? __('Amount before GST (MVR)') : __('Amount (MVR)') }}</label><input id="amount" name="amount" type="number" min="0.01" step="0.01" inputmode="decimal" required value="{{ old('amount') }}" class="{{ $field }}"></div>
            <div><label for="date" class="block text-sm font-medium text-gray-700">{{ __('Date') }}</label><input id="date" name="date" type="date" required value="{{ old('date', now()->toDateString()) }}" max="{{ now()->toDateString() }}" class="{{ $field }}"></div>
            <div><label for="paid_from_id" class="block text-sm font-medium text-gray-700">{{ __('Paid from') }}</label>
                <select id="paid_from_id" name="paid_from_id" class="{{ $field }}">
                    @foreach($accounts as $account)<option value="{{ $account->id }}" @selected((int) old('paid_from_id') === $account->id)>{{ $account->label() }}</option>@endforeach
                    @if($canOwe)<option value="" @selected(old('paid_from_id') === '')>{{ __('Not paid yet (owed to the person below)') }}</option>@endif
                </select></div>
            <div><label for="party_id" class="block text-sm font-medium text-gray-700">{{ __('Paid to (optional)') }}</label>
                <select id="party_id" name="party_id" class="{{ $field }}"><option value="">—</option>@foreach($people as $person)<option value="{{ $person->id }}" @selected((int) old('party_id') === $person->id)>{{ $person->name }}</option>@endforeach</select></div>
            <div><label for="receipt" class="block text-sm font-medium text-gray-700">{{ __('Photo of the receipt (optional)') }}</label><input id="receipt" name="receipt" type="file" accept="image/jpeg,image/png,image/webp" class="mt-1 block w-full min-h-11 text-sm"></div>
            @if($gst > 0)
                <label class="flex min-h-11 items-center gap-2 text-sm text-gray-700"><input type="checkbox" name="gst" value="1" class="h-5 w-5 rounded border-gray-300"> {{ __('GST :rate% was charged on it', ['rate' => $gst / 100]) }}</label>
            @endif
            <div class="sm:col-span-2"><label for="note" class="block text-sm font-medium text-gray-700">{{ __('Note (optional)') }}</label><input id="note" name="note" maxlength="300" value="{{ old('note') }}" class="{{ $field }}"></div>
            <div class="sm:col-span-2"><button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Save the expense') }}</button></div>
        </form>
        <section class="rounded-lg bg-white shadow">
            <ul class="divide-y divide-gray-100">
                @forelse($expenses as $expense)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-6 {{ $expense->voided_at ? 'opacity-50' : '' }}" data-expense="{{ $expense->id }}">
                        <span class="min-w-0">
                            <span class="block font-medium text-gray-900 {{ $expense->voided_at ? 'line-through' : '' }}">{{ $expense->account?->label() }} · {{ \App\Support\Money::format((float) $expense->total) }}</span>
                            <span class="block text-xs text-gray-500">{{ $expense->date->format('j M Y') }} · {{ $expense->paidFrom ? $expense->paidFrom->label() : __('owed to :name', ['name' => $expense->party?->name]) }}@if($expense->note) · {{ $expense->note }}@endif</span>
                        </span>
                        <span class="flex items-center gap-2">
                            @if($expense->receipt_path)<a href="{{ route('seller.business.expenses.receipt', $expense) }}" target="_blank" class="inline-flex min-h-11 items-center px-2 text-sm font-semibold text-primary-700">{{ __('Receipt') }}</a>@endif
                            {{-- A trip's expense is undone only while the trip is open (its settlement is fixed), by someone who may change trips --}}
                            @if(! $expense->voided_at && ($expense->trip_id === null || ($canUndoTrip && $expense->trip?->isOpen())))
                                <form method="POST" action="{{ route('seller.business.expenses.void', $expense) }}">@csrf<button type="submit" class="min-h-11 px-2 text-sm font-semibold text-red-700">{{ __('Undo') }}</button></form>
                            @endif
                        </span>
                    </li>
                @empty
                    <li class="px-4 py-6 text-sm text-gray-600 sm:px-6">{{ __('No expenses yet.') }}</li>
                @endforelse
            </ul>
        </section>
        {{ $expenses->links() }}
    </div>
</div>
@endsection
