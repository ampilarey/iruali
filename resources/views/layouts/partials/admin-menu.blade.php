{{-- The admin menu's groups (layouts/admin): in the sidebar and in the phone's drawer. In the drawer the groups fold
     away, with the current page's group open. Needs $navGroups (AdminNav::visible()), $inboxTotal and $where
     ("sidebar" or "drawer"; only the sidebar carries the data-nav markers). --}}
@php
    $link = function (array $item) use ($where, $inboxTotal) {
        return view('layouts.partials.admin-menu-item', ['item' => $item, 'where' => $where, 'inboxTotal' => $inboxTotal]);
    };
@endphp
{{-- Find a page: filters the links below as you type (the script is in layouts/admin) --}}
<div class="sticky -top-4 z-10 -mt-4 bg-reef pb-3 pt-4" data-admin-find-box>
    <label class="sr-only" for="admin-find-{{ $where }}">Find a page</label>
    <input id="admin-find-{{ $where }}" type="search" autocomplete="off" placeholder="Find a page" data-admin-find
           class="block min-h-11 w-full rounded-lg border-0 bg-white/10 px-3 text-sm text-white placeholder-white/50 focus:bg-white/15 focus:ring-2 focus:ring-sun">
    <p class="hidden px-3 pt-3 text-sm text-white/60" data-admin-find-none>No page by that name.</p>
</div>
<div class="{{ $where === 'drawer' ? 'space-y-1' : 'space-y-5' }}" data-admin-find-list>
    @foreach($navGroups as $heading => $items)
        @if($heading === '')
            <ul class="space-y-0.5 {{ $where === 'drawer' ? 'pb-2' : '' }}" data-admin-group>@foreach($items as $item){!! $link($item) !!}@endforeach</ul>
        @elseif($where === 'drawer')
            <details class="group" data-admin-group @if(collect($items)->contains('active', true)) open @endif>
                <summary class="flex cursor-pointer list-none items-center justify-between rounded-lg px-3 py-2.5 text-xs font-semibold uppercase tracking-wider text-white/60 hover:bg-white/5 [&::-webkit-details-marker]:hidden">
                    {{ $heading }}<span class="inline-block text-base transition-transform group-open:rotate-90">›</span>
                </summary>
                <ul class="space-y-0.5 pb-2">@foreach($items as $item){!! $link($item) !!}@endforeach</ul>
            </details>
        @else
            <div data-admin-group>
                <p class="px-3 pb-1 text-xs font-semibold uppercase tracking-wider text-white/50">{{ $heading }}</p>
                <ul class="space-y-0.5">@foreach($items as $item){!! $link($item) !!}@endforeach</ul>
            </div>
        @endif
    @endforeach
</div>
