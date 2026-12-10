@extends('layouts.app')

{{-- Business tools → Buying: purchases from suppliers (part 4) --}}
@section('title', __('Purchases'))

@section('content')
@php $money = fn ($v) => \App\Support\Money::format(\App\Business\Support\Num::toInt((string) $v, 2) / 100); @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Purchases')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        <div class="flex flex-wrap gap-2">
            @if(\App\Support\CurrentShop::can('seller.business.purchases.create'))<a href="{{ route('seller.business.purchases.create') }}" class="inline-flex min-h-11 items-center rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700">{{ __('New purchase') }}</a>@endif
            <a href="{{ route('seller.business.owe') }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700">{{ __('What I owe') }}</a>
            <a href="{{ route('seller.business.purchases.index', request()->boolean('open') ? [] : ['open' => 1]) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700">{{ request()->boolean('open') ? __('All purchases') : __('Not paid yet') }}</a>
        </div>
        <section class="rounded-lg bg-white shadow">
            <ul class="divide-y divide-gray-100">
                {{-- A draft opens in the purchase form: listed without a link for a role that cannot use it (an accountant) --}}
                @php $opensDrafts = \App\Support\CurrentShop::can('seller.business.purchases.create'); @endphp
                @forelse($docs as $doc)
                    @php $tag = $doc->status !== 'draft' || $opensDrafts ? 'a' : 'div'; @endphp
                    <li><{{ $tag }} @if($tag === 'a') href="{{ route('seller.business.purchases.show', $doc) }}" @endif class="flex min-h-11 items-center justify-between gap-3 px-4 py-3 hover:bg-gray-50 sm:px-6" data-purchase="{{ $doc->id }}">
                        <span class="min-w-0"><span class="block font-medium text-gray-900">{{ $doc->status === 'draft' ? __('Draft') : $doc->number }} · {{ $doc->party?->name }}</span>
                            <span class="block text-xs text-gray-500">{{ $doc->date->format('j M Y') }}@if($doc->status === 'draft') · <span class="text-amber-800" data-draft-row>{{ __('Not posted yet') }}</span>@elseif($doc->status === 'void') · {{ __('Voided') }}@elseif($doc->openLaari() > 0) · {{ __(':amount to pay', ['amount' => \App\Support\Money::format($doc->openLaari() / 100)]) }}@if($doc->daysLate() > 0) · <span class="text-red-700">{{ trans_choice(':count day late|:count days late', $doc->daysLate(), ['count' => $doc->daysLate()]) }}</span>@endif @else · {{ __('Paid') }}@endif</span></span>
                        <span class="shrink-0 font-semibold {{ $doc->status === 'void' ? 'text-gray-400 line-through' : 'text-gray-900' }}">{{ $money($doc->total) }}</span>
                    </{{ $tag }}></li>
                @empty
                    <li class="px-4 py-6 text-sm text-gray-600 sm:px-6">{{ __('No purchases yet.') }}</li>
                @endforelse
            </ul>
        </section>
        {{ $docs->links() }}
    </div>
</div>
@endsection
