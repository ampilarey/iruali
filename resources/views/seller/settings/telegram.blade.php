@extends('layouts.app')

@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => 'Telegram'])

    <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-6">
        @include('seller.settings._nav')

        <div class="rounded-lg bg-white p-6 shadow space-y-4">
            <div>
                <h2 class="text-base font-semibold text-gray-900">Shop notifications on Telegram</h2>
                <p class="text-sm text-gray-500">Get a Telegram message the moment {{ $shop->shopName() }} has a new order, a cancellation, a return or a customer message. Your emails from iruali carry on as before.</p>
            </div>

            @unless($configured)
                <p class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">Telegram notifications are not switched on for iruali yet.</p>
            @else
                @if($pending)
                    @include('partials.telegram-connect', [
                        'pending' => $pending, 'statusUrl' => route('seller.settings.telegram.status'),
                        'steps' => $pending['to'] === 'group'
                            ? 'Open Telegram, choose your shop\'s group and add the iruali bot to it. The link works once, for 15 minutes.'
                            : 'Open Telegram and press Start. The link works once, for 15 minutes.',
                        'open' => $pending['to'] === 'group' ? 'Choose the group in Telegram' : 'Open Telegram',
                        'waiting' => 'Waiting for Telegram… this page updates by itself once you are connected.',
                        'check' => 'I have done it: check now',
                    ])
                @endif

                <div class="flex flex-wrap gap-2">
                    @unless($mine)
                        <form method="POST" action="{{ route('seller.settings.telegram.connect') }}">@csrf<input type="hidden" name="to" value="me">
                            <button class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">Connect my Telegram</button></form>
                    @endunless
                    @if($isOwner)
                        <form method="POST" action="{{ route('seller.settings.telegram.connect') }}">@csrf<input type="hidden" name="to" value="group">
                            <button class="min-h-11 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Add to a group</button></form>
                    @endif
                </div>
                <p class="text-xs text-gray-500">The only real iruali bot is the one these buttons open. Never give a code or password to a bot you found by searching.</p>
            @endunless
        </div>

        @foreach($links as $link)
            @php $allowed = $link->allowedEvents(); @endphp
            <div class="rounded-lg bg-white p-6 shadow space-y-3" data-telegram-link="{{ $link->id }}">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-semibold text-gray-900">{{ $link->chat_title ?: 'Telegram chat' }}
                            <span class="ms-1 rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600">{{ $link->scope === \App\Models\TelegramLink::SHOP_STAFF ? ucfirst((string) $link->staffRole()) : $link->scopeLabel() }}</span></h3>
                        <p class="text-xs text-gray-500">Connected by {{ $link->user->name ?? 'someone' }} on {{ $link->created_at->format('j M Y') }}@if($link->last_delivered_at) · last message {{ $link->last_delivered_at->diffForHumans() }}@endif</p>
                    </div>
                    <div class="flex gap-2">
                        <form method="POST" action="{{ route('seller.settings.telegram.test', $link) }}">@csrf<button class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50">Send a test</button></form>
                        <form method="POST" action="{{ route('seller.settings.telegram.destroy', $link) }}">@csrf @method('DELETE')<button class="rounded-lg border border-red-200 bg-white px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50">Disconnect</button></form>
                    </div>
                </div>
                <form method="POST" action="{{ route('seller.settings.telegram.update', $link) }}" class="space-y-2">
                    @csrf @method('PUT')
                    <ul class="divide-y divide-gray-100">
                        @foreach($allowed as $key => $label)
                            <li class="flex items-start justify-between gap-4 py-2">
                                <label for="tg-{{ $link->id }}-{{ $key }}" class="flex-1 cursor-pointer">
                                    <span class="block text-sm font-medium text-gray-900">{{ $label }}</span>
                                    <span class="block text-xs text-gray-500">{{ $events[$key]['hint'] ?? '' }}</span>
                                </label>
                                <input id="tg-{{ $link->id }}-{{ $key }}" type="checkbox" name="events[]" value="{{ $key }}" class="mt-1 h-5 w-5 rounded border-gray-300 text-primary-600" @checked($link->wants($key))>
                            </li>
                        @endforeach
                    </ul>
                    <div class="flex justify-end"><button class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">Save</button></div>
                </form>
                @if($link->scope === \App\Models\TelegramLink::SHOP_GROUP)
                    <p class="text-xs text-gray-500">Everyone in this Telegram group sees these messages. When someone leaves your shop, remove them from the group too: iruali cannot do that for you.</p>
                @endif
            </div>
        @endforeach

        @if($links->isNotEmpty())
            <div class="rounded-lg bg-white p-6 shadow text-sm text-gray-700 space-y-1">
                <h3 class="font-semibold text-gray-900">What you can do in Telegram</h3>
                <p><strong>Start preparing</strong> under a new order marks it as being prepared, as in the Seller Centre. In a group, it works for people who connected their own Telegram here.</p>
                <p><code>/orders</code> lists the orders waiting to be packed or sent. <code>/today</code> shows today's orders and sales (owner and managers). <code>/help</code> lists these.</p>
            </div>
        @endif

        @if($isOwner)
            <p class="text-xs text-gray-500">Your staff (Seller Centre → Staff) can each connect their own Telegram from this page when they sign in: a manager gets everything here, a packer the orders to pack. Messages show the order number, the items and the island; the customer's name, phone and address stay in the Seller Centre.</p>
        @endif
    </div>
</div>
@endsection
