@php
    // The grouped menu, with only the pages the signed-in person may open (App\Support\SellerNav)
    $navGroups = \App\Support\SellerNav::visible();
    $currentGroup = collect($navGroups)->firstWhere('active', true);
    $currentTab = \App\Support\SellerNav::currentLabel() ?? __('Menu');
    $unread = $messageBadges['seller'] ?? 0;
    $badge = fn (array $item) => $item['route'] === 'seller.messages' && $unread > 0;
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
        {{-- Phones: one "menu" button; it opens the groups, the current one unfolded, so nothing scrolls sideways --}}
        <details class="group/menu lg:hidden pb-3 scroll-mt-32" data-seller-menu>
            <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-800 [&::-webkit-details-marker]:hidden">
                <span class="truncate">{{ $currentTab }}@if($unread > 0) <span class="ms-1 rounded-full bg-primary px-1.5 text-xs font-bold text-white">{{ $unread }}</span>@endif</span>
                <span class="flex shrink-0 items-center gap-1 text-xs font-medium text-gray-500">{{ __('All sections') }}<x-icon name="chevron-down" class="h-4 w-4 transition group-open/menu:rotate-180" /></span>
            </summary>
            <nav class="mt-2 space-y-1.5" aria-label="{{ __('Seller Centre') }}">
                @foreach($navGroups as $group)
                    @if($group['label'] === '' || count($group['items']) === 1)
                        {{-- The dashboard, and a group of one page (Business tools lists its own pages on them) --}}
                        @foreach($group['items'] as $item)
                            <a href="{{ $item['url'] }}" data-seller-tab="{{ $item['route'] }}" @if($item['active']) aria-current="page" @endif
                               class="flex min-h-11 items-center gap-2 rounded-lg px-3 text-sm font-semibold {{ $item['active'] ? 'bg-primary-50 text-primary-700 ring-1 ring-primary-200' : 'bg-gray-50 text-gray-800 hover:bg-gray-100' }}">
                                <x-icon :name="$item['icon']" class="h-5 w-5 shrink-0 {{ $item['active'] ? 'text-primary-600' : 'text-gray-400' }}" />{{ $item['label'] }}
                            </a>
                        @endforeach
                    @else
                        <details class="group/section rounded-lg bg-gray-50" data-seller-group @if($group['active']) open @endif>
                            <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-2 px-3 text-sm font-semibold text-gray-800 [&::-webkit-details-marker]:hidden">
                                <span>{{ $group['label'] }}@if(collect($group['items'])->contains($badge)) <span class="ms-1 rounded-full bg-primary px-1.5 text-xs font-bold text-white">{{ $unread }}</span>@endif</span>
                                <x-icon name="chevron-down" class="h-4 w-4 shrink-0 text-gray-500 transition group-open/section:rotate-180" />
                            </summary>
                            <div class="grid grid-cols-2 gap-1.5 px-2 pb-2">
                                @foreach($group['items'] as $item)
                                    <a href="{{ $item['url'] }}" data-seller-tab="{{ $item['route'] }}" @if($item['active']) aria-current="page" @endif
                                       class="flex min-h-11 items-center rounded-lg px-3 text-sm font-medium {{ $item['active'] ? 'bg-primary-50 text-primary-700 ring-1 ring-primary-200' : 'bg-white text-gray-700 hover:bg-gray-100' }}">
                                        {{ $item['label'] }}@if($badge($item)) <span class="ms-1 rounded-full bg-primary px-1.5 text-xs font-bold text-white" title="Unread messages">{{ $unread }}</span>@endif
                                    </a>
                                @endforeach
                            </div>
                        </details>
                    @endif
                @endforeach
                <a href="{{ route('home') }}" class="flex min-h-11 items-center gap-2 rounded-lg px-3 text-sm font-medium text-gray-600 hover:bg-gray-100" data-seller-view-shop><x-icon name="store" class="h-5 w-5 shrink-0 text-gray-400" />{{ __('View the shop') }}</a>
            </nav>
        </details>
        {{-- Wider screens: the groups on one row, the current group's pages on the next --}}
        <nav class="hidden lg:flex lg:flex-wrap gap-x-1 -mb-px" aria-label="{{ __('Seller Centre') }}" data-seller-groups>
            @foreach($navGroups as $group)
                <a href="{{ $group['url'] }}" @if($group['active']) aria-current="true" @endif
                   class="whitespace-nowrap border-b-2 px-4 py-3 text-sm font-semibold {{ $group['active'] ? 'border-primary-500 text-primary-700' : 'border-transparent text-gray-600 hover:text-gray-800 hover:border-gray-300' }}">
                    {{ $group['label'] === '' ? $group['items'][0]['label'] : $group['label'] }}@if(collect($group['items'])->contains($badge)) <span class="ms-1 rounded-full bg-primary px-1.5 text-xs font-bold text-white" title="Unread messages">{{ $unread }}</span>@endif
                </a>
            @endforeach
        </nav>
    </div>
    @if($currentGroup !== null && count($currentGroup['items']) > 1)
        <div class="hidden lg:block border-t border-gray-200 bg-gray-50">
            <nav class="max-w-7xl mx-auto flex flex-wrap gap-1 px-4 py-2 sm:px-6 lg:px-8" aria-label="{{ $currentGroup['label'] }}" data-seller-pages>
                @foreach($currentGroup['items'] as $item)
                    <a href="{{ $item['url'] }}" data-seller-tab="{{ $item['route'] }}" @if($item['active']) aria-current="page" @endif
                       class="inline-flex min-h-9 items-center gap-1.5 whitespace-nowrap rounded-lg px-3 text-sm font-medium {{ $item['active'] ? 'bg-white text-primary-700 shadow-sm ring-1 ring-gray-200' : 'text-gray-600 hover:bg-white hover:text-gray-800' }}">
                        <x-icon :name="$item['icon']" class="h-4 w-4 shrink-0 {{ $item['active'] ? 'text-primary-600' : 'text-gray-400' }}" />{{ $item['label'] }}@if($badge($item)) <span class="rounded-full bg-primary px-1.5 text-xs font-bold text-white" title="Unread messages">{{ $unread }}</span>@endif
                    </a>
                @endforeach
            </nav>
        </div>
    @endif
</div>
{{-- "More" on the phone's bottom bar opens the menu above --}}
<script @nonce>
    document.addEventListener('click', function (e) {
        var more = e.target.closest('[data-seller-more]');
        var menu = document.querySelector('[data-seller-menu]');
        if (!more || !menu) return;
        e.preventDefault();
        menu.open = true;
        menu.scrollIntoView({ block: 'start' });
        var first = menu.querySelector('summary');
        if (first) first.focus({ preventScroll: true });
    });
</script>

<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-6">
    @if(session('success'))
        <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('error') }}</div>
    @endif
    @include('seller.partials._holiday_reminder')
</div>
