{{-- A "Share" button for any page (a product, a category, a brand, a shop, a sale). On a phone it opens the phone's own
     share sheet (WhatsApp, Viber, Telegram, Messages, Copy…: resources/js/share.js). Where the browser has none, a small
     menu opens with WhatsApp, Viber, Telegram, Facebook and "Copy link". A product's shares are counted (ShareController).
     floating: the round button on a product card's picture; otherwise a button with the word "Share". --}}
@props(['url', 'title', 'text' => null, 'product' => null, 'floating' => false])
@php
    $shareText = trim((string) ($text ?? $title));
    $links = $product
        ? ['WhatsApp' => route('share.go', [$product, 'whatsapp']), 'Viber' => route('share.go', [$product, 'viber']), 'Telegram' => route('share.go', [$product, 'telegram']), 'Facebook' => route('share.go', [$product, 'facebook'])]
        : ['WhatsApp' => 'https://wa.me/?text='.urlencode($shareText.' '.$url), 'Viber' => 'viber://forward?text='.rawurlencode($shareText.' '.$url), 'Telegram' => 'https://t.me/share/url?url='.urlencode($url).'&text='.urlencode($shareText), 'Facebook' => 'https://www.facebook.com/sharer/sharer.php?u='.urlencode($url)];
@endphp
<div {{ $attributes->class([$floating ? 'absolute top-14 end-2 z-10 mt-1' : 'relative inline-block']) }} data-share-wrap>
    <button type="button" title="{{ __('Share') }}" aria-label="{{ __('Share') }}: {{ $title }}" aria-haspopup="true" aria-expanded="false"
            data-share data-share-url="{{ $url }}" data-share-title="{{ $title }}" data-share-text="{{ $shareText }}" data-copied="{{ __('Link copied') }}"
            @if($product) data-share-count="{{ route('share.copied', $product) }}" @endif
            class="{{ $floating ? 'flex h-11 w-11 items-center justify-center rounded-full border border-gray-200 bg-white/95 text-gray-600 shadow-sm hover:text-primary' : 'inline-flex min-h-11 items-center gap-2 rounded-lg border border-gray-300 bg-white px-3 text-sm font-medium text-gray-700 hover:border-primary hover:text-primary' }}">
        <x-icon name="share" class="h-5 w-5" />@unless($floating)<span>{{ __('Share') }}</span>@endunless
    </button>
    <div class="absolute end-0 top-full z-30 mt-1 hidden {{ $floating ? 'w-36' : 'w-44' }} rounded-lg border border-gray-200 bg-white p-1 text-sm shadow-lg" data-share-menu>
        @foreach($links as $name => $link)
            <a href="{{ $link }}" target="_blank" rel="noopener nofollow" class="flex min-h-11 items-center rounded-md px-3 text-gray-700 hover:bg-gray-50">{{ $name }}</a>
        @endforeach
        <button type="button" data-share-copy class="flex min-h-11 w-full items-center rounded-md px-3 text-start text-gray-700 hover:bg-gray-50">{{ __('Copy link') }}</button>
    </div>
</div>
