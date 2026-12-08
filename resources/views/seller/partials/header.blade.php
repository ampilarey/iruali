@php
    $tabs = [
        'seller.dashboard' => ['Dashboard', 'seller.dashboard'],
        'seller.products.index' => ['Products', 'seller.products.*'],
        'seller.stock' => [__('Stock'), 'seller.stock*'],
        'seller.preorders' => [__('Pre-orders'), 'seller.preorders*'],
        'seller.campaigns' => [__('Campaigns'), 'seller.campaigns*'],
        'seller.discounts' => [__('Discount codes'), 'seller.discounts*'],
        'seller.quotes' => [__('Quote requests'), 'seller.quotes*'],
        'seller.orders' => ['Orders', 'seller.orders*'],
        'seller.messages' => [__('Messages'), 'seller.messages*'],
        'seller.returns' => ['Returns', 'seller.returns'],
        'seller.questions' => ['Questions', 'seller.questions'],
        'seller.reviews' => [__('Reviews'), 'seller.reviews'],
        'seller.earnings' => ['Earnings', 'seller.earnings'],
        'seller.business.home' => [__('Business tools'), 'seller.business*'],
        'seller.analytics' => ['Analytics', 'seller.analytics'],
        'seller.performance' => [__('Performance'), 'seller.performance'],
        'seller.profile' => ['Profile', 'seller.profile*'],
        'seller.settings.bank' => [__('Settings'), 'seller.settings.*'],
        'seller.help' => [__('Help'), 'seller.help*'],
    ];
    // Pre-orders: only for a shop an admin allowed them, or one with pre-orders still to finish
    if (! app(\App\Services\PreorderService::class)->shopSees(\App\Support\CurrentShop::get())) {
        unset($tabs['seller.preorders']);
    }
@endphp
<div class="bg-white shadow">
    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
        <div class="flex flex-wrap items-center justify-between gap-3 py-4">
            <div>
                <p class="text-xs font-medium uppercase tracking-wider text-primary-600">Seller Centre</p>
                <h1 class="text-2xl font-bold text-gray-900">{{ $title }}</h1>
                @if(\App\Support\CurrentShop::get()->business_name)
                    <p class="text-sm text-gray-500">{{ \App\Support\CurrentShop::get()->business_name }}</p>
                @endif
                @include('seller.staff._signed_in_as')
            </div>
            <div class="flex flex-wrap items-center gap-3">
                {{-- An admin account that is also iruali's own shop goes back to Admin from here (User::maySell()) --}}
                @if(auth()->user()?->isStaff())
                    <a href="{{ route('admin.dashboard') }}" class="inline-flex items-center gap-1.5 min-h-11 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50" data-switch-to-admin><x-icon name="shield" class="w-4 h-4" />{{ __('Switch to Admin') }}</a>
                @endif
                @isset($action)
                    <div>{{ $action }}</div>
                @endisset
            </div>
        </div>
        @php
            $visibleTabs = \App\Support\ShopStaffAccess::visibleTabs($tabs + ['seller.staff' => [__('Staff'), 'seller.staff*']]);
            $currentTab = collect($visibleTabs)->first(fn ($tab) => request()->routeIs($tab[1]))[0] ?? __('Menu');
            $unread = $messageBadges['seller'] ?? 0;
        @endphp
        {{-- Phones: one "menu" button that opens every section as a grid, so nothing scrolls sideways --}}
        <details class="group lg:hidden pb-3" data-seller-menu>
            <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-800">
                <span class="truncate">{{ $currentTab }}@if($unread > 0) <span class="ms-1 rounded-full bg-primary px-1.5 text-xs font-bold text-white">{{ $unread }}</span>@endif</span>
                <span class="flex shrink-0 items-center gap-1 text-xs font-medium text-gray-500">{{ __('All sections') }}<x-icon name="chevron-down" class="h-4 w-4 transition group-open:rotate-180" /></span>
            </summary>
            <nav class="mt-2 grid grid-cols-2 gap-1.5 sm:grid-cols-3">
                @foreach($visibleTabs as $route => [$label, $pattern])
                    <a href="{{ route($route) }}" data-seller-tab="{{ $route }}"
                       class="flex min-h-11 items-center rounded-lg px-3 text-sm font-medium {{ request()->routeIs($pattern) ? 'bg-primary-50 text-primary-700 ring-1 ring-primary-200' : 'bg-gray-50 text-gray-700 hover:bg-gray-100' }}">
                        {{ $label }}@if($route === 'seller.messages' && $unread > 0) <span class="ms-1 rounded-full bg-primary px-1.5 text-xs font-bold text-white" title="Unread messages">{{ $unread }}</span>@endif
                    </a>
                @endforeach
            </nav>
        </details>
        {{-- Wider screens: the tabs, wrapping onto a second line rather than scrolling --}}
        <nav class="hidden lg:flex lg:flex-wrap gap-x-1 -mb-px">
            @foreach($visibleTabs as $route => [$label, $pattern])
                <a href="{{ route($route) }}" data-seller-tab="{{ $route }}"
                   class="whitespace-nowrap border-b-2 px-3 py-3 text-sm font-medium {{ request()->routeIs($pattern) ? 'border-primary-500 text-primary-700' : 'border-transparent text-gray-500 hover:text-gray-700 hover:border-gray-300' }}">
                    {{ $label }}@if($route === 'seller.messages' && $unread > 0) <span class="ms-1 rounded-full bg-primary px-1.5 text-xs font-bold text-white" title="Unread messages">{{ $unread }}</span>@endif
                </a>
            @endforeach
        </nav>
    </div>
</div>

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-6">
    @if(session('success'))
        <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('error') }}</div>
    @endif
    @include('seller.partials._holiday_reminder')
</div>
