<?php

namespace App\Support;

/**
 * A product's specifications as the shop types them (docs/PRODUCT_PAGE_BUILD.md, Part 1): rows of a label
 * and a value ("Capacity" → "1 L"), stored in products.specs, shown first in the product page's Specs
 * table, searched, and given to search engines.
 *
 * Plain text only: tags and control characters are stripped on the way in, and every view escapes on the
 * way out. A label that is one of the COMMON ones is shown translated (resources/lang/dv.json); any other
 * label shows as the shop typed it.
 */
class ProductSpecs
{
    public const MAX_ROWS = 40;

    public const MAX_LABEL = 60;

    public const MAX_VALUE = 300;

    /** Offered as suggestions on the form, and translated on the page. */
    public const COMMON = [
        'Capacity', 'Size', 'Colour', 'Material', 'Power', 'Voltage', 'Screen size', 'Storage', 'Memory',
        'Battery', 'Connectivity', 'Compatible with', 'Ingredients', 'Net weight', 'Country of origin',
        'Warranty', 'Model number', 'Age range', 'Care instructions', 'Expiry',
    ];

    /** Labels the listing helper gives its rows that are not suggestions: translated on the page like the common ones. */
    public const HELPER = ['Variety', 'Warnings', 'Specifications', 'How to use', 'Details'];

    /**
     * Rows as the form, a CSV cell or the listing helper gives them, cleaned: trimmed plain text, empty
     * rows and rows with no value dropped, a repeated label (any case) dropped, at most MAX_ROWS.
     *
     * @return list<array{label: string, value: string}>
     */
    public static function clean(mixed $rows): array
    {
        $out = [];
        $seen = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = self::text($row['label'] ?? '', self::MAX_LABEL);
            $value = self::text($row['value'] ?? '', self::MAX_VALUE);
            $key = mb_strtolower($label);
            if ($label === '' || $value === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = ['label' => $label, 'value' => $value];
            if (count($out) >= self::MAX_ROWS) {
                break;
            }
        }

        return $out;
    }

    /** The label as shown: translated when it is a common one, else as typed. */
    public static function label(string $label): string
    {
        foreach (array_merge(self::COMMON, self::HELPER) as $common) {
            if (strcasecmp($common, $label) === 0) {
                return __($common);
            }
        }

        return $label;
    }

    /** "Label: value | Label: value", for the CSV export. */
    public static function toCell(mixed $rows): string
    {
        return implode(' | ', array_map(fn ($r) => str_replace(['|', ':'], ['/', ' -'], $r['label']).': '.str_replace('|', '/', $r['value']), self::clean($rows)));
    }

    /**
     * A CSV cell back to rows: "Label: value | Label: value". A part with no colon is left out.
     *
     * @return list<array{label: string, value: string}>
     */
    public static function fromCell(string $cell): array
    {
        $rows = [];
        foreach (explode('|', $cell) as $part) {
            if (str_contains($part, ':')) {
                [$label, $value] = explode(':', $part, 2);
                $rows[] = ['label' => $label, 'value' => $value];
            }
        }

        return self::clean($rows);
    }

    /**
     * Text with HTML tags and comments taken out. Unlike strip_tags(), a "<" that does not start a tag stays:
     * "Under <5 kg" and "5<6" are kept whole (every view escapes on the way out anyway).
     */
    public static function withoutTags(string $text): string
    {
        return preg_replace('#<!--.*?-->|</?[a-zA-Z][^<>]*>#su', '', $text) ?? '';
    }

    /** Trimmed plain text: no tags, no control characters, spaces folded, cut to $max. */
    public static function text(mixed $value, int $max): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $text = self::withoutTags(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = preg_replace('/\p{C}+/u', ' ', $text) ?? '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');

        return mb_substr($text, 0, $max);
    }
}
