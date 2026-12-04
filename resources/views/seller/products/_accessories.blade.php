{{-- Seller product form: "Goes well with" (App\Support\ProductAccessories, docs/PRODUCT_PAGE_BUILD.md Part 4). The chosen
     products are ticked boxes, so saving keeps them without JavaScript; the script adds a search of the shop's own
     products and removes a row. accessories_form tells the server the section was sent (an empty list clears it). --}}
@php
    $chosen = $product->relationLoaded('accessories') ? $product->getRelation('accessories') : ($product->exists ? $product->accessories()->get() : collect());
    $oldIds = old('accessories');
    if (is_array($oldIds)) {
        $chosen = \App\Models\Product::where('seller_id', \App\Support\CurrentShop::id())->whereIn('id', array_map('intval', $oldIds))->get()
            ->sortBy(fn ($p) => array_search((int) $p->id, array_map('intval', $oldIds), true))->values();
    }
@endphp
<fieldset class="min-w-0 space-y-2" data-accessories data-max="{{ \App\Support\ProductAccessories::MAX }}" data-search="{{ route('seller.products.accessory-search') }}" data-except="{{ $product->id }}">
    <legend class="text-sm font-medium text-gray-700">{{ __('Goes well with') }}</legend>
    <p class="text-xs text-gray-500">{{ __('Up to :count of your other products shown with this one: a case for a phone, a charger, a refill.', ['count' => \App\Support\ProductAccessories::MAX]) }}</p>
    <input type="hidden" name="accessories_form" value="1">
    <ul class="space-y-2" data-accessory-list>
        @foreach($chosen as $item)
            <li class="flex items-center gap-2 rounded-lg border border-gray-200 p-2" data-accessory="{{ $item->id }}">
                <label class="flex min-w-0 flex-1 items-center gap-2">
                    <input type="checkbox" name="accessories[]" value="{{ $item->id }}" checked class="h-5 w-5 shrink-0 rounded border-gray-300 text-primary-600">
                    <span class="min-w-0 truncate text-sm">{{ $item->getTranslation('name', 'en', false) }} <span class="text-xs text-gray-500">{{ $item->sku }}</span></span>
                </label>
                <button type="button" data-accessory-remove class="min-h-11 shrink-0 rounded-lg px-3 text-sm font-medium text-red-700 hover:bg-red-50">{{ __('Remove') }}</button>
            </li>
        @endforeach
    </ul>
    <div class="hidden space-y-2" data-accessory-finder>
        <label for="accessory-search" class="block text-sm text-gray-700">{{ __('Find one of your products') }}</label>
        <input id="accessory-search" type="search" autocomplete="off" maxlength="80" placeholder="{{ __('Name or SKU') }}" class="block w-full rounded-lg border border-gray-300 px-3 py-2 text-sm">
        <ul class="space-y-1" data-accessory-results aria-live="polite"></ul>
    </div>
</fieldset>
<script @nonce>
    (function () {
        var box = document.currentScript && document.currentScript.previousElementSibling;
        if (!box || !box.matches('[data-accessories]') || !window.fetch) { return; }
        var list = box.querySelector('[data-accessory-list]'), finder = box.querySelector('[data-accessory-finder]');
        var input = finder.querySelector('input'), results = finder.querySelector('[data-accessory-results]');
        var max = parseInt(box.dataset.max, 10) || 8, timer = null;
        finder.classList.remove('hidden');

        function chosen() { return Array.prototype.map.call(list.querySelectorAll('[data-accessory]'), function (li) { return li.dataset.accessory; }); }
        function text(tag, cls, value) { var el = document.createElement(tag); if (cls) { el.className = cls; } el.textContent = value; return el; }

        function add(item) {
            if (chosen().indexOf(String(item.id)) !== -1 || chosen().length >= max) { return; }
            var li = document.createElement('li');
            li.className = 'flex items-center gap-2 rounded-lg border border-gray-200 p-2';
            li.dataset.accessory = item.id;
            var label = document.createElement('label'); label.className = 'flex min-w-0 flex-1 items-center gap-2';
            var box2 = document.createElement('input'); box2.type = 'checkbox'; box2.name = 'accessories[]'; box2.value = item.id; box2.checked = true;
            box2.className = 'h-5 w-5 shrink-0 rounded border-gray-300 text-primary-600';
            var name = text('span', 'min-w-0 truncate text-sm', item.name + ' ');
            name.appendChild(text('span', 'text-xs text-gray-500', item.sku));
            label.appendChild(box2); label.appendChild(name);
            var remove = text('button', 'min-h-11 shrink-0 rounded-lg px-3 text-sm font-medium text-red-700 hover:bg-red-50', @json(__('Remove')));
            remove.type = 'button'; remove.setAttribute('data-accessory-remove', '');
            li.appendChild(label); li.appendChild(remove);
            list.appendChild(li);
        }

        list.addEventListener('click', function (event) {
            var button = event.target.closest('[data-accessory-remove]');
            if (button) { button.closest('[data-accessory]').remove(); }
        });

        input.addEventListener('input', function () {
            clearTimeout(timer);
            var q = input.value.trim();
            if (q.length < 2) { results.textContent = ''; return; }
            timer = setTimeout(function () {
                var url = box.dataset.search + '?q=' + encodeURIComponent(q) + (box.dataset.except ? '&except=' + encodeURIComponent(box.dataset.except) : '');
                fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                    .then(function (r) { return r.ok ? r.json() : { results: [] }; })
                    .then(function (data) {
                        results.textContent = '';
                        (data.results || []).forEach(function (item) {
                            var li = document.createElement('li');
                            var b = text('button', 'flex min-h-11 w-full items-center gap-2 rounded-lg border border-gray-200 px-3 text-start text-sm hover:bg-gray-50', item.name + ' ');
                            b.type = 'button';
                            b.appendChild(text('span', 'text-xs text-gray-500', item.sku));
                            b.addEventListener('click', function () { add(item); input.value = ''; results.textContent = ''; input.focus(); });
                            li.appendChild(b); results.appendChild(li);
                        });
                        if (!(data.results || []).length) { results.appendChild(text('li', 'text-xs text-gray-500', @json(__('None of your products match.')))); }
                    }).catch(function () {});
            }, 250);
        });
    })();
</script>
