{{-- Home page: travel eSIMs (docs/ESIM_PLAN.md), shown only while they are on sale. The owner's featured
     destinations as flags that slide sideways on a phone (the page itself never does), and one button. --}}
@if(\App\Services\Esim\EsimOrderService::selling())
@php
    $esimCodes = \App\Services\Esim\EsimCatalogue::featured();
    $esimPlaces = $esimCodes === [] ? collect() : \App\Models\EsimLocation::where('available', true)->whereIn('code', $esimCodes)->get()
        ->sortBy(fn ($l) => array_search($l->code, $esimCodes, true))->take(6)->values();
    $esimSale = \App\Services\Esim\EsimPricing::salePercent();
@endphp
<section class="overflow-hidden rounded-2xl bg-primary text-white" data-home-esim>
    <div class="p-6 lg:flex lg:items-center lg:gap-8 lg:p-10">
        <div class="min-w-0 flex-1">
            <p class="text-sm font-semibold uppercase tracking-wider text-white/80">{{ __('Travel eSIMs') }}</p>
            @if($esimSale > 0)
                <p class="mt-2"><span class="inline-block rounded-full bg-coral px-3 py-1 text-sm font-bold text-white">{{ __('Sale: up to :percent% off every plan', ['percent' => rtrim(rtrim(number_format($esimSale, 1), '0'), '.')]) }}</span></p>
            @endif
            <h2 class="mt-1 font-display text-2xl font-bold leading-tight lg:text-3xl">{{ __('Mobile data abroad, ready before you fly') }}</h2>
            <p class="mt-2 max-w-xl text-white/90">{{ __('No roaming bill and no SIM to swap: scan a QR code and you are online when you land. Plans for one country or a whole region.') }}</p>
            <a href="{{ route('esim') }}" class="mt-4 inline-flex min-h-12 items-center gap-2 rounded-lg bg-white px-6 font-semibold text-primary hover:bg-white/90" data-home-esim-button>{{ __('See eSIM plans') }}<x-icon name="arrow-right" class="w-4 h-4 rtl:rotate-180" /></a>
        </div>
        @if($esimPlaces->isNotEmpty())
            <div class="-mx-6 mt-5 flex gap-2 overflow-x-auto px-6 pb-1 scrollbar-hide lg:mx-0 lg:mt-0 lg:grid lg:w-80 lg:shrink-0 lg:grid-cols-3 lg:overflow-visible lg:px-0">
                @foreach($esimPlaces as $place)
                    <a href="{{ route('esim.show', strtolower($place->code)) }}" class="flex w-24 shrink-0 flex-col items-center rounded-xl bg-white/15 px-2 py-3 text-center hover:bg-white/25 lg:w-auto">
                        <span class="text-3xl leading-none" aria-hidden="true">{{ $place->flag() }}</span>
                        <span class="mt-2 block w-full truncate text-xs font-semibold">{{ $place->name }}</span>
                    </a>
                @endforeach
            </div>
        @endif
    </div>
</section>
@endif
