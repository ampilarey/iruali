<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/**
 * A product description shown with headings and lists (docs/PRODUCT_PAGE_BUILD.md, Part 3). It is still
 * stored as plain text. On output every line is escaped first, then only three marks are read:
 *
 *   ## Heading           a small heading
 *   - item  /  • item    consecutive lines make one bulleted list
 *   (blank line)         a new paragraph
 *
 * Nothing else is recognised: no links, no images, no HTML. A description with no marks shows as before
 * (its lines kept, as nl2br did).
 */
class ProductText
{
    public static function render(?string $text): HtmlString
    {
        // Each line becomes a block: ['h', text], ['li', text], ['p', text] or ['gap']; then runs are joined
        $blocks = [];
        foreach (preg_split('/\R/u', trim((string) $text)) ?: [] as $raw) {
            $line = trim($raw);
            if ($line === '') {
                $blocks[] = ['gap', ''];
            } elseif (preg_match('/^##\s+(.+)$/u', $line, $m)) {
                $blocks[] = ['h', $m[1]];
            } elseif (preg_match('/^[-•]\s+(.+)$/u', $line, $m)) {
                $blocks[] = ['li', $m[1]];
            } else {
                $blocks[] = ['p', $line];
            }
        }

        $html = '';
        $count = count($blocks);
        for ($i = 0; $i < $count; $i++) {
            [$kind, $value] = $blocks[$i];
            if ($kind === 'h') {
                $html .= '<h3 class="mt-4 font-semibold text-dark">'.e($value).'</h3>';
            } elseif ($kind === 'li' || $kind === 'p') {
                // A run of the same kind: list items into one list, text lines into one paragraph
                $run = [];
                while ($i < $count && $blocks[$i][0] === $kind) {
                    $run[] = e($blocks[$i][1]);
                    $i++;
                }
                $i--;
                $html .= $kind === 'li'
                    ? '<ul class="list-disc space-y-1 ps-5">'.implode('', array_map(fn ($item) => '<li>'.$item.'</li>', $run)).'</ul>'
                    : '<p>'.implode('<br>', $run).'</p>';
            }
        }

        return new HtmlString('<div class="space-y-3">'.$html.'</div>');
    }

    /**
     * The description as plain sentences for the automatic key features: heading lines left out, list marks
     * taken off.
     *
     * @return list<string>
     */
    public static function sentences(?string $text, int $limit = 5): array
    {
        $out = [];
        foreach (preg_split('/\R/u', (string) $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || preg_match('/^##\s/u', $line)) {
                continue;
            }
            $line = preg_replace('/^[-•]\s+/u', '', $line) ?? $line;
            foreach (preg_split('/(?<=[.!?])\s+/u', $line) ?: [] as $sentence) {
                if (trim($sentence) !== '') {
                    $out[] = trim($sentence);
                }
                if (count($out) >= $limit) {
                    return $out;
                }
            }
        }

        return $out;
    }
}
