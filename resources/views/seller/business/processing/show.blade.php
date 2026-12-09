@extends('layouts.app')

{{-- Business tools → a processing batch (part 9) --}}
@section('title', __('Batch #:id', ['id' => $batch->id]))

@section('content')
@php $qty = fn ($v) => \App\Business\Support\Num::plain(\App\Business\Support\Num::toInt((string) $v, 3), 3); @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Batch #:id', ['id' => $batch->id])])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @error('batch')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <p class="font-semibold text-gray-900">{{ $batch->date->format('j M Y') }}@if($batch->status === 'void') · <span class="text-red-700">{{ __('Undone') }}</span>@endif</p>
            <p class="text-sm text-gray-600">{{ $batch->method === 'share' ? __('Cost spread by the shares given.') : __('Cost spread by weight.') }}@if($yield !== null) · <span data-yield="{{ $yield }}">{{ __(':pct% yield', ['pct' => $yield]) }}</span>@endif</p>
            @if($batch->note)<p class="mt-1 text-sm text-gray-600">{{ $batch->note }}</p>@endif
        </section>
        <section class="rounded-lg bg-white shadow">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50"><tr>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('What') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Quantity') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Value') }}</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($batch->lines as $line)
                        <tr data-line="{{ $line->direction }}">
                            <td class="px-4 py-2">{{ ['in' => __('In'), 'out' => __('Out'), 'waste' => __('Waste')][$line->direction] }}: {{ $line->item?->name ?? $line->description }}</td>
                            <td class="px-4 py-2 text-end">{{ $qty($line->quantity) }} {{ $line->item?->unit }}</td>
                            <td class="px-4 py-2 text-end">{{ $line->direction === 'waste' ? '—' : \App\Support\Money::format((float) $line->value) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
        @if($batch->status === 'posted' && \App\Support\CurrentShop::can('seller.business.batches.void'))
            <form method="POST" action="{{ route('seller.business.batches.void', $batch) }}">@csrf
                <button type="submit" class="min-h-11 rounded-lg border border-red-300 bg-white px-4 text-sm font-semibold text-red-700" onclick="return confirm(@js(__('Undo this batch? What came out goes back out and what went in comes back.')))">{{ __('Undo this batch') }}</button>
            </form>
        @endif
    </div>
</div>
@endsection
