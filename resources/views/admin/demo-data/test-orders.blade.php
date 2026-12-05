@extends('layouts.admin')

@section('title', 'Test orders')

@section('content')
{{-- Admin → Sample data → Test orders (App\Services\TestOrderRemover): tick the orders placed while trying the site
     out, type DELETE, and they are gone for good. Phone first: one card per order with a large tick box. --}}
<div class="min-h-screen bg-gray-100 pb-6 lg:pb-12">
    @include('admin.payouts._header', ['title' => 'Test orders', 'back' => route('admin.sample-data')])

    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        <div class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-900">
            <p class="font-semibold">Deleting an order cannot be undone.</p>
            <ul class="mt-1 list-disc space-y-1 ps-5">
                <li>The order goes with its lines, payment attempts, refund records, returns, disputes, messages, eSIM record and transfer slip.</li>
                <li>Nobody is sent a message. Stock is not put back. Loyalty points, wallet entries and gift cards are left as they are.</li>
                <li>An eSIM already issued stays issued at eSIM Access. A refund still owed must be sent before you delete its order.</li>
                <li>Only delete orders that were tests. A real customer's order must be kept, even when cancelled.</li>
            </ul>
        </div>

        @if($orders->isEmpty())
            <p class="rounded-lg bg-white px-4 py-6 text-center text-sm text-gray-500 shadow" data-no-orders>There are no orders.</p>
        @else
        <form method="POST" action="{{ route('admin.test-orders.remove') }}" class="space-y-4" data-test-orders>
            @csrf
            <div class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <p class="text-gray-600">{{ $total }} {{ $total === 1 ? 'order' : 'orders' }}@if($total > $orders->count()), the newest {{ $orders->count() }} shown @endif. Tick the tests.</p>
                <button type="button" hidden data-tick-all class="min-h-11 rounded-lg border border-gray-300 bg-white px-4 text-sm font-semibold text-gray-700 hover:bg-gray-50">Tick all that can be deleted</button>
            </div>
            @error('orders')<p class="text-sm text-red-600">{{ $message }}</p>@enderror

            <ul class="space-y-2">
                @foreach($orders as $order)
                    @php $note = $notes[$order->id]; $ticked = in_array($order->id, array_map('intval', (array) old('orders', [])), true); @endphp
                    <li>
                        <label class="flex min-h-11 items-start gap-3 rounded-lg bg-white p-3 shadow {{ $note['blocked'] ? 'opacity-60' : 'cursor-pointer' }}" data-order="{{ $order->id }}">
                            <input type="checkbox" name="orders[]" value="{{ $order->id }}" @checked($ticked && ! $note['blocked']) @disabled($note['blocked'] !== null) class="mt-0.5 h-6 w-6 shrink-0 rounded border-gray-300 text-red-600 focus:ring-red-500">
                            <span class="min-w-0 flex-1 text-sm">
                                <span class="flex flex-wrap items-baseline justify-between gap-x-3">
                                    <span class="font-semibold text-gray-900" dir="ltr">{{ $order->order_number }}</span>
                                    <span class="font-semibold text-gray-900" dir="ltr">{{ \App\Support\Money::format($order->total_amount) }}</span>
                                </span>
                                <span class="block truncate text-gray-700">{{ $order->customerName() ?? 'Deleted user' }}@if($order->isGuest()) (guest)@endif @if($order->esim) · eSIM @endif</span>
                                <span class="block text-xs text-gray-500">{{ $order->created_at->format('j M Y, H:i') }} · {{ \App\Enums\OrderStatus::labelFor($order->status) }} · {{ \App\Services\PaymentService::methodLabel($order->payment_method) }}</span>
                                @if($note['blocked'] || $note['warnings'])
                                    <span class="mt-1 flex flex-wrap gap-1">
                                        @if($note['blocked'])<span class="rounded-full bg-gray-200 px-2 text-xs font-medium text-gray-800" data-blocked>{{ $note['blocked'] }}</span>@endif
                                        @foreach($note['warnings'] as $warning)<span class="rounded-full bg-amber-100 px-2 text-xs font-medium text-amber-900" data-warning>{{ $warning }}</span>@endforeach
                                    </span>
                                @endif
                            </span>
                        </label>
                    </li>
                @endforeach
            </ul>

            <div class="space-y-3 rounded-lg bg-white p-4 shadow">
                <label class="flex items-start gap-3 text-sm text-gray-800">
                    <input type="hidden" name="include_paid" value="0">
                    <input type="checkbox" name="include_paid" value="1" @checked(old('include_paid')) class="mt-0.5 h-6 w-6 shrink-0 rounded border-gray-300 text-red-600 focus:ring-red-500">
                    <span>Also delete the ticked orders marked <strong>Paid</strong>, <strong>Refund due</strong>, <strong>Has an invoice number</strong> or <strong>eSIM issued</strong>. They were tests too.</span>
                </label>
                @error('include_paid')<p class="text-sm text-red-600">{{ $message }}</p>@enderror
                <div>
                    <label for="confirm" class="block text-sm font-medium text-gray-800">Type DELETE to confirm</label>
                    <input id="confirm" name="confirm" autocomplete="off" autocapitalize="characters" spellcheck="false" class="mt-1 block w-full max-w-xs rounded-lg border border-gray-300 px-3 py-2 text-sm focus:border-red-500 focus:ring-red-500">
                    @error('confirm')<p class="mt-1 text-sm text-red-600">{{ $message }}</p>@enderror
                </div>
                <button class="min-h-12 w-full rounded-lg bg-red-600 px-4 py-3 text-sm font-semibold text-white hover:bg-red-700">Delete the ticked orders for good</button>
            </div>
        </form>
        <script @nonce>
            (function () {
                var form = document.querySelector('[data-test-orders]'), button = form && form.querySelector('[data-tick-all]');
                if (!button) { return; }
                button.hidden = false;
                button.addEventListener('click', function () {
                    var boxes = form.querySelectorAll('input[name="orders[]"]:not(:disabled)');
                    var all = Array.prototype.every.call(boxes, function (b) { return b.checked; });
                    boxes.forEach(function (b) { b.checked = !all; });
                });
            })();
        </script>
        @endif
    </div>
</div>
@endsection
