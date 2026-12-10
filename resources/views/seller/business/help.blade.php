@extends('layouts.app')

{{-- Seller Centre → Help → Business tools (docs/BUSINESS_TOOLS_BUILD.md, part 13): each tool explained, with worked
     examples in figures for a boat, a farm and a shop (App\Business\Support\HelpGuide), in English and Dhivehi (the
     help pages follow the person's language, right-to-left in Dhivehi like the other guides). --}}
@section('title', __('Business tools help'))

@php
    $tools = \App\Business\Support\HelpGuide::tools();
    $chosen = isset($tools[$feature ?? '']) ? $feature : null;
    $helpShop = \App\Support\CurrentShop::get();
    $kind = \App\Business\Support\BusinessContext::for($helpShop, fn () => \App\Business\Models\Setting::current()?->kind) ?? 'fishing';
    $card = 'rounded-lg bg-white p-4 shadow sm:p-6';
    // "Open it" only for a tool the shop has and the person's role opens
    $opens = fn (string $key) => \App\Business\Billing\BusinessAccess::readable($helpShop, $key) && \App\Support\CurrentShop::can(\App\Business\Support\HelpGuide::PAGES[$key]);
@endphp

@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Business tools help')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8" data-business-help>
        <nav class="flex flex-wrap gap-2 text-sm" aria-label="{{ __('Business tools help') }}">
            <a href="{{ route('seller.help.business') }}" class="inline-flex min-h-11 items-center rounded-lg px-3 font-semibold {{ $chosen ? 'border border-gray-300 bg-white text-gray-700' : 'bg-gray-900 text-white' }}" @if(! $chosen) aria-current="page" @endif>{{ __('All Business tools help') }}</a>
            @foreach($tools as $key => $tool)
                <a href="{{ route('seller.help.business', ['feature' => $key]) }}" class="inline-flex min-h-11 items-center rounded-lg px-3 font-semibold {{ $chosen === $key ? 'bg-gray-900 text-white' : 'border border-gray-300 bg-white text-gray-700' }}" @if($chosen === $key) aria-current="page" @endif>{{ $tool['title'] }}</a>
            @endforeach
        </nav>
        @if($chosen)
            @php $tool = $tools[$chosen]; @endphp
            <article class="{{ $card }} space-y-4" data-help-feature="{{ $chosen }}">
                <div>
                    <h2 class="text-lg font-semibold text-gray-900">{{ $tool['title'] }}</h2>
                    <p class="mt-1 text-sm text-gray-700">{{ $tool['intro'] }}</p>
                </div>
                <section data-help-how>
                    <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">{{ __('How it works') }}</h3>
                    <ol class="mt-1 list-decimal space-y-1 ps-5 text-sm text-gray-700">@foreach($tool['how'] as $step)<li>{{ $step }}</li>@endforeach</ol>
                </section>
                <section>
                    <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">{{ __('Worked examples') }}</h3>
                    <ul class="mt-1 space-y-2 text-sm text-gray-700">@foreach($tool['examples'] as $example)<li class="rounded-lg bg-gray-50 px-3 py-2" data-help-example>{{ $example }}</li>@endforeach</ul>
                </section>
                @if($tool['notes'] !== [])
                    <section>
                        <h3 class="text-sm font-semibold uppercase tracking-wide text-gray-500">{{ __('Good to know') }}</h3>
                        <ul class="mt-1 list-disc space-y-1 ps-5 text-sm text-gray-700">@foreach($tool['notes'] as $note)<li>{{ $note }}</li>@endforeach</ul>
                    </section>
                @endif
                @if($opens($chosen))
                    <a href="{{ route(\App\Business\Support\HelpGuide::PAGES[$chosen]) }}" class="inline-flex min-h-11 items-center rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white" data-help-open>{{ __('Open :tool', ['tool' => $tool['title']]) }}</a>
                @endif
            </article>
        @else
        <section class="{{ $card }}">
            <h2 class="text-base font-semibold text-gray-900">{{ __('Getting started') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Ask iruali to switch on the tools you need (Seller Centre → Business tools). Then pick your kind of business once: the pages use its words (trip, harvest or job).') }}</p>
        </section>
        @foreach($tools as $key => $tool)
            <section class="{{ $card }}" data-help-summary="{{ $key }}">
                <h2 class="text-base font-semibold text-gray-900">{{ $tool['title'] }}</h2>
                <p class="mt-1 text-sm text-gray-700">{{ $tool['summary'] }}</p>
                <a href="{{ route('seller.help.business', ['feature' => $key]) }}" class="mt-1 inline-flex min-h-11 items-center text-sm font-semibold text-primary-700 underline">{{ __('How it works, with examples') }}</a>
            </section>
        @endforeach
        <section class="{{ $card }}" data-help-telegram>
            <h2 class="text-base font-semibold text-gray-900">{{ __('On Telegram') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Use the buttons in your shop\'s Telegram chat. Each one asks one thing at a time and saves only when you press Confirm; Cancel leaves nothing. You see the buttons of the tools your shop has and your role may use.') }}</p>
            <ul class="mt-2 divide-y divide-gray-100 text-sm">
                @foreach(\App\Business\Support\HelpGuide::telegram($kind) as $button)
                    <li class="py-2" data-telegram-button><span class="font-semibold text-gray-900">{{ $button['label'] }}</span>@if($button['does'] !== '') <span class="text-gray-700">· {{ $button['does'] }}</span>@endif</li>
                @endforeach
            </ul>
            @php
                $otherKinds = array_values(array_diff(['fishing', 'farming'], [$kind]));
                $otherWords = collect($otherKinds)->map(fn (string $other) => implode(', ', array_keys(\App\Services\Telegram\TelegramMenu::tripButtons($other))))->implode('; ');
            @endphp
            <p class="mt-2 text-sm text-gray-600">{{ __('The trip buttons use your kind of business\'s words; other kinds see their own: :buttons.', ['buttons' => $otherWords]) }}</p>
        </section>
        <section class="{{ $card }}" data-help-fees>
            <h2 class="text-base font-semibold text-gray-900">{{ __('Fees and read-only') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Each tool\'s fee comes off your next payout. If a fee stays unpaid after its due day, that tool turns read-only: you can still see and download everything in it, but not add or change anything until the fee is paid. Nothing is deleted.') }}</p>
        </section>
        <section class="{{ $card }}">
            <h2 class="text-base font-semibold text-gray-900">{{ __('Your records') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Your records are yours. Download everything at any time from the Books page, even when a feature is read-only.') }}</p>
            <p class="mt-1 text-sm text-gray-700">{{ __('If a tool is switched off, or your shop closes, you can still see and download your records for 90 days. A closed shop finds them in My Account → Business records.') }}</p>
        </section>
        @endif
        <section class="rounded-lg border border-primary-200 bg-primary-50 p-4 sm:p-6">
            <h2 class="text-base font-semibold text-gray-900">{{ __('A worked example: Catch N Go\'s month') }}</h2>
            <p class="mt-1 text-sm text-gray-700">{{ __('Two trips with the boat, fuel and ice bought from other boats, loins processed and sold to resorts on invoice, the crew paid their shares. Every step is on these pages.') }}</p>
        </section>
    </div>
</div>
@endsection
