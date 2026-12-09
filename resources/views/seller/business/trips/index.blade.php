@extends('layouts.app')

{{-- Business tools → trips (harvests, jobs) and the assets that go on them (part 8) --}}
@php
    $trips_ = __($settings->word('trips'));
    $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm';
    $assetWord = mb_strtolower(__($settings->word('asset')));
    $lead = __($settings->word('lead'));
    $member = __($settings->word('member'));
    $assetKind = ['fishing' => 'boat', 'farming' => 'field'][$settings->kind] ?? 'other';
    // Only what the signed-in person's role may do (an accountant sees trips read-only)
    $canStart = \App\Support\CurrentShop::can('seller.business.trips.store');
    $canAddAsset = \App\Support\CurrentShop::can('seller.business.assets.store');
@endphp
@section('title', $trips_)

@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => $trips_])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @if($errors->any())<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</p>@endif

        @if($assets->isNotEmpty() && $canStart)
            <form method="POST" action="{{ route('seller.business.trips.store') }}" class="grid grid-cols-1 gap-3 rounded-lg bg-white p-4 shadow sm:grid-cols-2 sm:p-6" data-trip-form>
                @csrf
                <h2 class="text-base font-semibold text-gray-900 sm:col-span-2">{{ __('New :trip', ['trip' => mb_strtolower(__($settings->word('trip')))]) }}</h2>
                <div><label for="asset_id" class="block text-sm font-medium text-gray-700">{{ __($settings->word('asset')) }}</label>
                    <select id="asset_id" name="asset_id" class="{{ $field }}">@foreach($assets as $asset)<option value="{{ $asset->id }}">{{ $asset->name }}</option>@endforeach</select></div>
                <div><label for="t-name" class="block text-sm font-medium text-gray-700">{{ __('Name') }}</label><input id="t-name" name="name" required maxlength="100" value="{{ old('name', now()->format('j M')) }}" class="{{ $field }}"></div>
                <div><label for="started_on" class="block text-sm font-medium text-gray-700">{{ __('Started') }}</label><input id="started_on" name="started_on" type="date" required value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" class="{{ $field }}"></div>
                <div><label for="loss_rule" class="block text-sm font-medium text-gray-700">{{ __('If it loses money') }}</label>
                    <select id="loss_rule" name="loss_rule" class="{{ $field }}">
                        <option value="owner" @selected(($settings->loss_rule ?? 'owner') === 'owner')>{{ __('The owner carries the loss') }}</option>
                        <option value="carry" @selected(($settings->loss_rule ?? 'owner') === 'carry')>{{ __('Carry it into the next one as an expense') }}</option>
                    </select>
                    @if($isOwner)<a href="{{ route('seller.business.setup') }}" class="mt-1 inline-flex min-h-11 items-center text-sm text-primary-700 underline">{{ __('Change your usual choice') }}</a>@endif</div>
                <div><label for="owner_cut_pct" class="block text-sm font-medium text-gray-700">{{ __('Owner\'s cut before shares, % (empty: none)') }}</label><input id="owner_cut_pct" name="owner_cut_pct" type="number" min="0" max="100" step="0.01" inputmode="decimal" class="{{ $field }}"></div>
                @if($workers->isNotEmpty())
                    <fieldset class="sm:col-span-2">
                        <legend class="text-sm font-medium text-gray-700">{{ __('Who went') }}</legend>
                        @foreach($workers as $worker)
                            <div class="flex min-h-11 items-center justify-between gap-2 border-t border-gray-100 py-1 text-sm">
                                <span>{{ $worker->name }}</span>
                                <label class="sr-only" for="w{{ $worker->id }}">{{ __('Role of :name', ['name' => $worker->name]) }}</label>
                                <select id="w{{ $worker->id }}" name="workers[{{ $worker->id }}]" class="min-h-11 rounded-lg border border-gray-300 px-2 text-sm">
                                    <option value="">{{ __('Did not go') }}</option><option value="captain">{{ $lead }}</option><option value="crew">{{ $member }}</option>
                                </select>
                            </div>
                        @endforeach
                    </fieldset>
                @else
                    <p class="text-sm text-gray-600 sm:col-span-2">{{ __('Add your workers in People (tick "Worker") to share with them.') }}</p>
                @endif
                <div class="sm:col-span-2"><button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Start') }}</button></div>
            </form>
        @endif

        <section class="rounded-lg bg-white shadow">
            <ul class="divide-y divide-gray-100">
                @forelse($trips as $trip)
                    <li><a href="{{ route('seller.business.trips.show', $trip) }}" class="flex min-h-11 items-center justify-between gap-3 px-4 py-3 hover:bg-gray-50 sm:px-6" data-trip="{{ $trip->id }}">
                        <span class="min-w-0"><span class="block font-medium text-gray-900">{{ $trip->name }} · {{ $trip->asset?->name }}</span><span class="block text-xs text-gray-500">{{ $trip->started_on->format('j M Y') }}</span></span>
                        <span class="shrink-0 text-sm {{ $trip->status === 'settled' ? ((float) $trip->profit < 0 ? 'text-red-700' : 'text-green-700') : 'text-amber-800' }}">{{ match ($trip->status) { 'settled' => \App\Support\Money::format((float) $trip->profit), 'void' => __('Voided'), default => __('Open') } }}</span>
                    </a></li>
                @empty
                    <li class="px-4 py-6 text-sm text-gray-600 sm:px-6">{{ $assets->isEmpty() && $canAddAsset ? __('Add your :asset first, below.', ['asset' => mb_strtolower(__($settings->word('asset')))]) : __('Nothing yet.') }}</li>
                @endforelse
            </ul>
        </section>
        {{ $trips->links() }}

        @if($canAddAsset)
        <details class="rounded-lg bg-white p-4 shadow sm:p-6" @if($assets->isEmpty()) open @endif>
            <summary class="min-h-11 cursor-pointer py-2 text-base font-semibold text-gray-900">{{ __('Add a :asset', ['asset' => mb_strtolower(__($settings->word('asset')))]) }}</summary>
            <form method="POST" action="{{ route('seller.business.assets.store') }}" class="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2" data-asset-form>
                @csrf
                <div><label for="a-name" class="block text-sm font-medium text-gray-700">{{ __('Name') }}</label><input id="a-name" name="name" required maxlength="100" class="{{ $field }}"></div>
                <div><label for="a-kind" class="block text-sm font-medium text-gray-700">{{ __('Kind') }}</label>
                    <select id="a-kind" name="kind" class="{{ $field }}">@foreach(['boat' => __('Boat'), 'field' => __('Field'), 'other' => __('Other')] as $kind => $label)<option value="{{ $kind }}" @selected($kind === $assetKind)>{{ $label }}</option>@endforeach</select></div>
                <p class="text-sm text-gray-600 sm:col-span-2">{{ __('The usual share units (each :trip can change them): for example the :asset 2, the :lead 2, each :member 1.', ['trip' => mb_strtolower(__($settings->word('trip'))), 'asset' => $assetWord, 'lead' => mb_strtolower($lead), 'member' => mb_strtolower($member)]) }}</p>
                <div><label for="plan_asset" class="block text-sm font-medium text-gray-700">{{ __('Units for the :asset', ['asset' => $assetWord]) }}</label><input id="plan_asset" name="plan_asset" type="number" min="0" max="1000" step="0.001" inputmode="decimal" value="2" class="{{ $field }}"></div>
                <div><label for="plan_captain" class="block text-sm font-medium text-gray-700">{{ __('Units for the :lead', ['lead' => mb_strtolower($lead)]) }}</label><input id="plan_captain" name="plan_captain" type="number" min="0" max="1000" step="0.001" inputmode="decimal" value="2" class="{{ $field }}"></div>
                <div><label for="plan_crew" class="block text-sm font-medium text-gray-700">{{ __('Units for each :member', ['member' => mb_strtolower($member)]) }}</label><input id="plan_crew" name="plan_crew" type="number" min="0" max="1000" step="0.001" inputmode="decimal" value="1" class="{{ $field }}"></div>
                <div class="sm:col-span-2"><button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-4 text-sm font-semibold text-gray-700">{{ __('Save') }}</button></div>
            </form>
        </details>
        @endif
    </div>
</div>
@endsection
