@extends('layouts.app')

{{-- Business tools → What I owe (part 4): suppliers, the most overdue first --}}
@section('title', __('What I owe'))

@section('content')
@php $money = fn (int $laari) => \App\Support\Money::format($laari / 100); @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('What I owe')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <p class="text-xs text-gray-500">{{ __('You owe suppliers') }}</p>
            <p class="text-2xl font-bold text-gray-900" data-owe-total="{{ $total }}">{{ $money($total) }}</p>
            @if($credits->isNotEmpty())
                <p class="mt-2 text-sm text-gray-600" data-owe-credit="{{ $credits->sum('credit') }}">{{ __('Paid ahead (credit with suppliers): :amount', ['amount' => $money($credits->sum('credit'))]) }}</p>
                <ul class="mt-1 text-xs text-gray-500">
                    @foreach($credits as $credit)
                        <li>{{ $credit['party']->name }}: {{ $money($credit['credit']) }}</li>
                    @endforeach
                </ul>
            @endif
        </section>
        <section class="rounded-lg bg-white shadow">
            <ul class="divide-y divide-gray-100">
                @forelse($rows as $row)
                    <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 sm:px-6" data-owe-row="{{ $row['party']->id }}">
                        <a href="{{ route('seller.business.people.show', $row['party']) }}" class="min-w-0">
                            <span class="block font-medium text-gray-900">{{ $row['party']->name }}</span>
                            <span class="block text-xs {{ $row['late'] > 0 ? 'text-red-700' : 'text-gray-500' }}">{{ $row['late'] > 0 ? trans_choice('Oldest bill :count day late|Oldest bill :count days late', $row['late'], ['count' => $row['late']]) : ($row['open'] > 0 ? trans_choice(':count bill not paid|:count bills not paid', $row['open'], ['count' => $row['open']]) : __('From the opening balance')) }}</span>
                        </a>
                        <span class="flex items-center gap-3"><span class="font-semibold text-gray-900">{{ $money($row['owed']) }}</span>
                            @if(\App\Support\CurrentShop::can('seller.business.supplier-payments.create'))<a href="{{ route('seller.business.supplier-payments.create', ['party' => $row['party']->id]) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Pay') }}</a>@endif</span>
                    </li>
                @empty
                    <li class="px-4 py-6 text-sm text-gray-600 sm:px-6">{{ __('You owe no supplier anything.') }}</li>
                @endforelse
            </ul>
        </section>
    </div>
</div>
@endsection
