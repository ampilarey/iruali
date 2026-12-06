{{-- Seller product form: specifications (App\Support\ProductSpecs, docs/PRODUCT_PAGE_BUILD.md Part 1). Rows of a label
     and a value, one empty row to start; the script only adds and removes rows, so the form works without it. --}}
@php
    $specRows = old('specs', \App\Support\ProductSpecs::clean($product->specs));
    $specRows = array_values(is_array($specRows) ? $specRows : []);
    // A draft from the listing helper: where each row came from (the label, the web with its page, or not sure),
    // shown beside the row until the shop saves. Rows the shop adds have none.
    $specFrom = isset($aiListing) && $aiListing && old('specs') === null ? \App\Services\Ai\ListingDrafts::specRows($aiListing) : [];
    if (count($specRows) < \App\Support\ProductSpecs::MAX_ROWS) {
        $specRows[] = ['label' => '', 'value' => '']; // one empty row to start; "+ Add a row" for more
    }
@endphp
<fieldset class="min-w-0 space-y-2" data-specs data-max="{{ \App\Support\ProductSpecs::MAX_ROWS }}">
    <legend class="text-sm font-medium text-gray-700">{{ __('Specifications') }} @if($specFrom === [])@include('seller.products._ai_mark', ['field' => 'specs'])@endif</legend>
    <p class="text-xs text-gray-500">{{ __('Facts a shopper compares: one per row, for example "Capacity" and "1 L". Leave a row empty to skip it.') }}</p>
    <datalist id="spec-labels">
        @foreach(\App\Support\ProductSpecs::COMMON as $common)<option value="{{ $common }}"></option>@endforeach
    </datalist>
    <div class="space-y-2" data-spec-rows>
        @foreach($specRows as $i => $row)
            <div class="grid grid-cols-1 gap-2 rounded-lg border border-gray-200 p-2 sm:grid-cols-[minmax(0,2fr)_minmax(0,3fr)_auto] sm:items-center" data-spec-row>
                <input name="specs[{{ $i }}][label]" value="{{ $row['label'] ?? '' }}" list="spec-labels" maxlength="{{ \App\Support\ProductSpecs::MAX_LABEL }}" placeholder="{{ __('Label, e.g. Capacity') }}" aria-label="{{ __('Label') }}" class="block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                <input name="specs[{{ $i }}][value]" value="{{ $row['value'] ?? '' }}" maxlength="{{ \App\Support\ProductSpecs::MAX_VALUE }}" placeholder="{{ __('Value, e.g. 1 L') }}" aria-label="{{ __('Value') }}" class="block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
                @php $from = isset($specFrom[$i]) && ($specFrom[$i]['label'] ?? null) === ($row['label'] ?? '') ? $specFrom[$i] : null; @endphp
                @if($from)
                    <p class="text-xs sm:col-span-3" data-spec-source="{{ $from['from'] }}">
                        @if($from['from'] === 'web')<span class="rounded bg-sky-100 px-1.5 py-0.5 font-medium text-sky-900">{{ __('From the web') }}</span>@if($from['url'] !== '') <a href="{{ $from['url'] }}" target="_blank" rel="noopener noreferrer nofollow" class="break-all text-primary-700 underline" dir="ltr">{{ parse_url($from['url'], PHP_URL_HOST) }}</a>@endif
                        @elseif($from['from'] === 'unsure')<span class="rounded bg-amber-100 px-1.5 py-0.5 font-medium text-amber-900">{{ __('Not sure: check this') }}</span>
                        @else<span class="rounded bg-green-100 px-1.5 py-0.5 font-medium text-green-900">{{ __('From the label') }}</span>@endif
                    </p>
                @endif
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
            copy.querySelectorAll('[data-spec-source]').forEach(function (tag) { tag.remove(); });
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
