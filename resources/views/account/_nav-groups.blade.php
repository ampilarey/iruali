{{-- The account menu's groups (account/_nav). $tiles: two tiles a row on a phone (a list from lg up). --}}
<div class="space-y-4">
    @foreach($groups as $heading => $items)
        <div>
            <p class="px-1 pb-1 text-xs font-semibold uppercase tracking-wider text-gray-500 lg:px-4">{{ $heading }}</p>
            <div class="{{ $tiles ? 'grid grid-cols-2 gap-2 sm:grid-cols-3 lg:block lg:space-y-1' : 'space-y-1' }}">
                @foreach($items as $item)
                    <a href="{{ $item['url'] }}" data-account-link="{{ $item['route'] }}" @if($item['active']) aria-current="page" @endif
                       class="flex min-h-11 items-center gap-2 rounded-lg px-3 py-2 text-sm lg:px-4 {{ $tiles ? 'border lg:border-0' : '' }} {{ $item['active'] ? 'border-primary/30 bg-primary/10 font-medium text-primary' : 'border-gray-200 text-gray-700 hover:bg-gray-50 hover:text-primary' }}">
                        <x-icon :name="$item['icon']" class="h-5 w-5 shrink-0 {{ $item['active'] ? 'text-primary' : 'text-gray-400' }}" />
                        <span class="min-w-0 flex-1 leading-tight">{{ $item['label'] }}</span>
                        @if($item['route'] === 'messages.index' && $unread > 0)<span class="shrink-0 rounded-full bg-primary px-1.5 text-xs font-semibold text-white">{{ $unread }}</span>@endif
                    </a>
                @endforeach
            </div>
        </div>
    @endforeach
</div>
