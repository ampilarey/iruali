@extends('layouts.admin')

@section('content')
@php
    $maxRevenue = max($months->max('revenue'), 1);
    $statusColors = [
        'pending' => 'bg-yellow-400', 'processing' => 'bg-blue-500', 'shipped' => 'bg-purple-500', 'out_for_delivery' => 'bg-indigo-500',
        'delivered' => 'bg-green-500', 'cancelled' => 'bg-red-500',
    ];
    $totalOrders = max($ordersByStatus->sum(), 1);
@endphp
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    <div class="bg-white shadow">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-wrap items-center justify-between gap-2 py-3 lg:py-4">
                <div class="flex items-center">
                    <h1 class="text-xl font-bold text-gray-900 lg:text-2xl">Analytics</h1>
                </div>
                <div class="flex items-center">
                </div>
            </div>
        </div>
    </div>

    <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8 space-y-6">
        {{-- Visitors: iruali's own count (VisitorStats), no Google needed --}}
        @php
            $visitorMax = max($visitors['daily']->max('visitors'), 1);
            $sourceTotal = max($visitors['sources']->sum('visitors'), 1);
            $deviceTotal = max($visitors['devices']->sum(), 1);
            $rangeLabel = [1 => 'Today', 7 => 'Last 7 days', 30 => 'Last 30 days'][$visitors['days']];
        @endphp
        <section class="rounded-lg bg-white shadow" id="visitors" data-visitors>
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-gray-100 px-4 py-3 sm:px-6">
                <h2 class="text-base font-semibold text-gray-900 sm:text-lg">Visitors</h2>
                <nav class="flex gap-1 text-sm" aria-label="Visitor period">
                    @foreach([1 => 'Today', 7 => '7 days', 30 => '30 days'] as $n => $label)
                        <a href="{{ route('admin.analytics', ['visitors' => $n]) }}#visitors" class="inline-flex min-h-11 items-center rounded-lg px-3 {{ $visitors['days'] === $n ? 'bg-primary-600 font-semibold text-white' : 'text-gray-700 hover:bg-gray-100' }}" @if($visitors['days'] === $n) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
            </div>
            <div class="space-y-6 p-4 sm:p-6">
                <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    @foreach([
                        ['Visitors', number_format($visitors['visitors']), $rangeLabel],
                        ['Pages seen', number_format($visitors['views']), $rangeLabel],
                        ['Pages per visitor', $visitors['visitors'] > 0 ? number_format($visitors['views'] / $visitors['visitors'], 1) : '0', 'On average'],
                        ['Orders placed', number_format($visitors['placed']), $visitors['visitors'] > 0 ? number_format(min($visitors['placed'], $visitors['visitors']) / $visitors['visitors'] * 100, 1).'% of visitors' : $rangeLabel],
                    ] as [$label, $value, $hint])
                        <div class="rounded-lg bg-gray-50 p-3">
                            <p class="text-xs font-medium text-gray-500 sm:text-sm">{{ $label }}</p>
                            <p class="mt-1 text-xl font-semibold text-gray-900 sm:text-2xl" data-visitor-stat="{{ \Illuminate\Support\Str::slug($label) }}">{{ $value }}</p>
                            <p class="text-xs text-gray-500">{{ $hint }}</p>
                        </div>
                    @endforeach
                </div>

                {{-- Who the visitors were, and the Seller Centre and admin area counted apart (never in the numbers above) --}}
                @php
                    $who = $visitors['people'];
                    $whoTotal = max($who->sum(), 1);
                    $islandTotal = max($visitors['islands']->sum('visitors') + $visitors['no_island'], 1);
                @endphp
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                    <div data-visitor-who>
                        <h3 class="text-sm font-semibold text-gray-900">Who visited the shop</h3>
                        <ul class="mt-2 space-y-2">
                            @foreach(['guest' => 'Not signed in', 'customer' => 'Signed-in customers', 'seller' => 'Shops (signed in as a seller)'] as $key => $label)
                                @php $n = (int) ($who[$key] ?? 0); @endphp
                                <li class="text-sm">
                                    <div class="flex justify-between gap-2"><span class="text-gray-700">{{ $label }}</span><span class="font-medium text-gray-900" data-visitor-who-count="{{ $key }}">{{ number_format($n) }} · {{ round($n / $whoTotal * 100) }}%</span></div>
                                    <div class="mt-1 h-1.5 rounded-full bg-gray-100"><div class="h-1.5 rounded-full bg-primary-500" style="width: {{ $n / $whoTotal * 100 }}%"></div></div>
                                </li>
                            @endforeach
                        </ul>
                        <p class="mt-2 text-sm text-gray-700"><strong data-visitor-signed-in>{{ number_format($visitors['signed_in']) }}</strong> different signed-in people in this period.</p>
                        <p class="mt-1 text-xs text-gray-500">A visitor is counted once a day. People who are not signed in cannot be told apart from one day to the next, so only signed-in people are counted once over the whole period.</p>
                    </div>
                    <div data-visitor-areas>
                        <h3 class="text-sm font-semibold text-gray-900">Seller Centre and admin</h3>
                        <table class="mt-2 min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50"><tr>
                                <th class="px-3 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">Area</th>
                                <th class="px-3 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">People</th>
                                <th class="px-3 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">Visits</th>
                                <th class="px-3 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">Pages</th>
                            </tr></thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach(['seller' => 'Seller Centre', 'admin' => 'Admin'] as $key => $label)
                                    <tr data-visitor-area="{{ $key }}">
                                        <td class="px-3 py-2 text-gray-700">{{ $label }}</td>
                                        <td class="px-3 py-2 text-end">{{ number_format($visitors['areas'][$key]['people']) }}</td>
                                        <td class="px-3 py-2 text-end">{{ number_format($visitors['areas'][$key]['visits']) }}</td>
                                        <td class="px-3 py-2 text-end">{{ number_format($visitors['areas'][$key]['views']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        <p class="mt-2 text-xs text-gray-500">Not part of the visitors above. People: different accounts in the period. Visits: a person on a day. The team also saw {{ number_format($visitors['areas']['staff_shop']) }} shop pages, left out as well.</p>
                    </div>
                </div>

                {{-- The island visitors shop for (the header's "Deliver to"), and their atolls --}}
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2" data-visitor-islands>
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Islands visitors shop for</h3>
                        <table class="mt-2 min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50"><tr>
                                <th class="px-3 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">Island</th>
                                <th class="px-3 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">Visitors</th>
                                <th class="px-3 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">Share</th>
                            </tr></thead>
                            <tbody class="divide-y divide-gray-100">
                                @foreach($visitors['islands'] as $row)
                                    <tr>
                                        <td class="px-3 py-2 text-gray-700">{{ $row->island }}@if($row->atoll) <span class="text-xs text-gray-500">{{ $row->atoll }}</span>@endif</td>
                                        <td class="px-3 py-2 text-end">{{ number_format($row->visitors) }}</td>
                                        <td class="px-3 py-2 text-end">{{ round($row->visitors / $islandTotal * 100) }}%</td>
                                    </tr>
                                @endforeach
                                <tr>
                                    <td class="px-3 py-2 text-gray-500">No island chosen</td>
                                    <td class="px-3 py-2 text-end" data-visitor-no-island>{{ number_format($visitors['no_island']) }}</td>
                                    <td class="px-3 py-2 text-end">{{ round($visitors['no_island'] / $islandTotal * 100) }}%</td>
                                </tr>
                            </tbody>
                        </table>
                        <p class="mt-2 text-xs text-gray-500">The island a visitor picked under "Deliver to". It is where they want delivery, not where their phone is: iruali does not look up locations.</p>
                    </div>
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Atolls</h3>
                        <ul class="mt-2 space-y-2">
                            @forelse($visitors['atolls'] as $row)
                                <li class="text-sm">
                                    <div class="flex justify-between gap-2"><span class="text-gray-700">{{ $row->atoll }}</span><span class="font-medium text-gray-900">{{ number_format($row->visitors) }} · {{ round($row->visitors / $islandTotal * 100) }}%</span></div>
                                    <div class="mt-1 h-1.5 rounded-full bg-gray-100"><div class="h-1.5 rounded-full bg-primary-500" style="width: {{ $row->visitors / $islandTotal * 100 }}%"></div></div>
                                </li>
                            @empty
                                <li class="text-sm text-gray-500">No visitor has chosen an island yet.</li>
                            @endforelse
                        </ul>
                    </div>
                </div>

                {{-- Which sources and islands turn into orders --}}
                @php $th = 'px-3 py-2 text-xs font-medium uppercase tracking-wider text-gray-500'; @endphp
                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2" data-visitor-orders>
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Orders by where visitors came from</h3>
                        <table class="mt-2 min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50"><tr>
                                <th class="{{ $th }} text-start">Source</th><th class="{{ $th }} text-end">Visitors</th><th class="{{ $th }} text-end">Orders</th><th class="{{ $th }} text-end">Order rate</th><th class="{{ $th }} text-end">Value (MVR)</th>
                            </tr></thead>
                            <tbody class="divide-y divide-gray-100">
                                @forelse($visitors['by_source'] as $row)
                                    <tr data-visitor-order-source="{{ $row->source }}">
                                        <td class="px-3 py-2 text-gray-700">{{ \App\Services\VisitorStats::SOURCE_NAMES[$row->source] ?? $row->source }}</td>
                                        <td class="px-3 py-2 text-end">{{ number_format($row->visitors) }}</td>
                                        <td class="px-3 py-2 text-end font-medium text-gray-900">{{ number_format($row->orders) }}</td>
                                        <td class="px-3 py-2 text-end">{{ $row->rate !== null ? $row->rate.'%' : '–' }}</td>
                                        <td class="px-3 py-2 text-end" dir="ltr">{{ number_format($row->revenue, 2) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="px-3 py-3 text-gray-500">No visitors counted yet.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                        <p class="mt-2 text-xs text-gray-500">Orders placed on the website, whether or not they were paid yet. The source is where the visitor first arrived from.</p>
                    </div>
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Orders by island</h3>
                        <table class="mt-2 min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50"><tr>
                                <th class="{{ $th }} text-start">Island</th><th class="{{ $th }} text-end">Visitors</th><th class="{{ $th }} text-end">Orders</th><th class="{{ $th }} text-end">Order rate</th><th class="{{ $th }} text-end">Value (MVR)</th>
                            </tr></thead>
                            <tbody class="divide-y divide-gray-100">
                                @forelse($visitors['island_orders'] as $row)
                                    <tr>
                                        <td class="px-3 py-2 text-gray-700">{{ $row->island }}@if($row->atoll) <span class="text-xs text-gray-500">{{ $row->atoll }}</span>@endif</td>
                                        <td class="px-3 py-2 text-end">{{ number_format($row->visitors) }}</td>
                                        <td class="px-3 py-2 text-end font-medium text-gray-900">{{ number_format($row->orders) }}</td>
                                        <td class="px-3 py-2 text-end">{{ $row->rate !== null ? $row->rate.'%' : '–' }}</td>
                                        <td class="px-3 py-2 text-end" dir="ltr">{{ number_format($row->revenue, 2) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="px-3 py-3 text-gray-500">No visitor has chosen an island yet.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                        <p class="mt-2 text-xs text-gray-500">An island with many visitors and few orders may have a delivery price or coverage problem.</p>
                    </div>
                </div>

                {{-- The hours visitors come, and what they search for --}}
                @php $hourMax = max($visitors['hours']->max(), 1); $busiest = $visitors['hours']->sortDesc()->keys()->first(); @endphp
                <div data-visitor-hours>
                    <h3 class="text-sm font-semibold text-gray-900">Busiest hours <span class="font-normal text-gray-500">(Maldives time)</span></h3>
                    <div class="mt-2 flex h-28 items-end gap-0.5" role="img" aria-label="Visitors by hour of the day">
                        @foreach($visitors['hours'] as $h => $n)
                            <div class="flex h-full min-w-0 flex-1 flex-col justify-end" title="{{ sprintf('%02d:00', $h) }}: {{ number_format($n) }} visitors">
                                <div class="rounded-t {{ $n > 0 && $h === $busiest ? 'bg-sun' : 'bg-primary-500' }}" style="height: {{ max($n / $hourMax * 100, $n > 0 ? 4 : 0) }}%"></div>
                            </div>
                        @endforeach
                    </div>
                    <div class="mt-1 flex justify-between text-xs text-gray-500" dir="ltr"><span>00</span><span>06</span><span>12</span><span>18</span><span>23</span></div>
                    <p class="mt-2 text-sm text-gray-700">@if($visitors['hours']->sum() > 0)Most visitors come around <strong data-visitor-busiest>{{ sprintf('%02d:00', $busiest) }}–{{ sprintf('%02d:00', ($busiest + 1) % 24) }}</strong>. A good time to post offers or send messages is just before it.@else No visitors counted yet.@endif</p>
                </div>

                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2" data-visitor-searches>
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">What visitors search for</h3>
                        <table class="mt-2 min-w-full divide-y divide-gray-200 text-sm">
                            <thead class="bg-gray-50"><tr><th class="{{ $th }} text-start">Search</th><th class="{{ $th }} text-end">Times</th><th class="{{ $th }} text-end">Products found</th></tr></thead>
                            <tbody class="divide-y divide-gray-100">
                                @forelse($visitors['searches'] as $row)
                                    <tr><td class="px-3 py-2 break-all text-gray-700">{{ $row->term }}</td><td class="px-3 py-2 text-end">{{ number_format($row->times) }}</td><td class="px-3 py-2 text-end {{ (int) $row->results === 0 ? 'font-semibold text-red-700' : '' }}">{{ number_format($row->results) }}</td></tr>
                                @empty
                                    <tr><td colspan="3" class="px-3 py-3 text-gray-500">No searches counted yet.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Searched for and not found</h3>
                        <table class="mt-2 min-w-full divide-y divide-gray-200 text-sm" data-visitor-not-found>
                            <thead class="bg-gray-50"><tr><th class="{{ $th }} text-start">Search</th><th class="{{ $th }} text-end">Times</th></tr></thead>
                            <tbody class="divide-y divide-gray-100">
                                @forelse($visitors['not_found'] as $row)
                                    <tr><td class="px-3 py-2 break-all text-gray-700">{{ $row->term }}</td><td class="px-3 py-2 text-end">{{ number_format($row->times) }}</td></tr>
                                @empty
                                    <tr><td colspan="2" class="px-3 py-3 text-gray-500">Every search found something.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                        <p class="mt-2 text-xs text-gray-500">Things people want and iruali does not have: worth showing to shops, or a spelling the search should understand.</p>
                    </div>
                </div>

                @if($visitors['days'] > 1)
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Visitors per day</h3>
                        <ul class="mt-2 space-y-1.5">
                            @foreach($visitors['daily']->reverse() as $day => $row)
                                <li class="flex items-center gap-2 text-xs">
                                    <span class="w-16 shrink-0 text-gray-600">{{ \Illuminate\Support\Carbon::parse($day)->format('D j M') }}</span>
                                    <span class="h-2.5 min-w-0 flex-1 rounded-full bg-gray-100"><span class="block h-2.5 rounded-full bg-primary-500" style="width: {{ $row['visitors'] / $visitorMax * 100 }}%"></span></span>
                                    <span class="w-20 shrink-0 text-end text-gray-900"><strong>{{ number_format($row['visitors']) }}</strong> · {{ number_format($row['views']) }} pages</span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Where visitors came from</h3>
                        <ul class="mt-2 space-y-2" data-visitor-sources>
                            @forelse($visitors['sources'] as $row)
                                <li class="text-sm">
                                    <div class="flex justify-between gap-2"><span class="text-gray-700">{{ \App\Services\VisitorStats::SOURCE_NAMES[$row->source] ?? $row->source }}</span><span class="font-medium text-gray-900">{{ number_format($row->visitors) }} · {{ round($row->visitors / $sourceTotal * 100) }}%</span></div>
                                    <div class="mt-1 h-1.5 rounded-full bg-gray-100"><div class="h-1.5 rounded-full bg-primary-500" style="width: {{ $row->visitors / $sourceTotal * 100 }}%"></div></div>
                                </li>
                            @empty
                                <li class="text-sm text-gray-500">No visitors counted yet.</li>
                            @endforelse
                        </ul>
                        @if($visitors['others']->isNotEmpty())
                            <p class="mt-3 text-xs font-medium text-gray-700">Other websites</p>
                            <ul class="mt-1 space-y-0.5 text-xs text-gray-600" data-visitor-others>
                                @foreach($visitors['others'] as $row)
                                    <li class="flex justify-between gap-2"><span class="min-w-0 break-all" dir="ltr">{{ $row->source_host }}</span><span>{{ number_format($row->visitors) }}</span></li>
                                @endforeach
                            </ul>
                        @endif
                        <p class="mt-2 text-xs text-gray-500">Links opened from the WhatsApp, Instagram and Facebook apps often arrive without saying where they came from, so they count as "typed the address". Add <span dir="ltr">?utm_source=whatsapp</span> to a link you share to have it counted.</p>
                    </div>
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">Devices</h3>
                        <ul class="mt-2 space-y-2" data-visitor-devices>
                            @foreach(\App\Services\VisitorStats::DEVICES as $key => $label)
                                @php $n = (int) ($visitors['devices'][$key] ?? 0); @endphp
                                <li class="text-sm">
                                    <div class="flex justify-between gap-2"><span class="text-gray-700">{{ $label }}</span><span class="font-medium text-gray-900">{{ number_format($n) }} · {{ round($n / $deviceTotal * 100) }}%</span></div>
                                    <div class="mt-1 h-1.5 rounded-full bg-gray-100"><div class="h-1.5 rounded-full bg-primary-500" style="width: {{ $n / $deviceTotal * 100 }}%"></div></div>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>

                <div>
                    <h3 class="text-sm font-semibold text-gray-900">Most seen pages</h3>
                    <table class="mt-2 min-w-full divide-y divide-gray-200 text-sm" data-visitor-pages>
                        <thead class="bg-gray-50"><tr>
                            <th class="px-3 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">Page</th>
                            <th class="px-3 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">Visitors</th>
                            <th class="px-3 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">Seen</th>
                        </tr></thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse($visitors['pages'] as $row)
                                <tr>
                                    <td class="px-3 py-2"><a href="{{ url($row->path) }}" class="break-all text-primary-700 hover:underline" target="_blank" rel="noopener">{{ $row->product ? $row->product->getTranslation('name', 'en', false) : ($row->path === '/' ? 'Home page' : $row->path) }}</a></td>
                                    <td class="px-3 py-2 text-end">{{ number_format($row->visitors) }}</td>
                                    <td class="px-3 py-2 text-end">{{ number_format($row->views) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="px-3 py-3 text-gray-500">No pages counted yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="text-xs text-gray-500">Counted by iruali itself: no cookies, nothing that names a person (a visitor is counted once a day), kept 90 days. Robots, link previews and iruali staff are left out.</p>
            </div>
        </section>

        <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
            @foreach([
                ['Revenue (all time)', \App\Support\Money::format($stats['revenue']), 'Excludes cancelled orders'],
                ['Revenue (30 days)', \App\Support\Money::format($stats['revenue_30d']), 'Average order ' . \App\Support\Money::format($stats['average_order'])],
                ['Orders', number_format($stats['total_orders']), number_format($stats['total_products']) . ' products listed'],
                ['Users', number_format($stats['total_users']), $stats['total_sellers'] . ' sellers · ' . $stats['new_users_30d'] . ' new in 30 days'],
            ] as [$label, $value, $hint])
                <div class="rounded-lg bg-white p-5 shadow">
                    <p class="text-sm font-medium text-gray-500">{{ $label }}</p>
                    <p class="mt-1 text-2xl font-semibold text-gray-900">{{ $value }}</p>
                    <p class="mt-1 text-xs text-gray-500">{{ $hint }}</p>
                </div>
            @endforeach
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <x-admin.fold title="Revenue, last 12 months" class="lg:col-span-2" :open="true">
                <div class="mt-6 flex h-48 items-end gap-2">
                    @foreach($months as $month => $row)
                        <div class="flex h-full flex-1 flex-col justify-end" title="{{ \Illuminate\Support\Carbon::parse($month . '-01')->format('M Y') }}: {{ \App\Support\Money::format($row['revenue']) }} · {{ $row['users'] }} new users">
                            <div class="w-full rounded-t bg-primary-500" style="height: {{ max($row['revenue'] / $maxRevenue * 100, $row['revenue'] > 0 ? 2 : 0) }}%"></div>
                        </div>
                    @endforeach
                </div>
                <div class="mt-2 flex gap-2">
                    @foreach($months as $month => $row)
                        <span class="flex-1 text-center text-xs text-gray-500">{{ \Illuminate\Support\Carbon::parse($month . '-01')->format('M') }}</span>
                    @endforeach
                </div>
            </x-admin.fold>

            <x-admin.fold title="Orders by status">
                <ul class="mt-4 space-y-3">
                    @forelse($ordersByStatus as $status => $count)
                        <li>
                            <div class="flex justify-between text-sm">
                                <span class="text-gray-700">{{ \App\Support\OrderStatus::label($status) }}</span>
                                <span class="font-medium text-gray-900">{{ $count }}</span>
                            </div>
                            <div class="mt-1 h-2 rounded-full bg-gray-100">
                                <div class="h-2 rounded-full {{ $statusColors[$status] ?? 'bg-gray-400' }}" style="width: {{ $count / $totalOrders * 100 }}%"></div>
                            </div>
                        </li>
                    @empty
                        <li class="text-sm text-gray-500">No orders yet.</li>
                    @endforelse
                </ul>
            </x-admin.fold>
        </div>

        @php
            $funnelSteps = ['view_product' => 'Viewed a product', 'add_to_cart' => 'Added to cart', 'begin_checkout' => 'Started checkout', 'order_paid' => 'Paid'];
            $funnelMax = max($funnel['30']['view_product']['count'] ?? 0, 1);
        @endphp
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2" id="funnel">
            <x-admin.fold title="Suggestions, last 30 days" flush data-suggestion-report>
                <table class="w-full text-sm">
                    <thead><tr class="bg-gray-50 text-xs uppercase tracking-wider text-gray-500"><th class="p-3 text-start">Where</th><th class="p-3 text-end">Shown</th><th class="p-3 text-end">Added to cart</th><th class="p-3 text-end">Rate</th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach(['product' => 'Product page: frequently bought together', 'cart' => 'Cart: customers also bought'] as $place => $label)
                            <tr><td class="p-3">{{ $label }}</td><td class="p-3 text-end">{{ number_format($suggestions[$place]['shown']) }}</td><td class="p-3 text-end">{{ number_format($suggestions[$place]['added']) }}</td><td class="p-3 text-end">{{ $suggestions[$place]['rate'] }}%</td></tr>
                        @endforeach
                    </tbody>
                </table>
                <p class="px-3 pb-3 text-xs text-gray-500">Worked out every night from the last year of paid orders (insights:compute-pairs).</p>
            </x-admin.fold>

            <x-admin.fold title="Funnel" flush>
                <div class="border-b border-gray-100 px-4 py-2 sm:px-6">
                    <p class="mt-1 text-xs text-gray-500">Visitors who reached each step (first-party, anonymised; no cookies or third parties). Conversion is from the step before.</p>
                </div>
                <div class="overflow-x-auto"><table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-5 py-3 text-start text-xs font-medium uppercase tracking-wider text-gray-500">Step</th>
                            <th class="px-5 py-3 text-end text-xs font-medium uppercase tracking-wider text-gray-500">7 days</th>
                            <th class="px-5 py-3 text-end text-xs font-medium uppercase tracking-wider text-gray-500">30 days</th>
                            <th class="px-5 py-3 text-end text-xs font-medium uppercase tracking-wider text-gray-500">Conversion (30d)</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($funnelSteps as $event => $label)
                            @php $week = $funnel['7'][$event]; $month = $funnel['30'][$event]; @endphp
                            <tr>
                                <td class="px-5 py-3 text-sm text-gray-900">
                                    {{ $label }}
                                    <div class="mt-1 h-1.5 w-40 rounded-full bg-gray-100"><div class="h-1.5 rounded-full bg-primary-500" style="width: {{ min(100, $month['count'] / $funnelMax * 100) }}%"></div></div>
                                </td>
                                <td class="px-5 py-3 text-end text-sm text-gray-700" data-funnel="{{ $event }}-7">{{ number_format($week['count']) }}</td>
                                <td class="px-5 py-3 text-end text-sm text-gray-900" data-funnel="{{ $event }}-30">{{ number_format($month['count']) }}</td>
                                <td class="px-5 py-3 text-end text-sm text-gray-700" data-funnel="{{ $event }}-rate">{{ $month['rate'] === null ? '—' : number_format($month['rate'], 1).'%' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table></div>
            </x-admin.fold>

            <x-admin.fold title="Best converting products" flush>
                <div class="border-b border-gray-100 px-4 py-2 sm:px-6">
                    <p class="mt-1 text-xs text-gray-500">Added to cart → paid, last 30 days.</p>
                </div>
                <div class="overflow-x-auto"><table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            <th class="px-5 py-3 text-start text-xs font-medium uppercase tracking-wider text-gray-500">Product</th>
                            <th class="px-5 py-3 text-end text-xs font-medium uppercase tracking-wider text-gray-500">In cart</th>
                            <th class="px-5 py-3 text-end text-xs font-medium uppercase tracking-wider text-gray-500">Paid</th>
                            <th class="px-5 py-3 text-end text-xs font-medium uppercase tracking-wider text-gray-500">Conversion</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($funnelProducts as $row)
                            <tr>
                                <td class="px-5 py-3 text-sm text-gray-900">{{ $row->product->name ?? 'Deleted product' }}</td>
                                <td class="px-5 py-3 text-end text-sm text-gray-700">{{ $row->carts }}</td>
                                <td class="px-5 py-3 text-end text-sm text-gray-700">{{ $row->paid }}</td>
                                <td class="px-5 py-3 text-end text-sm text-gray-900">{{ number_format($row->rate, 1) }}%</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-5 py-8 text-center text-sm text-gray-500">Nothing added to a cart in the last 30 days.</td></tr>
                        @endforelse
                    </tbody>
                </table></div>
            </x-admin.fold>
        </div>

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            @foreach([['Top products', $topProducts, 'Product'], ['Top sellers', $topSellers, 'Seller']] as [$title, $rows, $col])
                <x-admin.fold :title="$title" flush>
                    <div class="overflow-x-auto"><table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-5 py-3 text-left text-xs font-medium uppercase tracking-wider text-gray-500">{{ $col }}</th>
                                <th class="px-5 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">{{ $col === 'Product' ? 'Units' : 'Orders' }}</th>
                                <th class="px-5 py-3 text-right text-xs font-medium uppercase tracking-wider text-gray-500">Revenue</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse($rows as $row)
                                <tr>
                                    <td class="px-5 py-3 text-sm text-gray-900">{{ $col === 'Product' ? ($row->product->name ?? 'Deleted product') : $row->name }}</td>
                                    <td class="px-5 py-3 text-right text-sm text-gray-700">{{ $col === 'Product' ? $row->units : $row->orders }}</td>
                                    <td class="px-5 py-3 text-right text-sm text-gray-900">{{ \App\Support\Money::format($row->revenue) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="3" class="px-5 py-8 text-center text-sm text-gray-500">No sales yet.</td></tr>
                            @endforelse
                        </tbody>
                    </table></div>
                </x-admin.fold>
            @endforeach
        </div>

        {{-- Sales by brand (AdminController::brandSales): the brand links to its admin page for staff who may open it --}}
        @php $canEditBrands = \App\Support\StaffAccess::can('admin.brands.edit'); @endphp
        <x-admin.fold :title="__('Top brands')" flush id="top-brands">
            <div class="border-b border-gray-100 px-4 py-2 sm:px-6">
                <p class="mt-1 text-xs text-gray-500">{{ __('Last 30 days, counting orders the same way as top products and sellers: every order that is not cancelled. Share is of all branded sales.') }}</p>
            </div>
            <div class="overflow-x-auto"><table class="min-w-full divide-y divide-gray-200">
                <thead class="bg-gray-50">
                    <tr>
                        <th class="px-5 py-3 text-start text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Brand') }}</th>
                        <th class="px-5 py-3 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Units') }}</th>
                        <th class="px-5 py-3 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Revenue') }}</th>
                        <th class="px-5 py-3 text-end text-xs font-medium uppercase tracking-wider text-gray-500">{{ __('Share of brand sales') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($brandSales['rows'] as $row)
                        <tr data-top-brand="{{ $row['brand']?->id }}">
                            <td class="px-5 py-3 text-sm text-gray-900">
                                @if($row['brand'])
                                    <span class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                        @if($canEditBrands)
                                            <a href="{{ route('admin.brands.edit', $row['brand']) }}" class="font-medium text-primary-700 hover:underline">{{ $row['brand']->name }}</a>
                                        @else
                                            <span class="font-medium">{{ $row['brand']->name }}</span>
                                        @endif
                                        @if($row['brand']->activeProductCount() > 0)
                                            <a href="{{ route('brands.show', $row['brand']) }}" target="_blank" rel="noopener" class="text-xs text-gray-600 hover:underline">{{ __('Brand page') }} ↗</a>
                                        @endif
                                    </span>
                                @else
                                    <span class="text-gray-500">{{ __('Deleted brand') }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-3 text-end text-sm text-gray-700 tabular-nums">{{ number_format($row['units']) }}</td>
                            <td class="px-5 py-3 text-end text-sm text-gray-900 tabular-nums">{{ \App\Support\Money::format($row['revenue']) }}</td>
                            <td class="px-5 py-3 text-end text-sm text-gray-700 tabular-nums">{{ number_format($row['share'], 1) }}%</td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="px-5 py-8 text-center text-sm text-gray-500">{{ __('No brand sales in the last 30 days.') }}</td></tr>
                    @endforelse
                    @if($brandSales['unbranded'])
                        <tr class="bg-gray-50" data-top-brand="unbranded">
                            <td class="px-5 py-3 text-sm text-gray-600">{{ __('Unbranded products') }}</td>
                            <td class="px-5 py-3 text-end text-sm text-gray-600 tabular-nums">{{ number_format($brandSales['unbranded']['units']) }}</td>
                            <td class="px-5 py-3 text-end text-sm text-gray-600 tabular-nums">{{ \App\Support\Money::format($brandSales['unbranded']['revenue']) }}</td>
                            <td class="px-5 py-3 text-end text-sm text-gray-400">—</td>
                        </tr>
                    @endif
                </tbody>
            </table></div>
        </x-admin.fold>
    </div>
</div>
@endsection
