<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Support\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The product form's "Goes well with" search (docs/PRODUCT_PAGE_BUILD.md, Part 4): the shop's own products
 * by name or SKU, never another shop's.
 */
class ProductAccessoryController extends Controller
{
    public function search(Request $request): JsonResponse
    {
        $q = trim(mb_substr((string) $request->query('q', ''), 0, 80));
        if (mb_strlen($q) < 2) {
            return response()->json(['results' => []]);
        }
        $except = (int) $request->query('except', 0);
        // search_text is lower-cased (names in both languages, brand, SKU), so any case matches
        $term = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], mb_strtolower($q)).'%';

        $products = Product::where('seller_id', CurrentShop::id())
            ->whereNull('item_request_id')
            ->notSystem()
            ->when($except > 0, fn ($query) => $query->whereKeyNot($except))
            ->where(fn ($w) => $w->where('search_text', 'like', $term)->orWhere('sku', 'like', $term))
            ->with('mainImage')
            ->orderBy('id', 'desc')
            ->limit(10)
            ->get();

        return response()->json(['results' => $products->map(fn (Product $p) => [
            'id' => $p->id,
            'name' => (string) ($p->getTranslation('name', app()->getLocale(), false) ?: $p->getTranslation('name', 'en', false)),
            'sku' => (string) $p->sku,
            'image' => $p->mainImage?->url,
        ])->values()]);
    }
}
