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
        <section class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6 space-y-3" data-my-esim="{{ $esim->id }}">
            <div class="flex items-start gap-3">
                <span class="text-4xl leading-none" aria-hidden="true">{{ $esim->flag() }}</span>
                <div class="min-w-0 flex-1">
                    <h2 class="text-lg font-semibold text-dark">{{ $esim->location_name ?: $esim->location_code }}</h2>
                    <p class="text-sm text-gray-600"><bdi dir="ltr">{{ $esim->dataLabel() }}</bdi> · {{ trans_choice(':count day|:count days', $esim->duration, ['count' => $esim->duration]) }}</p>
                    <p class="text-xs text-gray-500">{{ __('Order :number', ['number' => $esim->order->order_number]) }} · {{ $esim->created_at->translatedFormat('j M Y') }}</p>
                </div>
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
            <div class="grid grid-cols-1 gap-2 sm:flex sm:flex-wrap">
                @if($esim->canBeToppedUp() && $esim->stage() !== 'not_installed')
                    <a href="{{ route('esim.topup', $esim->order) }}" class="flex min-h-11 items-center justify-center rounded-xl bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-hover">{{ __('Top up') }}</a>
                @endif
                <a href="{{ route('orders.show', $esim->order) }}" class="flex min-h-11 items-center justify-center rounded-xl border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 hover:bg-gray-50">{{ $esim->isReady() ? __('QR code and install steps') : __('View your order') }}</a>
            </div>
        </section>
    @empty
        <div class="rounded-2xl border border-gray-200 bg-white p-8 text-center">
            <p class="text-5xl leading-none" aria-hidden="true">&#x1F30D;</p>
            <p class="mt-3 font-semibold text-dark">{{ __('You have no eSIMs yet.') }}</p>
            <p class="mt-1 text-sm text-gray-600">{{ __('An eSIM you bought without signing in shows here once you sign in with the same mobile number or email.') }}</p>
            @if($selling)<a href="{{ route('esim') }}" class="mt-4 inline-flex min-h-11 items-center rounded-xl bg-primary px-5 text-sm font-semibold text-white hover:bg-primary-hover">{{ __('Buy an eSIM') }}</a>@endif
        </div>
    @endforelse
</div>
@endsection
