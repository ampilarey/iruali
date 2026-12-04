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
                    <p class="mt-1 text-sm text-gray-600">Makes listings from photos. Costs MVR {{ number_format($helperSettings->fee(), 2) }} per listing after {{ $helperSettings->freeTries() }} free tries, taken from the shop's payouts (Admin → Listing helper → Shops and fees).</p>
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
    </div>
@endif
