{{-- Order page (account or guest): paying by bank transfer or cash on delivery (ManualPaymentService). Bank transfer:
     the account, the amount and the reference, and the slip upload; cash on delivery: the amount to have ready.
     Needs $order and $slipAction (where the slip form posts). --}}
@php
    $manual = \App\Services\ManualPaymentService::class;
    $amountDue = \App\Support\Money::format($order->cardAmount());
@endphp
@if($order->payment_method === $manual::TRANSFER && $manual::awaiting($order))
    @php $bank = $manual::transferDetails(); @endphp
    <div class="mt-6 rounded-xl border border-primary-200 bg-primary-50 p-4 space-y-3 text-sm" data-transfer-box>
        <h3 class="font-semibold text-gray-900">{{ match (\App\Services\BookingFeeService::nextPart($order)) {
            'deposit' => __('Pay the booking fee by bank transfer'),
            'balance' => __('Pay the balance by bank transfer'),
            default => __('Pay by bank transfer'),
        } }}</h3>
        <p class="text-gray-700">{{ __('Transfer :amount to this account, with your order number as the reference:', ['amount' => $amountDue]) }}</p>
        <dl class="rounded-lg bg-white p-3 space-y-1">
            <div class="flex justify-between gap-3"><dt class="text-gray-600">{{ __('Bank') }}</dt><dd class="font-medium text-dark">{{ $bank['bank'] }}</dd></div>
            <div class="flex justify-between gap-3"><dt class="text-gray-600">{{ __('Account name') }}</dt><dd class="font-medium text-dark">{{ $bank['name'] }}</dd></div>
            <div class="flex items-center justify-between gap-3"><dt class="text-gray-600">{{ __('Account number') }}</dt><dd class="flex items-center gap-2 font-semibold text-dark"><span class="select-all whitespace-nowrap" dir="ltr">{{ $bank['number'] }}</span><x-copy-button :value="preg_replace('/\s+/', '', $bank['number'])" :what="__('Account number')" /></dd></div>
            <div class="flex items-center justify-between gap-3"><dt class="text-gray-600">{{ __('Amount') }}</dt><dd class="flex items-center gap-2 font-semibold text-dark"><span dir="ltr">{{ $amountDue }}</span><x-copy-button :value="number_format($order->cardAmount(), 2, '.', '')" :what="__('Amount')" /></dd></div>
            <div class="flex items-center justify-between gap-3"><dt class="text-gray-600">{{ __('Reference') }}</dt><dd class="flex items-center gap-2 font-semibold text-dark"><span class="select-all break-all" dir="ltr">{{ $order->order_number }}</span><x-copy-button :value="$order->order_number" :what="__('Reference')" /></dd></div>
        </dl>
        @include('orders._paymv_qr', ['order' => $order])
        @if($bank['note'] !== '')
            <p class="text-gray-700" dir="auto">{{ $bank['note'] }}</p>
        @endif
        @if($order->payment_slip_uploaded_at)
            <p class="rounded-lg bg-green-50 px-3 py-2 text-green-800" data-slip-received>{{ __('We have your transfer slip (sent :date). We are checking the payment and will email you once it is confirmed.', ['date' => $order->payment_slip_uploaded_at->translatedFormat('j M, H:i')]) }}</p>
        @elseif($order->balanceDue())
            <p class="text-gray-700">{{ __('Then upload a photo or PDF of the transfer slip here by :date.', ['date' => $order->balance_due_on?->translatedFormat('j M Y')]) }}</p>
        @else
            <p class="text-gray-700">{{ $manual::payWithinHours() === 1 ? __('Then upload a photo or PDF of the transfer slip here within 1 hour, or the order is cancelled.') : __('Then upload a photo or PDF of the transfer slip here within :hours hours, or the order is cancelled.', ['hours' => $manual::payWithinHours()]) }}</p>
            <p class="text-xs text-gray-500" data-transfer-tip>{{ __('Tip: copy the account number, open your bank\'s app to send the money, then come back to this page with the slip.') }}</p>
        @endif
        <form method="POST" action="{{ $slipAction }}" enctype="multipart/form-data" class="space-y-2">
            @csrf
            <label for="slip" class="block font-medium text-gray-900">{{ $order->payment_slip_uploaded_at ? __('Upload a different slip') : __('Transfer slip') }}</label>
            <input id="slip" name="slip" type="file" required accept="image/jpeg,image/png,image/webp,application/pdf" class="block w-full text-sm">
            @error('slip')<p class="text-danger text-xs">{{ $message }}</p>@enderror
            <button type="submit" class="w-full rounded-lg bg-primary px-4 py-2.5 font-semibold text-white hover:bg-primary-hover">{{ __('Send transfer slip') }}</button>
        </form>
        <p class="text-xs text-gray-500">{{ $order->isEsimOrder() ? __('Your eSIM is sent by email, and shown on this page, as soon as the payment is confirmed.') : __('The shops send your order once the payment is confirmed.') }}</p>
    </div>
@elseif($order->payment_method === $manual::COD && $manual::awaiting($order))
    <div class="mt-6 rounded-xl border border-primary-200 bg-primary-50 p-4 text-sm" data-cod-box>
        <h3 class="font-semibold text-gray-900">{{ __('Cash on delivery') }}</h3>
        <p class="mt-1 text-gray-700">{{ __('Please have :amount ready in cash when your order arrives (or when you collect it).', ['amount' => $amountDue]) }}</p>
    </div>
@elseif($order->payment_method === $manual::TRANSFER && $order->payment_status === 'paid')
    <p class="mt-6 rounded-xl bg-green-50 text-green-800 text-sm font-medium p-4 flex items-center gap-2"><x-icon name="check" class="w-4 h-4" />{{ __('Paid by bank transfer, confirmed :date.', ['date' => $order->paid_at?->translatedFormat('j M Y, H:i')]) }}</p>
@elseif($order->payment_method === $manual::COD && $order->payment_status === 'paid')
    <p class="mt-6 rounded-xl bg-green-50 text-green-800 text-sm font-medium p-4 flex items-center gap-2"><x-icon name="check" class="w-4 h-4" />{{ __('Paid in cash on :date.', ['date' => $order->paid_at?->translatedFormat('j M Y, H:i')]) }}</p>
@endif
