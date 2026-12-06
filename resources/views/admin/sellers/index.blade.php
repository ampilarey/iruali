@extends('layouts.admin')

@section('content')
<div class="min-h-screen bg-gray-100">
    <div class="bg-white shadow">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-wrap items-center justify-between gap-2 py-3 lg:py-4">
                <div>
                    <p class="text-xs font-medium uppercase tracking-wider text-primary-600">Marketplace</p>
                    <h1 class="text-xl font-bold text-gray-900 lg:text-2xl">Sellers</h1>
                </div>
                <div class="flex items-center space-x-4">
                    @php $applications = \App\Support\SellerApplications::status(); @endphp
                    <a href="{{ route('admin.seller-applications') }}" class="inline-flex min-h-11 items-center gap-2 border border-gray-300 text-gray-700 px-4 py-2 rounded-lg text-sm font-medium hover:bg-gray-50" data-applications-status="{{ $applications }}">
                        New shop applications
                        <span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ $applications === 'open' ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800' }}">{{ ucfirst($applications) }}</span>
                    </a>
                </div>
            </div>
        </div>
    </div>

    <div class="max-w-7xl mx-auto px-4 py-4 sm:px-6 lg:px-8 lg:py-6">
        @if(session('success'))
            <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800" role="alert">{{ session('error') }}</div>
        @endif
        <div class="md:rounded-lg md:bg-white md:shadow">
            <div class="md:p-6">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Shop</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Contact</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Applied</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider" title="{{ __('Paid orders not shipped within :n days of payment, last :days days.', ['n' => \App\Models\Setting::get('late_shipment_days'), 'days' => \App\Services\SellerPerformanceService::WINDOW_DAYS]) }}">{{ __('Late') }}</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ __('Rating') }}</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            @forelse($sellers ?? [] as $seller)
                            <tr class="align-top">
                                <td class="px-6 py-4">
                                    <div class="text-sm font-medium text-gray-900">{{ $seller->business_name ?: $seller->name }}</div>
                                    <div class="text-xs text-gray-500">{{ $seller->name }}</div>
                                    @if($seller->business_description)
                                        <p class="mt-1 max-w-sm text-xs text-gray-600">{{ \Illuminate\Support\Str::limit($seller->business_description, 140) }}</p>
                                    @endif
                                    @include('admin.tax._seller', ['seller' => $seller])
                                </td>
                                <td class="px-6 py-4 text-sm text-gray-900">
                                    <div>{{ $seller->email }}</div>
                                    <div class="text-xs text-gray-500">{{ collect([$seller->phone, $seller->city, $seller->state])->filter()->join(' · ') }}</div>
                                    <div class="text-xs text-gray-500" data-seller-coverage>{{ __('Home island') }}: {{ $seller->homeIsland?->localized_name ?? __('not set yet') }} · {{ \App\Services\ShopCoverage::options()[$seller->deliveryCoverage()]['label'] }}</div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    @if($seller->status === 'suspended')
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-800">Suspended</span>
                                    @elseif($seller->seller_approved)
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800">Approved</span>
                                    @else
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-yellow-100 text-yellow-800">Pending</span>
                                    @endif
                                    @include('admin.sellers._trust_status', ['seller' => $seller])
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                    {{ ($seller->seller_applied_at ?? $seller->created_at)->format('M d, Y') }}
                                </td>
                                @php $perf = $performance[$seller->id] ?? null; @endphp
                                <td class="px-6 py-4 whitespace-nowrap text-sm">
                                    @if($perf && $perf['late_rate'] !== null)
                                        <a href="{{ route('admin.sellers.performance', $seller) }}" class="font-medium {{ $perf['late_rate'] > 10 ? 'text-red-700' : 'text-gray-900' }} hover:underline">{{ rtrim(rtrim(number_format($perf['late_rate'], 1), '0'), '.') }}%</a>
                                        <span class="block text-xs text-gray-500">{{ $perf['late_count'] }}/{{ $perf['shipped_total'] }}</span>
                                    @else
                                        <a href="{{ route('admin.sellers.performance', $seller) }}" class="text-gray-400 hover:underline">—</a>
                                    @endif
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                    @if($perf && $perf['rating'] !== null){{ number_format($perf['rating'], 1) }} ★ <span class="text-xs text-gray-500">({{ $perf['reviews'] }})</span>@else<span class="text-gray-400">—</span>@endif
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                    <div class="flex flex-wrap items-center justify-end gap-2 md:justify-start" data-seller-actions>
                                    <a href="{{ route('admin.sellers.performance', $seller) }}" class="rounded-lg border border-gray-300 px-3 py-1.5 text-primary-700 hover:bg-gray-50">{{ __('Performance') }}</a>
                                    @if(! $seller->seller_approved)
                                    <form method="POST" action="{{ route('admin.sellers.approve', $seller->id) }}" class="inline">
                                        @csrf
                                        <button type="submit" class="rounded-lg bg-green-600 px-3 py-1.5 text-white hover:bg-green-700">Approve</button>
                                    </form>
                                    @endif
                                    <form method="POST" action="{{ route('admin.sellers.reject', $seller->id) }}" class="inline" onsubmit="return confirm('Remove seller access for this user?')">
                                        @csrf
                                        <button type="submit" class="rounded-lg border border-red-200 px-3 py-1.5 text-red-700 hover:bg-red-50">{{ $seller->seller_approved ? 'Revoke' : 'Reject' }}</button>
                                    </form>
                                    @if($seller->seller_approved && $seller->status !== 'suspended')
                                    <form method="POST" action="{{ route('admin.sellers.suspend', $seller->id) }}" class="inline" onsubmit="return confirm('Suspend this seller? Every product in their shop will be deactivated.')">
                                        @csrf
                                        <button type="submit" class="rounded-lg border border-orange-200 px-3 py-1.5 text-orange-700 hover:bg-orange-50" title="Deactivates every product in this shop">Suspend</button>
                                    </form>
                                    @endif
                                    </div>
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="7" class="px-6 py-4 text-center text-gray-500">No sellers found</td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                
                @if(isset($sellers) && $sellers->hasPages())
                <div class="mt-4">
                    {{ $sellers->links() }}
                </div>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
