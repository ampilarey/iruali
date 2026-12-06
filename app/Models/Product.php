<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Translatable\HasTranslations;

/**
 * Translatable columns (HasTranslations) read as the text in the current language and can be
 * written either as that text or as an array of locale => text.
 *
 * @property-read string $name
 * @property-write string|array<string, string|null> $name
 * @property-read string|null $description
 * @property-write string|array<string, string|null>|null $description
 */
class Product extends Model
{
    use HasFactory, HasTranslations, SoftDeletes;

    public $translatable = ['name', 'description'];

    protected $fillable = [
        'name',
        'description',
        'search_text',
        'sku',
        'slug',
        'category_id',
        'seller_id',
        'price',
        'compare_price',
        'stock_quantity',
        'has_variants',
        'shared_stock',
        'stock_unit',
        'wholesale',
        'min_quantity',
        'reorder_point',
        'is_active',
        'approved_at',
        'is_featured',
        'is_sponsored',
        'sponsored_until',
        'main_image',
        'images',
        'tags',
        'brand',
        'brand_id',
        'model',
        'weight',
        'dimensions',
        'requires_shipping',
        'is_digital',
        'digital_file',
        'wholesale_pricing',
        'meta_title',
        'meta_description',
        'flash_sale_ends_at',
        'delivery_surcharge',
        'specs', // App\Support\ProductSpecs
        'highlights', 'in_the_box', // App\Support\ProductLists
        'extra_videos', // App\Support\ProductVideo::extrasFromProduct()
    ];

    protected $casts = [
        'name' => 'array',
        'description' => 'array',
        'images' => 'array',
        'tags' => 'array',
        'specs' => 'array',
        'highlights' => 'array',
        'in_the_box' => 'array',
        'extra_videos' => 'array',
        'wholesale_pricing' => 'array',
        'is_active' => 'boolean',
        'has_variants' => 'boolean',
        'shared_stock' => 'boolean',
        'has_wholesale' => 'boolean',
        'wholesale' => 'boolean',
        'min_quantity' => 'integer',
        'is_featured' => 'boolean',
        'is_sponsored' => 'boolean',
        'sponsored_until' => 'datetime',
        'approved_at' => 'datetime',
        'requires_shipping' => 'boolean',
        'is_digital' => 'boolean',
        'flash_sale_ends_at' => 'datetime',
        'delivery_surcharge' => 'decimal:2',
        // Pre-orders while out of stock (App\Services\PreorderService)
        'preorder_enabled' => 'boolean',
        'preorder_ship_date' => 'date',
        'preorder_lead_days' => 'integer',
        'preorder_limit' => 'integer',
        'preorder_closes_on' => 'date',
        // A booking fee instead of the full price at checkout (App\Services\BookingFeeService)
        'preorder_deposit_value' => 'decimal:2',
        'preorder_confirm_first' => 'boolean',
        'preorder_balance_days' => 'integer',
        'preorder_late_days' => 'integer',
        // Listed before it goes on sale (App\Services\ComingSoonService)
        'coming_soon' => 'boolean',
        'available_on' => 'date',
    ];

    /** @return BelongsTo<Category, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /** @return HasMany<ProductVariant, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class);
    }

    /** @return HasMany<ProductReview, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(ProductReview::class);
    }

    /** @return HasMany<ProductQuestion, $this> */
    public function questions(): HasMany
    {
        return $this->hasMany(ProductQuestion::class);
    }

    /** @return HasMany<ProductImage, $this> */
    public function images(): HasMany
    {
        return $this->hasMany(ProductImage::class);
    }

    /**
     * The customer's item request this product was made for (ItemRequestService): never active, so in
     * no listing or review queue, and only that customer can buy it.
     *
     * @return BelongsTo<ItemRequest, $this>
     */
    public function itemRequest(): BelongsTo
    {
        return $this->belongsTo(ItemRequest::class);
    }

    /** @return HasOne<ProductImage, $this> */
    public function mainImage(): HasOne
    {
        return $this->hasOne(ProductImage::class)->where('is_main', true);
    }

