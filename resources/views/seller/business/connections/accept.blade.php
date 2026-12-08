@extends('layouts.app')

{{-- Business tools → a trade connection invitation, opened by the other business (part 12) --}}
@section('title', __('Trade connection'))

@section('content')
<div class="min-h-screen bg-gray-100 pb-12">
    <div class="max-w-xl mx-auto space-y-4 px-4 py-6 sm:px-6 lg:px-8">
        <section class="rounded-lg bg-white p-4 shadow sm:p-6" data-invite>
            @if($from)
                <h1 class="text-lg font-semibold text-gray-900">{{ __(':shop wants to link your businesses on iruali', ['shop' => $from->shopName()]) }}</h1>
                <p class="mt-2 text-sm text-gray-600">{{ __('Their invoices to you will arrive in your Business tools inbox as bills to confirm, and payments either of you records will ask the other to confirm. Neither of you sees the other\'s books.') }}</p>
                @if(auth()->user()?->is_seller)
                    <form method="POST" action="{{ route('seller.business.connections.accept', $code) }}" class="mt-4">@csrf
                        @error('link')<p class="mb-2 text-sm text-red-700">{{ $message }}</p>@enderror
                        <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Link our businesses') }}</button>
                    </form>
                @else
                    <p class="mt-4 text-sm text-amber-800">{{ __('Sign in as your shop\'s owner to accept.') }}</p>
                @endif
            @else
                <p class="text-sm text-gray-700">{{ __('This invitation link does not work any more. Ask for a new one.') }}</p>
            @endif
        </section>
    </div>
</div>
@endsection
