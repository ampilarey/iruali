@extends('layouts.app')

{{-- Business tools → an invoice (part 5): its lines, profit, what has been paid, share, remind, void --}}
@section('title', $doc->number)

@section('content')
@php
    $money = fn ($v) => \App\Support\Money::format(\App\Business\Support\Num::toInt((string) $v, 2) / 100);
    $qty = fn ($v) => \App\Business\Support\Num::plain(\App\Business\Support\Num::toInt((string) $v, 3), 3);
    // Only what the signed-in person's role may do (an accountant sees invoices read-only)
    $can = fn (string $route) => \App\Support\CurrentShop::can('seller.business.'.$route);
@endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => $doc->isOnline() ? __('Online sale :number', ['number' => $doc->number]) : __('Invoice :number', ['number' => $doc->number])])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @error('void')<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</p>@enderror
        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-invoice-card>
            <div class="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <p class="font-semibold text-gray-900">@if($doc->party_id)<a class="underline" href="{{ route('seller.business.people.show', $doc->party_id) }}">{{ $doc->party?->name }}</a>@else{{ __('Cash sale') }}@endif</p>
                    <p class="text-sm text-gray-600">{{ $doc->date->format('j M Y') }}@if($doc->due_date) · {{ __('Due :date', ['date' => $doc->due_date->format('j M Y')]) }}@endif</p>
                </div>
                <span class="rounded-full px-3 py-1 text-xs font-semibold {{ $doc->status === 'void' ? 'bg-gray-200 text-gray-700' : ($doc->openLaari() > 0 ? 'bg-amber-100 text-amber-900' : 'bg-green-100 text-green-800') }}" data-status>{{ $doc->status === 'void' ? __('Voided') : ($doc->openLaari() > 0 ? ($doc->isOnline() ? __(':amount owed by iruali until your payout', ['amount' => \App\Support\Money::format($doc->openLaari() / 100)]) : __(':amount to pay', ['amount' => \App\Support\Money::format($doc->openLaari() / 100)])) : __('Paid')) }}</span>
            </div>
            @if($doc->isOnline())
                @php $onlineOrder = $doc->sellerOrder?->order; @endphp
                <div class="mt-2 space-y-1 text-sm text-gray-700" data-online-sale>
                    <p><span class="me-1 rounded-full bg-primary-50 px-2 py-0.5 text-xs font-semibold text-primary-800">{{ __('Online') }}</span>{{ __('Customer: :name', ['name' => $onlineOrder?->customerName() ?? '—']) }}</p>
                    {{-- The order page only for a role that may open orders (not the sales role or the accountant) --}}
                    @if($onlineOrder && \App\Support\CurrentShop::can('seller.orders.show'))<p><a class="inline-flex min-h-11 items-center text-primary-700 underline" href="{{ route('seller.orders.show', $onlineOrder) }}">{{ __('Order :number', ['number' => $onlineOrder->order_number]) }}</a></p>
                    @elseif($onlineOrder)<p data-online-order>{{ __('Order :number', ['number' => $onlineOrder->order_number]) }}</p>@endif
                    <p class="text-gray-600">{{ __('A sale on iruali: it follows its order (a cancel or a return changes it by itself). iruali owes you the money until your payout.') }}</p>
                </div>
            @endif
            @if($doc->status === 'void')<p class="mt-2 text-sm text-gray-600">{{ __('Voided :date: :reason', ['date' => $doc->voided_at?->format('j M Y'), 'reason' => $doc->void_reason]) }}</p>@endif
            @if($doc->note && ! $doc->isOnline())<p class="mt-2 text-sm text-gray-600">{{ $doc->note }}</p>@endif
            @if($doc->customer_status)<p class="mt-2 text-sm {{ $doc->customer_status === 'confirmed' ? 'text-green-700' : 'text-red-700' }}" data-customer-answer>{{ $doc->customer_status === 'confirmed' ? __('The customer confirmed it.') : __('The customer questioned it: :note', ['note' => $doc->customer_note]) }}</p>@endif
        </section>

        <section class="rounded-lg bg-white shadow">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50"><tr>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('What') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Quantity') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Price') }}</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Total') }}</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @foreach($doc->lines as $line)
                        <tr><td class="px-4 py-2">{{ $line->description }}</td><td class="px-4 py-2 text-end">{{ $qty($line->quantity) }} {{ $line->unit }}</td><td class="px-4 py-2 text-end">{{ $money($line->unit_price) }}</td><td class="px-4 py-2 text-end">{{ $money($line->line_total) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <dl class="space-y-1 border-t border-gray-100 px-4 py-3 text-sm sm:px-6">
                @if((float) $doc->gst > 0)
                    <div class="flex justify-between"><dt>{{ __('Before GST') }}</dt><dd>{{ $money($doc->subtotal) }}</dd></div>
                    <div class="flex justify-between"><dt>{{ __('GST') }}</dt><dd>{{ $money($doc->gst) }}</dd></div>
                @endif
                @if($doc->isOnline())
                    @php $sold = \App\Business\Support\Num::toInt((string) $doc->subtotal, 2) + \App\Business\Support\Num::toInt((string) $doc->gst, 2); @endphp
                    <div class="flex justify-between"><dt>{{ __('The customer paid') }}</dt><dd>{{ \App\Support\Money::format($sold / 100) }}</dd></div>
                    <div class="flex justify-between"><dt>{{ __('iruali commission') }}</dt><dd data-commission>{{ \App\Support\Money::format(-($sold - $doc->totalLaari()) / 100) }}</dd></div>
                    <div class="flex justify-between font-semibold"><dt>{{ __('Owed by iruali') }}</dt><dd data-total>{{ $money($doc->total) }}</dd></div>
                @else
                    <div class="flex justify-between font-semibold"><dt>{{ __('Total') }}</dt><dd data-total>{{ $money($doc->total) }}</dd></div>
                @endif
                <div class="flex justify-between"><dt>{{ __('Paid') }}</dt><dd data-paid>{{ $money($doc->paid) }}</dd></div>
                <div class="flex justify-between gap-3 text-gray-600"><dt>{{ __('Profit') }} <span class="block text-xs">{{ (float) $doc->gst > 0 ? __('Price before GST less what the stock cost') : __('The price less what the stock cost') }}</span></dt><dd class="whitespace-nowrap" data-profit="{{ $profit }}">{{ \App\Support\Money::format($profit / 100) }}</dd></div>
            </dl>
        </section>

        @if($doc->payments->isNotEmpty())
            <section class="rounded-lg bg-white p-4 shadow sm:p-6">
                <h2 class="text-base font-semibold text-gray-900">{{ __('Payments') }}</h2>
                <ul class="mt-2 divide-y divide-gray-100 text-sm">
                    @foreach($doc->payments as $share)
                        <li class="flex flex-wrap items-center justify-between gap-2 py-2">
                            <span>{{ $share->payment?->date->format('j M Y') }} · {{ $money($share->amount) }}@if($share->payment && $share->payment->amountLaari() !== \App\Business\Support\Num::toInt((string) $share->amount, 2)) <span class="text-xs text-gray-500">({{ __('of :amount', ['amount' => $money($share->payment->amount)]) }})</span>@endif</span>
                            @if($share->payment && ! $share->payment->voided_at && ! $doc->isOnline() && $can('customer-payments.void'))
                                <form method="POST" action="{{ route('seller.business.customer-payments.void', $share->payment_id) }}">@csrf
                                    <button type="submit" class="min-h-11 px-2 text-sm font-semibold text-red-700" onclick="return confirm(@js(__('Undo this payment?')))">{{ __('Undo') }}</button>
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <div class="flex flex-wrap gap-2">
            <a href="{{ route('seller.business.invoices.print', $doc) }}" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700">{{ __('Print') }}</a>
            @if($shareUrl)
                <button type="button" data-copy="{{ $shareUrl }}" class="min-h-11 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700">{{ __('Copy the link for the customer') }}</button>
            @endif
            @if($doc->status === 'posted' && $doc->party_id && $doc->openLaari() > 0 && ! $doc->isOnline() && $can('customer-payments.create'))
                <a href="{{ route('seller.business.customer-payments.create', ['party' => $doc->party_id]) }}" class="inline-flex min-h-11 items-center rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Record a payment') }}</a>
            @endif
            @if($whatsApp)
                <a href="{{ $whatsApp }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700">{{ __('Remind on WhatsApp') }}</a>
            @endif
        </div>
        @if($doc->status === 'posted' && ! $doc->isOnline() && $can('invoices.void'))
            <details class="rounded-lg bg-white p-4 shadow sm:p-6">
                <summary class="min-h-11 cursor-pointer py-2 text-sm font-semibold text-red-700">{{ __('Void this invoice') }}</summary>
                <form method="POST" action="{{ route('seller.business.invoices.void', $doc) }}" class="mt-2 space-y-2" data-void>
                    @csrf
                    <p class="text-sm text-gray-600">{{ __('The stock comes back at what it cost when it left, and the debt is cleared. What was paid stays with the customer as credit. The number stays used.') }}</p>
                    <label for="reason" class="block text-sm font-medium text-gray-700">{{ __('Why') }}</label>
                    <input id="reason" name="reason" required maxlength="200" class="block w-full min-h-11 rounded-lg border border-gray-300 px-3 text-sm">
                    <button type="submit" class="min-h-11 rounded-lg border border-red-300 px-4 text-sm font-semibold text-red-700">{{ __('Void') }}</button>
                </form>
            </details>
        @endif
    </div>
</div>
<script @nonce>
    document.querySelectorAll('[data-copy]').forEach(function (b) {
        b.addEventListener('click', function () {
            if (navigator.clipboard) { navigator.clipboard.writeText(b.dataset.copy).then(function () { b.textContent = @json(__('Copied')); }); }
        });
    });
</script>
@endsection
