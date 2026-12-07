@extends('layouts.app')

@section('title', __('Travel eSIMs').' - iruali')
@section('share_description', __('Buy a travel eSIM before you fly and get online the moment you land. Set up in minutes, no SIM card to swap.'))

@section('content')
{{-- Phone first: a hero with the two things people come back for, the owner's featured destinations and the
     multi-country plans as rows that slide sideways (the page itself never does), then every country with a search box. --}}
@if($preview)
    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 pt-4">
        <div class="rounded-lg border border-sun bg-sun-soft px-4 py-3 text-sm text-sun-ink">Preview: eSIMs are not on sale yet. Only admins see this page (Admin → Travel eSIMs → "Sell eSIMs to customers").</div>
    </div>
@endif

<section class="bg-primary text-white" data-esim-hero>
    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-8 lg:py-12">
        <p class="text-sm font-semibold uppercase tracking-wider text-white/80">{{ __('Travel eSIMs') }}</p>
        @if(($sale = \App\Services\Esim\EsimPricing::salePercent()) > 0)
            <p class="mt-2"><span class="inline-block rounded-full bg-coral px-3 py-1 text-sm font-bold text-white" data-esim-sale>{{ __('Sale: up to :percent% off every plan', ['percent' => rtrim(rtrim(number_format($sale, 1), '0'), '.')]) }}</span></p>
        @endif
        <h1 class="mt-1 text-3xl font-bold leading-tight lg:text-4xl">{{ __('Mobile data abroad, ready before you fly') }}</h1>
        <p class="mt-3 max-w-2xl text-white/90">{{ \App\Services\Esim\EsimOrderService::payWith() === \App\Services\ManualPaymentService::TRANSFER ? __('Choose where you are going, pick a plan, and get your QR code once your bank transfer is confirmed.') : __('Choose where you are going, pick a plan, and get your QR code as soon as you pay.') }}</p>
        <div class="mt-5 flex flex-wrap gap-2 text-sm font-semibold">
            <a href="#esim-how" class="inline-flex min-h-11 items-center gap-1.5 rounded-full bg-white/15 px-4 hover:bg-white/25"><x-icon name="help" class="w-4 h-4" />{{ __('How it works') }}</a>
            <x-share-button :url="route('esim')" :title="__('Travel eSIMs').' · iruali'" :text="__('Mobile data abroad, ready before you fly').' – iruali'" data-share-esim />
            <a href="{{ route('account.esims') }}" class="inline-flex min-h-11 items-center gap-1.5 rounded-full bg-white/15 px-4 hover:bg-white/25"><x-icon name="phone" class="w-4 h-4" />{{ __('My eSIMs & top up') }}</a>
        </div>
    </div>
</section>