    /** @return BelongsTo<User, $this> */
    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    /**
     * The shared brand record. Named brandModel because products.brand already holds the name
     * as text (search, feeds and filters read that column); BrandService keeps the two in step.
     *
     * @return BelongsTo<Brand, $this>
     */
    public function brandModel(): BelongsTo
    {
        return $this->belongsTo(Brand::class, 'brand_id');
    }

    /**
     * The brand name shoppers see on product cards and in the compare table: the brand's Dhivehi
     * name on Dhivehi pages when it has one, else the name in products.brand. English pages need
     * no query; the listings that show cards eager-load brandModel for the Dhivehi ones.
     */
    public function brandLabel(): ?string
    {
        if (app()->getLocale() === 'dv' && $this->brand_id && filled($nameDv = $this->brandModel?->name_dv)) {
            return $nameDv;
        }

        return filled($this->brand) ? $this->brand : null;
    }

    /** @return BelongsToMany<Island, $this> */
    public function islands(): BelongsToMany
    {
        return $this->belongsToMany(Island::class, 'product_island')
            ->withPivot('stock_quantity', 'reorder_point', 'is_active')
            ->withTimestamps();
    }

    public function getFinalPriceAttribute()
    {
        // A live campaign the shop joined (and an admin approved) beats the list price
        return $this->campaignPrice() ?? $this->sale_price ?? $this->price;
    }

    /**
     * The "was" price shown struck through: sellers set it as compare_price. During a campaign the
     * list price itself is the "was" price when no higher compare price is set.
     */
    public function getWasPriceAttribute(): ?float
    {
        $was = (float) ($this->compare_price ?? 0);
        if ($this->campaignPrice() !== null) {
            $was = max($was, (float) ($this->sale_price ?? $this->price));
        }

        return $was > (float) $this->final_price ? $was : null;
    }

    public function getSavingsAttribute(): float
    {
        return $this->was_price ? round($this->was_price - (float) $this->final_price, 2) : 0.0;
    }

    public function getDiscountPercentageAttribute()
    {
        return $this->was_price ? (int) round($this->savings / $this->was_price * 100) : 0;
    }

    public function getIsOnSaleAttribute()
    {
        return $this->was_price !== null;
    }

    /**
     * When a marked-down price ends, if the seller set an end time (drives the deal countdown).
     * Returns the Carbon instance the flash_sale_ends_at datetime cast gives.
     */
    public function getDealEndsAtAttribute(): ?\Carbon\Carbon
    {
        return $this->is_on_sale && $this->flash_sale_ends_at && $this->flash_sale_ends_at->isFuture() ? $this->flash_sale_ends_at : null;
    }

    public function scopeOnSale($query)
    {
        return $query->whereNotNull('compare_price')->whereColumn('compare_price', '>', 'price');
    }

    public function getIsInStockAttribute()
    {
        return $this->stock_quantity > 0;
    }

    /** Products that only give an order line its seller (gift cards, travel eSIMs): never listed, edited or approved. */
    public const SYSTEM_SLUGS = ['gift-card', 'travel-esim'];

    public function isSystem(): bool
    {
        return in_array($this->slug, self::SYSTEM_SLUGS, true);
    }

