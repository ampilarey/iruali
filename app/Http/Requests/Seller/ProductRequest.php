<?php

namespace App\Http\Requests\Seller;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * A shop's product form: the product's own fields plus its variants table.
 *
 * Variant rows arrive as variants[n][sku|price|stock_quantity|low_stock_threshold|is_active|image|id|remove]
 * with variants[n][attributes] a JSON object such as {"Size":"M","Colour":"Blue"}.
 */
class ProductRequest extends FormRequest
{
    public const MAX_OPTION_TYPES = 3;

    public const MAX_VARIANTS = 100;

    public function authorize(): bool
    {
        return $this->user() !== null; // ownership is checked by the controller
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['has_variants' => $this->boolean('has_variants')]);

        // No SKU typed: make one (Product::generateSku()), so a shop never has to invent codes
        if (trim((string) $this->input('sku')) === '') {
            $this->merge(['sku' => Product::generateSku(\App\Support\CurrentShop::get()->shopName())]);
        }

        // Pre-orders and "coming soon" are for the shops an admin allowed each of them (User::allowsPreorders(),
        // allowsComingSoon()); another shop's form has no such fieldset, and one sent anyway is ignored
        $shop = \App\Support\CurrentShop::get();
        if (! $shop->allowsPreorders()) {
            $this->offsetUnset('preorder_form');
            $this->merge(['preorder_enabled' => 0]);
        }
        if ($this->boolean('has_variants') && $this->boolean('shared_stock')) {
            $this->merge(['preorder_enabled' => 0]); // one shared stock takes no pre-orders (App\Support\StockUnits)
        }
        if (! $shop->allowsComingSoon()) {
            $this->offsetUnset('coming_soon_form');
            $this->merge(['coming_soon' => 0]);
        }
    }

    public function rules(): array
    {
        /** @var Product|null $product */
        $product = $this->route('product');

        return [
            'name_en' => 'required|string|max:255',
            'name_dv' => 'nullable|string|max:255',
            'description_en' => 'nullable|string|max:5000',
            'description_dv' => 'nullable|string|max:5000',
            'sku' => ['required', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($product?->id)],
            'category_id' => ['required', 'integer', function (string $attribute, mixed $value, \Closure $fail) {
                if (\App\Support\CategoryOptions::label((int) $value) === null) {
                    $fail(__('Choose a category.'));
                }
            }],
            'price' => 'required|numeric|min:0|max:999999.99',
            'compare_price' => 'nullable|numeric|min:0|max:999999.99|gt:price',
            'flash_sale_ends_at' => 'nullable|date|after:now',
            'has_variants' => 'boolean',
            // With variants the product's stock is the sum of theirs, so the field is not submitted
            // Options that share one stock (App\Support\StockUnits): the product keeps the stock, in stock_unit
            'shared_stock' => ['nullable', 'boolean'],
            'stock_unit' => ['nullable', 'required_if:shared_stock,1', \Illuminate\Validation\Rule::in(\App\Support\StockUnits::UNITS)],
            'stock_quantity' => [\Illuminate\Validation\Rule::excludeIf(fn () => $this->boolean('has_variants') && ! $this->boolean('shared_stock')), 'required', 'integer', 'min:0', 'max:'.($this->sharesStock() ? 99999999 : 999999)],
            'reorder_point' => 'nullable|integer|min:0|max:999999',
            // The stock numbers as the form showed them when it opened (StockEdits)
            'stock_token' => ['nullable', 'uuid'],
            'original.products.*' => 'nullable|integer|min:0|max:999999',
            'original.variants.*' => 'nullable|integer|min:0|max:999999',
            'brand' => 'nullable|string|max:120',
            // Specifications (App\Support\ProductSpecs): rows of label and value; empty rows are dropped
            'specs' => ['nullable', 'array', 'max:60'],
            'specs.*.label' => ['nullable', 'string', 'max:'.\App\Support\ProductSpecs::MAX_LABEL],
            'specs.*.value' => ['nullable', 'string', 'max:'.\App\Support\ProductSpecs::MAX_VALUE],
            // Key points and what is in the box (App\Support\ProductLists), English and Dhivehi
            'highlights' => ['nullable', 'array'],
            'highlights.*' => ['nullable', 'array', 'max:30'],
            'highlights.*.*' => ['nullable', 'string', 'max:'.\App\Support\ProductLists::HIGHLIGHTS['length']],
            'in_the_box' => ['nullable', 'array'],
            'in_the_box.*' => ['nullable', 'array', 'max:40'],
            'in_the_box.*.*' => ['nullable', 'string', 'max:'.\App\Support\ProductLists::IN_THE_BOX['length']],
            'weight' => 'nullable|numeric|min:0|max:999.99',
            // Bulk quotes: the smallest quantity a customer can ask a quote for (empty: the default)
            'quote_min_quantity' => 'nullable|integer|min:2|max:'.\App\Services\QuoteService::MAX_QUANTITY,
            // Bulky items: added to the delivery fee per unit delivered, never waived by free delivery
            'delivery_surcharge' => 'nullable|numeric|min:0|max:99999.99',
            'main_image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            // More photos after the main one (ProductEditService::MAX_GALLERY in all); gallery_form says the section was sent
            'gallery_form' => ['nullable', 'boolean'],
            'more_images' => ['nullable', 'array', 'max:'.\App\Services\ProductEditService::MAX_GALLERY],
            'more_images.*' => 'image|mimes:jpeg,png,jpg,gif|max:2048',
            'gallery_remove' => ['nullable', 'array', 'max:50'],
            'gallery_remove.*' => ['string', 'max:255'],
            'video_url' => ['nullable', 'string', 'max:500', new \App\Rules\ProductVideoUrl],
            // Up to three more videos after the first (App\Support\ProductVideo::MAX_EXTRA)
            'extra_video_urls' => ['nullable', 'array', 'max:'.\App\Support\ProductVideo::MAX_EXTRA],
            'extra_video_urls.*' => ['nullable', 'string', 'max:500', new \App\Rules\ProductVideoUrl],
            // "Goes well with": the shop's own products (App\Support\ProductAccessories); accessories_form says the section was sent
            'accessories_form' => ['nullable', 'boolean'],
            'accessories' => ['nullable', 'array', 'max:'.\App\Support\ProductAccessories::MAX],
            'accessories.*' => ['integer'],

            'variants' => ['exclude_if:has_variants,false', 'required', 'array', 'min:1', 'max:'.self::MAX_VARIANTS],
            'variants.*.id' => 'nullable|integer',
            'variants.*.remove' => 'nullable|boolean',
            'variants.*.attributes' => ['required', 'string', 'max:1000', 'json'],
            'variants.*.sku' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'variants.*.price' => 'nullable|numeric|min:0.01|max:999999.99',
            'variants.*.stock_quantity' => [\Illuminate\Validation\Rule::excludeIf(fn () => $this->sharesStock()), 'required', 'integer', 'min:0', 'max:999999'],
            'variants.*.typed_amount' => 'nullable|boolean',
            // Wholesale options (a box, a carton) and the fewest of an option one order may hold
            'variants.*.wholesale' => 'nullable|boolean',
            // Quantity prices (App\Support\QuantityPrices): on a variant, or on a product without variants (quantity_form says the fieldset was sent)
            'variants.*.price_tiers' => 'nullable|array|max:'.\App\Support\QuantityPrices::MAX_STEPS,
            'variants.*.price_tiers.*.min_qty' => 'nullable|integer|min:2|max:999',
            'variants.*.price_tiers.*.price' => 'nullable|numeric|min:0.01|max:999999.99',
            'quantity_form' => 'nullable|boolean',
            'wholesale' => 'nullable|boolean',
            'min_quantity' => 'nullable|integer|min:1|max:999',
            'quantity_prices' => 'nullable|array|max:'.\App\Support\QuantityPrices::MAX_STEPS,
            'quantity_prices.*.min_qty' => 'nullable|integer|min:2|max:999',
            'quantity_prices.*.price' => 'nullable|numeric|min:0.01|max:999999.99',
            'variants.*.min_quantity' => 'nullable|integer|min:1|max:999',
            'variants.*.smallest' => 'nullable|integer|min:1|max:'.\App\Support\StockUnits::MAX_UNITS,
            'variants.*.units' => [\Illuminate\Validation\Rule::excludeIf(fn () => ! $this->sharesStock()), 'required', 'integer', 'min:1', 'max:'.\App\Support\StockUnits::MAX_UNITS],
            'variants.*.low_stock_threshold' => 'nullable|integer|min:0|max:999999',
            'variants.*.is_active' => 'nullable|boolean',
            'variants.*.image' => 'nullable|image|mimes:jpeg,png,jpg,gif|max:2048',
            // An image uploaded with an edit still waiting for review, sent back by the form (ProductReviewService keeps only that edit's own files)
            'variants.*.staged_image' => 'nullable|string|max:255',
        ] + \App\Services\MultiBuyService::formRules()
          + \App\Services\PreorderService::formRules()
          + \App\Services\ComingSoonService::formRules();
    }

    public function attributes(): array
    {
        return [
            'variants.*.sku' => __('variant SKU'),
            'variants.*.price' => __('variant price'),
            'variants.*.stock_quantity' => __('variant stock'),
            'variants.*.units' => __('amount the option uses'),
            'variants.*.attributes' => __('variant options'),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(fn (Validator $validator) => app(\App\Services\MultiBuyService::class)->validateForm($validator, \App\Support\CurrentShop::get(), (array) $this->input('multibuy', [])));
        $validator->after(function (Validator $validator) {
            if (! $this->boolean('has_variants')) {
                return;
            }

            /** @var Product|null $product */
            $product = $this->route('product');
            $rows = collect($this->input('variants', []))->filter(fn ($row) => empty($row['remove']));
            // One option at most whose amount the shopper types, and only for a stock counted by weight or volume
            $typed = $rows->filter(fn ($row) => ! empty($row['typed_amount']));
            if ($this->sharesStock() && $typed->count() > 1) {
                $validator->errors()->add('variants', __('Only one option can be the one whose amount shoppers type.'));
            }
            if ($this->sharesStock() && $typed->isNotEmpty() && $this->input('stock_unit') === 'piece') {
                $validator->errors()->add('variants', __('Shoppers can type an amount only when the stock is counted in grams or millilitres.'));
            }
            $seen = [];

            foreach ($rows as $index => $row) {
                $line = $index + 1;
                $attributes = json_decode((string) ($row['attributes'] ?? ''), true);
                if (! is_array($attributes) || $attributes === [] || count($attributes) > self::MAX_OPTION_TYPES) {
                    $validator->errors()->add("variants.$index.attributes", __('Variant :n needs between 1 and 3 options.', ['n' => $line]));

                    continue;
                }
                foreach ($attributes as $key => $value) {
                    if (! is_string($key) || trim($key) === '' || mb_strlen($key) > 50 || ! is_scalar($value) || trim((string) $value) === '' || mb_strlen((string) $value) > 100) {
                        $validator->errors()->add("variants.$index.attributes", __('Variant :n has an invalid option.', ['n' => $line]));

                        continue 2;
                    }
                }
                $combo = json_encode(array_map(fn ($v) => mb_strtolower(trim((string) $v)), $attributes));
                if (isset($seen[$combo])) {
                    $validator->errors()->add("variants.$index.attributes", __('Variant :n repeats the combination of variant :other.', ['n' => $line, 'other' => $seen[$combo]]));
                }
                $seen[$combo] = $line;

                // SKUs are unique across the whole marketplace, like product SKUs
                $sku = (string) ($row['sku'] ?? '');
                $id = (int) ($row['id'] ?? 0);
                $taken = ProductVariant::where('sku', $sku)->when($id, fn ($q) => $q->whereKeyNot($id))->exists()
                    || Product::withTrashed()->where('sku', $sku)->exists();
                if ($taken) {
                    $validator->errors()->add("variants.$index.sku", __('The SKU ":sku" is already in use.', ['sku' => $sku]));
                }
                if ($id && $product && ! $product->variants()->whereKey($id)->exists()) {
                    $validator->errors()->add("variants.$index.id", __('Variant :n does not belong to this product.', ['n' => $line]));
                }
            }

            if ($rows->isEmpty()) {
                $validator->errors()->add('variants', __('Add at least one variant, or turn variants off.'));
            }
        });
    }

    /** The form asks for options that share one stock (only with variants on). */
    public function sharesStock(): bool
    {
        return $this->boolean('has_variants') && $this->boolean('shared_stock');
    }

    /**
     * The product's own columns from the validated input.
     */
    public function productAttributes(): array
    {
        $data = $this->validated();

        $attributes = [
            'name' => array_filter(['en' => $data['name_en'], 'dv' => $data['name_dv'] ?? null]),
            'description' => array_filter(['en' => $data['description_en'] ?? null, 'dv' => $data['description_dv'] ?? null]),
            'sku' => $data['sku'],
            'category_id' => $data['category_id'],
            'price' => $data['price'],
            'compare_price' => $data['compare_price'] ?? null,
            'flash_sale_ends_at' => ! empty($data['compare_price']) ? ($data['flash_sale_ends_at'] ?? null) : null,
            'has_variants' => (bool) ($data['has_variants'] ?? false),
            'shared_stock' => $this->sharesStock(),
            'stock_unit' => $this->sharesStock() ? ($data['stock_unit'] ?? null) : null,
            'reorder_point' => $data['reorder_point'] ?? 5,
            'brand' => $data['brand'] ?? null,
            'weight' => $data['weight'] ?? null,
            'specs' => \App\Support\ProductSpecs::clean($data['specs'] ?? []),
            'highlights' => \App\Support\ProductLists::clean($data['highlights'] ?? [], \App\Support\ProductLists::HIGHLIGHTS),
            'in_the_box' => \App\Support\ProductLists::clean($data['in_the_box'] ?? [], \App\Support\ProductLists::IN_THE_BOX),
        ];

        if (array_key_exists('stock_quantity', $data)) {
            $attributes['stock_quantity'] = $data['stock_quantity'];
        }
        // Wholesale, the minimum quantity and quantity prices of a product without variants (a variant has its own);
        // only when the form sent the fieldset, so another form leaves them as they were
        if ($this->boolean('quantity_form')) {
            $plain = ! $attributes['has_variants'];
            $attributes['wholesale'] = $plain && ! empty($data['wholesale']);
            $attributes['min_quantity'] = $plain && (int) ($data['min_quantity'] ?? 0) > 1 ? (int) $data['min_quantity'] : null;
            $attributes['wholesale_pricing'] = $plain && ($steps = \App\Support\QuantityPrices::clean($data['quantity_prices'] ?? [])) !== [] ? $steps : null;
        }
        // Only when the form sent it, so a form without the field leaves the charge as it was
        if (array_key_exists('delivery_surcharge', $data)) {
            $attributes['delivery_surcharge'] = round((float) ($data['delivery_surcharge'] ?? 0), 2);
        }

        return $attributes;
    }

    /**
     * The variant rows to sync (empty when variants are off).
     */
    public function variantRows(): array
    {
        return $this->boolean('has_variants') ? array_values($this->validated()['variants'] ?? []) : [];
    }

    /**
     * The accessories the form asks for, or null when the form had no such section (nothing changes then).
     *
     * @return list<int>|null
     */
    public function accessoryIds(): ?array
    {
        $data = $this->validated();
        if (empty($data['accessories_form'])) {
            return null;
        }
        $product = $this->route('product');

        return \App\Support\ProductAccessories::clean($data['accessories'] ?? [], (int) \App\Support\CurrentShop::id(), $product instanceof Product ? (int) $product->id : null);
    }

    /**
     * The video columns from the form's video link (both null when it was emptied), or nothing
     * when the form did not send the field, so the video stays as it was.
     *
     * extra_videos (when the form sent them) are the videos after the first.
     *
     * @return array<string, mixed>
     */
    public function videoAttributes(): array
    {
        $data = $this->validated();
        $out = [];
        if (array_key_exists('video_url', $data)) {
            $video = \App\Support\ProductVideo::parse($data['video_url']);
            $out = ['video_provider' => $video?->provider, 'video_id' => $video?->id];
        }
        if (array_key_exists('extra_video_urls', $data)) {
            $extras = [];
            foreach ((array) $data['extra_video_urls'] as $url) {
                $video = \App\Support\ProductVideo::parse(is_string($url) ? $url : null);
                if ($video && ! in_array($video, $extras, false)) {
                    $extras[] = $video;
                }
            }
            // No first video but more given: the first of them becomes the main one. One equal to the main is left out.
            if (array_key_exists('video_url', $data) && $out['video_provider'] === null && $extras !== []) {
                $first = array_shift($extras);
                $out = ['video_provider' => $first->provider, 'video_id' => $first->id];
            }
            $extras = array_values(array_filter($extras, fn ($v) => ! (($out['video_provider'] ?? null) === $v->provider && ($out['video_id'] ?? null) === $v->id)));
            $out['extra_videos'] = \App\Support\ProductVideo::toList(array_slice($extras, 0, \App\Support\ProductVideo::MAX_EXTRA));
        }

        return $out;
    }

    /**
     * Messages for the "Pre-order" fieldset.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return \App\Services\PreorderService::formMessages() + \App\Services\ComingSoonService::formMessages();
    }

    /**
     * The "Coming soon" fieldset's columns, or nothing when the form did not have it
     * (ComingSoonService::attributesFromForm()).
     *
     * @return array{coming_soon?: bool, available_on?: ?string}
     */
    public function comingSoonAttributes(): array
    {
        return app(\App\Services\ComingSoonService::class)->attributesFromForm($this->validated());
    }

    /**
     * The pre-order columns from the form's "Pre-order" fieldset, or nothing when the form did not
     * have it (PreorderService::attributesFromForm()).
     *
     * @return array<string, mixed>
     */
    public function preorderAttributes(): array
    {
        return app(\App\Services\PreorderService::class)->attributesFromForm($this->validated());
    }

    /**
     * The "Bulk quotes" fieldset's minimum quantity (null for the default), or nothing when the
     * form did not send the field, so it stays as it was.
     *
     * @return array{quote_min_quantity?: int|null}
     */
    public function quoteAttributes(): array
    {
        $data = $this->validated();
        if (! array_key_exists('quote_min_quantity', $data)) {
            return [];
        }

        return ['quote_min_quantity' => filled($data['quote_min_quantity']) ? (int) $data['quote_min_quantity'] : null];
    }
}
