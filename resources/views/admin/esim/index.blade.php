@extends('layouts.admin')

@section('title', 'eSIM')

@section('content')
@php $field = 'mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm'; @endphp
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    @include('admin.payouts._header', ['title' => 'Travel eSIMs'])

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
        @if($errors->any())<div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</div>@endif

        <p class="text-sm text-gray-600">Travel eSIMs for customers going abroad, bought from eSIM Access when a customer pays and sold by iruali's own shop. Customers buy at <a href="{{ route('esim') }}" class="text-primary-700 underline">/esim</a> once selling is switched on; until then only admins can open that page, to test a purchase.</p>

        <div class="grid grid-cols-2 gap-3 text-center sm:grid-cols-4">
            <div class="rounded-lg bg-white p-4 shadow"><p class="text-xl font-bold {{ $balance !== null && $balance < 10 ? 'text-red-700' : 'text-gray-900' }}" data-esim-balance>{{ $balance !== null ? 'USD '.number_format($balance, 2) : '—' }}</p><p class="text-xs text-gray-500">eSIM Access balance</p></div>
            <div class="rounded-lg bg-white p-4 shadow"><p class="text-xl font-bold text-gray-900">{{ number_format($counts['packages']) }}</p><p class="text-xs text-gray-500">Plans</p></div>
            <div class="rounded-lg bg-white p-4 shadow"><p class="text-xl font-bold text-gray-900">{{ number_format($counts['locations']) }}</p><p class="text-xs text-gray-500">Destinations</p></div>
            <div class="rounded-lg bg-white p-4 shadow"><p class="text-xl font-bold {{ $enabled ? 'text-green-700' : 'text-gray-500' }}">{{ $enabled ? 'On' : 'Off' }}</p><p class="text-xs text-gray-500">Selling</p></div>
        </div>
        @if($balanceError)<div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">eSIM Access could not be asked for the balance: {{ $balanceError }}</div>@endif
        @unless($ownShop)<div class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">Choose iruali's own shop first (<a href="{{ route('admin.settings') }}" class="font-semibold underline">Admin → Settings → Payments</a>): eSIMs are sold by it.</div>@endunless

        <x-admin.fold title="eSIM Access connection" body="space-y-3 text-sm" :open="! $configured || ! $notifications" id="esim-connection">
            <x-slot:badge><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $configured ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-600' }}">{{ $configured ? 'Keys set' : 'Not set up' }}</span></x-slot:badge>
            @if($configured)
                <p class="text-gray-700">Keys set{{ $savedInAdmin ? '' : ' in the server\'s .env file' }}. They are kept encrypted and never shown again.</p>
            @else
                <p class="text-gray-700">In the eSIM Access console, open <strong>Developer</strong> and copy the <strong>AccessCode</strong> and the <strong>SecretKey</strong> here.</p>
            @endif
            <form method="POST" action="{{ route('admin.esim.keys') }}" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                @csrf @method('PUT')
                <div><label for="access_code" class="block font-medium text-gray-700">{{ $configured ? 'New access code' : 'Access code' }}</label>
                    <input id="access_code" name="access_code" type="password" autocomplete="off" dir="ltr" class="{{ $field }}"></div>
                <div><label for="secret_key" class="block font-medium text-gray-700">{{ $configured ? 'New secret key' : 'Secret key' }}</label>
                    <input id="secret_key" name="secret_key" type="password" autocomplete="off" dir="ltr" class="{{ $field }}"></div>
                <div class="sm:col-span-2"><button class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 font-semibold text-white hover:bg-primary-700">Save and test</button></div>
            </form>
            @if($savedInAdmin)
                <form method="POST" action="{{ route('admin.esim.keys.remove') }}">@csrf @method('DELETE')<button class="text-xs font-semibold text-red-700 underline">Remove the keys</button></form>
            @endif
            @if($configured)
                <div class="rounded-lg border border-gray-200 p-3" id="esim-notifications">
                    <p class="font-medium text-gray-900">Notifications from eSIM Access <span class="ml-1 rounded-full px-2 py-0.5 text-xs font-semibold {{ $notifications ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800' }}">{{ $notifications ? 'On' : 'Off' }}</span></p>
                    <p class="mt-1 text-xs text-gray-500">eSIM Access tells iruali at once when an eSIM is ready, installed, running low or ended. Without it iruali still checks by itself, a little later.</p>
                    <form method="POST" action="{{ route('admin.esim.notifications') }}" class="mt-2">@csrf
                        <button class="min-h-11 rounded-lg border border-gray-300 bg-white px-3 py-1.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">{{ $notifications ? 'Send the address again' : 'Switch on' }}</button></form>
                </div>
            @endif
            <p class="text-xs text-gray-500">eSIM Access has no test mode. Each eSIM sold is paid from your balance there, in US dollars; an eSIM that was never installed can be cancelled and its cost comes back to the balance.</p>
        </x-admin.fold>

        <x-admin.fold title="Prices and selling" body="text-sm" :open="$configured" id="esim-pricing">
            <form method="POST" action="{{ route('admin.esim.settings') }}" class="space-y-4">
                @csrf @method('PUT')
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                    <div><label for="esim_usd_rate" class="block font-medium text-gray-700">MVR for one US dollar</label>
                        <input id="esim_usd_rate" name="esim_usd_rate" type="number" step="0.01" min="1" value="{{ old('esim_usd_rate', $rate) }}" class="{{ $field }}">
                        <p class="mt-1 text-xs text-gray-500">What a dollar really costs you, not the bank's official rate.</p></div>
                    <div><label for="esim_margin_percent" class="block font-medium text-gray-700">Margin (%)</label>
                        <input id="esim_margin_percent" name="esim_margin_percent" type="number" step="0.1" min="0" value="{{ old('esim_margin_percent', $margin) }}" class="{{ $field }}">
                        <p class="mt-1 text-xs text-gray-500">Added on top of the cost. It has to cover BML's card fee and GST too.</p></div>
                    <div><label for="esim_round_to" class="block font-medium text-gray-700">Round prices up to</label>
                        <select id="esim_round_to" name="esim_round_to" class="{{ $field }}">
                            @foreach(['0.01' => 'No rounding', '0.5' => '50 laari', '1' => 'MVR 1', '5' => 'MVR 5', '10' => 'MVR 10'] as $value => $label)
                                <option value="{{ $value }}" @selected((float) old('esim_round_to', $roundTo) === (float) $value)>{{ $label }}</option>
                            @endforeach
                        </select></div>
                </div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div><label for="esim_margins" class="block font-medium text-gray-700">A different margin for some destinations</label>
                        <textarea id="esim_margins" name="esim_margins" rows="3" dir="ltr" placeholder="IN 30&#10;SA 20" class="{{ $field }}">{{ old('esim_margins', $margins) }}</textarea>
                        <p class="mt-1 text-xs text-gray-500">One per line: the destination's code and the margin. Leave empty to use one margin everywhere.</p></div>
                    <div><label for="esim_featured" class="block font-medium text-gray-700">Destinations shown first</label>
                        <input id="esim_featured" name="esim_featured" value="{{ old('esim_featured', $featured) }}" dir="ltr" class="{{ $field }}">
                        <p class="mt-1 text-xs text-gray-500">Codes in the order to show them, separated by commas.</p></div>
                    <div class="sm:col-span-2"><label for="esim_common" class="block font-medium text-gray-700">Countries listed first</label>
                        <textarea id="esim_common" name="esim_common" rows="2" dir="ltr" class="{{ $field }}">{{ old('esim_common', $common) }}</textarea>
                        <p class="mt-1 text-xs text-gray-500">Where "All destinations" starts, before "Show all": codes in order, separated by commas. Destinations shown first are skipped there (they are already cards above). Leave empty for the usual list.</p></div>
                </div>
                <div class="rounded-lg border border-gray-200 p-3" data-esim-daily-switch>
                    <label class="flex items-start gap-2 font-medium text-gray-800">
                        <input type="hidden" name="esim_daily_enabled" value="0">
                        <input type="checkbox" name="esim_daily_enabled" value="1" class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary-600 focus:ring-primary-500" @checked(old('esim_daily_enabled', \App\Models\Setting::get('esim_daily_enabled')))>
                        <span>Sell day-pass plans too
                            <span class="block text-xs font-normal text-gray-500">A fresh amount of data each day, for the number of days the customer picks (up to 365). Leave this off until you have bought one yourself: while it is off, only admins see these plans on a destination's page, marked as a test. iruali pays eSIM Access one day's price times the days, and eSIM Access refuses the order if it would charge anything else.</span></span>
                    </label>
                </div>
                <div class="max-w-xs"><label for="esim_sale_percent" class="block font-medium text-gray-700">Sale: % off every plan</label>
                    <input id="esim_sale_percent" name="esim_sale_percent" type="number" step="1" min="0" max="90" value="{{ old('esim_sale_percent', $sale) }}" class="{{ $field }}">
                    @if(\App\Services\Esim\EsimPricing::saleEatsMargin())
                        <p class="mt-1 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-xs font-semibold text-red-800" data-esim-sale-warning>This sale is as large as your margin: a {{ rtrim(rtrim(number_format($margin, 1), '0'), '.') }}% margin is {{ rtrim(rtrim(number_format($margin / (100 + $margin) * 100, 1), '0'), '.') }}% of the price. Plans are being sold at cost, before BML's card fee, and show a smaller "% off" than the sale. Lower the sale or raise the margin.</p>
                    @endif
                    <p class="mt-1 text-xs text-gray-500">0 for no sale. Customers see the usual price crossed out beside the sale price. A plan is never sold under its cost. For a code customers type in, make a voucher marked "For travel eSIMs" (Admin → Vouchers).</p></div>
                <div class="max-w-xs"><label for="esim_low_balance" class="block font-medium text-gray-700">Warn me when the balance is under (USD)</label>
                    <input id="esim_low_balance" name="esim_low_balance" type="number" step="1" min="0" value="{{ old('esim_low_balance', $lowBalance) }}" class="{{ $field }}">
                    <p class="mt-1 text-xs text-gray-500">A team alert (payment error), at most twice a day. A plan the balance cannot pay for is not sold.</p></div>
                <label class="flex items-start gap-2"><input type="hidden" name="esim_enabled" value="0"><input type="checkbox" name="esim_enabled" value="1" @checked(old('esim_enabled', $enabled)) class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary-600">
                    <span><span class="font-medium text-gray-900">Sell eSIMs to customers</span><span class="block text-xs text-gray-500">Leave off until you have tested a purchase yourself at /esim.</span></span></label>
                <button class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 font-semibold text-white hover:bg-primary-700">Save</button>
            </form>
        </x-admin.fold>

        <x-admin.fold title="eSIMs sold" flush :open="$sold->isNotEmpty()" id="esim-sold">
            <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm sm:px-6">
                <p class="text-gray-700">This month: <strong>{{ (int) ($month->sold ?? 0) }}</strong> sold · MVR {{ number_format((float) ($month->revenue ?? 0), 2) }} taken · MVR {{ number_format((float) ($month->cost ?? 0), 2) }} cost · <strong class="text-green-700">MVR {{ number_format((float) ($month->revenue ?? 0) - (float) ($month->cost ?? 0), 2) }} profit</strong> <span class="text-xs text-gray-500">(before card fees; GST is inside)</span></p>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wider text-gray-500"><tr><th class="px-4 py-2">Order</th><th class="px-4 py-2">Plan</th><th class="px-4 py-2">Status</th><th class="px-4 py-2">Price</th><th class="px-4 py-2">Cost</th><th class="px-4 py-2"></th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($sold as $row)
                            @php $live = $row->isTopUp() ? null : $row; @endphp
                            <tr data-esim-sold="{{ $row->id }}">
                                <td class="px-4 py-2">@if($row->order)<a href="{{ route('admin.orders.show', $row->order) }}" class="text-primary-700 hover:underline">{{ $row->order->order_number }}</a>@endif<span class="block text-xs text-gray-500">{{ $row->created_at->format('j M H:i') }}</span></td>
                                <td class="px-4 py-2 text-gray-900">{{ $row->isTopUp() ? 'Top-up: ' : '' }}{{ $row->package_name }}@if($row->iccid)<span class="block text-xs text-gray-500" dir="ltr">{{ $row->iccid }}</span>@endif</td>
                                <td class="px-4 py-2 text-gray-700">{{ $row->status === 'ready' && $live ? str_replace('_', ' ', $live->stage()) : $row->status }}@if($live && $row->status === 'ready' && $live->data_used)<span class="block text-xs text-gray-500">{{ \App\Models\EsimOrder::bytesLabel($live->remainingBytes()) }} left</span>@endif @if($row->failure)<span class="block text-xs text-red-700">{{ $row->failure }}</span>@endif</td>
                                <td class="px-4 py-2 text-gray-900">MVR {{ number_format((float) $row->price, 2) }}</td>
                                <td class="px-4 py-2 text-gray-700">MVR {{ number_format((float) $row->cost, 2) }}</td>
                                <td class="px-4 py-2">
                                    <div class="flex flex-wrap gap-2">
                                        @if(in_array($row->status, ['ready', 'ordering'], true))
                                            <form method="POST" action="{{ route('admin.esim.orders.refresh', $row) }}">@csrf<button class="rounded-lg border border-gray-300 bg-white px-2 py-1 text-xs font-semibold text-gray-700 hover:bg-gray-50">Check</button></form>
                                        @endif
                                        @if($live && $live->looksUnused())
                                            <form method="POST" action="{{ route('admin.esim.orders.cancel', $row) }}" data-confirm="Cancel this eSIM and refund the customer?">@csrf<button class="rounded-lg border border-red-200 bg-white px-2 py-1 text-xs font-semibold text-red-700 hover:bg-red-50">Cancel and refund</button></form>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-6 text-center text-gray-500">No eSIMs sold yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="px-4 py-3 text-xs text-gray-500 sm:px-6">The last 30. "Cancel and refund" is offered for an eSIM that was never installed: eSIM Access is asked first, the cost comes back to your balance and the customer's refund is raised on the order (sent from BML's portal as usual).</p>
        </x-admin.fold>

        <x-admin.fold title="Plans" flush :open="true" id="esim-plans">
            <div class="flex flex-wrap items-end justify-between gap-3 px-4 py-3 sm:px-6">
                <form method="GET" action="{{ route('admin.esim') }}" class="flex w-full min-w-0 items-end gap-2 sm:w-auto">
                    <div class="min-w-0 flex-1"><label for="destination" class="block text-xs font-medium text-gray-700">Destination</label>
                        <select id="destination" name="destination" class="mt-1 w-full min-w-0 rounded-lg border border-gray-300 px-3 py-2 text-sm">
                            @foreach($locations as $location)
                                <option value="{{ $location->code }}" @selected($current && $current->code === $location->code)>{{ $location->name }} ({{ $location->code }})</option>
                            @endforeach
                        </select></div>
                    <button class="shrink-0 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Show</button>
                </form>
                <div class="text-end">
                    @if($configured)<form method="POST" action="{{ route('admin.esim.sync') }}">@csrf<button class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Refresh plans</button></form>@endif
                    <p class="mt-1 text-xs text-gray-500">{{ $syncedAt ? 'Read from eSIM Access '.$syncedAt->diffForHumans() : 'Not read yet' }}</p>
                </div>
            </div>
            @if($current)
                <form method="POST" action="{{ route('admin.esim.locations.note', $current) }}" class="px-4 pb-3 text-sm sm:px-6" data-esim-note-form>
                    @csrf @method('PUT')
                    <label for="esim-note" class="block text-xs font-medium text-gray-700">Coverage note for {{ $current->name }} (shown on its page)</label>
                    <div class="mt-1 flex gap-2">
                        <input id="esim-note" name="note" maxlength="500" value="{{ old('note', $current->note) }}" placeholder="Reliable in cities; not guaranteed in remote areas." class="min-w-0 flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <button class="shrink-0 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">Save</button>
                    </div>
                </form>
            @endif
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wider text-gray-500"><tr><th class="px-4 py-2">Plan</th><th class="px-4 py-2">Data</th><th class="px-4 py-2">Days</th><th class="px-4 py-2">Cost</th><th class="px-4 py-2">Price</th><th class="px-4 py-2">Profit</th><th class="px-4 py-2">On sale</th></tr></thead>
                    <tbody class="divide-y divide-gray-100">
                        @forelse($packages as $package)
                            <tr data-esim-package="{{ $package->package_code }}">
                                <td class="px-4 py-2 text-gray-900">{{ $package->name }}<span class="block text-xs text-gray-500" dir="ltr">{{ $package->slug ?: $package->package_code }}@if($package->canTopUp()) · top-up @endif @if($package->speed) · {{ $package->speed }}@endif</span></td>
                                <td class="px-4 py-2 text-gray-700">{{ $package->dataLabel() }}{{ $package->isDaily() ? ' a day' : '' }}</td>
                                <td class="px-4 py-2 text-gray-700">{{ $package->isDaily() ? 'per day' : $package->duration }}</td>
                                <td class="px-4 py-2 text-gray-700">USD {{ number_format($package->costUsd(), 2) }}<span class="block text-xs text-gray-500">MVR {{ number_format($pricing->cost($package), 2) }}</span></td>
                                <td class="px-4 py-2 font-semibold text-gray-900">MVR {{ number_format($pricing->price($package), 2) }}</td>
                                <td class="px-4 py-2 text-green-700">MVR {{ number_format($pricing->profit($package), 2) }}</td>
                                <td class="px-4 py-2">
                                    <form method="POST" action="{{ route('admin.esim.packages.toggle', $package) }}">@csrf @method('PUT')<input type="hidden" name="enabled" value="{{ $package->enabled ? 0 : 1 }}">
                                        <button class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $package->enabled ? 'bg-green-100 text-green-800' : 'bg-gray-100 text-gray-600' }}">{{ $package->enabled ? 'On' : 'Off' }}</button></form>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="px-4 py-6 text-center text-gray-500">{{ ! $configured ? 'Save the eSIM Access keys first.' : ($counts['packages'] ? 'No plans for this destination.' : 'No plans yet: press "Refresh plans".') }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <p class="px-4 py-3 text-xs text-gray-500 sm:px-6">Cost is eSIM Access's wholesale price at your exchange rate. Profit is before BML's card fee, and GST is inside the price.</p>
        </x-admin.fold>
    </div>
</div>
@endsection