    public function scopeNotSystem($query)
    {
        return $query->whereNotIn('slug', self::SYSTEM_SLUGS);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    /** Has an option the shop sells wholesale (a box, a carton): kept in step by syncWholesale(). */
    public function scopeWholesale($query)
    {
        return $query->where('has_wholesale', true);
    }

    public function scopeInStock($query)
    {
        return $query->where('stock_quantity', '>', 0);
    }

    /**
     * Listed but not on sale yet: "coming soon" and its launch day (if any) still ahead.
     */
    public function isComingSoon(): bool
    {
        return (bool) $this->coming_soon && ($this->available_on === null || $this->available_on->isAfter(today()));
    }

    /** Products that are "coming soon" now (isComingSoon()). */
    public function scopeComingSoon($query)
    {
        return $query->where('products.coming_soon', true)
            ->where(fn ($q) => $q->whereNull('products.available_on')->orWhereDate('products.available_on', '>', today()));
    }

    /** Products that can be bought now, as far as "coming soon" goes. */
    public function scopeNotComingSoon($query)
    {
        return $query->where(fn ($q) => $q->where('products.coming_soon', false)
            ->orWhereDate('products.available_on', '<=', today()));
    }

    /**
     * When a pre-order placed today is expected to ship: the shop's date, or "about N days after the
     * order" (preorder_lead_days) counted from today. Null when neither is set.
     */
    public function preorderShipDate(): ?\Carbon\CarbonInterface
    {
        $days = (int) $this->preorder_lead_days;

        return $days > 0 ? today()->addDays($days) : $this->preorder_ship_date;
    }

    /**
     * Days past the expected date after which a pre-order of this product is late: Admin → Inbox
     * lists it, and a booking fee is then refunded in full if the customer cancels.
     */
    public function preorderLateDays(): int
    {
        return (int) $this->preorder_late_days > 0 ? (int) $this->preorder_late_days : \App\Services\PreorderService::LATE_AFTER_DAYS;
    }

    /** Days the customer has to pay the balance once a booking-fee pre-order has arrived. */
    public function preorderBalanceDays(): int
    {
        return (int) $this->preorder_balance_days > 0 ? (int) $this->preorder_balance_days : \App\Services\BookingFeeService::BALANCE_DAYS;
    }

    /** Pre-orders of this product are paid with a booking fee first (App\Services\BookingFeeService). */
    public function hasBookingFee(): bool
    {
        return in_array($this->preorder_deposit_type, \App\Services\BookingFeeService::TYPES, true)
            && (float) $this->preorder_deposit_value > 0;
    }

    /**
     * Pre-orders of this product are paid once the shop confirms it can get the item, in full
     * (App\Services\PreorderConfirmService). Never together with a booking fee.
     */
    public function confirmsFirst(): bool
    {
        return (bool) $this->preorder_confirm_first && ! $this->hasBookingFee();
    }

    /** Days the customer has to pay once the shop confirms a pre-order of this product. */
    public function preorderPayDays(): int
    {
        return (int) $this->preorder_balance_days > 0 ? (int) $this->preorder_balance_days : \App\Services\PreorderConfirmService::PAY_DAYS;
    }

    /**
     * Out of stock and open for pre-orders now, with units left (PreorderService::isPreorderable()
     * in SQL, for listings): switched on, the expected date today or later (or a number of days
     * after the order), pre-orders not closed, not "coming soon", the shop allowed pre-orders by an
     * admin, and fewer units waiting than the shop's limit.
     */
    public function scopePreorderable($query)
    {
        $waiting = '(SELECT COALESCE(SUM(oi.quantity - oi.preorder_allocated_quantity), 0) FROM order_items oi'
            .' JOIN orders o ON o.id = oi.order_id WHERE oi.product_id = products.id AND oi.is_preorder = 1'
            .' AND oi.preorder_allocated_at IS NULL AND o.status <> \'cancelled\' AND o.deleted_at IS NULL)';

        return $query->where('products.preorder_enabled', true)
            ->where('products.stock_quantity', '<=', 0)
            ->where(fn ($q) => $q->where('products.preorder_lead_days', '>', 0)->orWhereDate('products.preorder_ship_date', '>=', today()))
            ->where(fn ($q) => $q->whereNull('products.preorder_closes_on')->orWhereDate('products.preorder_closes_on', '>=', today()))
            ->notComingSoon()
            ->whereIn('products.seller_id', User::query()->select('id')->where('preorders_allowed', true))
            ->whereRaw('products.preorder_limit > '.$waiting);
    }

    public function scopePending($query)
    {
        return $query->where('is_active', false)->whereNull('item_request_id');
    }

    public function scopeApproved($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeRejected($query)
    {
        return $query->where('is_active', false);
    }

    /**
     * Get the localized name with fallback
     */
    public function getLocalizedNameAttribute()
    {
        return $this->getTranslation('name', app()->getLocale(), false) ?: $this->getTranslation('name', config('app.fallback_locale'), false);
    }

    /**
     * Get the localized description with fallback
     */
    public function getLocalizedDescriptionAttribute()
    {
        return $this->getTranslation('description', app()->getLocale(), false) ?: $this->getTranslation('description', config('app.fallback_locale'), false);
    }

    /**
     * Get all available translations for a field
     */
    public function getAllTranslations($field)
    {
        return $this->getTranslations($field);
    }

    /**
     * Check if a translation exists for a field
     */
    public function hasTranslation($field, $locale = null)
    {
        $locale = $locale ?: app()->getLocale();

        return $this->hasTranslation($field, $locale);
    }

    /**
     * Get the route key for the model.
     * Use slug instead of ID for URLs
     */
    public function getRouteKeyName()
    {
        return 'slug';
    }

    /**
     * A unique slug for the product, from its English name: a Dhivehi name has no Latin letters and
     * would give an empty slug (and so a broken product link) when the shop works in Dhivehi.
     */
    public function generateSlug(): string
    {
        $baseSlug = \Illuminate\Support\Str::slug($this->getTranslation('name', 'en', false) ?: $this->name);
        if ($baseSlug === '') {
            $baseSlug = \Illuminate\Support\Str::slug((string) $this->sku) ?: 'product';
        }
        $slug = $baseSlug;
        $counter = 1;

        // Check if slug already exists
        while (static::where('slug', $slug)->where('id', '!=', $this->id)->exists()) {
            $slug = $baseSlug.'-'.$counter;
            $counter++;
        }

        return $slug;
    }

    /**
     * Boot method to automatically generate slug
     */
    /**
     * Everything a search may match, lower-cased: both names, brand, model, SKU, the start of the description
     * the specifications' values, the key points and what is in the box.
     */
    public function buildSearchText(): string
    {
        $names = $this->getTranslations('name');
        $descriptions = $this->getTranslations('description');
        // The brand's Dhivehi name too, so a search in Thaana finds its products. BrandService sets the
        // relation whenever it links a product, so saving a list of products adds no query per product.
        $brandDv = $this->brand_id ? $this->brandModel?->name_dv : null;
        $parts = array_merge(array_values($names), [$this->brand, $brandDv, $this->model, $this->sku], array_map(fn ($d) => mb_substr(strip_tags((string) $d), 0, 300), array_values($descriptions)));
        // The specifications' values, so "1.5 L" or "2000 W" finds the product
        $parts = array_merge($parts, array_column(\App\Support\ProductSpecs::clean($this->specs), 'value'));
        // Key points and what is in the box (App\Support\ProductLists)
        $parts[] = \App\Support\ProductLists::words($this->highlights);
        $parts[] = \App\Support\ProductLists::words($this->in_the_box);

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', implode(' ', array_filter($parts, fn ($p) => filled($p))))));
    }

    /**
     * "Goes well with": the shop's own products shown with this one (App\Support\ProductAccessories).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany<Product, $this>
     */
    public function accessories(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'product_accessories', 'product_id', 'accessory_id')
            ->withPivot('sort_order')->withTimestamps()->orderBy('product_accessories.sort_order');
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($product) {
            if (empty($product->slug)) {
                $product->slug = $product->generateSlug();
            }
        });

        // One plain column to search instead of five JSON casts per row. The brand is linked first,
        // since linking can change how the brand name is spelled.
        static::saving(function ($product) {
            app(\App\Services\BrandService::class)->syncProduct($product);

            if ($product->isDirty(['name', 'description', 'brand', 'model', 'sku', 'specs', 'highlights', 'in_the_box']) || $product->search_text === null) {
                $product->search_text = $product->buildSearchText();
            }

            $product->trackSaleStart();
        });

        // Tell shoppers who asked to be notified when a sold-out product is back
        // A product a shop deletes must not stay in anyone's cart or saved list
        static::deleting(function ($product) {
            \App\Models\CartItem::where('product_id', $product->id)->delete();
            if (class_exists(\App\Models\SavedItem::class)) {
                \App\Models\SavedItem::where('product_id', $product->id)->delete();
            }
        });

        static::saved(function ($product) {
            if ($product->wasRecentlyCreated || $product->wasChanged(['wholesale', 'has_variants'])) {
                $product->syncWholesale();
            }
            // Went on show, came off, or got a new address: the sitemap (kept an hour) is built afresh
            if (($product->wasRecentlyCreated && $product->is_active) || $product->wasChanged(['is_active', 'slug'])) {
                \Illuminate\Support\Facades\Cache::forget('sitemap.xml');
            }
        });
        static::deleted(fn () => \Illuminate\Support\Facades\Cache::forget('sitemap.xml'));

        static::updated(function ($product) {
            // Options sharing one stock follow the product's stock (and a change of the setting itself)
            if ($product->sharesStock() && $product->wasChanged(['stock_quantity', 'shared_stock', 'has_variants'])) {
                $product->syncVariantsFromSharedStock();
            }
            // Not while it is still "coming soon": nobody can buy it yet
            if ($product->wasChanged('stock_quantity') && (int) $product->getOriginal('stock_quantity') <= 0 && (int) $product->stock_quantity > 0 && $product->is_active && ! $product->isComingSoon()) {
                app(\App\Services\StockAlertService::class)->productRestocked($product);
            }
            // Gone on sale (the shop switched "coming soon" off): tell those who asked
            if ($product->wasChanged('coming_soon') && ! $product->coming_soon && $product->getOriginal('coming_soon')) {
                app(\App\Services\ComingSoonService::class)->launched($product);
            }
        });

        static::updating(function ($product) {
            // Regenerate slug if name has changed
            if ($product->isDirty('name')) {
                $product->slug = $product->generateSlug();
            }
        });
    }

