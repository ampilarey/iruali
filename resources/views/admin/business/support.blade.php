@extends('layouts.admin')

{{-- Admin → Business tools → open a shop's records as support (part 13): read-only, written to the audit log --}}
@section('title', 'Business tools: '.$shop->shopName())

@section('content')
@php $money = fn (int $laari) => \App\Support\Money::format($laari / 100); @endphp
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    @include('admin.payouts._header', ['title' => 'Business tools: '.$shop->shopName()])
    <div class="max-w-5xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8" data-support-view>
        <p class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">Read-only, opened as support. This visit is in the audit log. Open a shop's records only to help when they ask.</p>
        @if($open)
            <a href="{{ route('admin.business.shop', $shop) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700">Back to the shop's features</a>
        @elseif($until)
            <p class="rounded-lg bg-white px-4 py-3 text-sm text-gray-700 shadow" data-support-closed>This shop is closed. Its records can be opened until {{ $until->format('j M Y') }}.</p>
        @else
            <p class="rounded-lg bg-white px-4 py-3 text-sm text-gray-700 shadow" data-support-closed>This shop is suspended. Its records can be opened while it is suspended.</p>
        @endif
        @if(! $settings)
            <p class="rounded-lg bg-white p-4 text-sm text-gray-600 shadow">This shop has not set up Business tools.</p>
        @else
            <section class="rounded-lg bg-white p-4 shadow">
                <p class="text-sm text-gray-600">Kind of business: {{ $settings->kind }} · books closed through {{ $settings->closed_through?->format('j M Y') ?? 'never' }}</p>
                <dl class="mt-2 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">@foreach($counts as $label => $count)<div><dt class="text-xs text-gray-500">{{ $label }}</dt><dd class="font-semibold">{{ $count }}</dd></div>@endforeach</dl>
            </section>
            <section class="rounded-lg p-4 shadow {{ $problems === [] ? 'bg-white' : 'bg-red-50' }}" data-support-check>
                <h2 class="text-base font-semibold text-gray-900">The books check</h2>
                @if($problems === [])<p class="text-sm text-green-700">All proofs pass.</p>@else<ul class="list-disc ps-5 text-sm text-red-800">@foreach($problems as $problem)<li>{{ $problem }}</li>@endforeach</ul>@endif
            </section>
            @if($position)
                <section class="rounded-lg bg-white p-4 shadow">
                    <h2 class="text-base font-semibold text-gray-900">Today</h2>
                    <p class="text-sm">Owns {{ $money($position['total_assets']) }} · owes {{ $money($position['total_liabilities']) }} · owner's share {{ $money($position['total_equity']) }}</p>
                </section>
            @endif
            <section class="rounded-lg bg-white shadow">
                <h2 class="border-b border-gray-100 px-4 py-3 text-base font-semibold text-gray-900">Latest book entries</h2>
                <ul class="divide-y divide-gray-100 text-sm">@forelse($recent as $entry)<li class="px-4 py-2">{{ $entry->date->format('j M Y') }} · {{ $entry->description }}</li>@empty<li class="px-4 py-2 text-gray-500">None yet.</li>@endforelse</ul>
            </section>
        @endif
    </div>
</div>
@endsection
