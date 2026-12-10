@extends('layouts.admin')

@section('title', 'Business tools · '.$shop->shopName())

@section('content')
@php
    $field = 'mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm';
    $features = array_diff_key((array) config('business.features'), ['people' => true]);
@endphp
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    @include('admin.payouts._header', ['title' => 'Business tools · '.$shop->shopName(), 'back' => route('admin.business.index')])
    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8"><a href="{{ route('admin.business.support', $shop) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700" data-open-support>Open their records as support (read-only, logged)</a></div>

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
        @if($ownShop)
            <p class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800" data-own-shop>This is iruali's own shop: every feature is on for it, free, whatever is set below.</p>
        @endif

        <form method="POST" action="{{ route('admin.business.save', $shop) }}" class="space-y-3" data-business-features-form>
            @csrf @method('PUT')
            @foreach($features as $key => $info)
                @php $row = $rows->get($key); $old = fn ($name, $default) => old("features.$key.$name", $default); $free = in_array($key, \App\Business\Billing\ShopFeature::FREE, true); @endphp
                <fieldset class="rounded-lg bg-white p-4 shadow" data-feature="{{ $key }}">
                    <legend class="sr-only">{{ $info['name'] }}</legend>
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="font-semibold text-gray-900">{{ $info['name'] }}@if($info['addon']) <span class="text-xs font-normal text-gray-500">add-on</span>@endif</p>
                        <p class="text-xs text-gray-500">
                            @if($row?->asked_at && ($row->state ?? 'off') !== 'on')<span class="font-semibold text-amber-800" data-asked>Asked {{ $row->asked_at->format('j M Y') }}</span>@endif
                            @if($row?->held_at)<span class="font-semibold text-red-700" data-held>Read-only since {{ $row->held_at->format('j M Y') }}: a fee is unpaid</span>@endif
                            @if($row?->state === 'on' && $row->grace_until && ! $row->grace_until->isPast())<span class="font-semibold text-amber-800" data-grace>On while a fee is unpaid, until {{ $row->grace_until->format('j M Y') }}</span>@endif
                            @if($row?->readableUntil())<span data-readable-until>Off: the shop can still read it until {{ $row->readableUntil()->format('j M Y') }}</span>@endif
                            @if($row?->billing_from && $row->chargeable()) · charged from {{ $row->billing_from->format('j M Y') }}@endif
                            @if($row?->billed_until && $row->charged()) · charged to {{ $row->billed_until->format('j M Y') }}@endif
                        </p>
                    </div>
                    <p class="text-xs text-gray-600">{{ $info['summary'] }}</p>
                    <div class="mt-2 grid grid-cols-2 gap-3 sm:grid-cols-4">
                        <div><label for="state-{{ $key }}" class="block text-xs font-medium text-gray-700">State</label>
                            <select id="state-{{ $key }}" name="features[{{ $key }}][state]" class="{{ $field }}">
                                @foreach(['off' => 'Off', 'on' => 'On', 'read_only' => 'Read-only'] as $value => $label)
                                    <option value="{{ $value }}" @selected($old('state', $row->state ?? 'off') === $value)>{{ $label }}</option>
                                @endforeach
                            </select></div>
                        @if($free)
                            <p class="self-end pb-2 text-sm text-gray-600 sm:col-span-3" data-free>Free: no price. Every connected business brings another one onto iruali.</p>
                        @else
                        <div><label for="price-{{ $key }}" class="block text-xs font-medium text-gray-700">Price (MVR, 0 = free)</label>
                            <input id="price-{{ $key }}" name="features[{{ $key }}][price]" type="number" min="0" step="0.01" inputmode="decimal" value="{{ $old('price', $row ? number_format((float) $row->price, 2, '.', '') : '0') }}" class="{{ $field }}"></div>
                        <div><label for="billing-{{ $key }}" class="block text-xs font-medium text-gray-700">Charged</label>
                            <select id="billing-{{ $key }}" name="features[{{ $key }}][billing]" class="{{ $field }}">
                                <option value="monthly" @selected($old('billing', $row->billing ?? 'monthly') === 'monthly')>Monthly</option>
                                <option value="one_time" @selected($old('billing', $row->billing ?? null) === 'one_time')>One time</option>
                            </select></div>
                        <div><label for="trial-{{ $key }}" class="block text-xs font-medium text-gray-700">Free until (trial)</label>
                            <input id="trial-{{ $key }}" name="features[{{ $key }}][trial_until]" type="date" value="{{ $old('trial_until', $row?->trial_until?->toDateString()) }}" class="{{ $field }}"></div>
                        @endif
                    </div>
                    @error("features.$key.price")<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                    <div class="mt-2"><label for="note-{{ $key }}" class="block text-xs font-medium text-gray-700">Note (staff only)</label>
                        <input id="note-{{ $key }}" name="features[{{ $key }}][note]" maxlength="255" value="{{ $old('note', $row?->note) }}" class="{{ $field }}"></div>
                </fieldset>
            @endforeach
            <div class="space-y-1 text-xs text-gray-600" data-form-help>
                <p>Prices include GST when iruali is GST-registered. The first charge is made on the day a feature is switched on, or the day after its trial ends. Changing or clearing a trial charges from that day on, never for the free days before.</p>
                <p>On is charged. Read-only (the shop sees and downloads everything, changes nothing) is not charged. Off is not charged, and stays read-only for {{ \App\Business\Billing\BusinessAccess::KEEP_DAYS }} days so the shop can download its records (Seller Terms).</p>
                <p>Switching a feature On while a fee is unpaid keeps it on for {{ (int) config('business.grace_days', 14) }} days from today; still unpaid then, it turns read-only again.</p>
                <p>People and businesses has no price: it is on with any paid feature on, and read-only with only Trade connections, which stays free.</p>
            </div>
            <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">Save features</button>
        </form>

        <section class="rounded-lg bg-white shadow" data-business-charges>
            <h2 class="border-b border-gray-100 px-4 py-3 text-base font-semibold text-gray-900">Charges</h2>
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50"><tr>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">Feature</th>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">Period</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">Amount</th>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">Status</th>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">Action</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($charges as $charge)
                        @php $inPayout = $charge->adjustment?->payout_id; @endphp
                        <tr data-charge="{{ $charge->id }}" data-charge-status="{{ $charge->status }}">
                            <td class="px-4 py-2">{{ $charge->name() }}</td>
                            <td class="px-4 py-2">{{ $charge->periodLabel() }}</td>
                            <td class="px-4 py-2 text-end">{{ \App\Support\Money::format((float) $charge->amount) }}@if((float) $charge->gst_amount > 0)<span class="block text-xs text-gray-500">GST {{ \App\Support\Money::format((float) $charge->gst_amount) }}</span>@endif</td>
                            <td class="px-4 py-2">
                                @if($charge->status === 'paid')
                                    Paid {{ $charge->paid_on?->format('j M Y') }} ({{ $charge->paid_by === 'payout' ? 'from '.$charge->reference : 'transfer'.($charge->reference ? ' '.$charge->reference : '') }})
                                    · <a href="{{ route('admin.business.charges.receipt', $charge) }}" class="text-primary-700 underline">Receipt {{ $charge->receipt_number }}</a>
                                @elseif($charge->status === 'due')
                                    Due{{ $inPayout ? ' · in payout #'.$inPayout : ' · next payout' }} · read-only after {{ $charge->lastDay()->format('j M Y') }}
                                @else
                                    {{ ucfirst($charge->status) }}
                                @endif
                            </td>
                            <td class="px-4 py-2">
                                @if($charge->status === 'due' && ! $inPayout)
                                    <form method="POST" action="{{ route('admin.business.charges.transfer', $charge) }}" class="flex flex-wrap items-center gap-1">
                                        @csrf
                                        <input name="reference" maxlength="100" placeholder="Transfer reference" aria-label="Transfer reference" class="min-h-11 w-40 rounded-lg border border-gray-300 px-2 text-sm">
                                        <button class="min-h-11 rounded-lg bg-primary-600 px-3 text-sm font-semibold text-white">Record transfer</button>
                                    </form>
                                    <div class="mt-1 flex gap-1">
                                        <form method="POST" action="{{ route('admin.business.charges.waive', $charge) }}" onsubmit="return confirm('Waive this charge? The shop does not pay it.')">@csrf<button class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm">Waive</button></form>
                                        <form method="POST" action="{{ route('admin.business.charges.void', $charge) }}" onsubmit="return confirm('Void this charge? Use this for a charge made in error. A one-time fee is charged again at the next run unless its price is set to 0 first.')">@csrf<button class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm">Void</button></form>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-4 py-3 text-gray-500">No charges yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </div>
</div>
@endsection
