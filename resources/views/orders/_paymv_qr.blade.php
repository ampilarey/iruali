{{-- The Maldives national QR (PayMV QR) for a bank transfer, with this order's amount in it (App\Support\PayMvQr).
     Shown only when an admin saved the account's QR text. Needs $order. --}}
@php
    $qrText = \App\Support\PayMvQr::forAmount($order->cardAmount());
    $qrImage = $qrText ? \App\Support\PayMvQr::image($qrText) : null;
@endphp
@if($qrImage)
    <div class="rounded-lg bg-white p-3 text-center" data-paymv-qr>
        <p class="font-medium text-gray-900">{{ __('Or scan to pay (PayMV QR)') }}</p>
        <img src="{{ $qrImage }}" alt="{{ __('PayMV QR code for this payment') }}" width="220" height="220" class="mx-auto mt-2 h-auto w-56 max-w-full">
        <p class="mt-2 text-xs text-gray-600">{{ __('Open your bank\'s app, choose "Scan QR" and scan this code: the account and the amount (:amount) are filled in for you. On this phone? Press and hold the code to save it to your photos, then pick it from the app\'s scanner.', ['amount' => \App\Support\Money::format($order->cardAmount())]) }}</p>
        <a href="{{ $qrImage }}" download="iruali-{{ $order->order_number }}-qr.png" class="mt-2 inline-flex min-h-11 items-center justify-center rounded-lg border border-primary-300 bg-white px-4 text-sm font-semibold text-primary-700 hover:bg-primary-50" data-paymv-save>{{ __('Save QR code') }}</a>
        <p class="mt-2 text-xs text-gray-500">{{ __('Type the order number :number as the remarks if the app asks.', ['number' => $order->order_number]) }}</p>
    </div>
@endif
