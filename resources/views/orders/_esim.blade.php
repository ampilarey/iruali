{{-- A travel eSIM order (docs/ESIM_PLAN.md): the eSIM's QR code and install steps once it is issued,
     "being prepared" with a check every few seconds until then. Needs $order; shown to the order's
     buyer (order page) or the holder of the guest link. --}}
@php $esim = $order->esim; @endphp
@if($esim && $esim->status !== \App\Models\EsimOrder::AWAITING_PAYMENT)
    <section class="mb-6 rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:p-6" data-esim="{{ $esim->status }}">
        <h2 class="text-lg font-semibold text-dark">{{ __('Your travel eSIM') }}</h2>
        <p class="text-sm text-gray-600">{{ $esim->location_name ?: $esim->location_code }} · {{ $esim->dataLabel() }} · {{ trans_choice(':count day|:count days', $esim->duration, ['count' => $esim->duration]) }}</p>

        @if($esim->status === \App\Models\EsimOrder::ORDERING)
            <div class="mt-4 rounded-lg border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900" data-esim-waiting data-status-url="{{ route('esim.status', array_filter(['order' => $order->id, 'token' => $order->guest_token])) }}">
                <p class="font-semibold">{{ __('We are preparing your eSIM…') }}</p>
                <p class="mt-1">{{ __('This usually takes less than a minute. The page shows your QR code by itself when it is ready, and we email you too. You can close this page.') }}</p>
            </div>
            <script @nonce>
            (function () {
                var box = document.querySelector('[data-esim-waiting]');
                if (!box) return;
                var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '', tries = 0;
                var timer = setInterval(function () {
                    if (++tries > 60 || document.hidden) return;
                    fetch(box.dataset.statusUrl, { method: 'POST', headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' }, credentials: 'same-origin' })
                        .then(function (r) { return r.ok ? r.json() : { done: false }; })
                        .then(function (d) { if (d.done) { clearInterval(timer); window.location.reload(); } })
                        .catch(function () {});
                }, 5000);
            })();
            </script>
        @elseif($esim->isReady())
            @php $codes = $esim->manualCodes(); @endphp
            <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="flex flex-col items-center rounded-lg border border-gray-200 bg-white p-3">
                    <div class="h-60 w-60 max-w-full" data-esim-qr>{!! $esim->qrSvg() !!}</div>
                    <p class="mt-2 text-center text-xs text-gray-500">{{ __('Scan this with the phone that will use the eSIM. It works once.') }}</p>
                </div>
                <div class="space-y-3 text-sm text-gray-700">
                    <p class="font-semibold text-dark">{{ $esim->active_type === 1 ? __('Install it only after you arrive: its days start as soon as it is installed.') : __('You can install it now on Wi-Fi: its days start when it first connects at your destination.') }}</p>
                    <p><span class="font-semibold">iPhone:</span> {{ __('Settings → Mobile Service (or Cellular) → Add eSIM → Use QR Code.') }}</p>
                    <p><span class="font-semibold">Samsung:</span> {{ __('Settings → Connections → SIM manager → Add eSIM → Scan QR code.') }}</p>
                    <p><span class="font-semibold">{{ __('Other Android phones') }}:</span> {{ __('Settings → Network & internet → SIMs → Add SIM → Download a SIM.') }}</p>
                    <p>{{ __('At your destination, switch mobile data to this eSIM and turn on data roaming for it. Keep your usual SIM for calls.') }}</p>
                </div>
            </div>
            @if($codes)
                <details class="mt-4 rounded-lg border border-gray-200 px-4 py-3 text-sm">
                    <summary class="cursor-pointer font-semibold text-dark">{{ __('Cannot scan? Type it in by hand') }}</summary>
                    <dl class="mt-2 space-y-2 break-all" dir="ltr">
                        <div><dt class="text-xs text-gray-500">SM-DP+ address</dt><dd class="font-mono text-gray-900">{{ $codes[0] }}</dd></div>
                        <div><dt class="text-xs text-gray-500">Activation code</dt><dd class="font-mono text-gray-900">{{ $codes[1] }}</dd></div>
                    </dl>
                </details>
            @endif
            <p class="mt-3 text-xs text-gray-500">@if($esim->expires_at){{ __('Install it before :date.', ['date' => $esim->expires_at->translatedFormat('j M Y')]) }} @endif{{ __('Do not delete the eSIM from your phone until your trip is over. An installed eSIM cannot be refunded.') }}@if($esim->iccid) <span dir="ltr">ICCID {{ $esim->iccid }}</span>@endif</p>
        @elseif($esim->status === \App\Models\EsimOrder::FAILED)
            <p class="mt-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ __('Sorry, we could not issue this eSIM. The order was cancelled and your payment is being refunded to your card, usually within a few business days.') }}</p>
        @elseif($esim->status === \App\Models\EsimOrder::CANCELLED)
            <p class="mt-4 text-sm text-gray-600">{{ __('This eSIM was cancelled.') }}</p>
        @endif
    </section>
@endif
