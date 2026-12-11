@php
    $hasVariants = (bool) old('has_variants', $product->has_variants);
    // Options that share one stock (App\Support\StockUnits): the stock is the product's, each row says what it uses
    $sharedStock = $hasVariants && (bool) old('shared_stock', $product->shared_stock);
    $own = $sharedStock ? 'hidden' : '';
    $uses = $sharedStock ? '' : 'hidden';
    $options = app(\App\Services\VariantService::class)->optionsOf($variants);
    // Rows come back from a failed submit as typed, else from the saved variants
    $rows = old('variants');
    if (! is_array($rows)) {
        $rows = $variants->map(fn ($v) => [
            'id' => $v->id,
            'attributes' => json_encode($v->attributes_list),
            'sku' => $v->sku,
            'price' => $v->price,
            'stock_quantity' => $v->stock_quantity,
            'units' => $v->units,
            'typed_amount' => (bool) $v->typed_amount,
            'wholesale' => (bool) $v->wholesale,
            'price_tiers' => \App\Support\QuantityPrices::clean($v->price_tiers),
            'min_quantity' => ! $v->typed_amount && (int) $v->min_quantity > 1 ? (int) $v->min_quantity : null,
            'smallest' => $v->typed_amount ? max(1, (int) $v->min_quantity) * max(1, (int) $v->units) : null,
            'low_stock_threshold' => $v->low_stock_threshold,
            'is_active' => $v->is_active,
            'image_url' => $v->image ? \Illuminate\Support\Facades\Storage::url($v->image) : null,
            'staged_image' => $v->getAttribute('staged_image'), // a new image in an edit waiting for review
            'has_orders' => $v->exists && $v->hasOrderHistory(),
        ])->values()->all();
    }
    $small = 'block w-full rounded-md border border-gray-300 px-2 py-1.5 text-sm focus:border-primary-500 focus:ring-primary-500';
    // Options that follow a Business tools stock item (part 10): their stock is set there only
    $bizLinked = $product->exists ? \App\Services\StockEdits::linkedItems((int) $product->seller_id) : [];
