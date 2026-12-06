@extends('layouts.app')

@section('title', __('Notifications'))

@section('content')
<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
    <div class="max-w-4xl mx-auto">
        <h1 class="text-3xl font-bold text-dark mb-8">{{ __('Notifications') }}</h1>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
            <aside class="lg:col-span-1">
                <div class="bg-white rounded-lg shadow-sm border border-gray-100 p-6">
                    <nav class="space-y-1" aria-label="{{ __('Account') }}">
                        <a href="{{ route('account') }}" class="flex min-h-11 items-center px-4 py-2 text-gray-600 hover:text-primary hover:bg-gray-50 rounded-lg">{{ __('Profile') }}</a>
                        <a href="{{ route('orders') }}" class="flex min-h-11 items-center px-4 py-2 text-gray-600 hover:text-primary hover:bg-gray-50 rounded-lg">{{ __('My Orders') }}</a>
                        <a href="{{ route('wishlist') }}" class="flex min-h-11 items-center px-4 py-2 text-gray-600 hover:text-primary hover:bg-gray-50 rounded-lg">{{ __('Wishlist') }}</a>
                        <a href="{{ route('account.brands') }}" class="flex min-h-11 items-center px-4 py-2 text-gray-600 hover:text-primary hover:bg-gray-50 rounded-lg">{{ __('Brands you follow') }}</a>
                        <a href="{{ route('account.notifications') }}" class="flex min-h-11 items-center px-4 py-2 text-primary bg-primary/10 rounded-lg font-medium" aria-current="page">{{ __('Notifications') }}</a>
                        @if(\App\Services\Esim\EsimOrderService::selling() || \App\Models\EsimOrder::where('user_id', auth()->id())->exists())<a href="{{ route('account.esims') }}" class="flex min-h-11 items-center px-4 py-2 text-gray-600 hover:text-primary hover:bg-gray-50 rounded-lg">{{ __('My eSIMs') }}</a>@endif
                    </nav>
                </div>
            </aside>

            <div class="lg:col-span-2 space-y-6">
                <section class="bg-white rounded-lg shadow-sm border border-gray-100 p-6">
                    <h2 class="text-xl font-semibold text-dark mb-1">{{ __('How should we reach you?') }}</h2>
                    <p class="text-sm text-gray-600 mb-5">{{ __('Choose email, text message (SMS) or both for each kind of message.') }}</p>

                    @unless($smsAvailable)
                        <div class="mb-5 rounded-lg border border-sun bg-sun-soft px-4 py-3 text-sm text-sun-ink">
                            @if($user->phone)
                                {{ __('Text messages need a verified mobile number.') }}
                                @if($smsLive)<a href="{{ route('verification.notice') }}" class="font-semibold underline">{{ __('Verify your phone') }}</a>@endif
                            @else
                                {{ __('Add a mobile number to your profile to get text messages.') }}
                                <a href="{{ route('account.edit') }}" class="font-semibold underline">{{ __('Edit profile') }}</a>
                            @endif
                        </div>
                    @endunless

                    <form method="POST" action="{{ route('account.notifications.update') }}" class="space-y-5">
                        @csrf @method('PUT')
                        @foreach($types as $type => [$label, $description])
                            <fieldset class="border-t border-gray-100 pt-4 first:border-0 first:pt-0">
                                <legend class="font-medium text-gray-900">{{ $label }}</legend>
                                <p class="text-sm text-gray-500 mb-2">{{ $description }}</p>
                                <div class="flex flex-wrap gap-4 text-sm">
                                    @foreach($choices[$type] as $value => $choice)
                                        @php $needsPhone = in_array($value, ['sms', 'both'], true); @endphp
                                        <label class="inline-flex items-center gap-2 {{ $needsPhone && ! $smsAvailable ? 'text-gray-400' : 'text-gray-800' }}">
                                            <input type="radio" name="{{ $type }}" value="{{ $value }}" class="text-primary focus:ring-primary"
                                                   @checked(old($type, $current[$type]) === $value) @disabled($needsPhone && ! $smsAvailable)>
                                            {{ $choice }}
                                        </label>
                                    @endforeach
                                </div>
                                @if(in_array($type, ['brand_updates', 'wishlist_price_drops'], true) && $user->marketing_opt_out_at)
                                    <p class="mt-1 text-xs text-gray-500">{{ __('Marketing emails are off, so these are not sent until you turn them back on in My Account.') }}</p>
                                @endif
                                @error($type)<p class="mt-1 text-sm text-danger">{{ $message }}</p>@enderror
                            </fieldset>
                        @endforeach
                        <button type="submit" class="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover">{{ __('Save settings') }}</button>
                    </form>
                </section>

                @if($telegramOn)
                    <section class="bg-white rounded-lg shadow-sm border border-gray-100 p-6 space-y-4" id="telegram">
                        <div>
                            <h2 class="text-xl font-semibold text-dark mb-1">{{ __('Telegram') }}</h2>
                            <p class="text-sm text-gray-600">{{ __('Get your order and delivery updates on Telegram too. It is free, and your email and text messages carry on as you chose above.') }}</p>
                        </div>
                        @if($telegramLink)
                            <p class="text-sm text-gray-800">{{ __('Connected: :name', ['name' => $telegramLink->chat_title ?: __('your Telegram')]) }}</p>
                            <form method="POST" action="{{ route('account.telegram.destroy') }}">@csrf @method('DELETE')
                                <button class="min-h-11 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">{{ __('Disconnect Telegram') }}</button></form>
                        @else
                            @if($telegramPending)
                                @include('partials.telegram-connect', [
                                    'pending' => $telegramPending, 'statusUrl' => route('account.telegram.status'),
                                    'steps' => __('Open Telegram and press Start. The link works once, for 15 minutes.'),
                                    'open' => __('Open Telegram'),
                                    'waiting' => __('Waiting for Telegram… this page updates by itself once you are connected.'),
                                    'check' => __('I have done it: check now'),
                                ])
                            @else
                                <form method="POST" action="{{ route('account.telegram.connect') }}">@csrf
                                    <button class="min-h-11 rounded-lg bg-[#229ED9] px-4 py-2 text-sm font-semibold text-white hover:opacity-90">{{ __('Connect Telegram') }}</button></form>
                            @endif
                            <p class="text-xs text-gray-500">{{ __('The only real iruali bot is the one this button opens. We never ask for a code or password on Telegram.') }}</p>
                        @endif
                    </section>
                @endif
                <p class="text-xs text-gray-500">{{ __('Verification codes and messages about your account security are always sent, whatever you choose here.') }}</p>
            </div>
        </div>
    </div>
</div>
@endsection
