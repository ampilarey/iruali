@extends('layouts.app')

@section('title', __('My eSIMs').' - iruali')

@section('content')
<div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 py-6 lg:py-8 space-y-6">
    <header class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <a href="{{ route('account') }}" class="text-sm text-primary hover:underline">{{ __('My Account') }}</a>
            <h1 class="mt-1 text-3xl font-bold text-dark">{{ __('My eSIMs') }}</h1>
        </div>
        @if($selling)<a href="{{ route('esim') }}" class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover">{{ __('Buy an eSIM') }}</a>@endif
    </header>

    @forelse($esims as $esim)
        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:p-6 space-y-3" data-my-esim="{{ $esim->id }}">
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 class="text-lg font-semibold text-dark">{{ $esim->location_name ?: $esim->location_code }}</h2>
                    <p class="text-sm text-gray-600">{{ $esim->dataLabel() }} · {{ trans_choice(':count day|:count days', $esim->duration, ['count' => $esim->duration]) }} · {{ __('Order :number', ['number' => $esim->order->order_number]) }}</p>
                </div>
                <span class="text-sm text-gray-500">{{ $esim->created_at->translatedFormat('j M Y') }}</span>
            </div>
            @if($esim->status === \App\Models\EsimOrder::READY)
                @include('esim._usage', ['esim' => $esim])
            @elseif($esim->status === \App\Models\EsimOrder::ORDERING)
                <p class="text-sm text-sky-900">{{ __('We are preparing your eSIM…') }}</p>
            @elseif($esim->status === \App\Models\EsimOrder::FAILED)
                <p class="text-sm text-red-800">{{ __('This eSIM could not be issued. The order was cancelled and refunded.') }}</p>
            @else
                <p class="text-sm text-gray-600">{{ __('This eSIM was cancelled.') }}</p>
            @endif
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('orders.show', $esim->order) }}" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">{{ $esim->isReady() ? __('QR code and install steps') : __('View your order') }}</a>
                @if($esim->canBeToppedUp() && $esim->stage() !== 'not_installed')
                    <a href="{{ route('esim.topup', $esim->order) }}" class="rounded-lg bg-primary px-3 py-2 text-sm font-semibold text-white hover:bg-primary-hover">{{ __('Top up') }}</a>
                @endif
            </div>
        </section>
    @empty
        <p class="rounded-lg border border-gray-200 bg-white p-6 text-gray-600">{{ __('You have no eSIMs yet.') }}</p>
    @endforelse
</div>
@endsection
