{{-- Admin → Sellers → a shop's page: the listing helper allowed for this shop or not (docs/AI_LISTING_BUILD.md, Part 5).
     Admins only, like pre-orders. iruali's own shop always has it, free. Admin pages are English only. --}}
@if(\App\Support\StaffAccess::can('admin.listing-helper.shop'))
    @php
        $helperOn = (bool) $seller->ai_listings_allowed;
        $helperOwn = \App\Support\OwnShop::is($seller);
        $helperSettings = app(\App\Services\Ai\AiSettings::class);
    @endphp
    <div class="rounded-lg bg-white p-5 shadow" data-listing-helper-allowed="{{ $helperOwn ? 'own' : ($helperOn ? 'on' : 'off') }}">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="max-w-3xl">
                <h2 class="text-lg font-semibold text-gray-900">Listing helper</h2>
                @if($helperOwn)
                    <p class="mt-1 text-sm text-gray-600">This is iruali's own shop: it always uses the listing helper, free.</p>
                @else
                    <p class="mt-1 text-sm text-gray-600">Makes listings from photos. Costs MVR {{ number_format($helperSettings->feeFor($seller), 2) }} per listing after the free tries, taken from the shop's payouts. A shop newly allowed gets {{ $helperSettings->freeTries() }} free tries.</p>
                    @if($helperOn)
                        <p class="mt-1 text-xs text-gray-500">On since {{ $seller->ai_listings_allowed_at?->format('d M Y') }} · {{ (int) $seller->ai_listing_free_left }} free tries left</p>
                        @unless($helperSettings->vendorsEnabled())<p class="mt-1 text-xs font-medium text-amber-700">Not in effect: "Other shops may use it" is off in Admin → Listing helper.</p>@endunless
                    @elseif($seller->ai_listings_requested_at)
                        <p class="mt-1 text-xs font-medium text-primary-700">The shop asked for it on {{ $seller->ai_listings_requested_at->format('d M Y') }}.</p>
                    @endif
                @endif
            </div>
            @unless($helperOwn)
                <form method="POST" action="{{ route('admin.listing-helper.shop', $seller) }}">
                    @csrf
                    <input type="hidden" name="enabled" value="{{ $helperOn ? 0 : 1 }}">
                    <button class="min-h-11 rounded-lg px-4 py-2 text-sm font-medium {{ $helperOn ? 'border border-gray-300 bg-white text-gray-700 hover:bg-gray-50' : 'bg-primary-600 text-white hover:bg-primary-700' }}">{{ $helperOn ? 'Turn off' : 'Allow the listing helper' }}</button>
                </form>
            @endunless
        </div>

        {{-- This shop's own settings. An empty box follows the common setting (shown as the placeholder). --}}
        @if($helperOwn || $helperOn)
            @php
                $num = 'mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500';
                $ownSet = $helperSettings->ownSettings($seller);
                $boxes = array_filter([
                    $helperOwn ? null : ['ai_fee_mvr', 'Fee per listing (MVR)', number_format($helperSettings->fee(), 2), '0.01', '0 makes it free for this shop.'],
                    ['ai_daily_limit', 'Listings a day', $helperSettings->dailyPerShop(), '1', null],
                    ['ai_monthly_listings', 'Listings a month', $helperSettings->monthlyPerShop() ?: 'no limit', '1', '0 means no limit for this shop.'],
                    $helperOwn ? null : ['ai_unpaid_limit_mvr', 'Unpaid fees that stop uploads (MVR)', $helperSettings->unpaidLimit() > 0 ? number_format($helperSettings->unpaidLimit(), 2) : 'no limit', '1', '0 means no limit for this shop.'],
                    ['ai_photos_per_listing', 'Photos per listing', $helperSettings->photosPerListing(), '1', null],
                ]);
                $lookupOwn = old('ai_web_lookup', $seller->ai_web_lookup === null ? '' : (string) (int) $seller->ai_web_lookup);
            @endphp
            <details class="mt-4 border-t border-gray-100 pt-3" data-helper-shop-settings @if($ownSet !== [] || $errors->hasAny(array_merge(array_keys(\App\Services\Ai\AiSettings::SHOP_SETTINGS), ['ai_listing_free_left']))) open @endif>
                <summary class="cursor-pointer text-sm font-semibold text-gray-900">This shop's own settings
                    <span class="ms-1 rounded-full px-2 py-0.5 text-xs font-medium {{ $ownSet !== [] ? 'bg-primary-100 text-primary-800' : 'bg-gray-100 text-gray-700' }}">{{ $ownSet !== [] ? count($ownSet).' of its own' : 'follows the common settings' }}</span></summary>
                <form method="POST" action="{{ route('admin.listing-helper.shop.settings', $seller) }}" class="mt-3 space-y-3 text-sm">
                    @csrf @method('PUT')
                    <p class="text-xs text-gray-500">Leave a box empty and this shop follows the common setting, shown in grey. The common settings are in Admin → Listing helper.</p>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        @foreach($boxes as [$column, $label, $common, $step, $hint])
                            <div><label for="{{ $column }}" class="block font-medium text-gray-700">{{ $label }}</label>
                                <input id="{{ $column }}" name="{{ $column }}" type="number" min="0" step="{{ $step }}" inputmode="decimal" value="{{ old($column, $seller->getAttribute($column)) }}" placeholder="Common: {{ $common }}" class="{{ $num }}">
                                @if($hint)<p class="mt-1 text-xs text-gray-500">{{ $hint }}</p>@endif
                                @error($column)<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                        @endforeach
                        <div><label for="ai_web_lookup" class="block font-medium text-gray-700">Look products up online</label>
                            <select id="ai_web_lookup" name="ai_web_lookup" class="{{ $num }}">
                                <option value="" @selected($lookupOwn === '')>Common: {{ $helperSettings->webLookup() ? 'on' : 'off' }}</option>
                                <option value="1" @selected($lookupOwn === '1')>On for this shop</option>
                                <option value="0" @selected($lookupOwn === '0')>Off for this shop</option>
                            </select></div>
                        @unless($helperOwn)
                            <div><label for="ai_listing_free_left" class="block font-medium text-gray-700">Free tries left</label>
                                <input id="ai_listing_free_left" name="ai_listing_free_left" type="number" min="0" step="1" inputmode="numeric" value="{{ old('ai_listing_free_left', (int) $seller->ai_listing_free_left) }}" class="{{ $num }}">
                                <p class="mt-1 text-xs text-gray-500">Give this shop more free listings at any time.</p>
                                @error('ai_listing_free_left')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                        @endunless
                    </div>
                    <button class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">Save this shop's settings</button>
                </form>
            </details>
        @endif
    </div>
@endif
