@extends('layouts.admin')

@section('content')
<div class="min-h-screen bg-gray-100">
    <div class="bg-white shadow">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-wrap items-center justify-between gap-2 py-3 lg:py-4">
                <div class="flex items-center">
                    <h1 class="text-xl font-bold text-gray-900 lg:text-2xl">Manage Orders</h1>
                </div>
                <div class="flex items-center space-x-4">
                </div>
            </div>
        </div>
    </div>

    <div class="max-w-7xl mx-auto px-3 py-4 sm:px-6 lg:px-8 lg:py-6">
        <div class="bg-white shadow rounded-lg">
            <div class="px-4 py-5 sm:p-6">
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Order ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Customer</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Amount</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Date</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            @forelse($orders ?? [] as $order)
                            <tr>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="text-sm font-medium text-gray-900">#{{ $order->id ?? 'N/A' }}</div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="text-sm text-gray-900">{{ $order->customerName() ?? 'Deleted user' }}@if($order->isGuest()) <span class="rounded-full bg-amber-100 text-amber-800 px-2 py-0.5 text-xs font-semibold">Guest</span>@endif</div>
                                    <div class="text-sm text-gray-500">{{ $order->customerEmail() ?? 'N/A' }}</div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <div class="text-sm font-medium text-gray-900">{{ \App\Support\Money::format($order->total_amount ?? 0) }}</div>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap">
                                    <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium {{ $order->status_badge }}">
                                        {{ \App\Support\OrderStatus::label($order->status ?? 'pending') }}
                                    </span>
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                    {{ $order->created_at->format('M d, Y') ?? 'N/A' }}
                                </td>
                                <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                    <a href="{{ route('admin.orders.show', $order) }}" class="font-medium text-primary hover:text-primary-hover">View</a>
                                </td>
                            </tr>
                            @empty
                            <tr>
                                <td colspan="6" class="px-6 py-4 text-center text-gray-500">No orders found</td>
                            </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                
                @if(isset($orders) && $orders->hasPages())
                <div class="mt-4">
                    {{ $orders->links() }}
                </div>
                @endif
                {{-- Each deploy places and cancels one test order: kept, but out of the list --}}
                <p class="mt-4 text-sm text-gray-500" data-test-orders>
                    @if(request()->boolean('tests'))
                        Showing the deploy's test orders too. <a href="{{ request()->fullUrlWithoutQuery(['tests', 'page']) }}" class="inline-flex min-h-11 items-center font-medium text-primary hover:text-primary-hover">Hide them</a>
                    @else
                        The test order each deploy places and cancels is hidden. <a href="{{ request()->fullUrlWithQuery(['tests' => 1, 'page' => null]) }}" class="inline-flex min-h-11 items-center font-medium text-primary hover:text-primary-hover">Show test orders</a>
                    @endif
                </p>
            </div>
        </div>
    </div>
</div>
@endsection