@endphp
<section data-variant-editor class="rounded-lg border border-gray-200 p-4 space-y-4">
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h2 class="text-base font-semibold text-gray-900">{{ __('Variants') }}</h2>
            <p class="text-xs text-gray-500">{{ __('Sizes, colours or other options, each with its own SKU, price and stock.') }}</p>
            <p class="text-xs text-gray-500">{{ __('"Quantity prices" under an option\'s price: a lower price each from a quantity up, for example from 12, MVR 42.') }}</p>
            <p class="text-xs text-gray-500">{{ __('Tick "Wholesale" on an option you sell wholesale (a box, a carton): the product gets a Wholesale label and shows under "Wholesale only" in the shop. "Sold from" is the fewest of that option one order may hold.') }}</p>
        </div>
        <label class="inline-flex items-center gap-2 text-sm font-medium text-gray-700">
            <input type="hidden" name="has_variants" value="0">
            <input type="checkbox" name="has_variants" value="1" data-has-variants class="rounded border-gray-300 text-primary-600 focus:ring-primary-500" @checked($hasVariants)>
            {{ __('This product comes in variants') }}
        </label>
    </div>

    {{-- Sold by weight or volume: a few boxes that fill in the options below (resources/js/variants.js); every row can be changed after --}}
    <details class="group/weight rounded-md border border-primary-200 bg-primary-50" data-weight-setup
             data-label-weight="{{ __('Weight') }}" data-label-volume="{{ __('Volume') }}" data-label-other="{{ __('Other amount') }}"
             data-per-kg="{{ __('= MVR :price per kg') }}" data-per-litre="{{ __('= MVR :price per litre') }}" data-done="{{ __('Filled in below. Check the rows, then save the product.') }}" data-need-price="{{ __('Type the price first.') }}">
        <summary class="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 px-3 text-sm font-semibold text-gray-800 [&::-webkit-details-marker]:hidden">
            <span>{{ __('Sold by weight or volume? Set it up here') }}</span>
            <x-icon name="chevron-down" class="h-4 w-4 shrink-0 text-gray-500 transition group-open/weight:rotate-180" />
        </summary>
        <div class="space-y-3 border-t border-primary-200 p-3">
            <p class="text-xs text-gray-600">{{ __('For rice, fish, oil and anything else sold by the kilo or the litre. Type the price per kg or litre and the sizes you sell; the options below are filled in for you.') }}</p>
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <label class="block text-sm font-medium text-gray-700">{{ __('Sold by') }}
                    <select class="{{ $small }} mt-1 min-h-11" data-ws-unit>
                        <option value="g">{{ __('Weight (kg)') }}</option>
                        <option value="ml" @selected(old('stock_unit', $product->stock_unit) === 'ml')>{{ __('Volume (litres)') }}</option>
                    </select>
                </label>
                <label class="block text-sm font-medium text-gray-700"><span data-ws-price-label data-kg="{{ __('Price per kg (MVR)') }}" data-litre="{{ __('Price per litre (MVR)') }}">{{ __('Price per kg (MVR)') }}</span>
                    <input type="number" step="0.01" min="0.01" inputmode="decimal" class="{{ $small }} mt-1 min-h-11" dir="ltr" placeholder="130" data-ws-price>
                </label>
                <label class="block text-sm font-medium text-gray-700"><span data-ws-stock-label data-kg="{{ __('Stock you have (kg)') }}" data-litre="{{ __('Stock you have (litres)') }}">{{ __('Stock you have (kg)') }}</span>
                    <input type="number" step="0.001" min="0" inputmode="decimal" class="{{ $small }} mt-1 min-h-11" dir="ltr" placeholder="20" data-ws-stock>
                </label>
            </div>
            <label class="block text-sm font-medium text-gray-700">{{ __('Sizes customers can pick') }}
                <input type="text" class="{{ $small }} mt-1 min-h-11" dir="ltr" value="250 g, 500 g, 1 kg" data-ws-sizes data-kg="250 g, 500 g, 1 kg" data-litre="250 ml, 500 ml, 1 l">
                <span class="mt-1 block text-xs font-normal text-gray-600">{{ __('Separate them with commas. Leave it empty if customers only type their own amount.') }}</span>
            </label>
            <div class="rounded-md bg-white p-3">
                <label class="flex items-start gap-2 text-sm font-medium text-gray-800">
                    <input type="checkbox" class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary-600 focus:ring-primary-500" checked data-ws-typed>
                    <span>{{ __('Customers can also type their own amount') }}</span>
                </label>
                <div class="mt-2 grid grid-cols-2 gap-3" data-ws-typed-fields>
                    <label class="block text-xs font-medium text-gray-700">{{ __('In steps of') }}
                        <select class="{{ $small }} mt-1 min-h-11" data-ws-step>
                            @foreach([10, 50, 100, 250, 500] as $step)
                                <option value="{{ $step }}" @selected($step === 50) data-ws-step-option>{{ $step }} g</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="block text-xs font-medium text-gray-700">{{ __('Smallest amount') }} (<span data-ws-small-unit>g</span>)
                        <input type="number" min="1" inputmode="numeric" class="{{ $small }} mt-1 min-h-11" dir="ltr" value="100" data-ws-smallest>
                    </label>
                </div>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <button type="button" class="min-h-11 rounded-lg bg-primary-600 px-4 text-sm font-semibold text-white hover:bg-primary-700" data-ws-apply>{{ __('Fill in the options') }}</button>
                <p class="text-sm text-primary-800" role="status" data-ws-status></p>
            </div>
        </div>
    </details>

    <div data-variants-section class="space-y-4 {{ $hasVariants ? '' : 'hidden' }}">
        <div class="rounded-md bg-gray-50 p-3">
            <p class="text-sm font-medium text-gray-700">{{ __('Option types (up to 3)') }}</p>
            <p class="text-xs text-gray-500 mb-2">{{ __('For example "Size" with values "S, M, L". Then generate the combinations and fill in each row.') }}</p>
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-3" data-option-types>
                @for($i = 0; $i < \App\Http\Requests\Seller\ProductRequest::MAX_OPTION_TYPES; $i++)
                    @php $name = array_keys($options)[$i] ?? ''; $values = $name !== '' ? implode(', ', $options[$name]) : ''; @endphp
                    <div class="space-y-1">
                        <input type="text" name="options[{{ $i }}][name]" value="{{ old("options.$i.name", $name) }}" placeholder="{{ __('Option, e.g. Size') }}" class="{{ $small }}" data-option-name>
                        <input type="text" name="options[{{ $i }}][values]" value="{{ old("options.$i.values", $values) }}" placeholder="{{ __('Values, comma-separated') }}" class="{{ $small }}" data-option-values>
                    </div>
                @endfor
            </div>
            <button type="button" data-generate-variants class="mt-3 min-h-11 rounded-lg bg-gray-800 px-3 py-1.5 text-sm font-medium text-white hover:bg-gray-900">{{ __('Generate combinations') }}</button>
            <p class="mt-1 text-xs text-gray-500">{{ __('Existing rows are kept; new combinations are added below.') }}</p>
        </div>

        <div class="rounded-md border border-primary-200 bg-primary-50 p-3" data-shared-stock-box>
            <label class="flex items-start gap-2 text-sm font-medium text-gray-800">
                <input type="hidden" name="shared_stock" value="0">
                <input type="checkbox" name="shared_stock" value="1" data-shared-stock class="mt-0.5 h-5 w-5 rounded border-gray-300 text-primary-600 focus:ring-primary-500" @checked($sharedStock)>
                <span>{{ __('These options share one stock (packs, boxes or weights)') }}
                    <span class="block text-xs font-normal text-gray-600">{{ __('For example "1 piece" and "Box of 24", or "100 g" and "1 kg". You type the stock once; each option says how much of it one sale uses.') }}</span></span>
            </label>
            <div class="mt-3 {{ $uses }}" data-shared-stock-fields>
                <label for="stock_unit" class="block text-sm font-medium text-gray-700">{{ __('The stock is counted in') }}</label>
                <select id="stock_unit" name="stock_unit" class="{{ $small }} mt-1 sm:w-56">
                    @foreach(\App\Support\StockUnits::options() as $unit => $unitName)
                        <option value="{{ $unit }}" @selected(old('stock_unit', $product->stock_unit ?: 'piece') === $unit)>{{ $unitName }}</option>
                    @endforeach
                </select>
                <p class="mt-1 text-xs text-gray-600">{{ __('For a weight shoppers type themselves, add one more option (for example "Other amount"), set "Uses" to the step (50 for every 50 g), give it the price of one step, and tick "Shoppers type the amount". "Smallest amount" is the least they can buy.') }}</p>
                <p class="mt-1 text-xs text-gray-600">{{ __('Type the stock in this unit in the "Stock" box above (2 kg is 2000 grams). In each row below, "Uses" is how many of the unit one sale of that option takes.') }}</p>
                @error('stock_unit')<p class="mt-1 text-xs text-red-600">{{ $message }}</p>@enderror
            </div>
        </div>

        @error('variants')<p class="text-sm text-red-600">{{ $message }}</p>@enderror

        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-xs font-medium uppercase tracking-wider text-gray-500">
                    <tr>
                        <th class="px-2 py-2 text-start">{{ __('Variant') }}</th>
                        <th class="px-2 py-2 text-start">{{ __('SKU') }}</th>
                        <th class="px-2 py-2 text-start">{{ __('Price') }}</th>
                        <th class="px-2 py-2 text-start {{ $uses }}" data-uses-cell>{{ __('Uses') }}</th>
                        <th class="px-2 py-2 text-start {{ $own }}" data-own-stock-cell>{{ __('Stock') }}</th>
                        <th class="px-2 py-2 text-start {{ $own }}" data-own-stock-cell>{{ __('Low-stock alert at') }}</th>
                        <th class="px-2 py-2 text-start">{{ __('Image') }}</th>
                        <th class="px-2 py-2 text-start">{{ __('Active') }}</th>
                        <th class="px-2 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-200" data-variant-rows data-product-sku-input="sku">
                    @foreach($rows as $i => $row)
                        @php $attrs = json_decode((string) ($row['attributes'] ?? '{}'), true) ?: []; @endphp
                        <tr data-variant-row data-attributes="{{ json_encode($attrs) }}" class="{{ ! empty($row['remove']) ? 'opacity-50' : '' }}">
                            <td class="px-2 py-2 align-top">
                                @if(! empty($row['id']))<input type="hidden" name="variants[{{ $i }}][id]" value="{{ $row['id'] }}"><input type="hidden" name="original[variants][{{ $row['id'] }}]" value="{{ old('original.variants.'.$row['id'], $row['stock_quantity'] ?? 0) }}">@endif
                                <input type="hidden" name="variants[{{ $i }}][attributes]" value="{{ json_encode($attrs) }}" data-variant-attributes>
                                <span class="font-medium text-gray-900" data-variant-label>{{ implode(' / ', array_map(fn ($k, $v) => __($k).': '.$v, array_keys($attrs), $attrs)) }}</span>
                                @if(! empty($row['has_orders']))<span class="block text-xs text-gray-500">{{ __('Has orders: removing deactivates it.') }}</span>@endif
                                @error("variants.$i.attributes")<span class="block text-xs text-red-600">{{ $message }}</span>@enderror
                                @error("variants.$i.id")<span class="block text-xs text-red-600">{{ $message }}</span>@enderror
                            </td>
                            <td class="px-2 py-2 align-top">
                                <input type="text" name="variants[{{ $i }}][sku]" value="{{ $row['sku'] ?? '' }}" required class="{{ $small }} min-w-[8rem]" dir="ltr">
                                @error("variants.$i.sku")<span class="block text-xs text-red-600">{{ $message }}</span>@enderror
                            </td>
                            <td class="px-2 py-2 align-top">
                                <input type="number" name="variants[{{ $i }}][price]" value="{{ $row['price'] ?? '' }}" step="0.01" min="0.01" placeholder="{{ __('Product price') }}" class="{{ $small }} min-w-[7rem]" dir="ltr">
                                @error("variants.$i.price")<span class="block text-xs text-red-600">{{ $message }}</span>@enderror
                                <label class="mt-2 flex items-center gap-1.5 text-xs text-gray-700">
                                    <input type="hidden" name="variants[{{ $i }}][wholesale]" value="0">
                                    <input type="checkbox" name="variants[{{ $i }}][wholesale]" value="1" data-wholesale class="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500" @checked(! empty($row['wholesale']))>
                                    {{ __('Wholesale') }}
                                </label>
                                <label class="mt-1 block text-xs text-gray-600" data-min-quantity-box>{{ __('Sold from (quantity)') }}
                                    <input type="number" name="variants[{{ $i }}][min_quantity]" value="{{ $row['min_quantity'] ?? '' }}" min="1" max="999" placeholder="1" class="{{ $small }} mt-0.5 w-20" dir="ltr" data-min-quantity>
                                </label>

                                <details class="mt-2 text-xs text-gray-700" data-price-tiers @if(! empty($row['price_tiers'])) open @endif>
                                    <summary class="cursor-pointer text-primary-700">{{ __('Quantity prices') }}</summary>
                                    <div class="mt-1 space-y-1">
                                        <div class="flex items-center gap-1">
                                            <span class="shrink-0">{{ __('From') }}</span>
                                            <input type="number" name="variants[{{ $i }}][price_tiers][0][min_qty]" value="{{ $row['price_tiers'][0]['min_qty'] ?? '' }}" min="2" max="999" aria-label="{{ __('From quantity') }}" class="{{ $small }} w-16" dir="ltr">
                                            <span class="shrink-0">{{ __('MVR') }}</span>
                                            <input type="number" name="variants[{{ $i }}][price_tiers][0][price]" value="{{ $row['price_tiers'][0]['price'] ?? '' }}" step="0.01" min="0.01" aria-label="{{ __('Price each') }}" class="{{ $small }} w-24" dir="ltr">
                                        </div>
                                        <div class="flex items-center gap-1">
                                            <span class="shrink-0">{{ __('From') }}</span>
                                            <input type="number" name="variants[{{ $i }}][price_tiers][1][min_qty]" value="{{ $row['price_tiers'][1]['min_qty'] ?? '' }}" min="2" max="999" aria-label="{{ __('From quantity') }}" class="{{ $small }} w-16" dir="ltr">
                                            <span class="shrink-0">{{ __('MVR') }}</span>
                                            <input type="number" name="variants[{{ $i }}][price_tiers][1][price]" value="{{ $row['price_tiers'][1]['price'] ?? '' }}" step="0.01" min="0.01" aria-label="{{ __('Price each') }}" class="{{ $small }} w-24" dir="ltr">
                                        </div>
                                        <div class="flex items-center gap-1">
                                            <span class="shrink-0">{{ __('From') }}</span>
                                            <input type="number" name="variants[{{ $i }}][price_tiers][2][min_qty]" value="{{ $row['price_tiers'][2]['min_qty'] ?? '' }}" min="2" max="999" aria-label="{{ __('From quantity') }}" class="{{ $small }} w-16" dir="ltr">
                                            <span class="shrink-0">{{ __('MVR') }}</span>
                                            <input type="number" name="variants[{{ $i }}][price_tiers][2][price]" value="{{ $row['price_tiers'][2]['price'] ?? '' }}" step="0.01" min="0.01" aria-label="{{ __('Price each') }}" class="{{ $small }} w-24" dir="ltr">
                                        </div>
                                    </div>
                                </details>
                                @error("variants.$i.min_quantity")<span class="block text-xs text-red-600">{{ $message }}</span>@enderror
                            </td>
                            <td class="px-2 py-2 align-top {{ $uses }}" data-uses-cell>
                                <input type="number" name="variants[{{ $i }}][units]" aria-label="{{ __('Uses') }}" value="{{ $row['units'] ?? '' }}" min="1" max="{{ \App\Support\StockUnits::MAX_UNITS }}" placeholder="1" class="{{ $small }} w-24" dir="ltr" data-uses-input @disabled(! $sharedStock)>
                                <span class="mt-1 block text-xs font-medium text-primary-800" data-per-large></span>

                                <label class="mt-2 flex items-start gap-1.5 text-xs text-gray-700" data-typed-box>
                                    <input type="hidden" name="variants[{{ $i }}][typed_amount]" value="0" data-uses-input @disabled(! $sharedStock)>
                                    <input type="checkbox" name="variants[{{ $i }}][typed_amount]" value="1" data-typed-amount data-uses-input class="mt-0.5 h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500" @checked(! empty($row['typed_amount'])) @disabled(! $sharedStock)>
                                    <span>{{ __('Shoppers type the amount, in steps of this') }}</span>
                                </label>
                                <label class="mt-1 block text-xs text-gray-600" data-typed-smallest-box>{{ __('Smallest amount') }}
                                    <input type="number" name="variants[{{ $i }}][smallest]" aria-label="{{ __('Smallest amount') }}" value="{{ $row['smallest'] ?? '' }}" min="1" placeholder="{{ __('Smallest amount') }}" class="{{ $small }} mt-1 w-28" dir="ltr" data-uses-input data-typed-smallest @disabled(! $sharedStock)>
                                </label>
                                @error("variants.$i.units")<span class="block text-xs text-red-600">{{ $message }}</span>@enderror
                                @error("variants.$i.smallest")<span class="block text-xs text-red-600">{{ $message }}</span>@enderror
                            </td>
                            <td class="px-2 py-2 align-top {{ $own }}" data-own-stock-cell>
                                @php $followsItem = ! empty($row['id']) ? ($bizLinked[$product->id.':'.(int) $row['id']] ?? null) : null; @endphp
                                <input type="number" name="variants[{{ $i }}][stock_quantity]" aria-label="{{ __('Stock') }}" value="{{ $row['stock_quantity'] ?? 0 }}" min="0" required @readonly($followsItem !== null) @if($followsItem !== null) data-follows-item @endif class="{{ $small }} w-20 {{ $followsItem !== null ? 'bg-gray-100' : '' }}" dir="ltr">
                                @if($followsItem !== null)<a href="{{ route('seller.business.items.show', $followsItem) }}" class="block text-xs text-primary-700 underline">{{ __('Set by Business tools stock') }}</a>@endif
                                @error("variants.$i.stock_quantity")<span class="block text-xs text-red-600">{{ $message }}</span>@enderror
                            </td>
                            <td class="px-2 py-2 align-top {{ $own }}" data-own-stock-cell>
                                <input type="number" name="variants[{{ $i }}][low_stock_threshold]" aria-label="{{ __('Low-stock alert at') }}" value="{{ $row['low_stock_threshold'] ?? '' }}" min="0" placeholder="{{ old('reorder_point', $product->reorder_point ?? 5) }}" class="{{ $small }} w-20" dir="ltr">
                            </td>
                            <td class="px-2 py-2 align-top">
                                @if(! empty($row['image_url']))<img src="{{ $row['image_url'] }}" alt="" class="mb-1 h-10 w-10 rounded object-cover">@endif
                                @if(! empty($row['staged_image']))<input type="hidden" name="variants[{{ $i }}][staged_image]" value="{{ $row['staged_image'] }}">@endif
                                <input type="file" name="variants[{{ $i }}][image]" accept="image/jpeg,image/png,image/gif" class="block w-36 text-xs text-gray-700">
                                @error("variants.$i.image")<span class="block text-xs text-red-600">{{ $message }}</span>@enderror
                            </td>
                            <td class="px-2 py-2 align-top">
                                <input type="hidden" name="variants[{{ $i }}][is_active]" value="0">
                                <input type="checkbox" name="variants[{{ $i }}][is_active]" value="1" class="rounded border-gray-300 text-primary-600 focus:ring-primary-500" @checked(! array_key_exists('is_active', $row) || $row['is_active'])>
                            </td>
                            <td class="px-2 py-2 align-top text-end whitespace-nowrap">
                                <label class="inline-flex items-center gap-1 text-xs text-red-600">
                                    <input type="checkbox" name="variants[{{ $i }}][remove]" value="1" data-variant-remove class="rounded border-gray-300 text-red-600 focus:ring-red-500" @checked(! empty($row['remove']))>
                                    {{ __('Remove') }}
                                </label>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p data-no-variants class="px-2 py-4 text-sm text-gray-500 {{ count($rows) ? 'hidden' : '' }}">{{ __('No variants yet. Add option types above and generate the combinations.') }}</p>
        </div>
    </div>

    <template data-variant-template>
        <tr data-variant-row data-attributes="">
            <td class="px-2 py-2 align-top">
                <input type="hidden" name="variants[__I__][attributes]" value="" data-variant-attributes>
                <span class="font-medium text-gray-900" data-variant-label></span>
            </td>
            <td class="px-2 py-2 align-top"><input type="text" name="variants[__I__][sku]" value="" required class="{{ $small }} min-w-[8rem]" dir="ltr"></td>
            <td class="px-2 py-2 align-top"><input type="number" name="variants[__I__][price]" value="" step="0.01" min="0.01" placeholder="{{ __('Product price') }}" class="{{ $small }} min-w-[7rem]" dir="ltr">
                                <label class="mt-2 flex items-center gap-1.5 text-xs text-gray-700">
                                    <input type="hidden" name="variants[__I__][wholesale]" value="0">
                                    <input type="checkbox" name="variants[__I__][wholesale]" value="1" data-wholesale class="h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500">
                                    {{ __('Wholesale') }}
                                </label>
                                <label class="mt-1 block text-xs text-gray-600" data-min-quantity-box>{{ __('Sold from (quantity)') }}
                                    <input type="number" name="variants[__I__][min_quantity]" value="" min="1" max="999" placeholder="1" class="{{ $small }} mt-0.5 w-20" dir="ltr" data-min-quantity>
                                </label>
                                <details class="mt-2 text-xs text-gray-700" data-price-tiers>
                                    <summary class="cursor-pointer text-primary-700">{{ __('Quantity prices') }}</summary>
                                    <div class="mt-1 space-y-1">
                                        <div class="flex items-center gap-1">
                                            <span class="shrink-0">{{ __('From') }}</span>
                                            <input type="number" name="variants[__I__][price_tiers][0][min_qty]" value="" min="2" max="999" aria-label="{{ __('From quantity') }}" class="{{ $small }} w-16" dir="ltr">
                                            <span class="shrink-0">{{ __('MVR') }}</span>
                                            <input type="number" name="variants[__I__][price_tiers][0][price]" value="" step="0.01" min="0.01" aria-label="{{ __('Price each') }}" class="{{ $small }} w-24" dir="ltr">
                                        </div>
                                        <div class="flex items-center gap-1">
                                            <span class="shrink-0">{{ __('From') }}</span>
                                            <input type="number" name="variants[__I__][price_tiers][1][min_qty]" value="" min="2" max="999" aria-label="{{ __('From quantity') }}" class="{{ $small }} w-16" dir="ltr">
                                            <span class="shrink-0">{{ __('MVR') }}</span>
                                            <input type="number" name="variants[__I__][price_tiers][1][price]" value="" step="0.01" min="0.01" aria-label="{{ __('Price each') }}" class="{{ $small }} w-24" dir="ltr">
                                        </div>
                                        <div class="flex items-center gap-1">
                                            <span class="shrink-0">{{ __('From') }}</span>
                                            <input type="number" name="variants[__I__][price_tiers][2][min_qty]" value="" min="2" max="999" aria-label="{{ __('From quantity') }}" class="{{ $small }} w-16" dir="ltr">
                                            <span class="shrink-0">{{ __('MVR') }}</span>
                                            <input type="number" name="variants[__I__][price_tiers][2][price]" value="" step="0.01" min="0.01" aria-label="{{ __('Price each') }}" class="{{ $small }} w-24" dir="ltr">
                                        </div>
                                    </div>
                                </details>
            </td>
            <td class="px-2 py-2 align-top hidden" data-uses-cell><input type="number" name="variants[__I__][units]" aria-label="{{ __('Uses') }}" value="" min="1" max="{{ \App\Support\StockUnits::MAX_UNITS }}" placeholder="1" class="{{ $small }} w-24" dir="ltr" data-uses-input disabled>
                                <span class="mt-1 block text-xs font-medium text-primary-800" data-per-large></span>
                                <label class="mt-2 flex items-start gap-1.5 text-xs text-gray-700" data-typed-box>
                                    <input type="hidden" name="variants[__I__][typed_amount]" value="0" data-uses-input disabled>
                                    <input type="checkbox" name="variants[__I__][typed_amount]" value="1" data-typed-amount data-uses-input class="mt-0.5 h-4 w-4 rounded border-gray-300 text-primary-600 focus:ring-primary-500" disabled>
                                    <span>{{ __('Shoppers type the amount, in steps of this') }}</span>
                                </label>
                                <label class="mt-1 block text-xs text-gray-600" data-typed-smallest-box>{{ __('Smallest amount') }}
                                    <input type="number" name="variants[__I__][smallest]" aria-label="{{ __('Smallest amount') }}" value="" min="1" placeholder="{{ __('Smallest amount') }}" class="{{ $small }} mt-1 w-28" dir="ltr" data-uses-input data-typed-smallest disabled>
                                </label>
            </td>
            <td class="px-2 py-2 align-top" data-own-stock-cell><input type="number" name="variants[__I__][stock_quantity]" aria-label="{{ __('Stock') }}" value="0" min="0" required class="{{ $small }} w-20" dir="ltr"></td>
            <td class="px-2 py-2 align-top" data-own-stock-cell><input type="number" name="variants[__I__][low_stock_threshold]" aria-label="{{ __('Low-stock alert at') }}" value="" min="0" class="{{ $small }} w-20" dir="ltr"></td>
            <td class="px-2 py-2 align-top"><input type="file" name="variants[__I__][image]" accept="image/jpeg,image/png,image/gif" class="block w-36 text-xs text-gray-700"></td>
            <td class="px-2 py-2 align-top">
                <input type="hidden" name="variants[__I__][is_active]" value="0">
                <input type="checkbox" name="variants[__I__][is_active]" value="1" checked class="rounded border-gray-300 text-primary-600 focus:ring-primary-500">
            </td>
            <td class="px-2 py-2 align-top text-end whitespace-nowrap">
                <button type="button" data-variant-delete class="text-xs font-medium text-red-600 hover:text-red-700">{{ __('Remove') }}</button>
            </td>
        </tr>
    </template>
</section>
