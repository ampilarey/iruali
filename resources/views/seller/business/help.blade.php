@extends('layouts.app')

{{-- Seller Centre → Help → Business tools (docs/BUSINESS_TOOLS_BUILD.md, part 13): each feature in a few
     lines, in English and Dhivehi (the help pages follow the person's language). --}}
@section('title', __('Business tools help'))

@php
    // One page per tool (?feature=), each with an example for a boat, a farm and a shop
    $examples = [
        'people' => [__('People and the books'), [__('A boat: the ice plant and the fuel shed as suppliers, the crew as workers, the resorts as customers.'), __('A farm: the seed seller and the boat that carries the crop, the workers, the shops that buy.'), __('A shop: the wholesalers in Malé, the cafés that buy on account, the staff.')]],
        'stock' => [__('Stock'), [__('A boat: ice in kg, bait in kg, fuel in litres; count the ice store every Friday.'), __('A farm: seedlings by the tray, fertiliser by the bag, chillies by the kg.'), __('A shop: rice by the bag, oil by the litre; a low-stock alert when it is time to order.')]],
        'buying' => [__('Buying'), [__('A boat: 2 tons of ice owed to the ice plant, paid at the end of the month.'), __('A farm: seeds paid in cash, fertiliser owed and paid in two parts.'), __('A shop: a wholesaler\'s bill with GST, paid by transfer.')]],
        'selling' => [__('Selling on invoice'), [__('A boat: frozen loins to a resort, due in 30 days, reminded once when late.'), __('A farm: watermelons to a shop in Malé, half paid now.'), __('A shop: a café\'s weekly order on account, one statement a month.')]],
        'money' => [__('Money and reports'), [__('A boat: fuel and food as expenses with photos of the receipts; this month\'s profit.'), __('A farm: water and transport costs, cash moved to the bank.'), __('A shop: rent and electricity, the GST report for MIRA.')]],
        'trips' => [__('Trips and shares'), [__('A boat: the boat takes 2 shares, the captain 2, each crew member 1; the owner carries a loss.'), __('A farm: a harvest shared between the field and the workers who picked it.'), __('A shop: a catering job shared by the people who worked on it.')]],
        'processing' => [__('Processing'), [__('A boat: 100 kg of tuna into 55 kg of loins and 15 kg of flakes.'), __('A farm: chillies dried into chilli powder.'), __('A shop: a big bag of rice into 1 kg packs.')]],
        'staff' => [__('Workers and pay'), [__('A boat: an advance to a crew member before the season, taken from the next wages.'), __('A farm: daily wages for pickers, paid each Thursday.'), __('A shop: monthly wages, a bonus at Eid, a deduction for a broken scale.')]],
        'connections' => [__('Trade connections'), [__('A boat linked to the resort it supplies: invoices arrive as their bills.'), __('A farm linked to the shop that buys its crop: both see the same balance.'), __('A shop linked to its wholesaler: payments are confirmed on both sides.')]],
    ];
    $chosen = isset($examples[$feature ?? '']) ? $feature : null;
@endphp

@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Business tools help')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8" data-business-help>
        <nav class="flex flex-wrap gap-2 text-sm" aria-label="{{ __('Business tools help') }}">
            <a href="{{ route('seller.help.business') }}" class="inline-flex min-h-11 items-center rounded-lg px-3 font-semibold {{ $chosen ? 'border border-gray-300 bg-white text-gray-700' : 'bg-gray-900 text-white' }}">{{ __('All Business tools help') }}</a>
            @foreach($examples as $key => [$title])
                <a href="{{ route('seller.help.business', ['feature' => $key]) }}" class="inline-flex min-h-11 items-center rounded-lg px-3 font-semibold {{ $chosen === $key ? 'bg-gray-900 text-white' : 'border border-gray-300 bg-white text-gray-700' }}">{{ $title }}</a>
            @endforeach
        </nav>
        @if($chosen)
            <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-help-feature="{{ $chosen }}">
                <h2 class="text-lg font-semibold text-gray-900">{{ $examples[$chosen][0] }}</h2>
                <h3 class="mt-3 text-sm font-semibold uppercase tracking-wide text-gray-500">{{ __('Examples') }}</h3>
                <ul class="mt-1 list-disc space-y-1 ps-5 text-sm text-gray-700">@foreach($examples[$chosen][1] as $example)<li>{{ $example }}</li>@endforeach</ul>
            </section>
        @else
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('Getting started') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Ask iruali to switch on the tools you need (Seller Centre → Business tools). Then pick your kind of business once: the pages use its words (trip, harvest or job).') }}</p>
        </section>
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('People and the books') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Add your suppliers, customers and workers once. Everything you buy, sell, pay or receive is written in the books for you; a person\'s statement shows what they owe or are owed.') }}</p>
        </section>
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('Stock') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Each item in its own unit (kg, litre, piece, bunch). Every movement is kept. Count what is really there from time to time: only the differences change your stock.') }}</p>
        </section>
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('Buying') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Enter a purchase with the price you paid this time. Pay now or owe it; pay a supplier later in parts. "What I owe" lists every supplier, the late ones first.') }}</p>
        </section>
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('Selling on invoice') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('An invoice for sales outside the storefront: print it or send the link. Remind customers who are late by SMS (once a week at most) or WhatsApp.') }}</p>
        </section>
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('Money and reports') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Expenses with a photo of the receipt, cash and bank, money moved between them. Profit, what you own and owe, and an export for your accountant, for any period.') }}</p>
        </section>
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('Trips and shares') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('A boat: who went, the fuel and ice, the catch at this trip\'s price. Settling shares the profit by units (the boat takes its shares too). A farm does the same with a harvest.') }}</p>
        </section>
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('Processing') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Whole fish in, loins and flakes out: the cost is spread over what came out, and the page shows the yield.') }}</p>
        </section>
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('On Telegram') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Use the buttons in your shop\'s Telegram chat: Bought, Sold, Paid a supplier, Got paid, Expense and Count. Each asks one thing at a time and saves only when you press Confirm.') }}</p>
        </section>
        <section class="rounded-lg bg-white p-4 shadow sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('Your records') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Your records are yours. Download everything at any time from the Books page, even when a feature is read-only.') }}</p>
        </section>
        @endif
        <section class="rounded-lg border border-primary-200 bg-primary-50 p-4 sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('A worked example: Catch N Go\'s month') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Two trips with the boat, fuel and ice bought from other boats, loins processed and sold to resorts on invoice, the crew paid their shares. Every step is on these pages.') }}</p>
        </section>
    </div>
</div>
@endsection
