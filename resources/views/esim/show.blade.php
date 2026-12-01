@extends('layouts.app')

@section('title', __('eSIM for :place', ['place' => $location->name]).' - iruali')

@section('content')
@php
    use App\Support\Money;
    $user = auth()->user();
    $chosen = (int) old('package', $packages->first()->id);
@endphp
<div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 py-6 lg:py-8 space-y-6">
    @if($preview)
        <div class="rounded-lg border border-sun bg-sun-soft px-4 py-3 text-sm text-sun-ink">Preview: eSIMs are not on sale yet. A purchase you make here is a real one, paid by card and bought from eSIM Access.</div>
    @endif

    <header>
        <a href="{{ route('esim') }}" class="text-sm text-primary hover:underline">{{ __('All destinations') }}</a>
        <h1 class="mt-1 text-3xl font-bold text-dark">{{ __('eSIM for :place', ['place' => $location->name]) }}</h1>
        @if($networks->isNotEmpty())<p class="mt-1 text-sm text-gray-600">{{ __('Networks: :list', ['list' => $networks->take(6)->join(', ')]) }}</p>@endif
        @if($location->isRegion() && $location->countries)
            <p class="mt-1 text-sm text-gray-600">{{ __('Works in: :list', ['list' => collect($location->countries)->pluck('name')->join(', ')]) }}</p>
        @endif
    </header>

    <form method="POST" action="{{ route('esim.buy', strtolower($location->code)) }}" class="space-y-6">
        @csrf
        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
            <h2 class="text-lg font-semibold text-dark">{{ __('1. Choose your plan') }}</h2>
            <p class="text-sm text-gray-500">{{ __('One amount of data for the whole trip. Prices include GST.') }}</p>
            <div class="mt-4 space-y-2">
                @foreach($packages as $package)
                    <label class="flex cursor-pointer items-center gap-3 rounded-lg border border-gray-200 p-3 hover:border-primary has-[:checked]:border-primary has-[:checked]:bg-primary/5" data-esim-plan="{{ $package->id }}">
                        <input type="radio" name="package" value="{{ $package->id }}" class="h-5 w-5 text-primary focus:ring-primary" @checked($chosen === $package->id) required>
                        <span class="min-w-0 flex-1">
                            <span class="block font-semibold text-dark">{{ $package->dataLabel() }} <span class="font-normal text-gray-600">· {{ trans_choice(':count day|:count days', $package->duration, ['count' => $package->duration]) }}</span></span>
                            <span class="block text-xs text-gray-500">@if($package->speed)<span dir="ltr">{{ $package->speed }}</span> · @endif{{ $package->canTopUp() ? __('More data can be added later') : __('One-time plan') }} · {{ $package->active_type === 1 ? __('Starts when installed') : __('Starts on first connection') }}</span>
                        </span>
                        <span class="shrink-0 font-bold text-dark">{{ Money::format($pricing->price($package)) }}</span>
                    </label>
                @endforeach
            </div>
            @error('package')<p class="mt-2 text-sm text-danger">{{ $message }}</p>@enderror
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:p-6 text-sm text-gray-700 space-y-2">
            <h2 class="text-lg font-semibold text-dark">{{ __('2. Before you buy') }}</h2>
            <p>{{ __('Dial *#06# on your phone. If you see an EID number, it supports eSIM. No EID: this eSIM will not work on it.') }}</p>
            <p>{{ __('Your phone must not be locked to one operator.') }}</p>
            <p>{{ __('These plans are for mobile data only: no calls or SMS on the eSIM. Keep your usual SIM in for calls.') }}</p>
            <p>{{ __('Install the eSIM on Wi-Fi with the QR code. A plan that "starts when installed" should be installed only after you arrive.') }}</p>
            <p>{{ __('The QR code works once. Do not delete the eSIM from your phone until your trip is over.') }}</p>
        </section>

        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:p-6 space-y-4">
            <h2 class="text-lg font-semibold text-dark">{{ __('3. Pay') }}</h2>
            @if(! $user)
                <p class="text-sm text-gray-600">{{ __('No account needed. We send the eSIM to this email.') }} <a href="{{ route('login') }}" class="text-primary underline">{{ __('Sign in') }}</a></p>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div><label for="esim-name" class="block text-sm font-medium text-gray-700">{{ __('Full name') }}</label>
                        <input id="esim-name" name="name" value="{{ old('name') }}" required autocomplete="name" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                        @error('name')<p class="mt-1 text-sm text-danger">{{ $message }}</p>@enderror</div>
                    <div><label for="esim-phone" class="block text-sm font-medium text-gray-700">{{ __('Mobile number') }}</label>
                        <input id="esim-phone" name="phone" type="tel" value="{{ old('phone') }}" required autocomplete="tel" dir="ltr" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                        @error('phone')<p class="mt-1 text-sm text-danger">{{ $message }}</p>@enderror</div>
                </div>
            @endif
            @if(! $user || blank($user->email))
                <div><label for="esim-email" class="block text-sm font-medium text-gray-700">{{ __('Email address') }}</label>
                    <input id="esim-email" name="email" type="email" value="{{ old('email') }}" required autocomplete="email" dir="ltr" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                    @error('email')<p class="mt-1 text-sm text-danger">{{ $message }}</p>@enderror</div>
            @else
                <p class="text-sm text-gray-600">{{ __('Your eSIM will be on your order page and sent to :email.', ['email' => $user->email]) }}</p>
            @endif

            <label class="flex items-start gap-2 text-sm text-gray-700">
                <input type="checkbox" name="agree" value="1" class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary" @checked(old('agree')) required>
                <span>{!! __('I accept the :terms and the :refunds. I understand that an eSIM that has been installed cannot be refunded.', [
                    'terms' => '<a href="'.e(route('policies.terms')).'" target="_blank" class="text-primary underline">'.e(__('Terms & Conditions')).'</a>',
                    'refunds' => '<a href="'.e(route('policies.refunds')).'" target="_blank" class="text-primary underline">'.e(__('Returns, Refunds & Cancellations')).'</a>',
                ]) !!}</span>
            </label>
            @error('agree')<p class="text-sm text-danger">{{ $message }}</p>@enderror

            @if($paymentsOpen)
                <button class="min-h-12 w-full rounded-lg bg-primary px-4 py-3 font-semibold text-white hover:bg-primary-hover">{{ __('Pay by card') }}</button>
                <p class="text-xs text-gray-500">{{ __('You pay on Bank of Maldives\' secure page. Transaction currency: MVR. Merchant outlet country: Maldives. Your QR code appears on your order page as soon as the payment is confirmed, usually within a minute.') }}</p>
            @else
                <p class="rounded-lg border border-sun bg-sun-soft px-4 py-3 text-sm text-sun-ink">{{ __('Card payment is not available right now, so eSIMs can\'t be bought. Please try again later.') }}</p>
            @endif
        </section>
    </form>
</div>
@endsection
