@extends('layouts.app')

@section('title', __('eSIM for :place', ['place' => $location->name]).' - iruali')
@section('share_description', __('Mobile data for :place on your phone: buy the eSIM on iruali, set it up in minutes and get online when you land.', ['place' => $location->name]))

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
        <h1 class="mt-1 flex items-center gap-3 text-3xl font-bold text-dark"><span class="text-4xl leading-none" aria-hidden="true">{{ $location->flag() }}</span><span>{{ __('eSIM for :place', ['place' => $location->name]) }}</span></h1>
        @if($networks->isNotEmpty())<p class="mt-1 text-sm text-gray-600">{{ __('Networks: :list', ['list' => $networks->take(6)->join(', ')]) }}</p>@endif
        @if($location->isRegion() && $location->countries)
            <p class="mt-1 text-sm text-gray-600">{{ __('Works in: :list', ['list' => collect($location->countries)->pluck('name')->join(', ')]) }}</p>
        @endif
        @if(filled($location->note))<p class="mt-2 rounded-lg bg-sun-soft px-3 py-2 text-sm text-sun-ink" data-esim-note>{{ $location->note }}</p>@endif
        @php $esimShare = __('eSIM for :place', ['place' => $location->name]); @endphp
        <div class="mt-3"><x-share-button :url="route('esim.show', strtolower($location->code))" :title="$esimShare.' · iruali'" :text="$esimShare.' – '.__('mobile data, ready before you fly').' – iruali'" data-share-esim /></div>
    </header>

    <form method="POST" action="{{ route('esim.buy', strtolower($location->code)) }}" class="space-y-6">
        @csrf
        <section class="rounded-lg border border-gray-200 bg-white p-4 shadow-sm sm:p-6">
            <h2 class="text-lg font-semibold text-dark">{{ __('1. Choose your plan') }}</h2>
            <p class="text-sm text-gray-500">{{ __('One amount of data for the whole trip. Prices include GST.') }}</p>
            {{-- With JavaScript the list below becomes a picker: network (where there is a choice), data, days. Each
                 choice ticks the matching radio button, so the form posts the same thing either way. --}}
            <div class="mt-4 hidden space-y-5" data-esim-picker>
                <div class="hidden" data-esim-step="net">
                    <h3 class="text-sm font-semibold text-dark">{{ __('Network') }}</h3>
                    <div class="mt-2 grid grid-cols-1 gap-2 sm:grid-cols-2" data-esim-choices></div>
                </div>
                <div data-esim-step="vol">
                    <h3 class="text-sm font-semibold text-dark">{{ __('Data') }}</h3>
                    <p class="text-xs text-gray-500">{{ __('One amount to use over your whole trip.') }}</p>
                    <div class="mt-2 grid grid-cols-3 gap-2 sm:grid-cols-4" data-esim-choices></div>
                </div>
                <div data-esim-step="days">
                    <h3 class="text-sm font-semibold text-dark">{{ __('How long') }}</h3>
                    <div class="mt-2 grid grid-cols-3 gap-2 sm:grid-cols-4" data-esim-choices></div>
                </div>
                <div class="rounded-2xl bg-dark p-4 text-white" data-esim-summary aria-live="polite">
                    <p class="text-xs font-semibold uppercase tracking-wider text-white/70">{{ __('Your plan') }}</p>
                    <p class="mt-1 flex flex-wrap items-baseline gap-x-2"><span class="text-lg text-white/60 line-through" data-esim-sum="was"></span><span class="text-3xl font-bold" data-esim-sum="price"></span><span class="hidden self-center rounded-full bg-coral px-2.5 py-1 text-sm font-bold text-white" data-esim-sum="off"></span></p>
                    <p class="text-xs text-white/70">{{ __('Prices include GST.') }}</p>
                    <p class="mt-3 font-semibold" data-esim-sum="plan"></p>
                    <p class="text-sm text-white/80" data-esim-sum="net"></p>
                    <p class="mt-1 text-sm text-white/80" data-esim-sum="note"></p>
                </div>
            </div>
            <div class="mt-4 space-y-2" data-esim-plain>
                @foreach($packages as $package)
                    @php
                        $net = $location->isRegion() ? '' : collect((array) $package->networks)->flatMap(fn ($n) => collect($n['operators'] ?? [])->pluck('name'))->filter()->unique()->sort()->join(' + ');
                        $was = $pricing->listPrice($package) > $pricing->price($package) ? Money::format($pricing->listPrice($package)) : '';
                        // The sale's own figure, or less where the plan's cost held the price up
                        $offPercent = $pricing->offPercent($package);
                        $off = $offPercent > 0 ? __(':percent% off', ['percent' => $offPercent]) : '';
                        $note = ($package->canTopUp() ? __('More data can be added later') : __('One-time plan')).' · '.($package->active_type === 1 ? __('Starts when installed') : __('Starts on first connection'));
                    @endphp
                    <label class="flex cursor-pointer items-center gap-3 rounded-lg border border-gray-200 p-3 hover:border-primary has-[:checked]:border-primary has-[:checked]:bg-primary/5" data-esim-plan="{{ $package->id }}"
                        data-net="{{ $net }}" data-vol="{{ $package->volume }}" data-vol-label="{{ $package->dataLabel() }}" data-days="{{ $package->duration }}" data-days-label="{{ trans_choice(':count day|:count days', $package->duration, ['count' => $package->duration]) }}"
                        data-price="{{ Money::format($pricing->price($package)) }}" data-was="{{ $was }}" data-off="{{ $off }}" data-note="{{ ($package->speed ? $package->speed.' · ' : '').$note }}">
                        <input type="radio" name="package" value="{{ $package->id }}" class="h-5 w-5 text-primary focus:ring-primary" @checked($chosen === $package->id) required>
                        <span class="min-w-0 flex-1">
                            <span class="block font-semibold text-dark"><bdi dir="ltr">{{ $package->dataLabel() }}</bdi> <span class="font-normal text-gray-600">· {{ trans_choice(':count day|:count days', $package->duration, ['count' => $package->duration]) }}</span></span>
                            <span class="block text-xs text-gray-500">@if($package->speed)<span dir="ltr">{{ $package->speed }}</span> · @endif{{ $note }}</span>
                        </span>
                        <span class="shrink-0 text-end font-bold text-dark">@if($off)<span class="mb-0.5 inline-block rounded-full bg-coral px-2 py-0.5 text-xs font-bold text-white">{{ $off }}</span>@endif @if($was)<span class="block text-xs font-normal text-gray-500 line-through">{{ $was }}</span>@endif{{ Money::format($pricing->price($package)) }}</span>
                    </label>
                @endforeach
            </div>
            @error('package')<p class="mt-2 text-sm text-danger">{{ $message }}</p>@enderror
            @if($daily->isNotEmpty())
                {{-- Day-pass plans: a fresh amount each day for the days picked. Each plan carries its price for every
                     choice of days, worked out here, so the page does no arithmetic of its own --}}
                <div class="mt-6 border-t border-gray-200 pt-4" data-esim-daily>
                    <h3 class="text-base font-semibold text-dark">{{ __('Or a fresh amount every day') }}</h3>
                    <p class="text-sm text-gray-500">{{ __('A new amount of data each day, for as many days as you choose: good for long stays.') }}</p>
                    @if($dailyPreview)<p class="mt-2 rounded-lg border border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-900" data-esim-daily-preview>{{ __('Only admins see these plans for now: day-pass plans are not on sale yet (Admin → Travel eSIMs).') }}</p>@endif
                    <div class="mt-3 space-y-2">
                        @foreach($daily as $package)
                            @php
                                $prices = collect(\App\Services\Esim\EsimOrderService::DAY_CHOICES)->mapWithKeys(fn (int $d) => [$d => Money::format($pricing->price($package, $d))])->all();
                                $after = $package->fup_policy ? __('then :speed for the rest of the day', ['speed' => $package->fup_policy]) : __('until the next day');
                            @endphp
                            <label class="flex cursor-pointer items-center gap-3 rounded-lg border border-gray-200 p-3 hover:border-primary has-[:checked]:border-primary has-[:checked]:bg-primary/5" data-esim-daily-plan
                                data-prices="{{ json_encode($prices) }}" data-label="{{ __(':amount a day', ['amount' => $package->dataLabel()]) }}" data-note="{{ ($package->speed ? $package->speed.' · ' : '').$after }}">
                                <input type="radio" name="package" value="{{ $package->id }}" class="h-5 w-5 text-primary focus:ring-primary" @checked($chosen === $package->id) required>
                                <span class="min-w-0 flex-1">
                                    <span class="block font-semibold text-dark"><bdi dir="ltr">{{ $package->dataLabel() }}</bdi> <span class="font-normal text-gray-600">{{ __('a day') }}</span></span>
                                    <span class="block text-xs text-gray-500">@if($package->speed)<span dir="ltr">{{ $package->speed }}</span> · @endif{{ $after }}</span>
                                </span>
                                <span class="shrink-0 text-end text-sm text-gray-600">{{ __('from') }} <span class="block font-bold text-dark">{{ $prices[1] }}</span>{{ __('a day') }}</span>
                            </label>
                        @endforeach
                    </div>
                    <label for="esim-days" class="mt-3 block text-sm font-medium text-gray-700">{{ __('How many days') }}</label>
                    <select id="esim-days" name="days" class="mt-1 block min-h-11 w-full rounded-lg border border-gray-300 px-3 py-2 sm:w-56" data-esim-days>
                        @foreach(\App\Services\Esim\EsimOrderService::DAY_CHOICES as $d)
                            <option value="{{ $d }}" @selected((int) old('days', 7) === $d)>{{ trans_choice(':count day|:count days', $d, ['count' => $d]) }}</option>
                        @endforeach
                    </select>
                    <p class="mt-2 hidden rounded-lg bg-primary-50 px-3 py-2 text-sm font-semibold text-dark" data-esim-daily-total aria-live="polite"></p>
                    @error('days')<p class="mt-1 text-sm text-danger">{{ $message }}</p>@enderror
                </div>
            @endif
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
                <p class="text-sm text-gray-600">{{ __('No need to sign in. We send the eSIM to this email and mobile number, and make you an iruali account with them, so you can find your eSIM and top it up later.') }} <a href="{{ route('login') }}" class="text-primary underline">{{ __('Sign in') }}</a></p>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div><label for="esim-name" class="block text-sm font-medium text-gray-700">{{ __('Full name') }}</label>
                        <input id="esim-name" name="name" value="{{ old('name') }}" required autocomplete="name" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                        @error('name')<p class="mt-1 text-sm text-danger">{{ $message }}</p>@enderror</div>
                    <div><label for="esim-phone" class="block text-sm font-medium text-gray-700">{{ __('Maldivian mobile number') }}</label>
                        <input id="esim-phone" name="phone" type="tel" inputmode="numeric" value="{{ old('phone') }}" autocomplete="tel" dir="ltr" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 disabled:bg-gray-100 disabled:text-gray-400" @required(! old('no_mv_number')) @disabled(old('no_mv_number'))>
                        <p class="mt-1 text-xs text-gray-500 @if(old('no_mv_number')) hidden @endif" data-esim-sms-line>{{ __('We text the eSIM link to this number as well.') }}</p>
                        <label class="mt-2 flex items-start gap-2 text-sm text-gray-700" data-esim-no-number>
                            <input type="checkbox" name="no_mv_number" value="1" class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary" @checked(old('no_mv_number'))>
                            <span>{{ __('I don\'t have a Maldivian number. Send it to my email only.') }}</span>
                        </label>
                        @error('phone')<p class="mt-1 text-sm text-danger">{{ $message }}</p>@enderror</div>
                </div>
            @endif
            @if(! $user || blank($user->email))
                <div><label for="esim-email" class="block text-sm font-medium text-gray-700">{{ __('Email address') }}</label>
                    <input id="esim-email" name="email" type="email" value="{{ old('email') }}" required autocomplete="email" dir="ltr" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2">
                    <p class="mt-1 hidden text-sm text-gray-700" data-esim-email-check>{{ __('Your eSIM will be sent to:') }} <strong class="break-all" dir="ltr" data-esim-email-echo></strong>. {{ __('Check it is spelled right.') }}</p>
                    <p class="mt-1 hidden text-sm font-semibold text-danger" data-esim-email-typo>{{ __('Did you mean') }} <button type="button" class="underline" dir="ltr" data-esim-email-fix></button>?</p>
                    @error('email')<p class="mt-1 text-sm text-danger">{{ $message }}</p>@enderror</div>
            @else
                <p class="text-sm text-gray-600">{{ __('Your eSIM will be on your order page and sent to :email.', ['email' => $user->email]) }}</p>
            @endif

            @if(! $user)
                {{-- The eSIM, its link and the account all go to these two: a tick that they were read once more --}}
                <label class="flex items-start gap-2 rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm text-gray-700" data-esim-confirm-contact>
                    <input type="checkbox" name="confirm_contact" value="1" class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary" @checked(old('confirm_contact')) required>
                    <span>{{ __('I have checked my email (and mobile number, if I gave one), and they are correct.') }}
                        <span class="mt-1 block text-xs font-normal text-gray-600" data-esim-confirm-why>{{ __('The link to your eSIM is sent to this email, and by SMS to a Maldivian number. If they are wrong, you may not receive it.') }}</span>
                        <span class="mt-1 hidden font-semibold text-dark" data-esim-confirm-echo><span class="block break-all" dir="ltr" data-esim-confirm-email></span><span class="block" dir="ltr" data-esim-confirm-phone></span></span></span>
                </label>
                @error('confirm_contact')<p class="text-sm text-danger">{{ $message }}</p>@enderror
            @endif

            <div data-esim-promo data-url="{{ route('esim.promo', strtolower($location->code)) }}">
                <label for="esim-promo" class="block text-sm font-medium text-gray-700">{{ __('Promo code') }} <span class="font-normal text-gray-500">({{ __('optional') }})</span></label>
                <div class="mt-1 flex gap-2">
                    <input id="esim-promo" name="promo" value="{{ old('promo') }}" autocomplete="off" autocapitalize="characters" dir="ltr" class="min-w-0 flex-1 rounded-lg border border-gray-300 px-3 py-2 uppercase">
                    <button type="button" data-esim-promo-apply class="hidden min-h-11 shrink-0 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-dark hover:border-primary">{{ __('Apply') }}</button>
                </div>
                <p class="mt-1 hidden text-sm" data-esim-promo-result aria-live="polite"></p>
                @error('promo')<p class="mt-1 text-sm text-danger">{{ $message }}</p>@enderror
            </div>

            <label class="flex items-start gap-2 text-sm text-gray-700">
                <input type="checkbox" name="agree" value="1" class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary" @checked(old('agree')) required>
                <span>{!! __('I accept the :terms and the :refunds. I understand that an eSIM that has been installed cannot be refunded.', [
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
                <p class="text-xs text-gray-500">{{ __('You pay on Bank of Maldives\' secure page. Transaction currency: MVR. Merchant outlet country: Maldives. Your QR code appears on your order page as soon as the payment is confirmed, usually within a minute.') }}</p>
            @else
                <p class="rounded-lg border border-sun bg-sun-soft px-4 py-3 text-sm text-sun-ink">{{ __('Payment is not available right now, so eSIMs can\'t be bought. Please try again later.') }}</p>
            @endif
        </section>
    </form>
</div>
<script @nonce>
(function () {
    var picker = document.querySelector('[data-esim-picker]'), plain = document.querySelector('[data-esim-plain]');
    if (!picker || !plain) return;
    var plans = Array.prototype.map.call(plain.querySelectorAll('[data-esim-plan]'), function (label) {
        var d = label.dataset;
        return { radio: label.querySelector('input'), net: d.net, vol: Number(d.vol), volLabel: d.volLabel, days: Number(d.days), daysLabel: d.daysLabel, price: d.price, note: d.note, was: d.was, off: d.off };
    });
    if (!plans.length) return;
    var on = 'min-h-12 rounded-xl border border-dark bg-dark px-3 py-2 text-sm font-semibold text-white';
    var off = 'min-h-12 rounded-xl border border-gray-300 bg-white px-3 py-2 text-sm font-semibold text-dark hover:border-primary';
    var first = plans.filter(function (p) { return p.radio.checked; })[0] || plans[0];
    var state = { net: first.net, vol: first.vol, days: first.days };
    function unique(list, key, label) {
        var seen = {}, out = [];
        list.forEach(function (p) { if (!seen[p[key]]) { seen[p[key]] = 1; out.push({ value: p[key], label: p[label] }); } });
        return out;
    }
    function step(name, options, current, wide) {
        var box = picker.querySelector('[data-esim-step="' + name + '"] [data-esim-choices]');
        box.textContent = '';
        options.forEach(function (o) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = (o.value === current ? on : off) + (wide ? ' text-start' : '');
            b.setAttribute('aria-pressed', o.value === current ? 'true' : 'false');
            b.dataset.esimChoice = name;
            if (name === 'vol') b.dir = 'ltr'; // "3 GB", not "GB 3", in Dhivehi
            b.textContent = o.label;
            b.addEventListener('click', function () { state[name] = o.value; draw(); });
            box.appendChild(b);
        });
    }
    function draw() {
        var nets = unique(plans, 'net', 'net');
        var inNet = plans.filter(function (p) { return p.net === state.net; });
        if (!inNet.length) { state.net = plans[0].net; inNet = plans.filter(function (p) { return p.net === state.net; }); }
        var vols = unique(inNet, 'vol', 'volLabel').sort(function (a, b) { return a.value - b.value; });
        if (!vols.some(function (v) { return v.value === state.vol; })) state.vol = vols[0].value;
        var inVol = inNet.filter(function (p) { return p.vol === state.vol; });
        var days = unique(inVol, 'days', 'daysLabel').sort(function (a, b) { return a.value - b.value; });
        if (!days.some(function (d) { return d.value === state.days; })) state.days = days[0].value;
        var plan = inVol.filter(function (p) { return p.days === state.days; })[0];

        picker.querySelector('[data-esim-step="net"]').classList.toggle('hidden', nets.length < 2);
        if (nets.length > 1) step('net', nets, state.net, true);
        step('vol', vols, state.vol, false);
        step('days', days, state.days, false);
        plan.radio.checked = true;
        var sum = function (key, text) { picker.querySelector('[data-esim-sum="' + key + '"]').textContent = text; };
        sum('price', plan.price);
        sum('was', plan.was || '');
        sum('off', plan.off || '');
        picker.querySelector('[data-esim-sum="off"]').classList.toggle('hidden', !plan.off);
        document.dispatchEvent(new CustomEvent('esim:plan'));
        sum('plan', '\u2066' + plan.volLabel + '\u2069 · ' + plan.daysLabel); // the amount kept left-to-right inside a Dhivehi line
        sum('net', plan.net);
        sum('note', plan.note);
    }
    draw();
    plain.classList.add('hidden');
    picker.classList.remove('hidden');
})();
</script>
<script @nonce>
(function () {
    // Day-pass plans: picking one, or the days, shows its total (each plan carries its price per number of days)
    var box = document.querySelector('[data-esim-daily]');
    if (!box) return;
    var days = box.querySelector('[data-esim-days]'), total = box.querySelector('[data-esim-daily-total]');
    var picker = document.querySelector('[data-esim-picker]');
    function draw() {
        var radio = box.querySelector('input[name="package"]:checked');
        total.classList.toggle('hidden', !radio);
        if (picker) picker.querySelectorAll('[data-esim-step]').forEach(function (step) { step.classList.toggle('opacity-50', !!radio); });
        if (!radio) return;
        var plan = radio.closest('[data-esim-daily-plan]'), prices = JSON.parse(plan.dataset.prices || '{}');
        var price = prices[days.value] || '', length = days.options[days.selectedIndex].textContent.trim();
        total.textContent = '\u2066' + plan.dataset.label + '\u2069 · ' + length + ' · ' + price;
        // The dark "Your plan" box above follows too
        var sum = function (key, text) { var el = picker && picker.querySelector('[data-esim-sum="' + key + '"]'); if (el) el.textContent = text; };
        sum('price', price); sum('was', ''); sum('off', '');
        var off = picker && picker.querySelector('[data-esim-sum="off"]');
        if (off) off.classList.add('hidden');
        sum('plan', '\u2066' + plan.dataset.label + '\u2069 · ' + length); sum('net', ''); sum('note', plan.dataset.note || '');
    }
    box.addEventListener('change', draw);
    // A fixed plan picked above unticks the day pass (the radios share a name)
    document.addEventListener('esim:plan', function () { window.setTimeout(draw, 0); });
    draw();
})();
</script>
<script @nonce>
(function () {
    // The email is the way back to the eSIM: read it back, and catch the usual slips in the well-known domains
    var input = document.getElementById('esim-email'), check = document.querySelector('[data-esim-email-check]');
    if (!input || !check) return;
    var echo = document.querySelector('[data-esim-email-echo]'), typo = document.querySelector('[data-esim-email-typo]'), fix = document.querySelector('[data-esim-email-fix]');
    var slips = { 'gmial.com': 'gmail.com', 'gmai.com': 'gmail.com', 'gmal.com': 'gmail.com', 'gamil.com': 'gmail.com', 'gnail.com': 'gmail.com', 'gmail.co': 'gmail.com', 'gmail.con': 'gmail.com', 'gmail.cm': 'gmail.com', 'gmaill.com': 'gmail.com',
        'hotmial.com': 'hotmail.com', 'hotmai.com': 'hotmail.com', 'hotmail.con': 'hotmail.com', 'hotmail.co': 'hotmail.com', 'yahooo.com': 'yahoo.com', 'yaho.com': 'yahoo.com', 'yahoo.con': 'yahoo.com', 'outlok.com': 'outlook.com', 'outlook.con': 'outlook.com', 'icloud.con': 'icloud.com', 'iclod.com': 'icloud.com' };
    function draw() {
        var value = input.value.trim(), at = value.lastIndexOf('@'), domain = at > 0 ? value.slice(at + 1).toLowerCase() : '';
        check.classList.toggle('hidden', at < 1 || domain.indexOf('.') < 1);
        echo.textContent = value;
        var better = slips[domain] ? value.slice(0, at + 1) + slips[domain] : '';
        typo.classList.toggle('hidden', !better);
        fix.textContent = better;
    }
    // The tick box shows both once more, and is cleared when either changes after it was ticked
    var phone = document.getElementById('esim-phone'), box = document.querySelector('[data-esim-confirm-contact] input'), both = document.querySelector('[data-esim-confirm-echo]');
    function confirmDraw(changed) {
        if (!box || !both) return;
        document.querySelector('[data-esim-confirm-email]').textContent = input.value.trim();
        document.querySelector('[data-esim-confirm-phone]').textContent = phone ? phone.value.trim() : '';
        both.classList.toggle('hidden', !input.value.trim() && !(phone && phone.value.trim()));
        if (changed) box.checked = false;
    }
    input.addEventListener('input', function () { draw(); confirmDraw(true); });
    input.addEventListener('blur', draw);
    if (phone) phone.addEventListener('input', function () { confirmDraw(true); });
    // "I don't have a Maldivian number": the number box is switched off and no longer needed
    var none = document.querySelector('[data-esim-no-number] input');
    if (none && phone) {
        var noNumber = function (changed) {
            phone.disabled = none.checked;
            phone.required = !none.checked;
            if (none.checked) phone.value = '';
            var line = document.querySelector('[data-esim-sms-line]');
            if (line) line.classList.toggle('hidden', none.checked); // no text is sent then
            confirmDraw(changed);
        };
        none.addEventListener('change', function () { noNumber(true); });
        noNumber(false);
    }
    fix.addEventListener('click', function () { input.value = fix.textContent; draw(); confirmDraw(true); });
    draw();
    confirmDraw(false);
})();
</script>
<script @nonce>
(function () {
    var box = document.querySelector('[data-esim-promo]');
    if (!box) return;
    var input = box.querySelector('input'), button = box.querySelector('[data-esim-promo-apply]'), result = box.querySelector('[data-esim-promo-result]');
    var token = document.querySelector('input[name="_token"]');
    function say(text, ok) {
        result.textContent = text;
        result.className = 'mt-1 text-sm ' + (text ? (ok ? 'text-green-700' : 'text-danger') : 'hidden');
    }
    button.classList.remove('hidden');
    button.addEventListener('click', function () {
        var chosen = document.querySelector('input[name="package"]:checked');
        if (!input.value.trim() || !chosen) return;
        button.disabled = true;
        fetch(box.dataset.url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token ? token.value : '' },
            body: JSON.stringify({ package: chosen.value, promo: input.value.trim(), days: (document.querySelector('[data-esim-days]') || {}).value || null }) })
            .then(function (r) { return r.json().then(function (j) { return j; }); })
            .then(function (j) { say((j.message || '') + (j.ok ? ' ' + j.total : ''), !!j.ok); })
            .catch(function () { say('', false); })
            .then(function () { button.disabled = false; });
    });
    // Another plan: what the code takes off is worked out again when Apply is pressed, or at payment
    document.addEventListener('esim:plan', function () { say('', true); });
})();
</script>
@endsection
