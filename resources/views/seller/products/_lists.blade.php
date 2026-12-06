{{-- Seller product form: key points and what is in the box (App\Support\ProductLists, docs/PRODUCT_PAGE_BUILD.md Part 2).
     One line per item, English with a folded Dhivehi list; the script only adds and removes lines. --}}
@php
    $listSections = [
        'highlights' => ['title' => __('Key points (shown at the top of the page)'), 'hint' => __('What a shopper wants to know first, one short line each. Leave empty and the first sentences of the description are used.'), 'limits' => \App\Support\ProductLists::HIGHLIGHTS, 'placeholder' => __('For example: Cold pressed, first harvest')],
        'in_the_box' => ['title' => __('In the box'), 'hint' => __('Everything the customer gets, one item per line.'), 'limits' => \App\Support\ProductLists::IN_THE_BOX, 'placeholder' => __('For example: 1 kettle, 1 base, manual')],
    ];
@endphp
@foreach($listSections as $listKey => $section)
    @php $saved = \App\Support\ProductLists::clean(old($listKey, $product->getAttribute($listKey)), $section['limits']); @endphp
    <fieldset class="min-w-0 space-y-2" data-list="{{ $listKey }}">
        <legend class="text-sm font-medium text-gray-700">{{ $section['title'] }} @include('seller.products._ai_mark', ['field' => $listKey])</legend>
        <p class="text-xs text-gray-500">{{ $section['hint'] }}</p>
        @foreach(['en' => null, 'dv' => __('Dhivehi')] as $locale => $folded)
            @php $items = $saved[$locale] ?? []; $items = count($items) < $section['limits']['items'] ? array_merge($items, ['']) : $items; // one empty line to start; "+ Add a line" for more @endphp
            @if($folded)<details class="rounded-lg border border-gray-200 px-3 py-2" @if(($saved['dv'] ?? []) !== []) open @endif><summary class="cursor-pointer text-sm font-medium text-gray-700">{{ $folded }} @include('seller.products._ai_mark', ['field' => $listKey.'_dv'])</summary><div class="mt-2 space-y-2">@endif
            <div class="space-y-2" data-list-rows data-max="{{ $section['limits']['items'] }}">
                @foreach($items as $item)
                    <div class="flex items-center gap-2" data-list-row>
                        <input name="{{ $listKey }}[{{ $locale }}][]" value="{{ $item }}" maxlength="{{ $section['limits']['length'] }}" @if($locale === 'dv') dir="rtl" @else placeholder="{{ $section['placeholder'] }}" @endif aria-label="{{ $section['title'] }}" class="block min-w-0 flex-1 rounded-lg border border-gray-300 px-3 py-2 text-sm">
                        <button type="button" data-list-remove class="min-h-11 shrink-0 rounded-lg px-3 text-sm font-medium text-red-700 hover:bg-red-50">{{ __('Remove') }}</button>
                    </div>
                @endforeach
            </div>
            <button type="button" data-list-add class="min-h-11 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50">+ {{ __('Add a line') }}</button>
            @if($folded)</div></details>@endif
        @endforeach
    </fieldset>
@endforeach
<script @nonce>
    (function () {
        document.querySelectorAll('[data-list]').forEach(function (box) {
            box.addEventListener('click', function (event) {
                var add = event.target.closest('[data-list-add]'), remove = event.target.closest('[data-list-remove]');
                if (add) {
                    var rows = add.previousElementSibling, all = rows.querySelectorAll('[data-list-row]');
                    if (all.length >= (parseInt(rows.dataset.max, 10) || 8)) { return; }
                    var copy = all[all.length - 1].cloneNode(true);
                    copy.querySelector('input').value = '';
                    rows.appendChild(copy);
                    copy.querySelector('input').focus();
                } else if (remove) {
                    var row = remove.closest('[data-list-row]'), list = row.parentNode;
                    if (list.querySelectorAll('[data-list-row]').length > 1) { row.remove(); } else { row.querySelector('input').value = ''; }
                }
            });
        });
    })();
</script>
