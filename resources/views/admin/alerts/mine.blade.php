@extends('layouts.admin')

@section('title', 'My alerts')

@section('content')
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    @include('admin.payouts._header', ['title' => 'My alerts'])

    <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
        @if(session('success'))<div class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>@endif
        @if(session('error'))<div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('error') }}</div>@endif
        @if($errors->any())<div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</div>@endif

        <div class="rounded-lg bg-white p-6 shadow space-y-4">
            <div>
                <h2 class="text-base font-semibold text-gray-900">Team alerts on your Telegram</h2>
                <p class="text-sm text-gray-500">Get told on your own Telegram the moment something in your area needs a person. What you can get follows your staff role.</p>
            </div>

            @if(! $configured)
                <p class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">Telegram is not set up for iruali yet (an admin saves the bot on Admin → Telegram).</p>
            @elseif(! $allowed)
                <p class="text-sm text-gray-600">Your role has no team alerts.</p>
            @elseif($link)
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <p class="text-sm text-gray-800">Connected: <strong>{{ $link->chat_title ?: 'your Telegram' }}</strong>@if($link->last_delivered_at) <span class="text-xs text-gray-500">· last message {{ $link->last_delivered_at->diffForHumans() }}</span>@endif</p>
                    <div class="flex gap-2">
                        <form method="POST" action="{{ route('admin.my-alerts.test') }}">@csrf<button class="rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-gray-700 hover:bg-gray-50">Send a test</button></form>
                        <form method="POST" action="{{ route('admin.my-alerts.destroy') }}">@csrf @method('DELETE')<button class="rounded-lg border border-red-200 bg-white px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50">Disconnect</button></form>
                    </div>
                </div>
                <form method="POST" action="{{ route('admin.my-alerts.update') }}" class="space-y-2">
                    @csrf @method('PUT')
                    <ul class="divide-y divide-gray-100">
                        @foreach($allowed as $key => $label)
                            <li class="flex items-start justify-between gap-4 py-2">
                                <label for="alert-{{ $key }}" class="flex-1 cursor-pointer">
                                    <span class="block text-sm font-medium text-gray-900">{{ $label }}</span>
                                    <span class="block text-xs text-gray-500">{{ $events[$key][1] ?? '' }}</span>
                                </label>
                                <input id="alert-{{ $key }}" type="checkbox" name="events[]" value="{{ $key }}" class="mt-1 h-5 w-5 rounded border-gray-300 text-primary-600" @checked($link->wants($key))>
                            </li>
                        @endforeach
                    </ul>
                    <div class="flex justify-end"><button class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">Save</button></div>
                </form>
                <p class="text-xs text-gray-500">At night, alerts that can wait arrive silently; payment errors, failed backups and site problems still ring.</p>
            @else
                @if($pending)
                    @include('partials.telegram-connect', [
                        'pending' => $pending, 'statusUrl' => route('admin.my-alerts.status'),
                        'steps' => 'Open Telegram and press Start. The link works once, for 15 minutes.',
                        'open' => 'Open Telegram',
                        'waiting' => 'Waiting for Telegram… this page updates by itself once you are connected.',
                        'check' => 'I have done it: check now',
                    ])
                @else
                    <form method="POST" action="{{ route('admin.my-alerts.connect') }}">@csrf
                        <button class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">Connect my Telegram</button></form>
                @endif
                <p class="text-sm text-gray-600">You will be able to get: {{ implode(', ', array_map('mb_strtolower', array_values($allowed))) }}.</p>
            @endif
        </div>
    </div>
</div>
@endsection
