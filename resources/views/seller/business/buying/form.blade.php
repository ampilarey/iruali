@extends('layouts.app')

{{-- Business tools → a new purchase (part 4): supplier, lines with the price paid this time, paid now or owed --}}
@section('title', __('New purchase'))

@section('content')
@php $field = 'mt-1 block w-full min-h-11 rounded-lg border border-gray-300 px-3 py-2 text-sm'; @endphp
<div class="min-h-screen bg-gray-100 pb-12">
    @include('seller.partials.header', ['title' => __('New purchase')])
    <div class="max-w-3xl mx-auto space-y-4 px-4 sm:px-6 lg:px-8">
        @include('seller.business._nav')
        @if($errors->any())<p class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $errors->first() }}</p>@endif
        @if($suppliers->isEmpty())
            <p class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">{{ __('Add your supplier first.') }} <a class="font-semibold underline" href="{{ route('seller.business.people.create') }}">{{ __('Add a person') }}</a></p>
        @endif
        <form method="POST" action="{{ route('seller.business.purchases.store') }}" class="space-y-4" data-purchase-form>
            @csrf
            @if($draft)<input type="hidden" name="draft_id" value="{{ $draft->id }}"><p class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-draft-note>{{ __('A draft, saved :date. Nothing is in your stock or books until you post it.', ['date' => $draft->updated_at?->format('j M Y H:i')]) }}</p>@endif
            <section class="grid grid-cols-1 gap-3 rounded-lg bg-white p-4 shadow sm:grid-cols-2 sm:p-6">
                <div class="sm:col-span-2"><label for="party_id" class="block text-sm font-medium text-gray-700">{{ __('Supplier') }}</label>
                    <select id="party_id" name="party_id" required class="{{ $field }}">
                        <option value="">{{ __('Choose…') }}</option>
                        @foreach($suppliers as $supplier)<option value="{{ $supplier->id }}" @selected((int) old('party_id', $party) === $supplier->id)>{{ $supplier->name }}</option>@endforeach
                    </select></div>
                <div><label for="date" class="block text-sm font-medium text-gray-700">{{ __('Date') }}</label><input id="date" name="date" type="date" required value="{{ old('date', $draft?->date?->toDateString() ?? now()->toDateString()) }}" max="{{ now()->toDateString() }}" class="{{ $field }}"></div>
                <div><label for="supplier_ref" class="block text-sm font-medium text-gray-700">{{ __('Their bill number (optional)') }}</label><input id="supplier_ref" name="supplier_ref" maxlength="60" value="{{ old('supplier_ref', $draft?->supplier_ref) }}" class="{{ $field }}"></div>
            </section>

            <section class="space-y-3 rounded-lg bg-white p-4 shadow sm:p-6" data-lines>
                <h2 class="text-base font-semibold text-gray-900">{{ __('What you bought') }}</h2>
                <p class="text-sm text-gray-600">@if($gst > 0){{ __('The price is what you paid this time, before GST. Leave a row empty to skip it.') }}@else{{ __('The price is what you paid this time. Leave a row empty to skip it.') }}@endif</p>
                @for($i = 0; $i < $rows; $i++)
                    <fieldset class="grid grid-cols-2 gap-2 border-t border-gray-100 pt-3 sm:grid-cols-6" data-line="{{ $i }}">
                        <legend class="sr-only">{{ __('Line :n', ['n' => $i + 1]) }}</legend>
                        <div class="col-span-2 sm:col-span-3"><label for="l{{ $i }}-item" class="block text-xs font-medium text-gray-600">{{ __('Item') }}</label>
                            <select id="l{{ $i }}-item" name="lines[{{ $i }}][item_id]" class="{{ $field }}">
                                <option value="">{{ __('Something else (describe it)') }}</option>
                                @foreach($items as $item)<option value="{{ $item->id }}" data-gst="{{ $item->gst_applies ? 1 : 0 }}" @selected((int) old("lines.$i.item_id", $prefill[$i]['item_id'] ?? null) === $item->id)>{{ $item->name }} ({{ $item->unit }})</option>@endforeach
                            </select></div>
                        <div class="col-span-2 sm:col-span-3"><label for="l{{ $i }}-desc" class="block text-xs font-medium text-gray-600">{{ __('Description (optional for an item)') }}</label><input id="l{{ $i }}-desc" name="lines[{{ $i }}][description]" maxlength="200" value="{{ old("lines.$i.description", $prefill[$i]['description'] ?? null) }}" class="{{ $field }}"></div>
                        <div class="sm:col-span-2"><label for="l{{ $i }}-qty" class="block text-xs font-medium text-gray-600">{{ __('Quantity') }}</label><input id="l{{ $i }}-qty" name="lines[{{ $i }}][quantity]" type="number" min="0.001" step="0.001" inputmode="decimal" value="{{ old("lines.$i.quantity", $prefill[$i]['quantity'] ?? null) }}" class="{{ $field }}"></div>
                        <div class="sm:col-span-2"><label for="l{{ $i }}-price" class="block text-xs font-medium text-gray-600">{{ __('Price each (MVR)') }}</label><input id="l{{ $i }}-price" name="lines[{{ $i }}][unit_price]" type="number" min="0" step="0.01" inputmode="decimal" value="{{ old("lines.$i.unit_price", $prefill[$i]['unit_price'] ?? null) }}" class="{{ $field }}"></div>
                        @if($gst > 0)
                            <label class="col-span-2 flex min-h-11 items-center gap-2 text-sm text-gray-700 sm:col-span-2 sm:mt-5"><input type="checkbox" name="lines[{{ $i }}][gst]" value="1" @checked(session()->hasOldInput() ? (old("lines.$i.item_id") || old("lines.$i.description") ? (bool) old("lines.$i.gst") : true) : ($prefill[$i]['gst'] ?? true)) data-gst-box class="h-5 w-5 rounded border-gray-300"> {{ __('GST :rate%', ['rate' => $gst / 100]) }}</label>
                        @endif
                    </fieldset>
                @endfor
                <a href="{{ route('seller.business.purchases.create', ['lines' => $rows + 5, 'party' => $party, 'draft' => $draft?->id]) }}" class="inline-flex min-h-11 items-center text-sm font-semibold text-primary-700">{{ __('More rows') }}</a>
            </section>

            <section class="grid grid-cols-1 gap-3 rounded-lg bg-white p-4 shadow sm:grid-cols-2 sm:p-6">
                <h2 class="text-base font-semibold text-gray-900 sm:col-span-2">{{ __('Paying') }}</h2>
                <div><label for="paid" class="block text-sm font-medium text-gray-700">{{ __('Paid now (MVR, empty if owed)') }}</label><input id="paid" name="paid" type="number" min="0" step="0.01" inputmode="decimal" value="{{ old('paid') }}" class="{{ $field }}"></div>
                <div><label for="account_id" class="block text-sm font-medium text-gray-700">{{ __('Paid from') }}</label>
                    <select id="account_id" name="account_id" class="{{ $field }}">@foreach($accounts as $account)<option value="{{ $account->id }}" @selected((int) old('account_id') === $account->id)>{{ $account->label() }}</option>@endforeach</select></div>
                <div><label for="method" class="block text-sm font-medium text-gray-700">{{ __('How') }}</label>
                    <select id="method" name="method" class="{{ $field }}">@foreach(['cash' => __('Cash'), 'transfer' => __('Bank transfer'), 'cheque' => __('Cheque'), 'other' => __('Other')] as $value => $label)<option value="{{ $value }}" @selected(old('method') === $value)>{{ $label }}</option>@endforeach</select></div>
                <div><label for="due_date" class="block text-sm font-medium text-gray-700">{{ __('Due date (if owed)') }}</label><input id="due_date" name="due_date" type="date" value="{{ old('due_date', $draft?->due_date?->toDateString()) }}" class="{{ $field }}"><p class="mt-1 text-xs text-gray-500">{{ __('Empty: the supplier\'s usual terms.') }}</p></div>
                <div class="sm:col-span-2"><label for="note" class="block text-sm font-medium text-gray-700">{{ __('Note (optional)') }}</label><input id="note" name="note" maxlength="500" value="{{ old('note', $draft?->note) }}" class="{{ $field }}"></div>
                <div class="flex flex-wrap gap-2 sm:col-span-2"><button type="submit" class="min-h-11 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">{{ __('Save the purchase') }}</button><button type="submit" name="save_draft" value="1" formnovalidate class="min-h-11 rounded-lg border border-gray-300 px-4 py-2 text-sm font-semibold text-gray-700" data-save-draft>{{ __('Save as a draft') }}</button></div>
            </section>
        </form>
        @if($draft)
            <form method="POST" action="{{ route('seller.business.purchases.drafts.destroy', $draft) }}" data-delete-draft>@csrf
                <button type="submit" class="min-h-11 rounded-lg border border-red-200 px-4 text-sm font-semibold text-red-700" onclick="return confirm(@js(__('Delete this draft?')))">{{ __('Delete this draft') }}</button>
            </form>
        @endif
    </div>
</div>
@if($gst > 0)
<script @nonce>
    document.querySelectorAll('[data-line]').forEach(function (row) {
        var select = row.querySelector('select'), box = row.querySelector('[data-gst-box]');
        if (!select || !box) return;
        select.addEventListener('change', function () {
            var option = select.options[select.selectedIndex];
            box.checked = !option || option.dataset.gst !== '0';
        });
    });
</script>
@endif
@endsection
