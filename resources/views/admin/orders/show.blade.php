@extends('layouts.admin')

@section('content')
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    <div class="bg-white shadow">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-wrap items-center justify-between gap-2 py-3 lg:py-4">
                <div>
                    <p class="text-xs font-medium uppercase tracking-wider text-gray-500">Order</p>
                    <h1 class="text-xl font-bold text-gray-900 lg:text-2xl">#{{ $order->order_number }}</h1>
                </div>
                <a href="{{ route('admin.orders') }}" class="inline-flex min-h-11 items-center bg-gray-600 hover:bg-gray-700 text-white px-4 py-2 rounded-lg text-sm font-medium">Back to orders</a>
            </div>
        </div>
    </div>

    <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-6">
        @if(session('success'))
            <div class="mb-4 rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800">{{ session('success') }}</div>
        @endif
        @if(session('error'))
            <div class="mb-4 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ session('error') }}</div>
        @endif

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            @php
                $fulfilment = app(\App\Services\FulfilmentService::class);
                $parts = $order->sellerOrders()->with('seller')->get();
                $unread = (int) $order->sellerOrders->sum(fn ($part) => (int) ($part->conversation->admin_unread_count ?? 0));
            @endphp
            <div class="lg:col-span-2 space-y-3">
            <x-admin.fold title="Items" :open="true" flush>
                <x-slot:badge><span class="text-sm font-semibold text-gray-900">{{ \App\Support\Money::format($order->total_amount) }}</span></x-slot:badge>
                <ul class="divide-y divide-gray-100">
                    @foreach($order->items as $item)
                        <li class="flex items-center justify-between gap-4 px-5 py-3">
                            <div class="min-w-0">
                                <p class="text-sm font-medium text-gray-900">{{ $item->product ? $item->displayName() : 'Deleted product' }}@if($item->variant_sku) <span class="text-xs text-gray-500" dir="ltr">({{ $item->variant_sku }})</span>@endif</p>
                                <p class="text-xs text-gray-500">
                                    {{ $item->quantity }} × {{ \App\Support\Money::format($item->price) }}
                                    @if($item->product?->seller)
                                        · {{ $item->product->seller->business_name ?: $item->product->seller->name }}
                                    @endif
                                </p>
                            </div>
                            <span class="text-sm font-medium text-gray-900">{{ \App\Support\Money::format($item->price * $item->quantity) }}</span>
                        </li>
                    @endforeach
                </ul>
                <dl class="space-y-1 border-t border-gray-100 px-5 py-4 text-sm">
                    @include('orders._shop_deals', ['order' => $order, 'as' => 'dl'])
                    @if($order->voucher_discount > 0)
                        <div class="flex justify-between text-gray-600"><dt>Voucher {{ $order->voucher_code }}</dt><dd>−{{ \App\Support\Money::format($order->voucher_discount) }}</dd></div>
                    @endif
                    @if($order->points_redeemed_discount > 0)
                        <div class="flex justify-between text-gray-600"><dt>Points ({{ $order->points_redeemed }})</dt><dd>−{{ \App\Support\Money::format($order->points_redeemed_discount) }}</dd></div>
                    @endif
                    <div class="flex justify-between text-gray-600"><dt>Delivery ({{ $order->delivery_zone === 'greater_male' ? 'Greater Malé' : 'other islands' }})</dt><dd>{{ \App\Support\Money::format($order->deliveryCharge()) }}</dd></div>
                    @if($order->small_order_fee > 0)<div class="flex justify-between text-gray-600"><dt>Small order fee (iruali)</dt><dd>{{ \App\Support\Money::format($order->small_order_fee) }}</dd></div>@endif
                    <div class="flex justify-between text-gray-600"><dt>Payment</dt><dd>{{ \App\Services\PaymentService::methodLabel($order->payment_method) }}</dd></div>
                    <div class="flex justify-between font-semibold text-gray-900"><dt>Total</dt><dd>{{ \App\Support\Money::format($order->total_amount) }}</dd></div>
                </dl>
            </x-admin.fold>
            <x-admin.fold title="Shops in this order" :open="$parts->contains(fn ($part) => $fulfilment->nextStatuses($part) !== [])">
                <x-slot:badge><span class="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-700">{{ $parts->count() }}</span></x-slot:badge>
                    <div class="space-y-3">
                        @foreach($parts as $part)
                            <div class="rounded-lg border border-gray-200 p-3 text-sm">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <p class="font-semibold text-gray-900">{{ $part->shopName() }}</p>
                                    <span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $part->status_badge }}">{{ \App\Support\OrderStatus::label($part->status) }}</span>
                                </div>
                                <p class="mt-1 text-xs text-gray-500">Items {{ \App\Support\Money::format($part->subtotal) }}@if((float) $part->shop_discount > 0) · shop's discounts &minus;{{ \App\Support\Money::format($part->shop_discount) }}@endif · commission {{ rtrim(rtrim(number_format((float) $part->commission_rate, 2), '0'), '.') }}% ({{ \App\Support\Money::format($part->commission_amount) }}) @if($part->shopDeliveryCharge() > 0) · shop's own delivery {{ \App\Support\Money::format($part->shopDeliveryCharge()) }}@endif · shop earns {{ \App\Support\Money::format($part->seller_earnings) }} · {{ str_replace('_', ' ', $part->earningsState()) }}</p>
                                <div class="mt-2">@include('orders._tracking', ['part' => $part])</div>
                                @include('preorders._part', ['part' => $part, 'for' => 'admin', 'class' => 'mt-2'])
                                @include('admin.orders._part_delivery', ['order' => $order, 'part' => $part])
                                @if($next = $fulfilment->nextStatuses($part))
                                    <div class="mt-2 flex flex-wrap gap-2">
                                        @foreach($next as $status)
                                            <form method="POST" action="{{ route('admin.orders.parts.status', [$order, $part]) }}" class="flex gap-2">
                                                @csrf
                                                <input type="hidden" name="status" value="{{ $status }}">
                                                @if($status === 'shipped')<input name="tracking_note" placeholder="Note to customer (optional)" class="rounded-lg border border-gray-300 px-2 py-1 text-xs">@endif
                                                <button class="rounded-lg border border-gray-300 px-3 py-1 text-xs font-semibold text-gray-700 hover:bg-gray-50">Mark {{ str_replace('_', ' ', $status) }}</button>
                                            </form>
                                        @endforeach
                                    </div>
                                @endif
                                @if(\App\Services\FulfilmentService::partCancellable($order, $part, $parts) && auth()->user()->hasRole('admin'))
                                    <form method="POST" action="{{ route('admin.orders.parts.cancel', [$order, $part]) }}" class="mt-2" data-cancel-part
                                          onsubmit="return confirm('Cancel {{ addslashes($part->shopName()) }}\'s part only? Its items go back on sale and the customer is refunded for them. The rest of the order carries on.')">
                                        @csrf
                                        <button class="rounded-lg border border-red-300 px-3 py-1 text-xs font-semibold text-red-700 hover:bg-red-50">Cancel this shop's part</button>
                                        <span class="ms-1 text-xs text-gray-500">When this shop can't supply and another shop has already sent its part.</span>
                                    </form>
                                @elseif($part->cancelled_alone_at)
                                    <p class="mt-2 text-xs text-gray-600">Cancelled on its own on {{ $part->cancelled_alone_at->format('d M Y') }}@if((float) $part->cancelled_refund > 0) · {{ \App\Support\Money::format($part->cancelled_refund) }} refunded with the order's refund @endif</p>
                                @endif
                                @if($part->status !== 'cancelled')
                                    <details class="mt-2">
                                        <summary class="cursor-pointer text-xs font-medium text-primary-700">{{ $part->hasTrackingDetails() ? 'Edit delivery details' : 'Add delivery details' }}</summary>
                                        <form method="POST" action="{{ route('admin.orders.parts.tracking', [$order, $part]) }}" class="mt-2 space-y-2">
                                            @csrf
                                            @include('orders._tracking_form', ['part' => $part])
                                            <button class="rounded-lg border border-gray-300 px-3 py-1 text-xs font-semibold text-gray-700 hover:bg-gray-50">Save details</button>
                                        </form>
                                    </details>
                                @endif
                            </div>
                        @endforeach
                    </div>
            </x-admin.fold>
            <x-admin.fold title="Conversations" :open="$unread > 0">
                <x-slot:badge>@if($unread)<span class="rounded-full bg-red-600 px-2 py-0.5 text-xs font-semibold text-white">{{ $unread }} unread</span>@endif</x-slot:badge>
                <div class="space-y-3">
                    @foreach($order->sellerOrders as $part)
                        @include('messaging._thread', [
                            'part' => $part,
                            'conversation' => $part->conversation,
                            'role' => 'admin',
                            'action' => route('admin.orders.messages.store', [$order, $part]),
                            'canReply' => true,
                            'closedNote' => null,
                        ])
                        @if($part->conversation)
                            <form method="POST" action="{{ route('admin.conversations.status', $part->conversation) }}" class="text-end -mt-1">
                                @csrf
                                <input type="hidden" name="status" value="{{ $part->conversation->isOpen() ? 'closed' : 'open' }}">
                                <button class="text-xs text-gray-500 underline hover:text-gray-800">{{ $part->conversation->isOpen() ? 'Close this conversation' : 'Reopen this conversation' }}</button>
                            </form>
                        @endif
                    @endforeach
                </div>
            </x-admin.fold>
            </div>

            <div class="space-y-3">
                <x-admin.fold title="Status" :open="true">
                    <x-slot:badge><span class="rounded-full px-2 py-0.5 text-xs font-medium {{ $order->status_badge }}">{{ \App\Support\OrderStatus::label($order->status) }}</span></x-slot:badge>
                    @include('partials.order-status-actions', ['action' => route('admin.orders.status', $order), 'nextStatuses' => $nextStatuses])
                </x-admin.fold>
                <x-admin.fold title="Payment" :open="$order->payment_status !== 'paid' || $order->refund_status === 'due'">
                    <x-slot:badge><span class="rounded-full px-2 py-0.5 text-xs font-medium {{ \App\Services\PaymentService::statusBadge($order->payment_status) }}">{{ \App\Services\PaymentService::statusLabel($order->payment_status) }}</span></x-slot:badge>
                    <p class="text-sm text-gray-900">{{ \App\Services\PaymentService::methodLabel($order->payment_method) }}</p>
                    <span class="mt-2 inline-block rounded-full px-2 py-1 text-xs font-medium {{ \App\Services\PaymentService::statusBadge($order->payment_status) }}">{{ \App\Services\PaymentService::statusLabel($order->payment_status) }}</span>
                    @if($order->paid_at)
                        <p class="mt-1 text-xs text-gray-500">Paid {{ $order->paid_at->format('d M Y, H:i') }}</p>
                    @endif
                    @if((float) $order->wallet_amount > 0)
                        <p class="mt-1 text-xs text-gray-600">{{ \App\Support\Money::format($order->wallet_amount) }} paid from the customer's wallet{{ $order->cardAmount() > 0 ? ', '.\App\Support\Money::format($order->cardAmount()).' by '.mb_strtolower(\App\Services\PaymentService::methodLabel($order->payment_method)) : '' }}{{ $order->wallet_refunded_at ? ' · wallet part returned '.$order->wallet_refunded_at->format('d M Y') : '' }}</p>
                    @endif
                    @if($order->payment_method === 'bml')
                        @php $attempts = $order->paymentTransactions()->latest('id')->get(); @endphp
                        <div class="mt-3 space-y-2">
                            @forelse($attempts as $attempt)
                                <div class="rounded-md border border-gray-200 px-3 py-2 text-xs">
                                    <div class="flex justify-between gap-2"><span class="font-mono text-gray-700 truncate">{{ $attempt->transaction_id ?? 'not created' }}</span>
                                        <span class="font-semibold {{ $attempt->isConfirmed() ? 'text-green-700' : ($attempt->hasFailed() || $attempt->state === 'MISMATCH' ? 'text-red-700' : 'text-gray-700') }}">{{ $attempt->state }}</span></div>
                                    <div class="text-gray-500">{{ $attempt->local_id }} · {{ \App\Support\Money::format($attempt->amount / 100) }} · {{ $attempt->created_at->format('d M, H:i') }}</div>
                                </div>
                            @empty
                                <p class="text-xs text-gray-500">The customer has not started a card payment yet.</p>
                            @endforelse
                            @if($attempts->whereNotNull('transaction_id')->isNotEmpty() && $order->payment_status !== 'paid')
                                <form method="POST" action="{{ route('admin.orders.bml-sync', $order) }}">
                                    @csrf
                                    <button class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-semibold text-gray-700 hover:bg-gray-50">Check with BML</button>
                                </form>
                            @endif
                            @if($order->payment_status === 'paid' && $order->status === 'cancelled')
                                <p class="rounded-md bg-amber-50 px-3 py-2 text-xs text-amber-800">This card payment needs a refund. Refund it in the BML merchant portal.</p>
                            @endif
                        </div>
                    @endif
                    @include('admin.orders._booking_fee', ['order' => $order])
                    @include('admin.orders._preorder_confirm', ['order' => $order])
                    @include('admin.orders._manual_payment', ['order' => $order])
                    @include('admin.orders._payment_link', ['order' => $order])
                            @if($order->refund_status === 'due')
                        <div class="mt-3 rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm space-y-2">
                            <p class="font-semibold text-red-800">Refund due: {{ \App\Support\Money::format($order->refund_amount) }}</p>
                            @if($order->payment_method === 'bml')
                                <p class="text-red-700">{{ $order->refund_reason }}. Refund it in the BML merchant portal (Transactions → {{ $order->order_number }} → Refund), then record the reference here.</p>
                            @else
                                <p class="text-red-700">{{ $order->refund_reason }}. Paid by {{ mb_strtolower(\App\Services\PaymentService::methodLabel($order->payment_method)) }}: send it back by bank transfer, then record the reference here.</p>
                            @endif
                            @include('admin._refund_approval', ['refundable' => $order, 'approveRoute' => 'admin.orders.refund-approve'])
                            @if(\App\Support\StaffAccess::can('admin.orders.refunded'))
                            <form method="POST" action="{{ route('admin.orders.refunded', $order) }}" class="flex flex-wrap gap-2">
                                @csrf
                                <input type="hidden" name="refund_amount_seen" value="{{ number_format((float) $order->refund_amount, 2, '.', '') }}">
                                <label for="refund_reference" class="sr-only">Refund reference</label>
                                <input id="refund_reference" name="refund_reference" required maxlength="100" placeholder="Refund reference" class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm">
                                <button class="rounded-lg bg-primary px-3 py-1.5 text-sm font-semibold text-white hover:bg-primary-hover">Mark as refunded</button>
                            </form>
                            @endif
                            @if($order->user && auth()->user()->hasRole('admin')) {{-- store credit is for admins only (routes/web/wallet.php) --}}
                                <form method="POST" action="{{ route('admin.orders.refund-wallet', $order) }}" class="border-t border-red-200 pt-2" onsubmit="return confirm('Credit {{ \App\Support\Money::format($order->refund_amount) }} to the customer\'s wallet instead of refunding the card?')">
                                    @csrf
                                    <input type="hidden" name="refund_amount_seen" value="{{ number_format((float) $order->refund_amount, 2, '.', '') }}">
                                    <button class="rounded-lg border border-primary-300 bg-white px-3 py-1.5 text-sm font-semibold text-primary-700 hover:bg-primary-50">Refund to wallet</button>
                                    <span class="ms-2 text-xs text-red-700">Instant store credit instead of a card refund.</span>
                                </form>
                            @endif
                        </div>
                    @elseif($order->refund_status === 'refunded')
                        <p class="mt-3 rounded-md bg-green-50 px-3 py-2 text-xs text-green-800">Refunded {{ \App\Support\Money::format($order->refund_amount) }} on {{ $order->refunded_at?->format('d M Y') }} · ref {{ $order->refund_reference }} ({{ $order->refund_reason }})</p>
                    @endif
                    {{-- Every refund on the order, one row each (the box above is the one due now, or the last sent) --}}
                    @if($order->refunds->count() > 1)
                        <div class="mt-3" data-refund-history>
                            <p class="text-xs font-semibold uppercase tracking-wide text-gray-500">All refunds on this order</p>
                            <ul class="mt-1 divide-y divide-gray-100 rounded-md border border-gray-200 text-xs text-gray-700">
                                @foreach($order->refunds->sortBy('id') as $refund)
                                    <li class="px-3 py-2">
                                        <span class="font-semibold text-gray-900">{{ \App\Support\Money::format($refund->amount) }}</span>
                                        · {{ $refund->reason }}
                                        @if($refund->status === \App\Models\Refund::REFUNDED)
                                            <span class="block text-gray-500">Sent {{ $refund->refunded_at?->format('d M Y') }} by {{ $refund->methodLabel() }} · ref {{ $refund->reference }}@if($refund->recorder) · recorded by {{ $refund->recorder->name }}@endif @if($refund->approver) · approved by {{ $refund->approver->name }}@endif</span>
                                        @else
                                            <span class="block text-red-700">Due</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    @if($order->payment_status !== 'paid' && $order->payment_method !== 'bml' && ($order->payment_status !== 'deposit_paid' || $order->balanceDue()) && ! $order->awaitingConfirmation() && \App\Support\StaffAccess::can('admin.orders.payment'))
                        <div class="mt-3 flex flex-wrap gap-2">
                            <form method="POST" action="{{ route('admin.orders.payment', $order) }}">
                                @csrf
                                <input type="hidden" name="action" value="confirm">
                                <button class="rounded-lg bg-primary px-3 py-1.5 text-sm font-semibold text-white hover:bg-primary-hover">Confirm payment</button>
                            </form>
                        </div>
                    @endif
                </x-admin.fold>
                <x-admin.fold title="Customer">
                    <x-slot:badge><span class="max-w-[10rem] truncate text-sm text-gray-600">{{ $order->customerName() ?? 'Deleted user' }}</span></x-slot:badge>
                    <p class="text-sm text-gray-900">{{ $order->customerName() ?? 'Deleted user' }}@if($order->isGuest()) <span class="rounded-full bg-amber-100 text-amber-800 px-2 py-0.5 text-xs font-semibold">Guest</span>@endif</p>
                    <p class="text-sm text-gray-600">{{ $order->customerEmail() ?? '' }}</p>
                    <p class="mt-3 text-sm text-gray-700">{{ $order->shipping_address }}</p>
                    <p class="text-sm text-gray-700">{{ collect([$order->shipping_city, $order->shipping_state, $order->shipping_zip])->filter()->join(', ') }}</p>
                    <p class="text-sm text-gray-700">{{ $order->shipping_country }}</p>
                    @include('orders._boat')
                    @if($order->shipping_phone)
                        <p class="mt-2 text-sm text-gray-700">Phone: <a href="tel:{{ $order->shipping_phone }}" dir="ltr" class="font-medium hover:underline">{{ $order->shipping_phone }}</a></p>
                    @endif
                    <p class="mt-3 text-xs text-gray-500">Placed {{ $order->created_at->format('d M Y, H:i') }}</p>
                </x-admin.fold>
                @include('admin.orders._delivery', ['order' => $order])
                @include('admin.tax._order', ['order' => $order])
            </div>
        </div>
    </div>
</div>
@endsection
