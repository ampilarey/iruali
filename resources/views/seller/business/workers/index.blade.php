@extends('layouts.app')

{{-- Business tools → workers and pay (part 11): what each worker is owed (archived or no longer ticked
     workers too, while anything is owed either way), wages, bonuses, deductions, payments --}}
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
                    <a href="{{ route('seller.business.workers.show', $row['party']) }}" class="inline-flex min-h-11 items-center font-semibold text-gray-900 underline">{{ $row['party']->name }}</a>
                    <span class="text-sm text-gray-700">{{ __('Wages :wages · shares :shares', ['wages' => $money($row['wages']), 'shares' => $money($row['shares'])]) }}</span>
                </div>
                @if($row['party']->archived || ! $row['party']->is_worker)<p class="text-xs text-gray-500">{{ $row['party']->archived ? __('Archived') : __('No longer ticked as a worker') }} · {{ __('listed while anything is owed') }}</p>@endif
                @if($row['wages'] < 0)<p class="text-sm text-amber-800">{{ __(':name owes back :amount of an advance.', ['name' => $row['party']->name, 'amount' => $money(-$row['wages'])]) }}</p>@endif
                @include('seller.business.workers._forms', ['worker' => $row['party'], 'wages' => $row['wages']])
            </section>
        @empty
            <p class="rounded-lg bg-white p-4 text-sm text-gray-600 shadow">{{ __('Add your workers in People (tick "Worker").') }} @if(\App\Support\CurrentShop::can('seller.business.people.create'))<a class="font-semibold underline" href="{{ route('seller.business.people.create') }}">{{ __('Add a person') }}</a>@endif</p>
        @endforelse
    </div>
</div>
@endsection
