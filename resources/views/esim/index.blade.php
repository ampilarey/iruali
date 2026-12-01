@extends('layouts.app')

@section('title', __('Travel eSIMs').' - iruali')

@section('content')
<div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 py-6 lg:py-8 space-y-8">
    @if($preview)
        <div class="rounded-lg border border-sun bg-sun-soft px-4 py-3 text-sm text-sun-ink">Preview: eSIMs are not on sale yet. Only admins see this page (Admin → Travel eSIMs → "Sell eSIMs to customers").</div>
    @endif

    <header>
        <h1 class="text-3xl font-bold text-dark">{{ __('Travel eSIMs') }}</h1>
        <p class="mt-2 text-gray-600">{{ __('Mobile data abroad without changing your SIM. Choose where you are going, pick a plan, and get your QR code as soon as you pay.') }}</p>
        <p class="mt-2 text-sm text-gray-500">{{ __('Your phone must support eSIM and must not be locked to one operator. Dial *#06#: if you see an EID number, your phone supports eSIM.') }}</p>
    </header>

    @if($featured->isNotEmpty())
        <section>
            <h2 class="text-lg font-semibold text-dark mb-3">{{ __('Popular destinations') }}</h2>
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                @foreach($featured as $location)
                    <a href="{{ route('esim.show', strtolower($location->code)) }}" class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm hover:border-primary hover:shadow">
                        <span class="block text-xs font-semibold uppercase tracking-wider text-primary" dir="ltr">{{ $location->code }}</span>
                        <span class="mt-1 block font-semibold text-dark">{{ $location->name }}</span>
                        <span class="mt-2 block text-sm text-primary">{{ __('View plans') }}</span>
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    @if($regions->isNotEmpty())
        <section>
            <h2 class="text-lg font-semibold text-dark mb-3">{{ __('Several countries on one eSIM') }}</h2>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                @foreach($regions as $location)
                    <a href="{{ route('esim.show', strtolower($location->code)) }}" class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm hover:border-primary hover:shadow">
                        <span class="block font-semibold text-dark">{{ $location->name }}</span>
                        @if($location->countries)<span class="mt-1 block text-xs text-gray-500">{{ trans_choice(':count country|:count countries', count($location->countries), ['count' => count($location->countries)]) }}</span>@endif
                    </a>
                @endforeach
            </div>
        </section>
    @endif

    <section>
        <div class="flex flex-wrap items-end justify-between gap-3 mb-3">
            <h2 class="text-lg font-semibold text-dark">{{ __('All destinations') }}</h2>
            <label class="w-full sm:w-64"><span class="sr-only">{{ __('Search destinations') }}</span>
                <input type="search" data-esim-search placeholder="{{ __('Search destinations') }}" class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm"></label>
        </div>
        <ul class="grid grid-cols-2 gap-x-4 gap-y-1 sm:grid-cols-3 lg:grid-cols-4" data-esim-list>
            @foreach($countries as $location)
                <li data-name="{{ mb_strtolower($location->name) }}"><a href="{{ route('esim.show', strtolower($location->code)) }}" class="block rounded px-2 py-2 text-sm text-gray-800 hover:bg-gray-50 hover:text-primary">{{ $location->name }}</a></li>
            @endforeach
        </ul>
        <p class="mt-3 hidden text-sm text-gray-500" data-esim-none>{{ __('No destination matches your search.') }}</p>
    </section>
</div>
<script @nonce>
(function () {
    var input = document.querySelector('[data-esim-search]'), none = document.querySelector('[data-esim-none]');
    if (!input) return;
    input.addEventListener('input', function () {
        var q = input.value.trim().toLowerCase(), shown = 0;
        document.querySelectorAll('[data-esim-list] li').forEach(function (li) {
            var hit = li.dataset.name.indexOf(q) !== -1;
            li.classList.toggle('hidden', !hit);
            if (hit) shown++;
        });
        none.classList.toggle('hidden', shown > 0);
    });
})();
</script>
@endsection
