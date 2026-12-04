{{-- Seller product form: specifications (App\Support\ProductSpecs, docs/PRODUCT_PAGE_BUILD.md Part 1). Rows of a label
     and a value, three empty ones to start; the script only adds and removes rows, so the form works without it. --}}
@php
    $specRows = old('specs', \App\Support\ProductSpecs::clean($product->specs));
    $specRows = array_values(is_array($specRows) ? $specRows : []);
    $blank = max(3 - count($specRows), 1);
    for ($i = 0; $i < $blank; $i++) { $specRows[] = ['label' => '', 'value' => '']; }
@endphp
<fieldset class="min-w-0 space-y-2" data-specs data-max="{{ \App\Support\ProductSpecs::MAX_ROWS }}">
    <legend class="text-sm font-medium text-gray-700">{{ __('Specifications') }} @include('seller.products._ai_mark', ['field' => 'specs'])</legend>
    <p class="text-xs text-gray-500">{{ __('Facts a shopper compares: one per row, for example "Capacity" and "1 L". Leave a row empty to skip it.') }}</p>
    <datalist id="spec-labels">
        @foreach(\App\Support\ProductSpecs::COMMON as $common)<option value="{{ $common }}"></option>@endforeach
    </datalist>
    <div class="space-y-2" data-spec-rows>
        @foreach($specRows as $i => $row)
            <div class="grid grid-cols-1 gap-2 rounded-lg border border-gray-200 p-2 sm:grid-cols-[minmax(0,2fr)_minmax(0,3fr)_auto] sm:items-center" data-spec-row>
                <input name="specs[{{ $i }}][label]" value="{{ $row['label'] ?? '' }}" list="spec-labels" maxlength="{{ \App\Support\ProductSpecs::MAX_LABEL }}" placeholder="{{ __('Label, e.g. Capacity') }}" aria-label="{{ __('Label') }}" class="block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                <input name="specs[{{ $i }}][value]" value="{{ $row['value'] ?? '' }}" maxlength="{{ \App\Support\ProductSpecs::MAX_VALUE }}" placeholder="{{ __('Value, e.g. 1 L') }}" aria-label="{{ __('Value') }}" class="block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                <button type="button" data-spec-remove class="min-h-11 rounded-lg px-3 text-sm font-medium text-red-700 hover:bg-red-50">{{ __('Remove') }}</button>
            </div>
        @endforeach
    </div>
    <button type="button" data-spec-add class="min-h-11 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">+ {{ __('Add a row') }}</button>
</fieldset>
<script @nonce>
    (function () {
        var box = document.currentScript && document.currentScript.previousElementSibling;
        if (!box || !box.matches('[data-specs]')) { return; }
        var list = box.querySelector('[data-spec-rows]'), max = parseInt(box.dataset.max, 10) || 40;
        function renumber() {
            list.querySelectorAll('[data-spec-row]').forEach(function (row, i) {
                row.querySelectorAll('input').forEach(function (input) { input.name = input.name.replace(/specs\[\d+\]/, 'specs[' + i + ']'); });
            });
        }
        box.querySelector('[data-spec-add]').addEventListener('click', function () {
            var rows = list.querySelectorAll('[data-spec-row]');
            if (rows.length >= max) { return; }
            var copy = rows[rows.length - 1].cloneNode(true);
            copy.querySelectorAll('input').forEach(function (input) { input.value = ''; });
            list.appendChild(copy);
            renumber();
            copy.querySelector('input').focus();
        });
        list.addEventListener('click', function (event) {
            var button = event.target.closest('[data-spec-remove]');
            if (!button) { return; }
            var row = button.closest('[data-spec-row]');
            if (list.querySelectorAll('[data-spec-row]').length > 1) { row.remove(); } else { row.querySelectorAll('input').forEach(function (input) { input.value = ''; }); }
            renumber();
        });
    })();
</script>
