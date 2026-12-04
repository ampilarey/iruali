@extends('layouts.admin')

@php $field = 'mt-1 block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-primary-500 focus:ring-primary-500'; @endphp

@section('content')
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    <div class="bg-white shadow">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-wrap items-center justify-between gap-2 py-3 lg:py-4">
                <div class="flex items-center">
                    <h1 class="text-xl font-bold text-gray-900 lg:text-2xl">Settings</h1>
                </div>
                <div class="flex items-center">
                </div>
            </div>
        </div>
    </div>

    <div class="max-w-3xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
        @if(session('success'))
            <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>
        @endif
        @if($errors->any())
            <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                <ul class="list-disc pl-5">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        {{-- Settings that live on their own page: the owner looks for them here --}}
        @php
            $ownPages = array_filter([
                ['admin.esim', 'Travel eSIMs', 'eSIM Access keys, prices and margin, destinations'],
                ['admin.telegram', 'Telegram', 'The bot and who gets which alerts'],
                ['admin.listing-helper', 'Listing helper', 'Claude and Gemini keys, who may use it, fees and limits'],
            ], fn ($l) => Route::has($l[0]) && \App\Support\StaffAccess::can($l[0]));
        @endphp
        @if($ownPages)
            <ul class="mb-3 space-y-3" data-settings-pages>
                @foreach($ownPages as [$route, $label, $hint])
                    <li>
                        <a href="{{ route($route) }}" class="flex items-center justify-between gap-3 rounded-xl bg-white px-4 py-3 shadow-sm hover:bg-gray-50">
                            <span class="min-w-0">
                                <span class="block font-semibold text-gray-900">{{ $label }}</span>
                                <span class="block text-xs text-gray-500">{{ $hint }}</span>
                            </span>
                            <span class="shrink-0 text-sm font-medium text-primary-700">Open</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        @endif

        <form method="POST" action="{{ route('admin.settings.update') }}" class="space-y-3">
            @csrf
            @method('PUT')

            <x-admin.fold title="Storefront">
                <div class="mt-4 space-y-4">
                    <div>
                        <label for="announcement_text" class="block text-sm font-medium text-gray-700">Announcement bar</label>
                        <input id="announcement_text" name="announcement_text" class="{{ $field }}" value="{{ old('announcement_text', $settings['announcement_text']) }}">
                        <p class="mt-1 text-xs text-gray-500">Shown at the top of every page. Leave empty to hide the bar.</p>
                    </div>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <div>
                            <label for="contact_email" class="block text-sm font-medium text-gray-700">Contact email</label>
                            <input id="contact_email" name="contact_email" type="email" class="{{ $field }}" value="{{ old('contact_email', $settings['contact_email']) }}">
                        </div>
                        <div>
                            <label for="contact_phone" class="block text-sm font-medium text-gray-700">Contact phone</label>
                            <input id="contact_phone" name="contact_phone" class="{{ $field }}" value="{{ old('contact_phone', $settings['contact_phone']) }}">
                        </div>
                        <div>
                            <label for="whatsapp_number" class="block text-sm font-medium text-gray-700">WhatsApp number</label>
                            <input id="whatsapp_number" name="whatsapp_number" class="{{ $field }}" placeholder="+960 7xx xxxx" value="{{ old('whatsapp_number', $settings['whatsapp_number'] ?? '') }}">
                            @error('whatsapp_number')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                        </div>
                    </div>
                    <p class="text-xs text-gray-500">Used by the “Contact Us” links. The WhatsApp number adds “Chat on WhatsApp” buttons to the help centre and product pages.</p>
                    <div class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3" data-dhivehi-setting>
                        <input type="hidden" name="dhivehi_enabled" value="0">
                        <label class="flex items-start gap-3 text-sm text-gray-800">
                            <input type="checkbox" name="dhivehi_enabled" value="1" @checked(old('dhivehi_enabled', $settings['dhivehi_enabled'] ?? 1)) class="mt-0.5 rounded text-primary-600 focus:ring-primary-500">
                            <span>
                                <span class="font-medium">Dhivehi (ދިވެހި) on the site</span>
                                <span class="block text-xs text-gray-500 mt-0.5">Off: the site is English only. The language button goes, Dhivehi page links (/dv/...) open the English page, emails go out in English and search engines stop listing the Dhivehi pages. All Dhivehi text you have entered is kept, so switching it back on brings it all back.</span>
                            </span>
                        </label>
                    </div>
                    <div class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3" data-staff-2fa-setting>
                        <input type="hidden" name="staff_require_two_factor" value="0">
                        <label class="flex items-start gap-3 text-sm text-gray-800">
                            <input type="checkbox" name="staff_require_two_factor" value="1" @checked(old('staff_require_two_factor', $settings['staff_require_two_factor'] ?? 1)) class="mt-0.5 rounded text-primary-600 focus:ring-primary-500">
                            <span>
                                <span class="font-medium">Staff must use two-step sign-in</span>
                                <span class="block text-xs text-gray-500 mt-0.5">On: admin, support, finance and catalogue staff must set up an authenticator app code before they can open the admin area. Off: it is optional. Anyone who already uses it is still asked for the code; they can turn it off for themselves in My Account → Security. Keeping it on is safer once the shop is live.</span>
                            </span>
                        </label>
                    </div>
                    <div class="rounded-lg border border-gray-200 bg-gray-50 px-4 py-3" data-prayer-setting>
                        <input type="hidden" name="prayer_times_enabled" value="0">
                        <label class="flex items-start gap-3 text-sm text-gray-800">
                            <input type="checkbox" name="prayer_times_enabled" value="1" @checked(old('prayer_times_enabled', $settings['prayer_times_enabled'] ?? 0)) class="mt-0.5 rounded text-primary-600 focus:ring-primary-500">
                            <span>
                                <span class="font-medium">Show prayer times</span>
                                <span class="block text-xs text-gray-500 mt-0.5">A small bar with today's prayer times for the shopper's island (Malé when none is chosen), worked out from the island's location. A calculation, so it can differ from the official times by a minute or two.</span>
                            </span>
                        </label>
                    </div>
                </div>
            </x-admin.fold>

            <x-admin.fold title="Payment methods" data-payment-methods>
                @php $bmlReady = app(\App\Services\BmlConnect::class)->enabled(); $box = 'rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 space-y-3'; @endphp
                <p class="mt-1 text-sm text-gray-500">What customers can choose at checkout. Bank transfer and cash on delivery are for when card payment is not available (for example while the BML gateway has a problem). Orders paid these ways stay unpaid until you confirm the money on the order page; shops' earnings on them are paid only after that.</p>
                <div class="mt-4 space-y-3">
                    <div class="{{ $box }}">
                        <input type="hidden" name="payment_card_enabled" value="0">
                        <label class="flex items-start gap-3 text-sm text-gray-800">
                            <input type="checkbox" name="payment_card_enabled" value="1" @checked(old('payment_card_enabled', $settings['payment_card_enabled'] ?? 1)) class="mt-0.5 rounded text-primary-600 focus:ring-primary-500">
                            <span><span class="font-medium">Card payment (BML)</span>
                                <span class="block text-xs text-gray-500 mt-0.5">{{ $bmlReady ? 'BML is set up.' : 'BML is not set up yet, so card payment is not offered even when this is ticked.' }} Untick to stop taking cards for a while.</span></span>
                        </label>
                    </div>

                    <div class="{{ $box }}">
                        <input type="hidden" name="payment_transfer_enabled" value="0">
                        <label class="flex items-start gap-3 text-sm text-gray-800">
                            <input type="checkbox" name="payment_transfer_enabled" value="1" @checked(old('payment_transfer_enabled', $settings['payment_transfer_enabled'] ?? 0)) class="mt-0.5 rounded text-primary-600 focus:ring-primary-500">
                            <span><span class="font-medium">Bank transfer</span>
                                <span class="block text-xs text-gray-500 mt-0.5">The customer transfers to this account with the order number as the reference and uploads the slip. You confirm the payment on the order page.</span></span>
                        </label>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div><label for="transfer_bank_name" class="block text-xs font-medium text-gray-700">Bank</label>
                                <input id="transfer_bank_name" name="transfer_bank_name" maxlength="100" class="{{ $field }}" value="{{ old('transfer_bank_name', $settings['transfer_bank_name'] ?? '') }}"></div>
                            <div><label for="transfer_account_name" class="block text-xs font-medium text-gray-700">Account name</label>
                                <input id="transfer_account_name" name="transfer_account_name" maxlength="150" class="{{ $field }}" value="{{ old('transfer_account_name', $settings['transfer_account_name'] ?? '') }}"></div>
                            <div><label for="transfer_account_number" class="block text-xs font-medium text-gray-700">Account number</label>
                                <input id="transfer_account_number" name="transfer_account_number" maxlength="40" dir="ltr" class="{{ $field }}" value="{{ old('transfer_account_number', $settings['transfer_account_number'] ?? '') }}">
                                @error('transfer_account_number')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror</div>
                        </div>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                            <div class="sm:col-span-2"><label for="transfer_note" class="block text-xs font-medium text-gray-700">Note for customers (optional)</label>
                                <input id="transfer_note" name="transfer_note" maxlength="300" class="{{ $field }}" value="{{ old('transfer_note', $settings['transfer_note'] ?? '') }}" placeholder="e.g. Transfers from other banks can take a day."></div>
                            <div><label for="transfer_pay_within_hours" class="block text-xs font-medium text-gray-700">Cancel if no slip after (hours)</label>
                                <input id="transfer_pay_within_hours" name="transfer_pay_within_hours" type="number" min="1" max="168" class="{{ $field }}" value="{{ old('transfer_pay_within_hours', $settings['transfer_pay_within_hours'] ?? 24) }}"></div>
                        </div>
                        <div><label for="transfer_qr_payload" class="block text-xs font-medium text-gray-700">PayMV QR text (optional)</label>
                            <textarea id="transfer_qr_payload" name="transfer_qr_payload" rows="3" maxlength="600" dir="ltr" spellcheck="false" autocomplete="off" class="{{ $field }} break-all font-mono text-xs">{{ old('transfer_qr_payload', $settings['transfer_qr_payload'] ?? '') }}</textarea>
                            <p class="mt-1 text-xs text-gray-500">The text inside this account's PayMV QR code (it starts with 000201). With it, a customer paying by transfer sees a QR code with the order's amount already set. Leave empty for no QR code.</p>
                            @error('transfer_qr_payload')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                            @if(\App\Support\PayMvQr::saved())<p class="mt-1 text-xs text-green-700" data-qr-saved>A valid PayMV QR is saved.</p>@endif</div>
                    </div>

                    <div class="{{ $box }}">
                        <input type="hidden" name="payment_cod_enabled" value="0">
                        <label class="flex items-start gap-3 text-sm text-gray-800">
                            <input type="checkbox" name="payment_cod_enabled" value="1" @checked(old('payment_cod_enabled', $settings['payment_cod_enabled'] ?? 0)) class="mt-0.5 rounded text-primary-600 focus:ring-primary-500">
                            <span><span class="font-medium">Cash on delivery</span>
                                <span class="block text-xs text-gray-500 mt-0.5">For orders from one shop, without pre-orders. The shop is told to collect the cash; press "Cash received" on the order once the money is with you.</span></span>
                        </label>
                        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <div><label for="cod_max_amount" class="block text-xs font-medium text-gray-700">Largest order (MVR, 0 = no limit)</label>
                                <input id="cod_max_amount" name="cod_max_amount" type="number" min="0" step="0.01" class="{{ $field }}" value="{{ old('cod_max_amount', $settings['cod_max_amount'] ?? 0) }}"></div>
                            <div class="flex items-end">
                                <input type="hidden" name="cod_greater_male_only" value="0">
                                <label class="flex items-center gap-2 text-sm text-gray-800 pb-2">
                                    <input type="checkbox" name="cod_greater_male_only" value="1" @checked(old('cod_greater_male_only', $settings['cod_greater_male_only'] ?? 0)) class="rounded text-primary-600 focus:ring-primary-500">
                                    Greater Malé deliveries only
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
            </x-admin.fold>

            <x-admin.fold title="Pre-order imports">
                {{-- "Import from a link" (App\Services\ProductImportService): the MVR price suggested to shops --}}
                <p class="mt-2 text-sm text-gray-600">When a shop fills a pre-order product from a page abroad, its price is suggested in MVR: the price on the page × the rate, plus shipping per kg when the page gives the weight, plus the margin. The shop sets the final price.</p>
                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div class="sm:row-span-2">
                        <label for="import_exchange_rates" class="block text-sm font-medium text-gray-700">Exchange rates to MVR</label>
                        <textarea id="import_exchange_rates" name="import_exchange_rates" rows="5" maxlength="1000" dir="ltr" class="{{ $field }} font-mono" placeholder="USD 15.42&#10;EUR 16.80&#10;CNY 2.15">{{ old('import_exchange_rates', $settings['import_exchange_rates'] ?? '') }}</textarea>
                        <p class="mt-1 text-xs text-gray-500">One per line: the currency code and what 1 of it costs in MVR.</p>
                        @error('import_exchange_rates')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="import_shipping_per_kg" class="block text-sm font-medium text-gray-700">Shipping to the Maldives (MVR per kg)</label>
                        <input id="import_shipping_per_kg" name="import_shipping_per_kg" type="number" min="0" step="0.01" class="{{ $field }}" value="{{ old('import_shipping_per_kg', $settings['import_shipping_per_kg'] ?? 0) }}">
                    </div>
                    <div>
                        <label for="import_margin_percent" class="block text-sm font-medium text-gray-700">Margin (%)</label>
                        <input id="import_margin_percent" name="import_margin_percent" type="number" min="0" max="500" step="0.1" class="{{ $field }}" value="{{ old('import_margin_percent', $settings['import_margin_percent'] ?? 0) }}">
                    </div>
                </div>
                {{-- "The shop confirms first" pre-orders (App\Services\PreorderConfirmService::expireUnanswered()) --}}
                <div class="mt-6 border-t border-gray-100 pt-4 sm:max-w-xs">
                    <label for="preorder_confirm_days" class="block text-sm font-medium text-gray-700">Days a shop has to confirm a pre-order</label>
                    <input id="preorder_confirm_days" name="preorder_confirm_days" type="number" min="1" max="60" step="1" required class="{{ $field }}" value="{{ old('preorder_confirm_days', $settings['preorder_confirm_days'] ?? 7) }}">
                    <p class="mt-1 text-xs text-gray-500">For pre-orders where the shop confirms it can get the item before the customer pays. With no answer after this many days, the order is cancelled and the customer is told.</p>
                    @error('preorder_confirm_days')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
                </div>
            </x-admin.fold>

            <x-admin.fold title="Loyalty & referrals">
                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <label for="loyalty_spend_per_point" class="block text-sm font-medium text-gray-700">MVR spent per point</label>
                        <input id="loyalty_spend_per_point" name="loyalty_spend_per_point" type="number" min="1" step="0.01" required class="{{ $field }}" value="{{ old('loyalty_spend_per_point', $settings['loyalty_spend_per_point']) }}">
                    </div>
                    <div>
                        <label for="referral_referrer_points" class="block text-sm font-medium text-gray-700">Referrer reward (points)</label>
                        <input id="referral_referrer_points" name="referral_referrer_points" type="number" min="0" required class="{{ $field }}" value="{{ old('referral_referrer_points', $settings['referral_referrer_points']) }}">
                    </div>
                    <div>
                        <label for="referral_referee_points" class="block text-sm font-medium text-gray-700">New customer reward (points)</label>
                        <input id="referral_referee_points" name="referral_referee_points" type="number" min="0" required class="{{ $field }}" value="{{ old('referral_referee_points', $settings['referral_referee_points']) }}">
                    </div>
                </div>
                <div class="mt-4 max-w-xs">
                    <label for="points_expire_months" class="block text-sm font-medium text-gray-700">Points expire after (months)</label>
                    <input id="points_expire_months" name="points_expire_months" type="number" min="0" max="120" class="{{ $field }}" value="{{ old('points_expire_months', $settings['points_expire_months'] ?? 0) }}">
                    <p class="mt-1 text-xs text-gray-500">0 = never. Oldest points go first; customers are emailed a month before. Needs the scheduler cron. Report under <a href="{{ route('admin.rewards') }}" class="underline">Rewards</a>.</p>
                </div>
                <p class="mt-2 text-xs text-gray-500">Referral rewards are paid once, when a referred customer places their first order.</p>

                <div class="mt-5 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 space-y-3" data-loyalty-tiers>
                    <input type="hidden" name="loyalty_tiers_enabled" value="0">
                    <label class="flex items-start gap-3 text-sm text-gray-800">
                        <input type="checkbox" name="loyalty_tiers_enabled" value="1" @checked(old('loyalty_tiers_enabled', $settings['loyalty_tiers_enabled'] ?? 1)) class="mt-0.5 rounded text-primary-600 focus:ring-primary-500">
                        <span><span class="font-medium">Loyalty tiers</span>
                            <span class="block text-xs text-gray-500 mt-0.5">Reef for everyone; Lagoon and Atoll by what a customer spent in the last 12 months, earning more points per MVR. Customers are emailed when they move up; tiers go down quietly as old orders pass a year.</span></span>
                    </label>
                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div><label for="loyalty_tier_lagoon_min" class="block text-xs font-medium text-gray-700">Lagoon from (MVR in 12 months)</label>
                            <input id="loyalty_tier_lagoon_min" name="loyalty_tier_lagoon_min" type="number" min="1" step="1" class="{{ $field }}" value="{{ old('loyalty_tier_lagoon_min', $settings['loyalty_tier_lagoon_min'] ?? 5000) }}"></div>
                        <div><label for="loyalty_tier_lagoon_multiplier" class="block text-xs font-medium text-gray-700">Lagoon points × </label>
                            <input id="loyalty_tier_lagoon_multiplier" name="loyalty_tier_lagoon_multiplier" type="number" min="1" max="5" step="0.05" class="{{ $field }}" value="{{ old('loyalty_tier_lagoon_multiplier', $settings['loyalty_tier_lagoon_multiplier'] ?? 1.25) }}"></div>
                        <div><label for="loyalty_tier_atoll_min" class="block text-xs font-medium text-gray-700">Atoll from (MVR in 12 months)</label>
                            <input id="loyalty_tier_atoll_min" name="loyalty_tier_atoll_min" type="number" min="1" step="1" class="{{ $field }}" value="{{ old('loyalty_tier_atoll_min', $settings['loyalty_tier_atoll_min'] ?? 15000) }}"></div>
                        <div><label for="loyalty_tier_atoll_multiplier" class="block text-xs font-medium text-gray-700">Atoll points ×</label>
                            <input id="loyalty_tier_atoll_multiplier" name="loyalty_tier_atoll_multiplier" type="number" min="1" max="5" step="0.05" class="{{ $field }}" value="{{ old('loyalty_tier_atoll_multiplier', $settings['loyalty_tier_atoll_multiplier'] ?? 1.5) }}"></div>
                    </div>
                    @error('loyalty_tier_atoll_min')<p class="text-xs text-red-600">{{ $message }}</p>@enderror
                </div>

                <div class="mt-3 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 space-y-3" data-birthday-offer>
                    <input type="hidden" name="birthday_offer_enabled" value="0">
                    <label class="flex items-start gap-3 text-sm text-gray-800">
                        <input type="checkbox" name="birthday_offer_enabled" value="1" @checked(old('birthday_offer_enabled', $settings['birthday_offer_enabled'] ?? 0)) class="mt-0.5 rounded text-primary-600 focus:ring-primary-500">
                        <span><span class="font-medium">Birthday offer</span>
                            <span class="block text-xs text-gray-500 mt-0.5">Customers who give their birthday in My Account get a single-use discount code on the day (by email, and SMS if they chose it for offers), once a year. Not sent to customers who turned off offers.</span></span>
                    </label>
                    <div class="grid grid-cols-2 gap-3">
                        <div><label for="birthday_offer_percent" class="block text-xs font-medium text-gray-700">Discount (%)</label>
                            <input id="birthday_offer_percent" name="birthday_offer_percent" type="number" min="1" max="100" class="{{ $field }}" value="{{ old('birthday_offer_percent', $settings['birthday_offer_percent'] ?? 10) }}"></div>
                        <div><label for="birthday_offer_days" class="block text-xs font-medium text-gray-700">Valid for (days)</label>
                            <input id="birthday_offer_days" name="birthday_offer_days" type="number" min="1" max="60" class="{{ $field }}" value="{{ old('birthday_offer_days', $settings['birthday_offer_days'] ?? 7) }}"></div>
                    </div>
                </div>
            </x-admin.fold>

            <x-admin.fold title="Abandoned cart emails">
                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <label class="flex items-start gap-3 text-sm text-gray-700">
                        <input type="hidden" name="abandoned_cart_emails_enabled" value="0">
                        <input type="checkbox" name="abandoned_cart_emails_enabled" value="1" @checked(old('abandoned_cart_emails_enabled', $settings['abandoned_cart_emails_enabled'] ?? 1)) class="mt-0.5 h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500">
                        <span><span class="font-medium text-gray-900">Send reminders</span><br><span class="text-xs text-gray-500">Signed-in customers who leave items in their cart get an email after 3 hours and again after 48 hours. Needs the scheduler cron.</span></span>
                    </label>
                    <div>
                        <label for="abandoned_cart_voucher_percent" class="block text-sm font-medium text-gray-700">Voucher in the second email (%)</label>
                        <input id="abandoned_cart_voucher_percent" name="abandoned_cart_voucher_percent" type="number" min="0" max="100" step="0.01" class="{{ $field }}" value="{{ old('abandoned_cart_voucher_percent', $settings['abandoned_cart_voucher_percent'] ?? 0) }}">
                        <p class="mt-1 text-xs text-gray-500">0 sends no voucher. Otherwise the second email carries a single-use code for that customer, valid 7 days.</p>
                    </div>
                    <label class="flex items-start gap-3 text-sm text-gray-700" data-cart-sms-setting>
                        <input type="hidden" name="abandoned_cart_sms_enabled" value="0">
                        <input type="checkbox" name="abandoned_cart_sms_enabled" value="1" @checked(old('abandoned_cart_sms_enabled', $settings['abandoned_cart_sms_enabled'] ?? 0)) class="mt-0.5 h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500">
                        <span><span class="font-medium text-gray-900">Also by SMS</span><br><span class="text-xs text-gray-500">To customers with a verified phone who chose offers by SMS (wording under SMS → Messages; the monthly limit and quiet hours apply).</span></span>
                    </label>
                </div>
            </x-admin.fold>

            <x-admin.fold title="Ordering" id="ordering">
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <label for="min_order_amount" class="block text-sm font-medium text-gray-700">Minimum order (MVR)</label>
                        <input id="min_order_amount" name="min_order_amount" type="number" min="0" step="0.01" class="{{ $field }}" value="{{ old('min_order_amount', $settings['min_order_amount'] ?? 0) }}">
                    </div>
                    <div>
                        <label for="small_order_threshold" class="block text-sm font-medium text-gray-700">Small-order fee on orders under (MVR)</label>
                        <input id="small_order_threshold" name="small_order_threshold" type="number" min="0" step="0.01" class="{{ $field }}" value="{{ old('small_order_threshold', $settings['small_order_threshold'] ?? 0) }}">
                    </div>
                    <div>
                        <label for="small_order_fee" class="block text-sm font-medium text-gray-700">Small-order fee (MVR)</label>
                        <input id="small_order_fee" name="small_order_fee" type="number" min="0" step="0.01" class="{{ $field }}" value="{{ old('small_order_fee', $settings['small_order_fee'] ?? 0) }}">
                    </div>
                </div>
                <p class="mt-2 text-xs text-gray-500">On the goods total after discounts. 0 turns each off. Shops can set their own minimum (Seller Centre → Delivery &amp; pickup). The fee is added to delivery and kept by iruali.</p>

                <div class="mt-5 rounded-lg border border-gray-200 bg-gray-50 px-4 py-3 space-y-3" data-ordering-pause-settings>
                    <h3 class="text-sm font-semibold text-gray-900">Pause ordering</h3>
                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-3">
                        <div>
                            <label for="ordering_pause_mode" class="block text-sm font-medium text-gray-700">Pause</label>
                            <select id="ordering_pause_mode" name="ordering_pause_mode" class="{{ $field }}">
                                @foreach(['off' => 'Off: taking orders', 'all' => 'All ordering', 'delivery' => 'Delivery only (pickup still works)', 'cod' => 'Cash on delivery only'] as $mode => $label)
                                    <option value="{{ $mode }}" @selected(old('ordering_pause_mode', $settings['ordering_pause_mode'] ?? 'off') === $mode)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="ordering_pause_from" class="block text-sm font-medium text-gray-700">From (optional)</label>
                            <input id="ordering_pause_from" name="ordering_pause_from" type="datetime-local" class="{{ $field }}" value="{{ old('ordering_pause_from', $settings['ordering_pause_from'] ?? '') }}">
                        </div>
                        <div>
                            <label for="ordering_pause_until" class="block text-sm font-medium text-gray-700">Until (optional)</label>
                            <input id="ordering_pause_until" name="ordering_pause_until" type="datetime-local" class="{{ $field }}" value="{{ old('ordering_pause_until', $settings['ordering_pause_until'] ?? '') }}">
                        </div>
                    </div>
                    <div>
                        <label for="ordering_pause_message" class="block text-sm font-medium text-gray-700">Message on the site (optional)</label>
                        <input id="ordering_pause_message" name="ordering_pause_message" maxlength="255" class="{{ $field }}" value="{{ old('ordering_pause_message', $settings['ordering_pause_message'] ?? '') }}" placeholder="We are closed for Eid and back on Sunday.">
                    </div>
                    <p class="text-xs text-gray-500">Maldives time. Leave the dates empty to pause now until you switch it off. While all ordering is paused, customers can leave their email and are told when it is back.</p>
                </div>
            </x-admin.fold>

            <x-admin.fold title="Delivery fees (MVR)">
                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <label for="delivery_fee_greater_male" class="block text-sm font-medium text-gray-700">Greater Malé</label>
                        <input id="delivery_fee_greater_male" name="delivery_fee_greater_male" type="number" min="0" step="0.01" required class="{{ $field }}" value="{{ old('delivery_fee_greater_male', $settings['delivery_fee_greater_male']) }}">
                    </div>
                    <div>
                        <label for="delivery_fee_islands" class="block text-sm font-medium text-gray-700">Other islands</label>
                        <input id="delivery_fee_islands" name="delivery_fee_islands" type="number" min="0" step="0.01" required class="{{ $field }}" value="{{ old('delivery_fee_islands', $settings['delivery_fee_islands']) }}">
                    </div>
                    <div>
                        <label for="free_delivery_over" class="block text-sm font-medium text-gray-700">Free delivery over</label>
                        <input id="free_delivery_over" name="free_delivery_over" type="number" min="0" step="0.01" required class="{{ $field }}" value="{{ old('free_delivery_over', $settings['free_delivery_over']) }}">
                    </div>
                </div>
                <p class="mt-2 text-xs text-gray-500">Greater Malé is Malé, Hulhumalé and Villimalé. Set "Free delivery over" to 0 to always charge delivery. Checked against the order total after discounts.</p>
                @if(Route::has('admin.delivery'))<p class="mt-1 text-xs text-gray-500"><a href="{{ route('admin.delivery') }}" class="font-medium text-primary-700 underline">{{ __('Fees for each atoll, delivery estimates and Malé time slots') }}</a></p>@endif
            </x-admin.fold>

            @php $missing = \App\Support\Company::missing(); @endphp
            <x-admin.fold title="Business details">
                <p class="mt-1 text-sm text-gray-500">Shown on the About &amp; Contact page, the policies, the footer and at checkout. Bank of Maldives checks these before approving card payments.</p>
                @if($missing)
                    <div class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        <p class="font-semibold">Still needed for BML:</p>
                        <ul class="mt-1 list-disc ps-5">@foreach($missing as $label)<li>{{ $label }}</li>@endforeach</ul>
                    </div>
                @endif
                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <div>
                        <label for="company_legal_name" class="block text-sm font-medium text-gray-700">Registered business name</label>
                        <input id="company_legal_name" name="company_legal_name" class="{{ $field }}" value="{{ old('company_legal_name', $settings['company_legal_name']) }}">
                    </div>
                    <div>
                        <label for="company_trading_name" class="block text-sm font-medium text-gray-700">Trading name</label>
                        <input id="company_trading_name" name="company_trading_name" class="{{ $field }}" value="{{ old('company_trading_name', $settings['company_trading_name']) }}">
                    </div>
                    <div>
                        <label for="company_registration_no" class="block text-sm font-medium text-gray-700">Registration number</label>
                        <input id="company_registration_no" name="company_registration_no" class="{{ $field }}" value="{{ old('company_registration_no', $settings['company_registration_no']) }}">
                    </div>
                    <div>
                        <label for="customer_service_hours" class="block text-sm font-medium text-gray-700">Customer service hours</label>
                        <input id="customer_service_hours" name="customer_service_hours" class="{{ $field }}" value="{{ old('customer_service_hours', $settings['customer_service_hours']) }}">
                    </div>
                    <div class="sm:col-span-2">
                        <label for="company_address" class="block text-sm font-medium text-gray-700">Business address (permanent establishment)</label>
                        <input id="company_address" name="company_address" class="{{ $field }}" placeholder="House / building, street, island, postcode" value="{{ old('company_address', $settings['company_address']) }}">
                    </div>
                    <div class="sm:col-span-2">
                        <label for="company_postal_address" class="block text-sm font-medium text-gray-700">Postal address <span class="text-gray-500 font-normal">(if different)</span></label>
                        <input id="company_postal_address" name="company_postal_address" class="{{ $field }}" value="{{ old('company_postal_address', $settings['company_postal_address']) }}">
                    </div>
                    <div>
                        <label for="return_window_days" class="block text-sm font-medium text-gray-700">Days to report a problem / return</label>
                        <input id="return_window_days" name="return_window_days" type="number" min="0" max="90" class="{{ $field }}" value="{{ old('return_window_days', $settings['return_window_days']) }}">
                    </div>
                </div>
                <p class="mt-3 text-xs text-gray-500">Customer service email and phone are set under Contact above. Write the phone with the country code, e.g. +960 777 1234.</p>
            </x-admin.fold>

            @php $bml = app(\App\Services\BmlConnect::class); @endphp
            <x-admin.fold title="Payments">
                <div class="mb-4 max-w-xs" data-refund-approval-setting>
                    <label for="refund_approval_over" class="block text-sm font-medium text-gray-700">Refunds over this need a second person (MVR)</label>
                    <input id="refund_approval_over" name="refund_approval_over" type="number" min="0" step="0.01" class="{{ $field }}" value="{{ old('refund_approval_over', $settings['refund_approval_over'] ?? 0) }}">
                    <p class="mt-1 text-xs text-gray-500">One staff member approves, another sends and records it. 0 = no approval needed. A summary of refunds is emailed every morning.</p>
                </div>
                <div class="mt-3 rounded-lg border px-4 py-3 text-sm {{ $bml->enabled() ? 'border-green-200 bg-green-50 text-green-800' : 'border-amber-200 bg-amber-50 text-amber-800' }}">
                    @if($bml->enabled())
                        <p class="font-semibold">BML card payments are on{{ $bml->isSandbox() ? ' (sandbox: test cards only, no real money, sent to BML in '.$bml->currency().')' : '' }}.</p>
                        <p class="mt-1">Card payment is the only payment method. Customers pay on Bank of Maldives' secure page. Refunds are made in the BML merchant portal.</p>
                    @else
                        <p class="font-semibold">BML card payments are off, so checkout is closed.</p>
                        <p class="mt-1">Add <code>BML_API_KEY</code> (and <code>BML_ENVIRONMENT=production</code> when BML approves you) to the server's <code>.env</code>. See docs/PAYMENTS_BML.md.</p>
                    @endif
                </div>
                <div class="mt-4 max-w-xs">
                    <label for="default_commission_rate" class="block text-sm font-medium text-gray-700">Default shop commission (%)</label>
                    <input id="default_commission_rate" name="default_commission_rate" type="number" step="0.01" min="0" max="100" class="{{ $field }}" value="{{ old('default_commission_rate', $settings['default_commission_rate']) }}">
                    <p class="mt-1 text-xs text-gray-500">What iruali keeps from each shop's item sales. Set a different rate per shop under Shop payouts. Changes apply to new orders.</p>
                </div>
                <div class="mt-4 max-w-md" data-own-shop>
                    <label for="own_shop_id" class="block text-sm font-medium text-gray-700">iruali's own shop</label>
                    <select id="own_shop_id" name="own_shop_id" class="{{ $field }}">
                        <option value="">None: iruali does not sell itself</option>
                        @foreach(\App\Models\User::where('is_seller', true)->where('seller_approved', true)->orderByRaw('COALESCE(business_name, name)')->get(['id', 'name', 'business_name']) as $shopOption)
                            <option value="{{ $shopOption->id }}" @selected((int) old('own_shop_id', $settings['own_shop_id'] ?? 0) === $shopOption->id)>{{ $shopOption->shopName() }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-xs text-gray-500">The one shop that is iruali itself. It is run like any shop in the Seller Centre, but no commission is taken from it, nothing is paid out to it (its sales are iruali's income, shown in Finance), its invoices carry the company details and GST number from this page, and customers see it marked as iruali's own. Travel eSIMs and gift cards are sold by it. Changes apply to new orders.</p>
                </div>
            </x-admin.fold>

            <x-admin.fold :title="__('Marketplace / seller terms')">
                <p class="mt-1 text-sm text-gray-500">{{ __('Shown to shops on the Seller Terms page and in the Seller Centre, and used to flag late shipments. The commission rate is under Payments above.') }}</p>
                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <label for="payout_schedule" class="block text-sm font-medium text-gray-700">{{ __('Payout schedule') }}</label>
                        <select id="payout_schedule" name="payout_schedule" class="{{ $field }}">
                            @foreach(\App\Support\SellerTerms::SCHEDULES as $schedule)
                                <option value="{{ $schedule }}" @selected(old('payout_schedule', $settings['payout_schedule'] ?? 'weekly') === $schedule)>{{ ucfirst($schedule) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="payout_day" class="block text-sm font-medium text-gray-700">{{ __('Payout day') }}</label>
                        <input id="payout_day" name="payout_day" maxlength="30" class="{{ $field }}" placeholder="Sunday" value="{{ old('payout_day', $settings['payout_day'] ?? '') }}">
                        <p class="mt-1 text-xs text-gray-500">{{ __('A weekday for weekly or fortnightly payouts, or a date for monthly ones (e.g. "the 5th").') }}</p>
                    </div>
                    <div>
                        <label for="late_shipment_days" class="block text-sm font-medium text-gray-700">{{ __('Days to ship after payment') }}</label>
                        <input id="late_shipment_days" name="late_shipment_days" type="number" min="0" max="60" class="{{ $field }}" value="{{ old('late_shipment_days', $settings['late_shipment_days'] ?? 3) }}">
                        <p class="mt-1 text-xs text-gray-500">{{ __('Parts shipped later than this count as late on performance pages.') }}</p>
                    </div>
                    <div>
                        <label for="late_start_hours" class="block text-sm font-medium text-gray-700">Alert when not started after (hours)</label>
                        <input id="late_start_hours" name="late_start_hours" type="number" min="1" max="720" class="{{ $field }}" value="{{ old('late_start_hours', $settings['late_start_hours'] ?? 24) }}">
                        <p class="mt-1 text-xs text-gray-500">Paid orders a shop has not started by then: the shop is emailed and the team alerted (Team alerts → Late orders), once.</p>
                    </div>
                </div>
                <p class="mt-3 text-xs text-gray-500">{{ __('The return window is under Business details above. The Seller Terms page fills in these values through placeholders; edit its wording under Legal pages.') }}</p>
            </x-admin.fold>

            @php $analyticsProvider = old('analytics_provider', $settings['analytics_provider'] ?? 'none'); @endphp
            <x-admin.fold title="Site analytics">
                <p class="mt-1 text-sm text-gray-500">Visitor statistics. The tag is added to storefront pages only (never admin or Seller Centre), and never for browsers that send Do Not Track. The shopping funnel under Analytics works without any provider.</p>
                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <div>
                        <label for="analytics_provider" class="block text-sm font-medium text-gray-700">Provider</label>
                        <select id="analytics_provider" name="analytics_provider" class="{{ $field }}">
                            <option value="none" @selected($analyticsProvider === 'none')>None</option>
                            <option value="plausible" @selected($analyticsProvider === 'plausible')>Plausible (privacy-friendly)</option>
                            <option value="ga4" @selected($analyticsProvider === 'ga4')>Google Analytics 4</option>
                        </select>
                    </div>
                    <div>
                        <label for="analytics_domain" class="block text-sm font-medium text-gray-700">Plausible domain</label>
                        <input id="analytics_domain" name="analytics_domain" class="{{ $field }}" placeholder="iruali.mv" value="{{ old('analytics_domain', $settings['analytics_domain'] ?? '') }}">
                        @error('analytics_domain')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="analytics_id" class="block text-sm font-medium text-gray-700">GA4 measurement ID</label>
                        <input id="analytics_id" name="analytics_id" class="{{ $field }}" placeholder="G-XXXXXXXXXX" value="{{ old('analytics_id', $settings['analytics_id'] ?? '') }}">
                        @error('analytics_id')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                    </div>
                </div>
            </x-admin.fold>

            <x-admin.fold title="Social profiles">
                <p class="mt-1 text-sm text-gray-500">Linked from the site's structured data (Organization "sameAs") so search engines connect the profiles to iruali. Full URLs.</p>
                <div class="mt-4 grid grid-cols-1 gap-4 sm:grid-cols-2">
                    @foreach(['social_facebook' => 'Facebook', 'social_instagram' => 'Instagram', 'social_tiktok' => 'TikTok', 'social_x' => 'X (Twitter)'] as $key => $label)
                        <div>
                            <label for="{{ $key }}" class="block text-sm font-medium text-gray-700">{{ $label }}</label>
                            <input id="{{ $key }}" name="{{ $key }}" type="url" class="{{ $field }}" placeholder="https://" value="{{ old($key, $settings[$key] ?? '') }}">
                            @error($key)<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                        </div>
                    @endforeach
                </div>
            </x-admin.fold>

            <x-admin.fold title="Product feeds">
                <p class="mt-1 text-sm text-gray-500">Give these URLs to Google Merchant Center and Facebook Commerce Manager (catalogue → data feed, scheduled fetch). They list every active product (one item per variant) and refresh hourly. The token keeps scrapers out; don't share it publicly.</p>
                <dl class="mt-4 space-y-3 text-sm">
                    <div>
                        <dt class="font-medium text-gray-700">Google Merchant (RSS)</dt>
                        <dd><code class="block break-all rounded bg-gray-50 px-3 py-2 text-xs text-gray-800" dir="ltr">{{ \App\Support\FeedToken::url('feeds.google-merchant') }}</code></dd>
                    </div>
                    <div>
                        <dt class="font-medium text-gray-700">Facebook / Instagram catalogue (CSV)</dt>
                        <dd><code class="block break-all rounded bg-gray-50 px-3 py-2 text-xs text-gray-800" dir="ltr">{{ \App\Support\FeedToken::url('feeds.facebook-catalog') }}</code></dd>
                    </div>
                </dl>
            </x-admin.fold>

            <div class="flex justify-end sticky z-20 -mx-4 border-t border-gray-200 bg-white/95 px-4 py-3 sm:-mx-6 sm:px-6 backdrop-blur max-lg:bottom-[calc(3.5rem+env(safe-area-inset-bottom))] lg:static lg:mx-0 lg:border-0 lg:bg-transparent lg:px-0 lg:py-0 lg:backdrop-blur-none" data-save-bar>
                <button class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">Save settings</button>
            </div>
        </form>

        @if(Route::has('admin.sample-data'))
            <x-admin.fold :title="__('Sample data')" class="mt-3">
                <p class="mt-1 text-sm text-gray-500">{{ __('Take the demo shops and sample products off the site before launch, or bring them back.') }}</p>
                <a href="{{ route('admin.sample-data') }}" class="mt-3 inline-block text-sm font-medium text-primary-700 hover:underline">{{ __('Open sample data') }}</a>
            </x-admin.fold>
        @endif
    </div>
</div>
@endsection
