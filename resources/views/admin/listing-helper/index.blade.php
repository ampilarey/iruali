@extends('layouts.admin')

@section('title', 'Listing helper')

@section('content')
@php
    $field = 'mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm';
    $button = 'min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700';
    $plain = 'min-h-11 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50';
    $current = $s->service();
@endphp
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    @include('admin.payouts._header', ['title' => 'Listing helper'])

    <div class="max-w-3xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
        <p class="text-sm text-gray-600">Shops upload photos of a product; the helper reads the label and fills in the product form for the shop to check. Every product it helps with still waits for an admin's approval under Products, like any other.</p>

        {{-- Status card: always open --}}
        <div class="rounded-lg bg-white p-4 shadow sm:p-6" data-helper-status="{{ $on ? 'on' : 'off' }}">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-base font-semibold text-gray-900">The helper is
                    <span class="rounded-full px-2 py-0.5 text-sm {{ $on ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-700' }}">{{ $on ? 'On' : 'Off' }}</span></p>
                <p class="text-sm text-gray-600">Works with <strong>{{ \App\Services\Ai\AiSettings::SERVICES[$current]['label'] }}</strong></p>
            </div>
            <dl class="mt-3 grid grid-cols-2 gap-3 text-center">
                <div class="rounded-lg bg-gray-50 p-3"><dt class="text-xs text-gray-500">Requests this month</dt><dd class="text-xl font-bold text-gray-900">{{ number_format($calls) }}</dd></div>
                <div class="rounded-lg bg-gray-50 p-3"><dt class="text-xs text-gray-500">Estimated spend</dt>
                    <dd class="text-xl font-bold {{ $limit > 0 && $spent >= $limit ? 'text-red-700' : 'text-gray-900' }}">USD {{ number_format($spent, 2) }}</dd>
                    <dd class="text-xs text-gray-500">{{ $limit > 0 ? 'of USD '.number_format($limit, 2) : 'no limit' }}</dd></div>
            </dl>
            @if($nextStep)<p class="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" data-helper-next>{{ $nextStep }}</p>@endif
        </div>

        {{-- Why "Add from photos" does or does not show for iruali's own shop: each thing it needs, with where to fix it --}}
        @php
            $ownShop = \App\Support\OwnShop::get();
            $ownChosen = (int) \App\Models\Setting::get('own_shop_id') > 0;
            $serviceLabel = \App\Services\Ai\AiSettings::SERVICES[$current]['label'];
            $ownChecks = [
                [$s->enabled(), 'The helper is switched on', 'Tick "Switch the listing helper on" under Switch below, and save.'],
                [$services[$current]['has_key'] && $services[$current]['status'] !== 'refused', 'There is a working '.$serviceLabel.' key',
                    $services[$current]['has_key'] ? 'The '.$serviceLabel.' key was refused. Paste a new one under Keys below.' : 'The helper works with '.$serviceLabel.', and it has no key. Paste one under Keys below (a key for the other service is not enough), or choose the other service.'],
                [$ownShop !== null, 'iruali\'s own shop is chosen'.($ownShop ? ': '.$ownShop->shopName() : ''),
                    $ownChosen ? 'The shop chosen is no longer an approved shop. Approve it under Sellers, or choose another in Settings.' : 'Choose it in Admin → Settings, in the "iruali\'s own shop" list, and save.'],
            ];
            $ownReady = collect($ownChecks)->every(fn ($c) => $c[0]);
            $isOwnAccount = $ownShop && (int) auth()->id() === (int) $ownShop->id;
        @endphp
        <div class="rounded-lg bg-white p-4 shadow sm:p-6" data-own-shop-check="{{ $ownReady ? 'ready' : 'missing' }}">
            <p class="text-base font-semibold text-gray-900">"Add from photos" for iruali's own shop</p>
            <ul class="mt-2 space-y-2 text-sm">
                @foreach($ownChecks as [$ok, $label, $fix])
                    <li class="flex items-start gap-2" data-own-check="{{ $ok ? 'ok' : 'missing' }}">
                        <span class="mt-1.5 inline-block h-2.5 w-2.5 shrink-0 rounded-full {{ $ok ? 'bg-green-500' : 'bg-red-500' }}"></span>
                        <span><span class="font-medium text-gray-900">{{ $label }}</span>@unless($ok)<span class="block text-gray-600">{{ $fix }}@if($loop->last) <a href="{{ route('admin.settings') }}" class="font-medium text-primary-700 underline">Open Settings</a>@endif</span>@endunless</span>
                    </li>
                @endforeach
            </ul>
            @if($ownReady)
                <p class="mt-3 text-sm text-gray-700">Everything is set. The button "Add from photos" is in the Seller Centre of <strong>{{ $ownShop->shopName() }}</strong>, under Products.</p>
                @if($isOwnAccount)
                    <a href="{{ route('seller.products.from-photos') }}" class="mt-2 inline-flex min-h-11 items-center rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700" data-open-from-photos>Open "Add from photos"</a>
                @else
                    <p class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900" data-own-other-account>You are signed in as {{ auth()->user()->name }}, which is not that shop's account, so you will not see the button. Sign in as the shop ({{ $ownShop->email ?: $ownShop->phone }}) or as one of its staff.</p>
                @endif
            @endif
        </div>

        {{-- 1. Switch --}}
        <x-admin.fold title="Switch" id="helper-switch" :open="true">
            <form method="POST" action="{{ route('admin.listing-helper.switch') }}" class="space-y-3 text-sm">
                @csrf @method('PUT')
                <label class="flex items-start gap-2"><input type="hidden" name="ai_enabled" value="0"><input type="checkbox" name="ai_enabled" value="1" @checked($s->enabled()) class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary-600">
                    <span><span class="font-medium text-gray-900">Listing helper is on</span><span class="block text-xs text-gray-500">Off hides it from every shop at once. Nothing is sent to Claude or Google while it is off.</span></span></label>
                <button class="{{ $button }}">Save</button>
            </form>
        </x-admin.fold>

        {{-- 2 and 3. Keys --}}
        @foreach($services as $service => $info)
            <x-admin.fold :title="$info['label'].' key'" :id="'helper-key-'.$service" :open="! $info['has_key']" body="space-y-3 text-sm">
                <x-slot:badge>
                    @if($info['has_key'])
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $info['status'] === 'refused' ? 'bg-red-100 text-red-800' : 'bg-green-100 text-green-800' }}" data-key-badge="{{ $service }}">{{ $info['status'] === 'refused' ? 'Refused' : 'Set' }}, ends {{ $info['hint'] }}</span>
                    @else
                        <span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600" data-key-badge="{{ $service }}">Not set</span>
                    @endif
                </x-slot:badge>
                <p class="text-gray-700">Get a key at <strong>{{ $info['where'] }}</strong>, paste it below and save. It is checked first, kept encrypted and never shown again.@if($info['has_key'] && ! $info['in_admin']) The key in use now comes from the server's .env file.@endif</p>
                <form method="POST" action="{{ route('admin.listing-helper.key', $service) }}" class="flex flex-wrap items-end gap-2">
                    @csrf @method('PUT')
                    <div class="min-w-0 flex-1">
                        <label for="key-{{ $service }}" class="block font-medium text-gray-700">{{ $info['has_key'] ? 'Replace the key' : 'Key' }}</label>
                        <input id="key-{{ $service }}" name="key" type="password" autocomplete="off" dir="ltr" class="{{ $field }}">
                    </div>
                    <button class="{{ $button }}">Save</button>
                </form>
                @if($info['has_key'])
                    <div class="flex flex-wrap gap-2">
                        <form method="POST" action="{{ route('admin.listing-helper.key.test', $service) }}">@csrf
                            <button class="{{ $plain }}">Test</button></form>
                        @if($info['in_admin'])
                            <form method="POST" action="{{ route('admin.listing-helper.key.remove', $service) }}">@csrf @method('DELETE')
                                <button class="min-h-11 rounded-lg px-4 py-2 text-sm font-semibold text-red-700 underline">Remove</button></form>
                        @endif
                    </div>
                @endif
            </x-admin.fold>
        @endforeach

        {{-- 4. Service --}}
        <x-admin.fold title="Which service does the work" id="helper-service">
            <form method="POST" action="{{ route('admin.listing-helper.service') }}" class="space-y-3 text-sm">
                @csrf @method('PUT')
                <label class="flex items-start gap-2"><input type="radio" name="ai_service" value="claude" @checked($current === 'claude') class="mt-0.5 h-5 w-5 border-gray-300 text-primary-600">
                    <span><span class="font-medium text-gray-900">Claude</span><span class="block text-xs text-gray-500">Reads labels well, including small print. The usual choice.</span></span></label>
                <label class="flex items-start gap-2"><input type="radio" name="ai_service" value="gemini" @checked($current === 'gemini') class="mt-0.5 h-5 w-5 border-gray-300 text-primary-600">
                    <span><span class="font-medium text-gray-900">Google Gemini</span><span class="block text-xs text-gray-500">A second choice, if Claude is not available.</span></span></label>
                <p class="text-xs text-gray-500">Looking products up online always uses Claude. Without a Claude key, the draft comes from the label only.</p>
                <details class="rounded-lg border border-gray-200 px-3 py-2">
                    <summary class="cursor-pointer font-medium text-gray-700">Advanced: models</summary>
                    <div class="mt-2 space-y-3">
                        @foreach($services as $service => $info)
                            <div><label for="ai_model_{{ $service }}" class="block font-medium text-gray-700">{{ $info['label'] }} model</label>
                                <input id="ai_model_{{ $service }}" name="ai_model_{{ $service }}" dir="ltr" maxlength="100" value="{{ old('ai_model_'.$service, $info['model']) }}" placeholder="{{ $info['default_model'] }}" class="{{ $field }}">
                                <p class="mt-1 text-xs text-gray-500">Leave empty for the usual one ({{ $info['default_model'] }}).</p></div>
                        @endforeach
                    </div>
                </details>
                <button class="{{ $button }}">Save</button>
            </form>
        </x-admin.fold>

        {{-- 5. Limits --}}
        <x-admin.fold title="Limits" id="helper-limits">
            <form method="POST" action="{{ route('admin.listing-helper.limits') }}" class="space-y-3 text-sm">
                @csrf @method('PUT')
                <div><label for="ai_monthly_limit_usd" class="block font-medium text-gray-700">Monthly spending limit (US dollars)</label>
                    <input id="ai_monthly_limit_usd" name="ai_monthly_limit_usd" type="number" min="0" step="1" value="{{ old('ai_monthly_limit_usd', $limit) }}" class="{{ $field }}">
                    <p class="mt-1 text-xs text-gray-500">0 means no limit. When it is reached, other shops stop until the 1st and you get one email; iruali's own shop keeps working.</p></div>
                <div><label for="ai_daily_per_shop" class="block font-medium text-gray-700">Listings per shop per day</label>
                    <input id="ai_daily_per_shop" name="ai_daily_per_shop" type="number" min="1" max="1000" value="{{ old('ai_daily_per_shop', $s->dailyPerShop()) }}" class="{{ $field }}"></div>
                <div><label for="ai_photos_per_listing" class="block font-medium text-gray-700">Photos per listing</label>
                    <input id="ai_photos_per_listing" name="ai_photos_per_listing" type="number" min="1" max="10" value="{{ old('ai_photos_per_listing', $s->photosPerListing()) }}" class="{{ $field }}"></div>
                <div><label for="ai_monthly_per_shop" class="block font-medium text-gray-700">Listings per shop per month</label>
                    <input id="ai_monthly_per_shop" name="ai_monthly_per_shop" type="number" min="0" max="100000" value="{{ old('ai_monthly_per_shop', $s->monthlyPerShop()) }}" class="{{ $field }}">
                    <p class="mt-1 text-xs text-gray-500">0 means no limit.</p></div>
                <label class="flex items-start gap-2"><input type="hidden" name="ai_web_lookup" value="0"><input type="checkbox" name="ai_web_lookup" value="1" @checked(old('ai_web_lookup', $s->webLookup())) class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary-600">
                    <span><span class="font-medium text-gray-900">Look products up online</span><span class="block text-xs text-gray-500">After the label is read, search the web for the product's facts and the maker's photos. It is the costliest step; off, a listing is made from the label alone.</span></span></label>
                <label class="flex items-start gap-2"><input type="hidden" name="ai_write_dhivehi" value="0"><input type="checkbox" name="ai_write_dhivehi" value="1" @checked(old('ai_write_dhivehi', $s->writeDhivehi())) class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary-600">
                    <span><span class="font-medium text-gray-900">Write a Dhivehi draft with every listing</span><span class="block text-xs text-gray-500">Off: nothing is written in Dhivehi by itself, and a shop presses "Translate to Dhivehi" on the product form when it wants a draft to check. On: a Dhivehi name, description and key points come with every listing.</span></span></label>
                <p class="rounded-lg bg-gray-50 px-3 py-2 text-xs text-gray-600">These are the common settings. A shop can have its own on its page (Admin → Sellers → the shop → Listing helper); a shop with none follows these.</p>
                <button class="{{ $button }}">Save</button>
            </form>
        </x-admin.fold>

        {{-- 6. Shops and fees --}}
        <x-admin.fold title="Shops and fees" id="helper-shops" :open="$askingShops->isNotEmpty()">
            <form method="POST" action="{{ route('admin.listing-helper.shops') }}" class="space-y-3 text-sm">
                @csrf @method('PUT')
                <p class="text-gray-700">iruali's own shop always uses the helper free. Other shops use it only when this is on and you allow each one on its own page (Admin → Sellers → the shop).</p>
                <label class="flex items-start gap-2"><input type="hidden" name="ai_vendors_enabled" value="0"><input type="checkbox" name="ai_vendors_enabled" value="1" @checked($s->vendorsEnabled()) class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary-600">
                    <span><span class="font-medium text-gray-900">Other shops may use it</span><span class="block text-xs text-gray-500">Off stops every other shop at once; iruali's own shop keeps it.</span></span></label>
                <div><label for="ai_fee_mvr" class="block font-medium text-gray-700">Fee per listing (MVR)</label>
                    <input id="ai_fee_mvr" name="ai_fee_mvr" type="number" min="0" step="0.01" value="{{ old('ai_fee_mvr', $s->fee()) }}" class="{{ $field }}">
                    <p class="mt-1 text-xs text-gray-500">Charged when a draft is ready (never for photos that could not be read), taken from the shop's next payout.</p></div>
                <div><label for="ai_free_tries" class="block font-medium text-gray-700">Free tries for a newly allowed shop</label>
                    <input id="ai_free_tries" name="ai_free_tries" type="number" min="0" max="1000" value="{{ old('ai_free_tries', $s->freeTries()) }}" class="{{ $field }}"></div>
                <div><label for="ai_unpaid_limit_mvr" class="block font-medium text-gray-700">Unpaid fees limit per shop (MVR)</label>
                    <input id="ai_unpaid_limit_mvr" name="ai_unpaid_limit_mvr" type="number" min="0" step="1" value="{{ old('ai_unpaid_limit_mvr', $s->unpaidLimit()) }}" class="{{ $field }}">
                    <p class="mt-1 text-xs text-gray-500">When a shop's fees not yet taken from a payout reach this, it cannot start new listings until a payout settles them. 0 means no limit.</p></div>
                <button class="{{ $button }}">Save</button>
            </form>
            @if($askingShops->isNotEmpty())
                <div class="mt-4 border-t border-gray-100 pt-3 text-sm" data-asking-shops>
                    <h3 class="font-semibold text-gray-900">Shops asking for it</h3>
                    <ul class="mt-1 divide-y divide-gray-100">
                        @foreach($askingShops as $shop)
                            <li class="flex items-center justify-between gap-3 py-2"><a href="{{ route('admin.sellers.performance', $shop) }}" class="min-w-0 truncate font-medium text-primary-700 hover:underline">{{ $shop->business_name ?: $shop->name }}</a><span class="shrink-0 text-xs text-gray-500">{{ $shop->ai_listings_requested_at?->format('d M Y') }}</span></li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <div class="mt-4 border-t border-gray-100 pt-3 text-sm" data-allowed-shops>
                <h3 class="font-semibold text-gray-900">Shops allowed</h3>
                <ul class="mt-1 divide-y divide-gray-100">
                    @forelse($allowedShops as $shop)
                        <li class="flex items-center justify-between gap-3 py-2"><a href="{{ route('admin.sellers.performance', $shop) }}" class="min-w-0 truncate font-medium text-primary-700 hover:underline">{{ $shop->business_name ?: $shop->name }}</a><span class="shrink-0 text-end text-xs text-gray-500">MVR {{ number_format($s->feeFor($shop), 2) }} · {{ $shop->ai_listing_free_left }} free left
                            @if($s->ownSettings($shop) !== [])<span class="block font-medium text-primary-700" data-own-settings>Own settings: {{ count($s->ownSettings($shop)) }}</span>@endif</span></li>
                    @empty
                        <li class="py-2 text-gray-500">None yet.</li>
                    @endforelse
                </ul>
            </div>
        </x-admin.fold>

        {{-- 7. Use this month --}}
        <x-admin.fold title="Use this month" flush id="helper-use">
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wider text-gray-500"><tr><th class="px-4 py-2">Shop</th><th class="px-4 py-2">Listings made</th><th class="px-4 py-2">Failed</th><th class="px-4 py-2">Requests</th><th class="px-4 py-2">Estimated cost</th><th class="px-4 py-2">Fees charged</th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($byShop as $row)
                            @php $made = $listings->get($row->user_id); @endphp
                            <tr>
                                <td class="px-4 py-2">{{ $row->shop ? ($row->shop->business_name ?: $row->shop->name) : 'No shop' }}</td>
                                <td class="px-4 py-2">{{ number_format((int) ($made->made ?? 0)) }}</td>
                                <td class="px-4 py-2">{{ number_format((int) ($made->failed_listings ?? 0)) }}</td>
                                <td class="px-4 py-2">{{ number_format((int) $row->calls) }}@if((int) $row->failed > 0) <span class="text-xs text-gray-500">({{ (int) $row->failed }} failed)</span>@endif</td>
                                <td class="px-4 py-2">USD {{ number_format((float) $row->cost, 2) }}</td>
                                <td class="px-4 py-2" data-fees>MVR {{ number_format((float) ($made->fees ?? 0), 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-4 text-gray-500">Nothing yet this month.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="px-4 py-3 text-xs text-gray-500 sm:px-6">Costs are estimates from the tokens used, not Anthropic's or Google's bill. Fees are what shops were charged (free tries count as 0).</p>
        </x-admin.fold>
    </div>
</div>
@endsection