<div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-6 lg:py-8 space-y-10">
    @if($featured->isNotEmpty())
        <section data-esim-featured>
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">{{ __('Featured') }}</p>
            <h2 class="text-xl font-bold text-dark">{{ __('Popular destinations') }}</h2>
            <div class="mt-3 -mx-4 flex snap-x scroll-px-4 gap-3 overflow-x-auto px-4 pb-2 sm:mx-0 sm:grid sm:grid-cols-4 sm:overflow-visible sm:px-0">
                @foreach($featured as $location)
                    <a href="{{ route('esim.show', strtolower($location->code)) }}" class="flex w-40 shrink-0 snap-start flex-col items-center rounded-2xl border border-gray-200 bg-white p-4 text-center shadow-sm hover:border-primary hover:shadow sm:w-auto">
                        <span class="text-5xl leading-none" aria-hidden="true">{{ $location->flag() }}</span>
                        <span class="mt-3 block font-semibold text-dark">{{ $location->name }}</span>
                        <span class="mt-2 inline-flex items-center gap-1 text-sm font-semibold text-primary">{{ __('View plans') }}<x-icon name="arrow-right" class="w-4 h-4 rtl:rotate-180" /></span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if($regions->isNotEmpty())
        <section data-esim-regions>
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">{{ __('Several countries on one eSIM') }}</p>
            <h2 class="text-xl font-bold text-dark">{{ __('Regional & global') }}</h2>
            <div class="mt-3 -mx-4 flex snap-x scroll-px-4 gap-3 overflow-x-auto px-4 pb-2 sm:mx-0 sm:grid sm:grid-cols-3 sm:overflow-visible sm:px-0 lg:grid-cols-4">
                @foreach($regions as $location)
                    <a href="{{ route('esim.show', strtolower($location->code)) }}" class="flex w-44 shrink-0 snap-start flex-col rounded-2xl bg-dark p-4 text-white shadow-sm hover:opacity-90 sm:w-auto">
                        <x-icon name="globe" class="w-8 h-8 text-white/80" />
                        <span class="mt-3 block font-semibold">{{ $location->name }}</span>
                        @if($location->countries)<span class="mt-1 block text-xs uppercase tracking-wider text-white/70">{{ trans_choice(':count country|:count countries', count($location->countries), ['count' => count($location->countries)]) }}</span>@endif
                        <span class="mt-3 inline-flex items-center gap-1 text-sm font-semibold">{{ __('View plans') }}<x-icon name="arrow-right" class="w-4 h-4 rtl:rotate-180" /></span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <section data-esim-all>
        <h2 class="text-xl font-bold text-dark">{{ __('All destinations') }}</h2>
        <p class="text-sm text-gray-500">{{ trans_choice(':count country|:count countries', $countries->count(), ['count' => $countries->count()]) }}</p>
        <label class="relative mt-3 block"><span class="sr-only">{{ __('Search destinations') }}</span>
            <x-icon name="search" class="pointer-events-none absolute start-3 top-1/2 h-5 w-5 -translate-y-1/2 text-gray-400" />
            <input type="search" data-esim-search placeholder="{{ __('Search destinations') }}" class="w-full rounded-xl border border-gray-300 py-3 pe-3 ps-10"></label>
        <ul class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3" data-esim-list>
            @foreach($countries as $location)
                <li data-name="{{ mb_strtolower($location->name) }}">
                    <a href="{{ route('esim.show', strtolower($location->code)) }}" class="flex min-h-12 items-center gap-3 rounded-xl border border-gray-200 bg-white px-3 py-2 hover:border-primary">
                        <span class="text-2xl leading-none" aria-hidden="true">{{ $location->flag() }}</span>
                        <span class="min-w-0 flex-1 truncate font-medium text-dark">{{ $location->name }}</span>
                        <x-icon name="chevron-right" class="h-4 w-4 shrink-0 text-gray-400 rtl:rotate-180" />
                    </a>
                </li>
            @endforeach
        </ul>
        {{-- With JavaScript only the first few show until "Show all" is pressed; a search always looks through every country --}}
        <button type="button" data-esim-more class="mt-3 hidden min-h-12 w-full rounded-xl border border-gray-300 bg-white px-4 font-semibold text-primary hover:border-primary">{{ __('Show all :count countries', ['count' => $countries->count()]) }}</button>
        <p class="mt-3 hidden text-sm text-gray-500" data-esim-none>{{ __('No destination matches your search.') }}</p>
    </section>

    <section id="esim-how" class="scroll-mt-24 rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
        <h2 class="text-xl font-bold text-dark">{{ __('How it works') }}</h2>
        <ol class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach([
                [__('Choose'), __('Pick your destination and a plan.')],
                ...(\App\Services\Esim\EsimOrderService::payWith() === \App\Services\ManualPaymentService::TRANSFER ? [
                    [__('Pay'), __('By bank transfer: upload the slip on your order page.')],
                    [__('Get your QR code'), __('On your order page and by email, once we have confirmed your transfer.')],
                ] : [
                    [__('Pay'), __('By card, on Bank of Maldives\' secure page.')],
                    [__('Get your QR code'), __('On your order page and by email, usually within a minute.')],
                ]),
                [__('Install'), __('Scan the QR code on Wi-Fi. Add more data later from My eSIMs.')],
            ] as $i => [$title, $text])
                <li class="flex gap-3">
                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-primary text-sm font-bold text-white">{{ $i + 1 }}</span>
                    <span><span class="block font-semibold text-dark">{{ $title }}</span><span class="block text-sm text-gray-600">{{ $text }}</span></span>
                </li>
            @endforeach
        </ol>
        <div class="mt-5 rounded-xl bg-gray-50 p-4 text-sm text-gray-700">
            <p class="font-semibold text-dark">{{ __('Does your phone support eSIM?') }}</p>
            <p class="mt-1">{{ __('Your phone must support eSIM and must not be locked to one operator. Dial *#06#: if you see an EID number, your phone supports eSIM.') }}</p>
            <details class="mt-2" data-esim-phones>
                <summary class="cursor-pointer font-semibold text-primary">{{ __('Phones that usually support eSIM') }}</summary>
                <ul class="mt-2 list-disc space-y-1 ps-5">
                    <li><span dir="ltr">iPhone XS, XR</span> {{ __('and newer') }} <span dir="ltr">(iPhone SE 2020+)</span></li>
                    <li><span dir="ltr">Samsung Galaxy S20</span> {{ __('and newer') }}, <span dir="ltr">Z Fold / Z Flip, Note 20</span>; <span dir="ltr">A54, A55</span> {{ __('and some other recent A models') }}</li>
                    <li><span dir="ltr">Google Pixel 3</span> {{ __('and newer') }}</li>
                    <li><span dir="ltr">Xiaomi 12T Pro, 13</span> {{ __('and newer') }}; <span dir="ltr">OPPO Find X3 Pro, Find X5</span> {{ __('and newer') }}; <span dir="ltr">Huawei P40, P40 Pro</span></li>
                    <li><span dir="ltr">iPad (Wi-Fi + Cellular)</span>: <span dir="ltr">iPad Pro 2018+, Air 3+, mini 5+, iPad 7+</span></li>
                </ul>
                <p class="mt-2 text-xs text-gray-500">{{ __('Phones made for some markets (mainland China, Hong Kong and some dual-SIM models) have no eSIM even when the model is on this list. The *#06# check on your own phone is what counts.') }}</p>
            </details>
            <p class="mt-1">{{ __('These plans are for mobile data only: no calls or SMS on the eSIM. Keep your usual SIM in for calls.') }} {{ __('Calls work through WhatsApp, Viber and similar apps.') }}</p>
        </div>
    </section>
</div>
<script @nonce>
(function () {
    var input = document.querySelector('[data-esim-search]'), none = document.querySelector('[data-esim-none]'), more = document.querySelector('[data-esim-more]');
    if (!input) return;
    var rows = Array.prototype.slice.call(document.querySelectorAll('[data-esim-list] li')), first = 8, all = rows.length <= first;
    function draw() {
        var q = input.value.trim().toLowerCase(), shown = 0;
        rows.forEach(function (li, i) {
            var hit = q ? li.dataset.name.indexOf(q) !== -1 : (all || i < first);
            li.classList.toggle('hidden', !hit);
            if (hit) shown++;
        });
        none.classList.toggle('hidden', shown > 0);
        more.classList.toggle('hidden', all || q !== '');
    }
    input.addEventListener('input', draw);
    more.addEventListener('click', function () { all = true; draw(); });
    draw();
})();
</script>
@endsection
