@extends('layouts.admin')

@section('title', 'Telegram')

@section('content')
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    @include('admin.payouts._header', ['title' => 'Telegram'])

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
        <p class="text-sm text-gray-600">Shops and customers connect their own Telegram and get their notifications there (shops: Seller Centre → Settings → Telegram; customers: My Account → Notifications). The team's own group is on <a href="{{ route('admin.alerts') }}" class="text-primary-700 hover:underline">Team alerts</a>.</p>

        @if($errors->any())<div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</div>@endif

        @if($configured && $takenBy !== '')
            <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" data-telegram-taken-by>
                <p class="font-semibold">This bot is being used by {{ $takenBy }}.</p>
                <p>Telegram sends the bot's messages and button presses to one site only, so connecting and buttons do not work here. Give each site its own bot: make a new one with @BotFather and save its token below.</p>
            </div>
        @endif

        <x-admin.fold title="The iruali bot" body="space-y-3 text-sm" :open="! $configured || $takenBy !== ''" id="telegram-bot">
            <x-slot:badge><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $configured ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-600' }}">{{ $configured ? ($botUsername ? '@'.$botUsername : 'Token set') : 'Not set up' }}</span></x-slot:badge>
            @if($configured)
                <p class="text-gray-700">Token set{{ $savedInAdmin ? '' : ' in the server\'s .env file' }}@if($botUsername): messages are sent by <strong>{{ '@'.$botUsername }}</strong>@endif. The token is kept encrypted and is never shown again.</p>
            @else
                <ol class="list-decimal ps-5 space-y-1 text-gray-700">
                    <li>In Telegram, message <strong>@BotFather</strong>, send <code>/newbot</code> and follow the steps (a name, then a username ending in "bot").</li>
                    <li>BotFather gives you a token (a long line like <code>123456789:AA…</code>). Paste it below and save.</li>
                </ol>
            @endif
            <form method="POST" action="{{ route('admin.telegram.bot') }}" class="flex flex-wrap items-end gap-2">
                @csrf @method('PUT')
                <div class="min-w-0 flex-1">
                    <label for="bot_token" class="block font-medium text-gray-700">{{ $configured ? 'Replace the token' : 'Bot token' }}</label>
                    <input id="bot_token" name="bot_token" type="password" autocomplete="off" dir="ltr" placeholder="123456789:AA…" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                </div>
                <button class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 font-semibold text-white hover:bg-primary-700">Save</button>
                @if(session('telegram_take_over') || $takenBy !== '')
                    <label class="flex w-full items-center gap-2 text-gray-700" data-take-over><input type="checkbox" name="take_over" value="1" class="h-5 w-5 rounded border-gray-300"> Move it here (the other site stops getting its messages)</label>
                @endif
            </form>
            <p class="text-xs text-gray-500">Use one bot per site: test.iruali.mv and iruali.mv each need their own. Changing to another bot disconnects the chats connected to the old one (they connect again).</p>
            @if($savedInAdmin)
                <form method="POST" action="{{ route('admin.telegram.bot.remove') }}">@csrf @method('DELETE')
                    <button class="text-xs font-semibold text-red-700 underline">Remove the token</button></form>
            @endif
            @if($configured)
                <div class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 space-y-2" data-telegram-delivery="{{ $mode }}">
                    <p class="text-gray-700"><strong>{{ $mode === 'webhook' ? 'Instant delivery is on.' : 'The site checks Telegram every minute.' }}</strong>
                        {{ $mode === 'webhook' ? 'Telegram calls the site the moment someone presses a button or sends a command. If its calls stop arriving for a while, the site checks every minute instead, and goes back to instant by itself.' : 'Buttons and commands are answered within about a minute. Instant delivery answers at once, when the host lets Telegram call the site.' }}</p>
                    <form method="POST" action="{{ route('admin.telegram.delivery') }}">@csrf @method('PUT')
                        <input type="hidden" name="mode" value="{{ $mode === 'webhook' ? 'poll' : 'webhook' }}">
                        <button class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50">{{ $mode === 'webhook' ? 'Switch to checking every minute' : 'Switch on instant delivery' }}</button></form>
                </div>
            @endif
            <p class="text-xs text-gray-500">Anyone with the token can send messages as the bot. If it ever leaks, send <code>/revoke</code> to @BotFather and save the new token here. A new bot means shops and customers connect again.</p>
        </x-admin.fold>

        <div class="grid grid-cols-3 gap-3 text-center">
            <div class="rounded-lg bg-white p-4 shadow"><p class="text-2xl font-bold text-gray-900">{{ $connectedShops }}<span class="text-sm font-medium text-gray-500"> / {{ $shops->count() }}</span></p><p class="text-xs text-gray-500">Shops connected</p></div>
            <div class="rounded-lg bg-white p-4 shadow"><p class="text-2xl font-bold text-gray-900">{{ $customers }}</p><p class="text-xs text-gray-500">Customers connected</p></div>
            <div class="rounded-lg bg-white p-4 shadow"><p class="text-2xl font-bold {{ $failedToday ? 'text-red-700' : 'text-gray-900' }}">{{ $failedToday }}</p><p class="text-xs text-gray-500">Failed in 24 hours</p></div>
        </div>

        <x-admin.fold title="Shops" flush :open="true" id="telegram-shops">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wider text-gray-500"><tr><th class="px-4 py-2">Shop</th><th class="px-4 py-2">Connected chats</th><th class="px-4 py-2">Last message</th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($shops as $row)
                            <tr>
                                <td class="px-4 py-2 font-medium text-gray-900">{{ $row['shop']->shopName() }}</td>
                                <td class="px-4 py-2 text-gray-700">
                                    @forelse($row['links'] as $link)
                                        <span class="block">{{ $link->scopeLabel() }}: {{ $link->chat_title ?: $link->user?->name }}</span>
                                    @empty
                                        <span class="text-gray-400">Not connected</span>
                                    @endforelse
                                </td>
                                <td class="px-4 py-2 text-gray-700">{{ optional($row['links']->max('last_delivered_at'))->diffForHumans() ?? '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="px-4 py-6 text-center text-gray-500">No approved shops yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </x-admin.fold>

        <x-admin.fold title="Log" flush :open="true" id="telegram-log">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wider text-gray-500"><tr><th class="px-4 py-2">When</th><th class="px-4 py-2">To</th><th class="px-4 py-2">Event</th><th class="px-4 py-2">Message</th><th class="px-4 py-2">Result</th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($messages as $message)
                            <tr>
                                <td class="px-4 py-2 whitespace-nowrap text-gray-600">{{ $message->created_at->format('j M H:i') }}</td>
                                <td class="px-4 py-2 text-gray-700">{{ $message->link?->shop?->shopName() ?? ($message->link ? 'Customer' : '—') }}@if($message->link) <span class="text-xs text-gray-500">({{ $message->link->scopeLabel() }})</span>@endif</td>
                                <td class="px-4 py-2 text-gray-700">{{ $message->event }}</td>
                                <td class="px-4 py-2 text-gray-700 break-words">{{ \Illuminate\Support\Str::limit($message->text, 140) }}</td>
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $message->status === 'sent' ? 'bg-green-100 text-green-800' : ($message->status === 'retrying' ? 'bg-amber-100 text-amber-900' : 'bg-red-100 text-red-800') }}">{{ $message->status === 'retrying' ? 'will try again' : $message->status }}</span> @if ((int) $message->attempt >= 2)<span class="ms-1 text-xs text-gray-500">try {{ $message->attempt }}</span>@endif @if($message->error)<span class="block text-xs text-red-700">{{ $message->error }}</span>@endif</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-4 py-6 text-center text-gray-500">Nothing sent yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="px-4 py-3">{{ $messages->links() }}</div>
        </x-admin.fold>
        <p class="text-xs text-gray-500">The log keeps {{ config('telegram.log_days') }} days.</p>
    </div>
</div>
@endsection
