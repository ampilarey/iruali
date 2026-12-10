@extends('layouts.app')

{{-- Business tools → processing (part 9): items in, items out with the cost spread over them, waste --}}
@section('title', __('Processing'))

@section('content')
@php $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm'; @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Processing')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @if($errors->any())<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</p>@endif
        @if(\App\Support\CurrentShop::can('seller.business.batches.store'))
        <form method="POST" action="{{ route('seller.business.batches.store') }}" class="space-y-4 rounded-lg bg-white p-4 shadow sm:p-6" data-batch-form>
            @csrf
            <h2 class="text-base font-semibold text-gray-900">{{ __('New batch') }}</h2>
            <p class="text-sm text-gray-600">{{ __('What went in leaves your stock at what it cost; that cost is spread over what came out. Waste carries no cost.') }}</p>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <div><label for="date" class="block text-sm font-medium text-gray-700">{{ __('Date') }}</label><input id="date" name="date" type="date" required value="{{ old('date', now()->toDateString()) }}" max="{{ now()->toDateString() }}" class="{{ $field }}"></div>
                <div><label for="method" class="block text-sm font-medium text-gray-700">{{ __('Spread the cost') }}</label>
                    <select id="method" name="method" class="{{ $field }}"><option value="weight">{{ __('By weight (what came out is in one unit)') }}</option><option value="share" @selected(old('method') === 'share')>{{ __('By the share I give each output') }}</option></select></div>
            </div>
            @foreach(['in' => __('In'), 'out' => __('Out')] as $side => $label)
                <fieldset class="space-y-2" data-side="{{ $side }}">
                    <legend class="text-sm font-semibold text-gray-900">{{ $label }}</legend>
                    @for($i = 0; $i < \App\Business\Http\Controllers\ProcessingController::ROWS; $i++)
                        <div class="grid grid-cols-2 gap-2 {{ $side === 'out' ? 'sm:grid-cols-4' : 'sm:grid-cols-3' }}">
                            <div class="col-span-2"><label for="{{ $side }}{{ $i }}-item" class="sr-only">{{ __('Item') }}</label>
                                <select id="{{ $side }}{{ $i }}-item" name="{{ $side }}[{{ $i }}][item_id]" class="{{ $field }}"><option value="">{{ __('Item') }}…</option>@foreach($items as $item)<option value="{{ $item->id }}" @selected((int) old("$side.$i.item_id") === $item->id)>{{ $item->name }} ({{ $item->unit }})</option>@endforeach</select></div>
                            <div><label for="{{ $side }}{{ $i }}-qty" class="sr-only">{{ __('Quantity') }}</label><input id="{{ $side }}{{ $i }}-qty" name="{{ $side }}[{{ $i }}][quantity]" type="number" min="0.001" step="0.001" inputmode="decimal" placeholder="{{ __('Quantity') }}" value="{{ old("$side.$i.quantity") }}" class="{{ $field }}"></div>
                            @if($side === 'out')<div><label for="out{{ $i }}-share" class="sr-only">{{ __('Share') }}</label><input id="out{{ $i }}-share" name="out[{{ $i }}][share]" type="number" min="0" step="0.01" inputmode="decimal" placeholder="{{ __('Share (if by share)') }}" value="{{ old("out.$i.share") }}" class="{{ $field }}"></div>@endif
                        </div>
                    @endfor
                </fieldset>
            @endforeach
            <div class="grid grid-cols-2 gap-2">
                <div><label for="waste_description" class="block text-sm font-medium text-gray-700">{{ __('Waste (optional)') }}</label><input id="waste_description" name="waste_description" maxlength="200" placeholder="{{ __('Heads, bones…') }}" class="{{ $field }}"></div>
                <div><label for="waste_quantity" class="block text-sm font-medium text-gray-700">{{ __('Quantity') }}</label><input id="waste_quantity" name="waste_quantity" type="number" min="0.001" step="0.001" inputmode="decimal" class="{{ $field }}"></div>
            </div>
            <div><label for="note" class="block text-sm font-medium text-gray-700">{{ __('Note (optional)') }}</label><input id="note" name="note" maxlength="300" class="{{ $field }}"></div>
            <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Save the batch') }}</button>
        </form>
        @endif
        <section class="rounded-lg bg-white shadow">
            <ul class="divide-y divide-gray-100">
                @forelse($batches as $batch)
                    <li><a href="{{ route('seller.business.batches.show', $batch) }}" class="flex min-h-11 items-center justify-between gap-3 px-4 py-3 hover:bg-gray-50 sm:px-6" data-batch="{{ $batch->id }}">
                        <span class="min-w-0"><span class="block font-medium text-gray-900 {{ $batch->status === 'void' ? 'line-through' : '' }}">#{{ $batch->id }} · {{ $batch->lines->where('direction', 'in')->map(fn ($l) => $l->item?->name)->implode(', ') }} → {{ $batch->lines->where('direction', 'out')->map(fn ($l) => $l->item?->name)->implode(', ') }}</span><span class="block text-xs text-gray-500">{{ $batch->date->format('j M Y') }}</span></span>
                        @if(($y = \App\Business\Services\ProcessingService::yield($batch)) !== null)<span class="shrink-0 text-sm text-gray-700">{{ __(':pct% yield', ['pct' => $y]) }}</span>@endif
                    </a></li>
                @empty
                    <li class="px-4 py-6 text-sm text-gray-600 sm:px-6">{{ __('No batches yet.') }}</li>
                @endforelse
            </ul>
        </section>
        {{ $batches->links() }}
    </div>
</div>
@endsection
