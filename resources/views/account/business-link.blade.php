@extends('layouts.app')

{{-- A shop's link to show this account what its records say about them (Business tools) --}}
@section('title', __('Link to :shop', ['shop' => $shop->shopName()]))

@section('content')
<div class="mx-auto max-w-xl px-4 py-6 sm:px-6">
    <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-account-link-page>
        <h1 class="text-lg font-semibold text-gray-900">{{ __(':shop keeps you in its records as :name', ['shop' => $shop->shopName(), 'name' => $party->name]) }}</h1>
        <p class="mt-2 text-sm text-gray-600">{{ __('Link your iruali account to see what is about you: your pay and shares, or the bills the shop sends you. The shop sees nothing more of your account.') }}</p>
        @error('link')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        <form method="POST" action="{{ request()->fullUrl() }}" class="mt-4">@csrf
            <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Link my account') }}</button>
        </form>
    </section>
</div>
@endsection
