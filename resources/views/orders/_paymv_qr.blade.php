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
        <p class="mt-2 text-xs text-gray-600">{{ __('Open your bank\'s app, choose "Scan QR" and scan this code: the account and the amount (:amount) are filled in for you. On this phone? Press "Save QR code" and choose "Save Image", then pick it from the app\'s scanner.', ['amount' => \App\Support\Money::format($order->cardAmount())]) }}</p>
        {{-- A phone's share sheet has "Save Image" (iPhone Safari does nothing useful with a download link to a
             data: address); elsewhere the picture is downloaded. Hidden without JavaScript: press and hold still works. --}}
        <button type="button" hidden data-paymv-save data-name="iruali-{{ $order->order_number }}-qr.png" class="mt-2 inline-flex min-h-11 items-center justify-center rounded-lg border border-primary-300 bg-white px-4 text-sm font-semibold text-primary-700 hover:bg-primary-50">{{ __('Save QR code') }}</button>
        <p class="mt-2 text-xs text-gray-500">{{ __('Type the order number :number as the remarks if the app asks.', ['number' => $order->order_number]) }}</p>
    </div>
    @once
        <script @nonce>
            document.addEventListener('DOMContentLoaded', function () {
                document.querySelectorAll('[data-paymv-save]').forEach(function (button) {
                    var image = button.closest('[data-paymv-qr]').querySelector('img');
                    if (!image || !window.fetch || !window.Blob) { return; }
                    // The picture is made ready now, so the press itself opens the share sheet: an iPhone refuses to
                    // share after a wait
                    fetch(image.src).then(function (r) { return r.blob(); }).then(function (blob) {
                        var name = button.dataset.name, file = null;
                        try { file = new File([blob], name, { type: 'image/png' }); } catch (e) {}
                        button.hidden = false;
                        button.addEventListener('click', function () {
                            if (file && navigator.canShare && navigator.canShare({ files: [file] })) {
                                navigator.share({ files: [file] }).catch(function () {});

                                return;
                            }
                            var url = URL.createObjectURL(blob), link = document.createElement('a');
                            link.href = url; link.download = name; document.body.appendChild(link); link.click(); link.remove();
                            setTimeout(function () { URL.revokeObjectURL(url); }, 10000);
                        });
                    }).catch(function () {});
                });
            });
        </script>
    @endonce
@endif
