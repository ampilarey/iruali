{{-- A travel eSIM order (docs/ESIM_PLAN.md): the eSIM's QR code and install steps once it is issued,
     "being prepared" with a check every few seconds until then. Needs $order; shown to the order's
     buyer (order page) or the holder of the guest link. --}}
@php $esim = $order->esim; @endphp
@if($esim && $esim->isTopUp() && $esim->status !== \App\Models\EsimOrder::AWAITING_PAYMENT)
    <section class="mb-6 rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:p-6 text-sm" data-esim-topup="{{ $esim->status }}">
        <h2 class="text-lg font-semibold text-dark">{{ __('eSIM top-up') }}</h2>
        <p class="text-gray-600">{{ $esim->package_name }}</p>
        @if($esim->status === \App\Models\EsimOrder::READY)
            <p class="mt-2 text-green-800">{{ __('Added to your eSIM. Nothing needs to be installed again.') }}</p>
        @elseif($esim->status === \App\Models\EsimOrder::ORDERING)
            <p class="mt-2 text-sky-900">{{ __('We are adding it to your eSIM…') }}</p>
        @else
            <p class="mt-2 text-red-800">{{ __('This top-up could not be added. The order was cancelled and your payment is being refunded.') }}</p>
        @endif
        @if($esim->parent?->order)<a href="{{ $esim->parent->order->customerUrl() }}" class="mt-2 inline-block text-primary underline">{{ __('Open my eSIM') }}</a>@endif
    </section>