    /**
     * Scope to include only soft deleted products
     */
    public function scopeOnlyTrashed($query)
    {
        return $query->onlyTrashed();
    }

    /**
     * Scope to include both active and soft deleted products
     */
    public function scopeWithTrashed($query)
    {
        return $query->withTrashed();
    }

    /**
     * Check if product is soft deleted
     */
    public function isTrashed(): bool
    {
        return $this->trashed();
    }

    /**
     * Restore a soft deleted product
     */
    public function restoreProduct(): bool
    {
        return $this->restore();
    }

    /**
     * Force delete a product (permanently remove)
     */
    public function forceDeleteProduct(): bool
    {
        return $this->forceDelete();
    }

    /**
     * Approved by an admin at some point: the shop may switch it off and on without re-approval.
     * Visibility (is_active) is separate; an active product that was never approved is not approved.
     */
    public function isApproved(): bool
    {
        return $this->approved_at !== null;
    }

    // ---- Variants -------------------------------------------------------------------------

    /** @return HasMany<ProductVariant, $this> */
    public function activeVariants(): HasMany
    {
        return $this->hasMany(ProductVariant::class)->where('is_active', true)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Units that can be sold: the sum of the active variants' stock when the product has variants,
     * else its own stock column.
     */
    public function effectiveStock(): int
    {
        if (! $this->has_variants) {
            return (int) $this->stock_quantity;
        }

        $variants = $this->relationLoaded('variants') ? $this->variants->where('is_active', true) : $this->activeVariants()->get();

        // Options sharing one stock: the most that can be bought of any one option (their stocks overlap)
        return (int) ($this->sharesStock() ? $variants->max('stock_quantity') : $variants->sum('stock_quantity'));
    }

    /** The fewest one order line may hold of a product without variants (a variant has its own). */
    public function minimumQuantity(): int
    {
        return $this->has_variants ? 1 : max(1, (int) $this->min_quantity);
    }

    /** Keep has_wholesale equal to "an active variant is marked wholesale" (the label on cards, the shop's filter). */
    public function syncWholesale(): void
    {
        $has = $this->has_variants
            ? $this->variants()->where('is_active', true)->where('wholesale', true)->exists()
            : (bool) $this->wholesale;
        if ((bool) $this->has_wholesale !== $has) {
            static::whereKey($this->id)->update(['has_wholesale' => $has]);
            $this->setAttribute('has_wholesale', $has)->syncOriginalAttribute('has_wholesale');
        }
    }

    /** Its variants are selling options that share one stock, counted in stock_unit (App\Support\StockUnits). */
    public function sharesStock(): bool
    {
        return (bool) $this->has_variants && (bool) $this->shared_stock;
    }

    /**
     * Keep the stock column equal to the active variants' total, so listings, "in stock" filters
     * and sort orders need no extra query. Called whenever a variant is saved or deleted.
     */
    public function syncStockFromVariants(): void
    {
        if (! $this->has_variants) {
            return;
        }
        // Options sharing one stock: the other way round, each option's stock comes from the product's
        if ($this->sharesStock()) {
            $this->syncVariantsFromSharedStock();

            return;
        }

        $total = (int) $this->variants()->where('is_active', true)->sum('stock_quantity');
        if ((int) $this->stock_quantity !== $total) {
            $this->unsetRelation('variants');
            $this->update(['stock_quantity' => $total]);
        }
    }

    /**
     * Options sharing one stock: each option can be bought as many times as its units fit into the shared
     * stock. Written without model events (a variant's saved hook calls back here); shoppers waiting for an
     * option that can be bought again are told.
     */
    public function syncVariantsFromSharedStock(): void
    {
        $stock = max(0, (int) static::whereKey($this->id)->value('stock_quantity'));
        foreach ($this->variants()->get() as $variant) {
            $fits = intdiv($stock, max(1, (int) $variant->units));
            if ((int) $variant->stock_quantity === $fits) {
                continue;
            }
            $was = (int) $variant->stock_quantity;
            ProductVariant::whereKey($variant->id)->update(['stock_quantity' => $fits]);
            if ($was <= 0 && $fits > 0 && $variant->is_active) {
                app(\App\Services\StockAlertService::class)->variantRestocked($variant->forceFill(['stock_quantity' => $fits])->syncOriginal());
            }
        }
        $this->unsetRelation('variants');
    }

    /**
     * Running low: any active variant at or under its threshold, or the product at its reorder point.
     */
    public function isLowStock(): bool
    {
        if ($this->has_variants && ! $this->sharesStock()) {
            $variants = $this->relationLoaded('variants') ? $this->variants->where('is_active', true) : $this->activeVariants()->get();

            return $variants->contains(fn ($v) => $v->isLowStock());
        }

        return (int) $this->stock_quantity <= (int) ($this->reorder_point ?? 0);
    }

    /**
     * [min, max] of the active variants' prices, or null when the product has no variants.
     *
     * @return array{0: float, 1: float}|null
     */
    public function variantPriceRange(): ?array
    {
        if (! $this->has_variants) {
            return null;
        }

        $variants = $this->relationLoaded('variants') ? $this->variants->where('is_active', true) : $this->activeVariants()->get();
        if ($variants->isEmpty()) {
            return null;
        }

        $prices = $variants->map(fn ($v) => $v->setRelation('product', $this)->effectivePrice());

        return [(float) $prices->min(), (float) $prices->max()];
    }

    /**
     * The lowest variant price when variants are priced differently (cards show "from MVR x").
     */
    public function getFromPriceAttribute(): ?float
    {
        $range = $this->variantPriceRange();

        return $range && $range[0] < $range[1] ? $range[0] : null;
    }

    // ---- Campaigns ------------------------------------------------------------------------

    /** @return BelongsToMany<Campaign, $this> */
    public function campaigns(): BelongsToMany
    {
        return $this->belongsToMany(Campaign::class, 'campaign_products')
            ->withPivot(['seller_id', 'discount_percent', 'approved_at'])
            ->withTimestamps();
    }

    /** @return HasMany<CampaignProduct, $this> */
    public function campaignParticipations(): HasMany
    {
        return $this->hasMany(CampaignProduct::class);
    }

    /**
     * The biggest discount (percent) from a live campaign this product is approved in, or 0.
     */
    public function campaignDiscountPercent(): float
    {
        return (float) (Campaign::liveDiscounts()[(int) $this->id] ?? 0);
    }

    /**
     * The price after the live campaign discount, or null when no campaign applies.
     */
    public function campaignPrice(): ?float
    {
        $pct = $this->campaignDiscountPercent();
        if ($pct <= 0) {
            return null;
        }

        return $this->applyCampaignDiscount((float) ($this->sale_price ?? $this->price));
    }

    /**
     * Take the live campaign discount off a price (used for variants priced on their own too).
     */
    public function applyCampaignDiscount(float $price): float
    {
        $pct = $this->campaignDiscountPercent();

        return $pct > 0 ? round($price * (1 - $pct / 100), 2) : round($price, 2);
    }

    // ---- Brand followers ------------------------------------------------------------------

    /**
     * Note when shoppers can first see the current markdown (compare price above the price, on a
     * product that is on show), so the brand followers' daily digest can tell what went on sale
     * since it last wrote. Cleared when the markdown ends; a product put on sale while hidden
     * (waiting for approval) counts from when it is shown.
     */
    public function trackSaleStart(): void
    {
        $attributes = $this->getAttributes();
        if (! array_key_exists('price', $attributes) || ! array_key_exists('compare_price', $attributes)) {
            return; // loaded without its prices (or created without a compare price): nothing changes
        }

        $onSale = fn (mixed $compare, mixed $price): bool => $compare !== null && (float) $compare > (float) $price;
        if (! $onSale($this->compare_price, $this->price)) {
            $this->sale_started_at = null;

            return;
        }

        $shownBefore = $this->exists && $this->getOriginal('is_active') && $onSale($this->getOriginal('compare_price'), $this->getOriginal('price'));
        if ($this->is_active && ! $shownBefore) {
            $this->sale_started_at = $this->freshTimestamp();
        }
    }

    // ---- Shop deals -----------------------------------------------------------------------

    /**
     * The shop's multi-buy offer on this product ("buy 2, save 5%"), shared with the other products
     * of a mix-and-match group when the offer has a name.
     *
     * @return BelongsTo<MultiBuyOffer, $this>
     */
    public function multibuyOffer(): BelongsTo
    {
        return $this->belongsTo(MultiBuyOffer::class, 'multibuy_offer_id');
    }

    // ---- Edits waiting for review (App\Services\ProductReviewService) --------------------

    /** @return HasMany<ProductChangeRequest, $this> */
    public function changeRequests(): HasMany
    {
        return $this->hasMany(ProductChangeRequest::class);
    }

    /**
     * The shop's edit waiting for an admin, if any (at most one per product).
     *
     * @return HasOne<ProductChangeRequest, $this>
     */
    public function pendingChange(): HasOne
    {
        return $this->hasOne(ProductChangeRequest::class)->where('status', ProductChangeRequest::PENDING);
    }

    /**
     * A new SKU for a shop that left the box empty: the first three letters of its name and six
     * random letters and digits, e.g. "IRU-7K3F9Q". Unique among products (deleted ones too) and variants.
     */
    public static function generateSku(string $shopName = ''): string
    {
        $prefix = substr(strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', \Illuminate\Support\Str::ascii($shopName))), 0, 3) ?: 'SKU';
        do {
            $sku = $prefix.'-'.strtoupper(\Illuminate\Support\Str::random(6));
        } while (self::withTrashed()->where('sku', $sku)->exists() || ProductVariant::where('sku', $sku)->exists());

        return $sku;
    }
}
