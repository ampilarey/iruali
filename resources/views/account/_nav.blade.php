{{-- My Account's menu, grouped, the same on every account page (App\Support\AccountNav).
     $mode: "home" (the Profile page: always open, tiles on a phone), "side" (a page with a side column: the
     list on a computer, one button on a phone so the page's content comes first), or "button" (a page
     with no side column: one button that opens the menu, on every screen). --}}
@php
    $mode = $mode ?? 'side';
    $accountGroups = \App\Support\AccountNav::visible(auth()->user());
    $accountCurrent = collect($accountGroups)->flatten(1)->firstWhere('active', true);
    $accountUnread = (int) ($messageBadges['customer'] ?? 0);
    $accountList = function (bool $tiles) use ($accountGroups, $accountUnread) {
        return view('account._nav-groups', ['groups' => $accountGroups, 'unread' => $accountUnread, 'tiles' => $tiles]);
    };
@endphp
@if($mode === 'home')
    <nav aria-label="{{ __('Account') }}" data-account-nav>{!! $accountList(true) !!}</nav>
@else
    @if($mode === 'side')
        <nav class="hidden lg:block" aria-label="{{ __('Account') }}" data-account-nav>{!! $accountList(false) !!}</nav>
    @endif
    <details class="group/account {{ $mode === 'side' ? 'lg:hidden' : '' }}" data-account-menu>
        <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-800 [&::-webkit-details-marker]:hidden">
            <span class="flex min-w-0 items-center gap-2"><x-icon :name="$accountCurrent['icon'] ?? 'user'" class="h-5 w-5 shrink-0 text-primary" /><span class="truncate">{{ $accountCurrent['label'] ?? __('My Account') }}</span>@if($accountUnread > 0)<span class="shrink-0 rounded-full bg-primary px-1.5 text-xs font-semibold text-white">{{ $accountUnread }}</span>@endif</span>
            <span class="flex shrink-0 items-center gap-1 text-xs font-medium text-gray-500">{{ __('Account menu') }}<x-icon name="chevron-down" class="h-4 w-4 transition group-open/account:rotate-180" /></span>
        </summary>
        <nav class="mt-2 rounded-lg border border-gray-200 bg-white p-3" aria-label="{{ __('Account') }}">{!! $accountList(true) !!}</nav>
    </details>
@endif