@elseif($esim && $esim->status !== \App\Models\EsimOrder::AWAITING_PAYMENT)
    <section class="mb-6 overflow-hidden rounded-2xl border border-gray-200 bg-white shadow-sm" data-esim="{{ $esim->status }}">
        <div class="flex items-center gap-3 bg-dark px-4 py-4 text-white sm:px-6">
            <span class="text-4xl leading-none" aria-hidden="true">{{ $esim->flag() }}</span>
            <div class="min-w-0">
                <h2 class="text-lg font-semibold">{{ __('Your travel eSIM') }}</h2>
                <p class="text-sm text-white/80">{{ $esim->location_name ?: $esim->location_code }} · <bdi dir="ltr">{{ $esim->dataLabel() }}</bdi> · {{ trans_choice(':count day|:count days', $esim->duration, ['count' => $esim->duration]) }}</p>
            </div>
        </div>
        <div class="p-4 sm:p-6">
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
            @php $codes = $esim->manualCodes(); $links = $esim->installLinks(); @endphp
            <p class="rounded-xl bg-sun-soft px-4 py-3 text-sm font-semibold text-sun-ink">{{ $esim->active_type === 1 ? __('Install it only after you arrive: its days start as soon as it is installed.') : __('You can install it now on Wi-Fi: its days start when it first connects at your destination.') }}</p>

            <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="flex flex-col items-center rounded-2xl border border-gray-200 bg-white p-4">
                    <div class="h-60 w-60 max-w-full" data-esim-qr>{!! $esim->qrSvg() !!}</div>
                    <p class="mt-2 text-center text-xs text-gray-500">{{ __('Scan this with the phone that will use the eSIM. It works once.') }}</p>
                </div>
                <div class="space-y-3 text-sm text-gray-700">
                    @if($links)
                        <div class="rounded-2xl border border-primary/30 bg-primary/5 p-4" data-esim-install>
                            <p class="font-semibold text-dark">{{ __('Reading this on the phone that needs the eSIM?') }}</p>
                            <p class="mt-1 text-xs text-gray-600">{{ __('A phone cannot scan its own screen. Tap the button for your phone and it opens the eSIM screen for you.') }}</p>
                            <div class="mt-3 grid grid-cols-1 gap-2">
                                <a href="{{ $links['ios'] }}" data-esim-install-link="ios" class="flex min-h-12 items-center justify-center rounded-xl bg-primary px-4 text-center font-semibold text-white hover:bg-primary-hover">{{ __('Install on this iPhone') }}</a>
                                <a href="{{ $links['android'] }}" data-esim-install-link="android" class="flex min-h-12 items-center justify-center rounded-xl bg-primary px-4 text-center font-semibold text-white hover:bg-primary-hover">{{ __('Install on this Android phone') }}</a>
                            </div>
                            <p class="mt-2 text-xs text-gray-500">{{ __('Needs iOS 17.4 or newer, or a recent Android phone. If nothing opens, use the steps below.') }}</p>
                        </div>
                    @endif
                    <div class="space-y-2" data-esim-steps>
                        <p class="font-semibold text-dark">{{ __('Install with the QR code') }}</p>
                        @foreach([
                            'ios' => ['iPhone', __('Settings → Mobile Service (or Cellular) → Add eSIM → Use QR Code.')],
                            'samsung' => ['Samsung', __('Settings → Connections → SIM manager → Add eSIM → Scan QR code.')],
                            'android' => [__('Other Android phones'), __('Settings → Network & internet → SIMs → Add SIM → Download a SIM.')],
                        ] as $key => [$phone, $path])
                            <details class="rounded-xl border border-gray-200 px-3 py-2" data-esim-phone="{{ $key }}" @if($loop->first) open @endif>
                                <summary class="cursor-pointer font-semibold text-dark">{{ $phone }}</summary>
                                <p class="mt-1">{{ $path }}</p>
                            </details>
                        @endforeach
                    </div>
                </div>
            </div>

            <p class="mt-4 rounded-xl border border-gray-200 px-4 py-3 text-sm text-gray-700" data-esim-keep-link>{{ __('Keep the email and the text message we sent you. Their link opens this page without signing in, which matters abroad: a sign-in code by SMS may not reach you there.') }}</p>

            <div class="mt-4 rounded-2xl bg-gray-50 p-4 text-sm text-gray-700">
                <p class="font-semibold text-dark">{{ __('When you land') }}</p>
                <ol class="mt-2 list-decimal space-y-1 ps-5">
                    <li>{{ __('Choose this eSIM for mobile data.') }}</li>
                    <li>{{ __('Turn on data roaming for this eSIM.') }}</li>
                    <li>{{ __('Keep your usual SIM for calls, with its data roaming off.') }}</li>
                </ol>
            </div>

            @if($codes)
                <details class="mt-4 rounded-xl border border-gray-200 px-4 py-3 text-sm">
                    <summary class="cursor-pointer font-semibold text-dark">{{ __('Cannot scan? Type it in by hand') }}</summary>
                    <dl class="mt-2 space-y-3" dir="ltr">
                        @foreach(['SM-DP+ address' => $codes[0], 'Activation code' => $codes[1]] as $name => $value)
                            <div>
                                <dt class="text-xs text-gray-500">{{ $name }}</dt>
                                <dd class="mt-0.5 flex items-center gap-2">
                                    <span class="min-w-0 flex-1 break-all font-mono text-gray-900" data-esim-code>{{ $value }}</span>
                                    <button type="button" data-esim-copy="{{ $value }}" data-copied="{{ __('Copied') }}" class="hidden shrink-0 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-xs font-semibold text-dark hover:border-primary">{{ __('Copy') }}</button>
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                </details>
            @endif
            <script @nonce>
            (function () {
                // The install button for this phone only; on a computer both stay (and the QR code is the way)
                var ua = navigator.userAgent || '', ios = /iPhone|iPad|iPod/.test(ua), android = /Android/.test(ua);
                if (ios || android) {
                    document.querySelectorAll('[data-esim-install-link]').forEach(function (a) { a.classList.toggle('hidden', a.dataset.esimInstallLink !== (ios ? 'ios' : 'android')); });
                    document.querySelectorAll('[data-esim-phone]').forEach(function (d) {
                        d.open = ios ? d.dataset.esimPhone === 'ios' : d.dataset.esimPhone === (/Samsung|SM-/.test(ua) ? 'samsung' : 'android');
                    });
                } else {
                    var box = document.querySelector('[data-esim-install]');
                    if (box) box.classList.add('hidden');
                }
                if (navigator.clipboard) {
                    document.querySelectorAll('[data-esim-copy]').forEach(function (b) {
                        var text = b.textContent;
                        b.classList.remove('hidden');
                        b.addEventListener('click', function () {
                            navigator.clipboard.writeText(b.dataset.esimCopy).then(function () { b.textContent = b.dataset.copied; setTimeout(function () { b.textContent = text; }, 2000); });
                        });
                    });
                }
            })();
            </script>
            <p class="mt-3 text-xs text-gray-500">{{ __('Do not delete the eSIM from your phone until your trip is over. An installed eSIM cannot be refunded.') }}@if($esim->iccid) <span dir="ltr">ICCID {{ $esim->iccid }}</span>@endif</p>
            @php $esim = app(\App\Services\Esim\EsimCare::class)->refresh($esim); $tokenParams = array_filter(['order' => $order->id, 'token' => request()->route('token') || ! $order->user_id ? $order->guest_token : null]); // on the private link, the buttons stay on it @endphp
            <div class="mt-4 border-t border-gray-100 pt-4 space-y-3">
                @include('esim._usage', ['esim' => $esim])
                <div class="flex flex-wrap gap-2">
                    @if($esim->canBeToppedUp() && $esim->stage() !== 'not_installed')
                        <a href="{{ route('esim.topup', $tokenParams) }}" class="inline-flex min-h-11 items-center rounded-xl bg-primary px-4 text-sm font-semibold text-white hover:bg-primary-hover">{{ __('Top up') }}</a>
                    @endif
                </div>
                @if($esim->looksUnused())
                    <details class="rounded-lg border border-gray-200 px-4 py-3 text-sm">
                        <summary class="cursor-pointer font-semibold text-dark">{{ __('Not installed and do not need it? Cancel for a refund') }}</summary>
                        <form method="POST" action="{{ route('esim.cancel', $tokenParams) }}" class="mt-3 space-y-3">
                            @csrf
                            <p class="text-gray-700">{{ __('An eSIM that was never put on a phone can be cancelled and refunded to your card. Once cancelled, the QR code stops working.') }}</p>
                            <label class="flex items-start gap-2"><input type="checkbox" name="confirm" value="1" required class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary"><span>{{ __('I have not installed this eSIM and want to cancel it.') }}</span></label>
                            <button class="rounded-lg border border-red-200 bg-white px-3 py-2 font-semibold text-red-700 hover:bg-red-50">{{ __('Cancel this eSIM') }}</button>
                        </form>
                    </details>
                @endif
            </div>
        @elseif($esim->status === \App\Models\EsimOrder::FAILED)
            <p class="mt-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ __('Sorry, we could not issue this eSIM. The order was cancelled and your payment is being refunded to your card, usually within a few business days.') }}</p>
        @elseif($esim->status === \App\Models\EsimOrder::CANCELLED)
            <p class="mt-4 text-sm text-gray-600">{{ __('This eSIM was cancelled.') }}</p>
        @endif
        </div>
    </section>
@endif
