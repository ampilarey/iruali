<?php

namespace App\Services\Telegram;

use App\Models\Product;
use App\Models\ProductChangeRequest;
use App\Services\ProductReviewService;
use App\Support\Money;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * What a team alert on Telegram says about the thing to decide, so it can be decided from the message: a new
 * product's details and its photo, and for an edit what changes (before → after). Telegram only: a text
 * message keeps its one short line.
 */
class TeamDetails
{
    public static function product(Product $product): string
    {
        // Never in the way of saving a product: without its details the alert still goes
        try {
            return self::describe($product);
        } catch (\Throwable $e) {
            report($e);

            return '';
        }
    }

    protected static function describe(Product $product): string
    {
        $product->loadMissing(['category.parent', 'variants', 'images']);
        $category = $product->category;
        $lines = array_filter([
            $category ? 'Category: '.trim(($category->parent ? $category->parent->getTranslation('name', 'en', false).' › ' : '').$category->getTranslation('name', 'en', false)) : 'Category: none',
            filled($product->brand) ? 'Brand: '.$product->brand : null,
            'Price: '.Money::format((float) $product->price).((float) $product->compare_price > (float) $product->price ? ' (was '.Money::format((float) $product->compare_price).')' : ''),
            'Stock: '.(int) $product->effectiveStock().($product->has_variants ? ' in '.$product->variants->count().' options' : ''),
            'Photos: '.((filled($product->main_image) ? 1 : 0) + $product->getRelation('images')->where('is_main', false)->count()).(filled($product->getAttribute('ai_listing_id')) ? ' · made with the listing helper' : ''),
            filled($product->getTranslation('name', 'dv', false)) ? null : 'No Dhivehi name',
        ]);
        $description = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $product->getTranslation('description', 'en', false))));
        if ($description !== '') {
            $lines[] = '';
            $lines[] = Str::limit($description, 350);
        }
        foreach (array_slice(array_filter((array) $product->highlights, 'is_string'), 0, 4) as $point) {
            $lines[] = '• '.Str::limit($point, 100);
        }

        return implode("\n", $lines);
    }

    /** The product's main photo, as an address Telegram can show under the message. */
    public static function photo(Product $product): ?string
    {
        $path = (string) $product->main_image;
        if ($path === '') {
            return null;
        }
        $url = Str::startsWith($path, ['http://', 'https://']) ? $path : url(Storage::disk('public')->url($path));

        return Str::startsWith($url, 'https://') ? $url : null;
    }

    /** What an edit changes, a line per field: "Price: 150.00 → 175.00". */
    public static function edit(ProductChangeRequest $change): string
    {
        try {
            $diff = app(ProductReviewService::class)->changes($change);
        } catch (\Throwable $e) {
            report($e);

            return '';
        }
        $short = fn ($value) => $value === null ? '(empty)' : Str::limit(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $value))), 90);
        $lines = [];
        foreach (array_slice($diff['fields'], 0, 10) as $field) {
            $lines[] = '• '.$field['label'].': '.$short($field['before']).' → '.$short($field['after']);
        }
        if (count($diff['fields']) > 10) {
            $lines[] = '• and '.(count($diff['fields']) - 10).' more';
        }
        if (($diff['variants'] ?? []) !== []) {
            $lines[] = '• Options: '.count($diff['variants']).' changed';
        }
        if (in_array('main_image', array_keys((array) $change->payload), true) && ($change->payload['main_image'] ?? null) !== ($change->product?->main_image)) {
            $lines[] = '• New main photo';
        }

        return $lines === [] ? '' : "What changes:\n".implode("\n", $lines);
    }
}
