@extends('layouts.app')

@section('title', __('Top up your eSIM').' - iruali')

@section('content')
@php use App\Support\Money; @endphp
<div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 py-6 lg:py-8 space-y-6">
    <header>
        <a href="{{ $token ? $order->esimLink() : $order->customerUrl() }}" class="text-sm text-primary hover:underline">{{ __('Back to my eSIM') }}</a>
        <h1 class="mt-1 text-3xl font-bold text-dark">{{ __('Top up your eSIM') }}</h1>
        <p class="mt-1 flex items-center gap-2 text-gray-600"><span class="text-2xl leading-none" aria-hidden="true">{{ $esim->flag() }}</span><span>{{ $esim->location_name ?: $esim->location_code }} · {{ __('Order :number', ['number' => $order->order_number]) }}</span></p>
    </header>

    <section class="rounded-2xl border border-gray-200 bg-white p-4 shadow-sm sm:p-6">@include('esim._usage', ['esim' => $esim])</section>

    @if($error)
        <p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $error }}</p>
    @elseif(! $esim->canBeToppedUp())
        <p class="rounded-lg border border-gray-200 bg-white p-4 text-sm text-gray-700">{{ $esim->can_top_up ? __('This eSIM has ended, so it cannot be topped up. Buy a new eSIM for your next trip.') : __('This plan cannot be topped up. If you need more data, buy a new eSIM.') }}
            <a href="{{ route('esim') }}" class="text-primary underline">{{ __('See eSIM plans') }}</a></p>
    @elseif($plans->isEmpty())
        <p class="rounded-lg border border-gray-200 bg-white p-4 text-sm text-gray-700">{{ __('There are no top-up plans for this eSIM right now.') }}</p>
    @else
        <form method="POST" action="{{ route('esim.topup.buy', array_filter(['order' => $order->id, 'token' => $token])) }}" class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:p-6 space-y-4">
            @csrf
            <div>
                <h2 class="text-lg font-semibold text-dark">{{ __('Choose a top-up') }}</h2>
                <p class="text-sm text-gray-500">{{ __('Added to the eSIM already on your phone: more data and more days, nothing to install. Prices include GST.') }}</p>
            </div>
            <div class="space-y-2">
                @foreach($plans as $plan)
                    <label class="flex cursor-pointer items-center gap-3 rounded-lg border border-gray-200 p-3 hover:border-primary has-[:checked]:border-primary has-[:checked]:bg-primary/5">
                        <input type="radio" name="plan" value="{{ $plan['packageCode'] }}" class="h-5 w-5 text-primary focus:ring-primary" @checked(old('plan') === $plan['packageCode'] || ($loop->first && ! old('plan'))) required>
                        <span class="min-w-0 flex-1 font-semibold text-dark"><bdi dir="ltr">{{ \App\Models\EsimOrder::bytesLabel((int) ($plan['volume'] ?? 0)) }}</bdi> <span class="font-normal text-gray-600">· {{ trans_choice(':count day|:count days', (int) ($plan['duration'] ?? 0), ['count' => (int) ($plan['duration'] ?? 0)]) }}</span></span>
                        <span class="shrink-0 font-bold text-dark">{{ Money::format($plan['sell']) }}</span>
                    </label>
                @endforeach
            </div>
            @error('plan')<p class="text-sm text-danger">{{ $message }}</p>@enderror
            <label class="flex items-start gap-2 text-sm text-gray-700">
                <input type="checkbox" name="agree" value="1" class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary" required>
                <span>{!! __('I accept the :terms and the :refunds. I understand that a top-up is added at once and cannot be refunded.', [
                    'terms' => '<a href="'.e(route('policies.terms')).'" target="_blank" class="text-primary underline">'.e(__('Terms & Conditions')).'</a>',
                    'refunds' => '<a href="'.e(route('policies.refunds')).'" target="_blank" class="text-primary underline">'.e(__('Returns, Refunds & Cancellations')).'</a>',
                ]) !!}</span>
            </label>
            @error('agree')<p class="text-sm text-danger">{{ $message }}</p>@enderror
            @if($payWith === \App\Services\ManualPaymentService::TRANSFER)
                <button class="min-h-12 w-full rounded-lg bg-primary px-4 py-3 font-semibold text-white hover:bg-primary-hover" data-esim-pay="transfer">{{ __('Order and pay by bank transfer') }}</button>
                <p class="text-xs text-gray-500" data-esim-transfer-note>{{ __('Card payment is not available right now. The next page shows our bank account: transfer the amount and upload the slip there. We check it and then your QR code appears on your order page and is emailed to you, usually within a few hours during the day.') }}</p>
            @elseif($payWith)
                <button class="min-h-12 w-full rounded-lg bg-primary px-4 py-3 font-semibold text-white hover:bg-primary-hover" data-esim-pay="card">{{ __('Pay by card') }}</button>
            @else
                <p class="rounded-lg border border-sun bg-sun-soft px-4 py-3 text-sm text-sun-ink">{{ __('Payment is not available right now, so eSIMs can\'t be bought. Please try again later.') }}</p>
            @endif
        </form>
    @endif
</div>
@endsection
