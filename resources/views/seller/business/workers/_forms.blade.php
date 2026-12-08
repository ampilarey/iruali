{{-- A worker's wages, bonus or deduction, and a payment to them. Both are dated: wages for last month go
     on a day in last month. Needs $worker (Party), $wages (owed in wages, laari) and $accounts. --}}
@php $wf = 'min-h-11 rounded-lg border border-gray-300 px-2 text-sm'; @endphp
<form method="POST" action="{{ route('seller.business.workers.entry', $worker) }}" class="flex flex-wrap items-end gap-2" data-worker-entry-form>@csrf
    <select name="kind" aria-label="{{ __('What') }}" class="{{ $wf }}"><option value="wage">{{ __('Wages due') }}</option><option value="bonus">{{ __('Bonus') }}</option><option value="deduction">{{ __('Deduction') }}</option></select>
    <input name="amount" type="number" min="0.01" step="0.01" inputmode="decimal" required aria-label="{{ __('Amount (MVR)') }}" placeholder="{{ __('MVR') }}" class="{{ $wf }} w-28">
    <input name="note" maxlength="100" aria-label="{{ __('For (optional)') }}" placeholder="{{ __('For, e.g. March') }}" class="{{ $wf }} w-32">
    <input name="date" type="date" required value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" aria-label="{{ __('Date') }}" class="{{ $wf }}">
    <button type="submit" class="min-h-11 rounded-lg border border-gray-300 px-3 text-sm font-semibold text-gray-700">{{ __('Add') }}</button>
</form>
<p class="text-xs text-gray-500">{{ __('Wages for last month? Pick a day in last month.') }}</p>
<form method="POST" action="{{ route('seller.business.workers.pay', $worker) }}" class="flex flex-wrap items-end gap-2" data-worker-pay-form>@csrf
    <input name="amount" type="number" min="0.01" step="0.01" inputmode="decimal" required value="{{ $wages > 0 ? \App\Business\Support\Num::toDecimal($wages, 2) : '' }}" aria-label="{{ __('Pay (MVR)') }}" class="{{ $wf }} w-28">
    <select name="account_id" aria-label="{{ __('Paid from') }}" class="{{ $wf }}">@foreach($accounts as $account)<option value="{{ $account->id }}">{{ $account->label() }}</option>@endforeach</select>
    <input name="date" type="date" required value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" aria-label="{{ __('Date paid') }}" class="{{ $wf }}">
    <button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-3 text-sm font-semibold text-white">{{ $wages > 0 ? __('Pay wages') : __('Pay an advance') }}</button>
</form>
