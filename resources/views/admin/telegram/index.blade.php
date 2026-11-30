@extends('layouts.admin')

@section('title', 'Telegram')

@section('content')
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    @include('admin.payouts._header', ['title' => 'Telegram'])

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
        <p class="text-sm text-gray-600">Shops and customers connect their own Telegram and get their notifications there (shops: Seller Centre → Settings → Telegram; customers: My Account → Notifications). The team's own group is on <a href="{{ route('admin.alerts') }}" class="text-primary-700 hover:underline">Team alerts</a>.</p>

        @unless($configured)
            <div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">Telegram is not set up: put the bot's token in <code>.env</code> as <code>TELEGRAM_BOT_TOKEN</code> (see PRODUCTION_DEPLOY.md). Until then nobody is offered "Connect Telegram".</div>
        @endunless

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
                                <td class="px-4 py-2"><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $message->status === 'sent' ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">{{ $message->status }}</span>@if($message->error)<span class="block text-xs text-red-700">{{ $message->error }}</span>@endif</td>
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
