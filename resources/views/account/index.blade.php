@extends('layouts.app')

@section('title', __('My Account'))

@section('content')
<div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-8">
    <div class="max-w-4xl mx-auto">
        <h1 class="text-2xl lg:text-3xl font-bold text-dark mb-4 lg:mb-8">{{ __('My Account') }}</h1>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-4 lg:gap-8">
            <aside class="lg:col-span-1">
                <div class="bg-white rounded-lg shadow-sm border border-gray-100 p-4 lg:p-6">
                    <div class="flex items-center gap-4 mb-4 lg:mb-6">
                        <span class="w-14 h-14 shrink-0 rounded-full bg-primary-50 text-primary font-display text-xl font-bold flex items-center justify-center" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name ?: '#', 0, 1)) }}</span>
                        <div class="min-w-0">
                            <h2 class="text-lg font-semibold text-dark truncate">{{ $user->name ?: $user->phone }}</h2>
                            <p class="text-sm text-gray-500 truncate" dir="ltr">{{ $user->email ?: ($user->name ? $user->phone : '') }}</p>
                        </div>
                    </div>
                    {{-- Phones: a grid of tiles, every section in view with no sideways swiping; computers: the list --}}
                    @php
                        $accountLinks = array_values(array_filter([
                            ['url' => route('account'), 'label' => __('Profile'), 'icon' => 'user', 'current' => true],
                            ['url' => route('orders'), 'label' => __('My Orders'), 'icon' => 'box'],
                            ['url' => route('messages.index'), 'label' => __('My messages'), 'icon' => 'chat', 'badge' => (int) ($messageBadges['customer'] ?? 0)],
                            ['url' => route('account.addresses'), 'label' => __('My addresses'), 'icon' => 'map-pin'],
                            ['url' => route('wishlist'), 'label' => __('Wishlist'), 'icon' => 'heart'],
                            \App\Services\Esim\EsimOrderService::selling() || \App\Models\EsimOrder::where('user_id', auth()->id())->exists() ? ['url' => route('account.esims'), 'label' => __('My eSIMs'), 'icon' => 'globe'] : null,
                            ['url' => route('account.rewards'), 'label' => __('Rewards'), 'icon' => 'gift'],
                            ['url' => route('account.wallet'), 'label' => __('Wallet'), 'icon' => 'bank'],
                            app(\App\Services\CreditService::class)->account($user) ? ['url' => route('account.credit'), 'label' => __('Pay later'), 'icon' => 'clock'] : null,
                            ['url' => route('quotes.index'), 'label' => __('Quote requests'), 'icon' => 'tag'],
                            ['url' => route('item-requests.index'), 'label' => __('Item requests'), 'icon' => 'search'],
                            ['url' => route('account.brands'), 'label' => __('Brands you follow'), 'icon' => 'badge'],
                            // A shop that closed (for 90 days) or is suspended still sees its Business tools records
                            \App\Business\Billing\BusinessAccess::keepsRecords($user) ? ['url' => route('account.business.records'), 'label' => __('Business records'), 'icon' => 'store'] : null,
                            ['url' => route('account.notifications'), 'label' => __('Notifications'), 'icon' => 'bell'],
                            ['url' => '#security', 'label' => __('Security'), 'icon' => 'shield'],
                        ]));
                    @endphp
                    <nav class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:block lg:space-y-1" aria-label="{{ __('Account') }}" data-account-nav>
                        @foreach($accountLinks as $link)
                            <a href="{{ $link['url'] }}" @if(! empty($link['current'])) aria-current="page" @endif
                               class="flex min-h-12 items-center gap-2 rounded-lg border px-3 py-2 text-sm lg:border-0 lg:px-4 lg:text-base {{ ! empty($link['current']) ? 'border-primary/30 bg-primary/10 font-medium text-primary' : 'border-gray-200 text-gray-700 hover:bg-gray-50 hover:text-primary' }}">
                                <x-icon :name="$link['icon']" class="h-5 w-5 shrink-0 {{ ! empty($link['current']) ? 'text-primary' : 'text-gray-400' }}" />
                                <span class="min-w-0 flex-1 leading-tight">{{ $link['label'] }}</span>
                                @if(($link['badge'] ?? 0) > 0)<span class="shrink-0 rounded-full bg-primary px-1.5 text-xs font-semibold text-white">{{ $link['badge'] }}</span>@endif
                            </a>
                        @endforeach
                    </nav>
                </div>
            </aside>

            <div class="lg:col-span-2 space-y-6">
                {{-- Only an email that was given and not confirmed; a mobile number confirmed by SMS code is enough --}}
                @if(filled($user->email) && ! $user->isEmailVerified() && ! $user->isPhoneVerified())
                    <div class="rounded-lg border border-sun bg-sun-soft px-4 py-3 text-sm text-sun-ink flex flex-wrap items-center justify-between gap-2">
                        <span>{{ __('Your email is not verified yet.') }}</span>
                        <a href="{{ route('verification.notice') }}" class="font-semibold underline">{{ __('Verify now') }}</a>
                    </div>
                @endif

                <section class="bg-white rounded-lg shadow-sm border border-gray-100 p-6">
                    <div class="flex items-center justify-between gap-3 mb-5">
                        <h2 class="text-xl font-semibold text-dark">{{ __('Profile Information') }}</h2>
                        <a href="{{ route('account.edit') }}" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">{{ __('Edit') }}</a>
                    </div>
                    <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2 text-sm">
                        <div><dt class="text-gray-500">{{ __('Name') }}</dt><dd class="text-gray-900">@if(filled($user->name)){{ $user->name }}@else{{ __('Not added') }} <a href="{{ route('account.edit') }}" class="font-medium text-primary hover:underline">{{ __('Add your name') }}</a>@endif</dd></div>
                        <div><dt class="text-gray-500">{{ __('Email') }}</dt><dd class="text-gray-900" dir="ltr">{{ $user->email ?: __('Not added') }}</dd></div>
                        <div><dt class="text-gray-500">{{ __('Phone') }}</dt><dd class="text-gray-900" dir="ltr">{{ $user->phone ?: __('Not added') }}@if($user->phone && $user->isPhoneVerified()) <span class="text-xs text-green-700">({{ __('verified') }})</span>@endif</dd></div>
                        <div><dt class="text-gray-500">{{ __('Language') }}</dt><dd class="text-gray-900">{{ ($user->preferred_language ?? 'en') === 'dv' ? 'ދިވެހި' : 'English' }}</dd></div>
                        <div class="sm:col-span-2"><dt class="text-gray-500">{{ __('Delivery address') }}</dt>
                            <dd class="text-gray-900">@if($user->address){{ $user->address }}@if($user->city), {{ $user->city }}@endif @if($user->state){{ $user->state }}@endif @if($user->postal_code){{ $user->postal_code }}@endif @else{{ __('Not added') }}@endif
                                <a href="{{ route('account.addresses') }}" class="ms-2 text-primary hover:underline">{{ __('Manage saved addresses') }}</a></dd></div>
                        <div><dt class="text-gray-500">{{ __('Member Since') }}</dt><dd class="text-gray-900">{{ $user->created_at->translatedFormat('j F Y') }}</dd></div>
                        <div><dt class="text-gray-500">{{ __('Loyalty Points') }}</dt><dd class="text-gray-900">{{ max(0, (int) $user->loyalty_points) }} · <a href="{{ route('account.rewards') }}" class="text-primary hover:underline">{{ __('Rewards') }}</a></dd></div>
                        <div><dt class="text-gray-500">{{ __('Wallet balance') }}</dt><dd class="text-gray-900" dir="ltr">{{ \App\Support\Money::format($user->wallet_balance) }} · <a href="{{ route('account.wallet') }}" class="text-primary hover:underline">{{ __('Wallet') }}</a></dd></div>
                    </dl>
                </section>

                @if(\App\Notifications\Channels\WebPushChannel::configured())
                    <section id="notifications" class="bg-white rounded-lg shadow-sm border border-gray-100 p-6 scroll-mt-36" data-push data-state="off"
                             data-key="{{ config('webpush.public_key') }}" data-store="{{ route('account.push.store') }}" data-destroy="{{ route('account.push.destroy') }}"
                             data-labels="{{ json_encode([
                                 'on' => __('Get order updates on this device'),
                                 'off' => __('Turn off updates on this device'),
                                 'statusOn' => __('On. You will get a notification when an order is paid, sent or delivered.'),
                                 'statusOff' => __('Off. Turn on to be told when your order is paid, sent or delivered.'),
                                 'unsupported' => __('Your browser does not support notifications.'),
                                 'denied' => __('Notifications are blocked for iruali in your browser settings.'),
                                 'failed' => __('Could not change notifications. Please try again.'),
                             ]) }}">
                        <h2 class="text-xl font-semibold text-dark">{{ __('Notifications') }}</h2>
                        <p class="mt-1 text-sm text-gray-600" data-push-status>{{ __('Off. Turn on to be told when your order is paid, sent or delivered.') }}</p>
                        <button type="button" data-push-toggle class="mt-4 rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">{{ __('Get order updates on this device') }}</button>
                    </section>
                @endif

                <section id="security" class="bg-white rounded-lg shadow-sm border border-gray-100 p-6 scroll-mt-36 space-y-6">
                    <h2 class="text-xl font-semibold text-dark">{{ __('Security') }}</h2>

                    @php $freshCode = \App\Http\Controllers\Customer\CodeLoginController::recentlySignedInWithCode(request()); @endphp
                    @if($user->hasPassword() || $freshCode || filled($user->phone_verified_at))
                    <form method="POST" action="{{ route('account.password') }}" class="space-y-3 max-w-md" data-password-form>
                        @csrf @method('PUT')
                        <h3 class="font-medium text-gray-900">{{ $user->hasPassword() ? __('Change password') : __('Set a password') }}</h3>
                        @if($freshCode)
                        <p class="rounded-md bg-primary-50 px-3 py-2 text-sm text-primary-800" data-fresh-code>{{ __('You signed in with a code, so you can set a new password now without the old one.') }}</p>
                        @elseif($user->hasPassword())
                        <div>
                            <label for="current_password" class="block text-sm text-gray-700">{{ __('Current password') }}</label>
                            <input id="current_password" name="current_password" type="password" autocomplete="current-password" required class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 text-sm focus:ring-2 focus:ring-primary-500 focus:border-primary-500 @error('current_password') border-red-500 @enderror">
                            @error('current_password')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                        </div>
                        @endif
                        <div>
                            <label for="password" class="block text-sm text-gray-700">{{ __('New password') }}</label>
                            <input id="password" name="password" type="password" autocomplete="new-password" required class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 text-sm focus:ring-2 focus:ring-primary-500 focus:border-primary-500 @error('password') border-red-500 @enderror">
                            <p class="mt-1 text-xs text-gray-500">{{ __('At least 8 characters with upper and lower case letters, a number and a symbol.') }}</p>
                            @error('password')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <label for="password_confirmation" class="block text-sm text-gray-700">{{ __('Confirm password') }}</label>
                            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" required class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 text-sm focus:ring-2 focus:ring-primary-500 focus:border-primary-500">
                        </div>
                        <button type="submit" class="min-h-11 rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover">{{ __('Change password') }}</button>
                    </form>
                    @endif

                    @include('account._social_accounts', ['user' => $user])

                    <form method="POST" action="{{ route('account.marketing') }}" class="border-t border-gray-100 pt-5 flex flex-wrap items-center justify-between gap-3">
                        @csrf @method('PUT')
                        <div>
                            <h3 class="font-medium text-gray-900">{{ __('Marketing emails') }}</h3>
                            <p class="text-sm text-gray-600">{{ $user->marketing_opt_out_at ? __('Off. You only get emails about your orders.') : __('On. Offers and reminders about items left in your cart.') }}</p>
                        </div>
                        <input type="hidden" name="marketing_emails" value="{{ $user->marketing_opt_out_at ? 1 : 0 }}">
                        <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">{{ $user->marketing_opt_out_at ? __('Turn on') : __('Turn off') }}</button>
                    </form>

                    <div class="border-t border-gray-100 pt-5 flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h3 class="font-medium text-gray-900">{{ __('Two-step sign-in') }}</h3>
                            <p class="text-sm text-gray-600">{{ $user->isTwoFactorEnabled() ? __('On. A code from your authenticator app is needed to sign in.') : __('Off. Add a code from an authenticator app to protect your account.') }}</p>
                        </div>
                        <a href="{{ route('profile.2fa.setup') }}" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">{{ $user->isTwoFactorEnabled() ? __('Manage') : __('Turn on') }}</a>
                    </div>

                    <form method="POST" action="{{ route('account.sign-out-everywhere') }}" class="border-t border-gray-100 pt-5 flex flex-wrap items-center justify-between gap-3" data-sign-out-everywhere>
                        @csrf
                        <div>
                            <h3 class="font-medium text-gray-900">{{ __('Sign out everywhere') }}</h3>
                            <p class="text-sm text-gray-600">{{ __('Lost a phone or used a shared computer? Sign out on every other device. You stay signed in here.') }}</p>
                        </div>
                        <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50">{{ __('Sign out everywhere') }}</button>
                    </form>

                    @php
                        $accounts = app(\App\Services\CustomerAccountService::class);
                        $deleteBlocked = $accounts->notACustomer($user) ? __('Shop and staff accounts are closed by the iruali team. Please contact us.') : $accounts->eraseProblem($user);
                    @endphp
                    <details class="border-t border-gray-100 pt-5" id="delete-account" @if($errors->deleteAccount->any()) open @endif>
                        <summary class="cursor-pointer font-medium text-gray-900">{{ __('Delete my account') }}</summary>
                        <div class="mt-3 max-w-md space-y-3 text-sm">
                            <p class="text-gray-600">{{ __('This removes your name, email, phone, addresses, saved lists and points. Your past orders stay in our records without your details, as the law requires. It cannot be undone.') }}</p>
                            @if($deleteBlocked)
                                <p class="rounded-md bg-amber-50 px-3 py-2 text-amber-800">{{ $deleteBlocked }}</p>
                            @else
                                <form method="POST" action="{{ route('account.delete') }}" class="space-y-3" data-delete-account>
                                    @csrf @method('DELETE')
                                    @if($user->hasPassword() && ! $freshCode)
                                        <div>
                                            <label for="delete_password" class="block text-sm text-gray-700">{{ __('Your password') }}</label>
                                            <input id="delete_password" name="password" type="password" autocomplete="current-password" required class="mt-1 block w-full rounded-md border border-gray-300 px-3 py-2 text-sm">
                                            @error('password', 'deleteAccount')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                                        </div>
                                    @endif
                                    <label class="flex items-start gap-2"><input type="checkbox" name="confirm" value="1" required class="mt-1"> <span>{{ __('Yes, delete my account and my personal data') }}</span></label>
                                    @error('confirm', 'deleteAccount')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                                    <button type="submit" class="min-h-11 rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700">{{ __('Delete my account') }}</button>
                                </form>
                            @endif
                        </div>
                    </details>
                </section>
            </div>
        </div>
    </div>
</div>
@endsection
