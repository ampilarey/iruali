@extends('layouts.app')

{{-- Business tools → Stock counts (part 3) --}}
@section('title', __('Stock counts'))

@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Stock counts')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @if(\App\Support\CurrentShop::can('seller.business.counts.store'))
            <form method="POST" action="{{ route('seller.business.counts.store') }}" class="flex flex-wrap items-end gap-2 rounded-lg bg-white p-4 shadow sm:p-6" data-start-count>
                @csrf
                <p class="w-full text-sm text-gray-600">{{ __('Count what is really there, item by item. Only the differences change your stock, and only when you post the count.') }}</p>
                <div><label for="count-date" class="block text-sm font-medium text-gray-700">{{ __('Date') }}</label>
                    <input id="count-date" name="date" type="date" required value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="mt-1 block min-h-11 rounded-lg border border-gray-300 px-3 text-sm"></div>
                <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Start a count') }}</button>
            </form>
        @endif
        <section class="rounded-lg bg-white shadow">
            <ul class="divide-y divide-gray-100">
                @forelse($counts as $count)
                    <li><a href="{{ route('seller.business.counts.show', $count) }}" class="flex min-h-11 items-center justify-between gap-3 px-4 py-3 hover:bg-gray-50 sm:px-6">
                        <span>{{ $count->date->format('j M Y') }} · {{ trans_choice(':count item|:count items', $count->lines_count, ['count' => $count->lines_count]) }}</span>
                        <span class="text-sm {{ $count->status === 'posted' ? 'text-green-700' : 'text-amber-800' }}">{{ $count->status === 'posted' ? __('Posted') : __('Not posted yet') }}</span>
                    </a></li>
                @empty
                    <li class="px-4 py-6 text-sm text-gray-600 sm:px-6">{{ __('No counts yet.') }}</li>
                @endforelse
            </ul>
        </section>
        {{ $counts->links() }}
    </div>
</div>
@endsection
