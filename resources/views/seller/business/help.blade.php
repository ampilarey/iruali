@extends('layouts.app')

{{-- Seller Centre → Help → Business tools (docs/BUSINESS_TOOLS_BUILD.md, part 13): each feature in a few
     lines, in English and Dhivehi (the help pages follow the person's language). --}}
@section('title', __('Business tools help'))

@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Business tools help')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8" data-business-help>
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
        <section class="rounded-lg border border-primary-200 bg-primary-50 p-4 sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('A worked example: Catch N Go\'s month') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Two trips with the boat, fuel and ice bought from other boats, loins processed and sold to resorts on invoice, the crew paid their shares. Every step is on these pages.') }}</p>
        </section>
    </div>
</div>
@endsection
