@extends('layouts.admin')

@section('title', 'Business tools')

@section('content')
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    @include('admin.payouts._header', ['title' => 'Business tools'])

    <div class="max-w-5xl mx-auto px-4 sm:px-6 lg:px-8 space-y-4">
        <p class="text-sm text-gray-600">Tools shops use to run their business on iruali (docs/BUSINESS_TOOLS_PLAN.md). Switch a feature on per shop with its price; a trial is the same feature free until a date. Monthly fees are charged in advance and taken from the shop's next payout; one unpaid for {{ (int) config('business.grace_days', 14) }} days turns the feature read-only until paid.</p>

        <form method="GET" action="" class="flex flex-wrap items-end gap-2 rounded-lg bg-white p-4 shadow" data-open-shop
              onsubmit="event.preventDefault(); if (this.shop.value) { window.location = this.shop.value; }">
            <div class="min-w-0 flex-1">
                <label for="shop" class="block text-sm font-medium text-gray-700">Open a shop</label>
                <select id="shop" name="shop" class="mt-1 w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                    <option value="">Choose a shop…</option>
                    @foreach($sellers as $seller)
                        <option value="{{ route('admin.business.shop', $seller) }}">{{ $seller->business_name ?: $seller->name }}</option>
                    @endforeach
                </select>
            </div>
            <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">Open</button>
        </form>

        <section class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="rounded-lg bg-white p-4 shadow" data-feature-usage>
                <h2 class="text-base font-semibold text-gray-900">Shops using each feature</h2>
                <p class="text-xs text-gray-500">As the shops have them: People and businesses is on with a paid feature on, read-only otherwise; a feature switched off counts as read-only for its {{ \App\Business\Billing\BusinessAccess::KEEP_DAYS }} days; suspended shops are not counted.</p>
                <ul class="mt-2 space-y-1 text-sm">
                    @foreach((array) config('business.features') as $key => $feature)
                        @php $states = $usage[$key] ?? []; @endphp
                        <li class="flex justify-between gap-2"><span>{{ $feature['name'] }}</span><span class="text-gray-700" data-usage="{{ $key }}">{{ $states['on'] ?? 0 }} on @if(($states['trial'] ?? 0) > 0)({{ $states['trial'] }} on trial) @endif @if(($states['read_only'] ?? 0) > 0)· {{ $states['read_only'] }} read-only @endif</span></li>
                    @endforeach
                </ul>
            </div>
            <div class="rounded-lg bg-white p-4 shadow" data-charges-by-month>
                <h2 class="text-base font-semibold text-gray-900">Charges by month</h2>
                <ul class="mt-2 space-y-1 text-sm">
                    @forelse($months as $month => $sums)
                        <li class="flex justify-between gap-2"><span>{{ \Illuminate\Support\Carbon::parse($month.'-01')->format('M Y') }}</span><span>paid {{ \App\Support\Money::format($sums['paid']) }} · due {{ \App\Support\Money::format($sums['due']) }}</span></li>
                    @empty
                        <li class="text-gray-500">No charges yet.</li>
                    @endforelse
                </ul>
            </div>
        </section>

        <section class="rounded-lg bg-white shadow">
            <h2 class="border-b border-gray-100 px-4 py-3 text-base font-semibold text-gray-900">Shops with Business tools, or asking for them</h2>
            <table class="min-w-full divide-y divide-gray-200 text-sm" data-business-shops>
                <thead class="bg-gray-50"><tr>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">Shop</th>
                    <th class="px-4 py-2 text-start text-xs font-medium uppercase tracking-wider text-gray-500">Features</th>
                    <th class="px-4 py-2 text-end text-xs font-medium uppercase tracking-wider text-gray-500">Unpaid</th>
                </tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($shops as $row)
                        <tr>
                            <td class="px-4 py-2">
                                @if($row['shop']->isSeller())
                                    <a href="{{ route('admin.business.shop', $row['shop']) }}" class="inline-flex min-h-11 items-center font-medium text-primary-700 hover:underline">{{ $row['shop']->shopName() }}</a>
                                @elseif(\App\Business\Billing\BusinessAccess::keepsRecords($row['shop']))
                                    {{-- Closed (90 days) or suspended: only its records, read-only, as support --}}
                                    <a href="{{ route('admin.business.support', $row['shop']) }}" class="inline-flex min-h-11 items-center font-medium text-primary-700 hover:underline" data-closed-shop>{{ $row['shop']->shopName() }}</a> <span class="text-xs text-gray-500">({{ $row['shop']->status === 'suspended' ? 'suspended' : 'closed' }}, records read-only)</span>
                                @else
                                    {{ $row['shop']->shopName() }} <span class="text-xs text-gray-500">(no longer a shop)</span>
                                @endif
                            </td>
                            <td class="px-4 py-2">
                                @foreach($row['features'] as $feature)
                                    <span class="me-1 inline-block rounded-full px-2 py-0.5 text-xs {{ $feature->state === 'on' ? 'bg-green-100 text-green-800' : ($feature->state === 'read_only' ? 'bg-amber-100 text-amber-900' : 'bg-gray-100 text-gray-700') }}">{{ $feature->name() }}{{ $feature->asked_at && $feature->state === 'off' ? ' (asked '.$feature->asked_at->format('j M').')' : '' }}{{ $feature->held_at ? ' (unpaid)' : '' }}</span>
                                @endforeach
                            </td>
                            <td class="px-4 py-2 text-end">{{ isset($due[$row['shop']->id]) ? \App\Support\Money::format((float) $due[$row['shop']->id]->total) : '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="px-4 py-3 text-gray-500">No shop has Business tools yet. Open a shop above to switch features on.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </section>
    </div>
</div>
@endsection
