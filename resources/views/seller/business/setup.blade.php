@extends('layouts.app')

{{-- Business tools → set-up (docs/BUSINESS_TOOLS_BUILD.md, part 2): the kind of business, asked once. --}}
@section('title', __('Set up Business tools'))

@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('Set up Business tools')])
    <div class="max-w-2xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        <form method="POST" action="{{ route('seller.business.setup.store') }}" class="space-y-4 rounded-lg bg-white p-4 shadow sm:p-6" data-business-setup>
            @csrf
            <fieldset>
                <legend class="text-base font-semibold text-gray-900">{{ __('What kind of business is this?') }}</legend>
                <p class="mt-1 text-sm text-gray-600">{{ $settings?->kindLocked() ? __('Set once: your books have started, so it stays as it is.') : __('It sets the words, units and expense categories you see. You choose it once: it can still change until you post anything.') }}</p>
                <div class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2">
                    @foreach($kinds as $key => $kind)
                        <label class="flex min-h-11 cursor-pointer items-center gap-3 rounded-lg border border-gray-200 px-3 py-2 has-[:checked]:border-primary-600 has-[:checked]:bg-primary-50">
                            <input type="radio" name="kind" value="{{ $key }}" @checked(old('kind', $settings?->kind) === $key) @disabled($settings?->kindLocked() && $settings->kind !== $key) class="h-5 w-5 border-gray-300 text-primary-600" required>
                            <span class="text-sm font-medium text-gray-900">{{ __($kind['name']) }}</span>
                        </label>
                    @endforeach
                </div>
                @error('kind')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
            </fieldset>
            @if($trips)
                <div data-setup-loss-rule>
                    <label for="loss_rule" class="block text-base font-semibold text-gray-900">{{ __('When a :trip loses money', ['trip' => mb_strtolower(__($settings?->word('trip') ?? 'Trip'))]) }}</label>
                    <p class="mt-1 text-sm text-gray-600">{{ __('Your usual choice for each new one. Each can still be changed while it is open.') }}</p>
                    <select id="loss_rule" name="loss_rule" class="mt-2 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <option value="owner" @selected(old('loss_rule', $settings?->loss_rule ?? 'owner') === 'owner')>{{ __('The owner carries the loss') }}</option>
                        <option value="carry" @selected(old('loss_rule', $settings?->loss_rule) === 'carry')>{{ __('Carry it into the next one as an expense') }}</option>
                    </select>
                    @error('loss_rule')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
            @endif
            <p class="rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700" data-setup-gst>
                {{ $gstRegistered ? __('Your shop is GST-registered: GST is worked out on your invoices and bills.') : __('Your shop is not GST-registered: no GST is added to your invoices and bills.') }}
                <a href="{{ route('seller.settings.tax') }}" class="text-primary-700 underline">{{ __('Change in Settings → Tax') }}</a>
            </p>
            <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ $settings ? __('Save') : __('Start') }}</button>
        </form>
    </div>
</div>
@endsection
