<?php

namespace App\Support;

/**
 * Short lists a shop writes for a product (docs/PRODUCT_PAGE_BUILD.md, Part 2): its key points, shown at the
 * top of the product page instead of the sentences cut from the description, and what is in the box. Stored
 * as {"en": ["…"], "dv": ["…"]}; a language with no items is left out, so a product with none stores [].
 * Plain text only, like ProductSpecs.
 */
class ProductLists
{
    public const HIGHLIGHTS = ['items' => 8, 'length' => 160];

    public const IN_THE_BOX = ['items' => 20, 'length' => 120];

    /**
     * @param  array{items: int, length: int}  $limits  HIGHLIGHTS or IN_THE_BOX
     * @return array<string, list<string>> by language, empty languages left out
     */
    public static function clean(mixed $value, array $limits): array
    {
        $out = [];
        foreach (['en', 'dv'] as $locale) {
            $items = [];
            foreach ((array) (is_array($value) ? ($value[$locale] ?? []) : []) as $item) {
                $text = ProductSpecs::text($item, $limits['length']);
                if ($text !== '' && ! in_array($text, $items, true)) {
                    $items[] = $text;
                }
                if (count($items) >= $limits['items']) {
                    break;
                }
            }
            if ($items !== []) {
                $out[$locale] = $items;
            }
        }

        return $out;
    }

    /**
     * The items to show in a language: that language's, else the English ones.
     *
     * @return list<string>
     */
    public static function forLocale(mixed $value, ?string $locale = null): array
    {
        $lists = self::clean($value, ['items' => 50, 'length' => 1000]);
        $locale ??= app()->getLocale();

        return $lists[$locale] ?? $lists['en'] ?? [];
    }

    /** Every item, any language, for the search text. */
    public static function words(mixed $value): string
    {
        return implode(' ', array_merge(...array_values(self::clean($value, ['items' => 50, 'length' => 1000])) ?: [[]]));
    }
}
