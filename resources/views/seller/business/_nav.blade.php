{{-- Business tools: the pages of the tools this shop has (docs/BUSINESS_TOOLS_BUILD.md) --}}
@php
    $bizShop = \App\Support\CurrentShop::get();
    $bizLinks = ['seller.business.home' => [__('Overview'), 'seller.business.home']];
    if (\App\Business\Billing\BusinessAccess::readable($bizShop, 'people')) {
        $bizLinks['seller.business.people.index'] = [__('People'), 'seller.business.people.*'];
        $bizLinks['seller.business.books'] = [__('Books'), 'seller.business.books*'];
    }
    if (\App\Business\Billing\BusinessAccess::readable($bizShop, 'stock')) {
        $bizLinks['seller.business.items.index'] = [__('Stock'), ['seller.business.items.*', 'seller.business.counts.*']];
    }
    if (\App\Business\Billing\BusinessAccess::readable($bizShop, 'buying')) {
        $bizLinks['seller.business.purchases.index'] = [__('Buying'), ['seller.business.purchases.*', 'seller.business.supplier-payments.*', 'seller.business.owe']];
    }
    if (\App\Business\Billing\BusinessAccess::readable($bizShop, 'selling')) {
        $bizLinks['seller.business.invoices.index'] = [__('Selling'), ['seller.business.invoices.*', 'seller.business.customer-payments.*', 'seller.business.owed*']];
    }
    if (\App\Business\Billing\BusinessAccess::readable($bizShop, 'money')) {
        $bizLinks['seller.business.dashboard'] = [__('Money'), ['seller.business.dashboard', 'seller.business.money.*', 'seller.business.expenses.*', 'seller.business.reports.*']];
    }
    if (\App\Business\Billing\BusinessAccess::readable($bizShop, 'trips')) {
        $bizLinks['seller.business.trips.index'] = [__(\App\Business\Support\BusinessContext::for($bizShop, fn () => \App\Business\Models\Setting::current()?->word('trips')) ?? 'Trips'), 'seller.business.trips.*'];
    }
    if (\App\Business\Billing\BusinessAccess::readable($bizShop, 'processing')) {
        $bizLinks['seller.business.batches.index'] = [__('Processing'), 'seller.business.batches.*'];
    }
    if (\App\Business\Billing\BusinessAccess::readable($bizShop, 'staff')) {
        $bizLinks['seller.business.workers.index'] = [__('Workers'), 'seller.business.workers.*'];
    }
    if (\App\Business\Billing\BusinessAccess::readable($bizShop, 'connections')) {
        $bizLinks['seller.business.connections.index'] = [__('Connections'), ['seller.business.connections.*', 'seller.business.inbox.*']];
    }
    // Staff see only the pages their role opens (config/shop_staff.php)
    $bizLinks = array_filter($bizLinks, fn ($link, $route) => \App\Support\CurrentShop::can($route), ARRAY_FILTER_USE_BOTH);
@endphp
@if(count($bizLinks) > 1)
    <nav class="flex flex-wrap gap-2" aria-label="{{ __('Business tools') }}" data-business-nav>
        @foreach($bizLinks as $route => [$label, $pattern])
            <a href="{{ route($route) }}" class="inline-flex min-h-11 items-center rounded-lg px-4 text-sm font-semibold {{ request()->routeIs($pattern) ? 'bg-primary-600 text-white' : 'border border-gray-300 bg-white text-gray-700 hover:bg-gray-50' }}" @if(request()->routeIs($pattern)) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
@endif
