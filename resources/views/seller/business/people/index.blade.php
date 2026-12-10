@extends('layouts.app')

{{-- Business tools → People (docs/BUSINESS_TOOLS_BUILD.md, part 2) --}}
@section('title', __('People'))

@section('content')
@php $money = fn (int $laari) => \App\Support\Money::format(abs($laari) / 100); @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('People')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')

        <div class="flex flex-wrap items-center justify-between gap-2">
            <form method="GET" class="flex min-w-0 flex-1 flex-wrap gap-2" role="search">
                <label for="people-q" class="sr-only">{{ __('Search') }}</label>
                <input id="people-q" name="q" value="{{ $search }}" placeholder="{{ __('Name or phone') }}" class="min-h-11 min-w-0 flex-1 rounded-lg border border-gray-300 px-3 text-sm">
                @if($only === null){{-- a buyer sees suppliers only, sales customers only --}}
                    <label for="people-role" class="sr-only">{{ __('Show') }}</label>
                    <select id="people-role" name="role" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm">
                        <option value="">{{ __('Everyone') }}</option>
                        <option value="supplier" @selected($role === 'supplier')>{{ __('Suppliers') }}</option>
                        <option value="customer" @selected($role === 'customer')>{{ __('Customers') }}</option>
                        <option value="worker" @selected($role === 'worker')>{{ __('Workers') }}</option>
                    </select>
                @endif
                <button type="submit" class="min-h-11 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700">{{ __('Search') }}</button>
            </form>
            @if(\App\Support\CurrentShop::can('seller.business.people.create'))
                <a href="{{ route('seller.business.people.create') }}" class="inline-flex min-h-11 items-center rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Add a person') }}</a>
            @endif
        </div>

        <section class="rounded-lg bg-white shadow" data-people>
            <ul class="divide-y divide-gray-100">
                @forelse($people as $person)
                    @php $balance = $balances[$person->id] ?? 0; @endphp
                    <li>
                        <a href="{{ route('seller.business.people.show', $person) }}" class="flex min-h-11 items-center justify-between gap-3 px-4 py-3 hover:bg-gray-50 sm:px-6" data-person="{{ $person->id }}">
                            <span class="min-w-0">
                                <span class="block truncate font-medium text-gray-900">{{ $person->name }}</span>
                                <span class="block text-xs text-gray-500">{{ $person->roles() ?: __('No role') }}@if($person->phone) · <span dir="ltr">{{ $person->phone }}</span>@endif</span>
                            </span>
                            <span class="shrink-0 text-end text-sm">
                                @if($balance > 0)<span class="font-semibold text-green-700">{{ __('Owes you :amount', ['amount' => $money($balance)]) }}</span>
                                @elseif($balance < 0)<span class="font-semibold text-red-700">{{ __('You owe :amount', ['amount' => $money($balance)]) }}</span>
                                @else<span class="text-gray-500">{{ __('Settled') }}</span>@endif
                            </span>
                        </a>
                    </li>
                @empty
                    <li class="px-4 py-6 text-sm text-gray-600 sm:px-6">{{ $search !== '' || $role ? __('Nobody matches.') : __('No one yet. Add your suppliers, customers and workers.') }}</li>
                @endforelse
            </ul>
        </section>
        {{ $people->links() }}
        <a href="{{ route('seller.business.people.index', ['archived' => $archived ? null : 1]) }}" class="inline-flex min-h-11 items-center text-sm text-gray-600 underline">{{ $archived ? __('Back to the list') : __('Archived people') }}</a>
    </div>
</div>
@endsection
