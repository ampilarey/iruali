<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Setting;
use App\Services\CatalogService;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function index(Request $request, CatalogService $catalog)
    {
        return view('catalog.index', $catalog->listing($request) + [
            'title' => __('All products'),
            'crumbs' => [],
        ]);
    }

    public function show(Request $request, Product $product)
    {
        // Not live yet (waiting for approval, or switched off): iruali staff and the product's own shop see a
        // preview, marked as such and never indexed; nobody can order it (the cart refuses inactive products)
        $preview = ! $product->is_active && ! $product->item_request_id && $this->maySeePreview($request->user(), $product);
        if (! $product->is_active && ! $preview) {
            // A customer's item request product is never listed: its customer sees their request instead
            $itemRequest = $product->item_request_id ? $product->itemRequest : null;
            abort_unless($itemRequest && app(\App\Services\ItemRequestService::class)->canView($itemRequest, $request->user()), 404);

            return redirect()->route('item-requests.show', $itemRequest);
        }

        $product->load([
            'category.parent', 'images', 'variants', 'seller.homeIsland', 'brandModel',
            'reviews' => fn ($q) => $q->where('is_approved', true)->with(['user', 'photos', 'replier'])->orderByDesc('helpful_count')->latest(),
        ]);
        $product->reviews->each->setRelation('product', $product); // replies are signed with the product's shop

        $cards = fn ($q) => $q->active()->with(['category', 'mainImage', 'seller', 'brandModel'])
            ->withCount(['reviews as rating_count' => fn ($r) => $r->where('is_approved', true)])
            ->withAvg(['reviews as rating_avg' => fn ($r) => $r->where('is_approved', true)], 'rating');

        $moreFromSeller = $product->seller_id
            ? $cards(Product::query())->where('seller_id', $product->seller_id)->whereKeyNot($product->id)->inStock()->latest()->take(8)->get()
            : collect();

        // Other shops' products in the same department (this shop's are already in the row above),
        // narrowed like every listing to what reaches the customer's island
        $shopping = app(\App\Services\ShoppingIsland::class);
        $reaching = fn () => app(\App\Services\ShopCoverage::class)->apply(Product::query(), $shopping->filterIsland(), $shopping->view());
        $relatedProducts = $cards($reaching())
            ->where('category_id', $product->category_id)
            ->whereKeyNot($product->id)
            ->whereNotIn('id', $moreFromSeller->pluck('id'))
            ->orderByRaw('CASE WHEN stock_quantity > 0 THEN 0 ELSE 1 END')
            ->inRandomOrder()
            ->take(8)
            ->get();

        // "Goes well with": the shop's chosen products a customer could open now, in the shop's order
        $accessoryIds = \App\Support\ProductAccessories::ids($product);
        $accessories = $accessoryIds === [] ? collect() : $cards($reaching())->whereIn('id', $accessoryIds)->get()
            ->sortBy(fn ($p) => array_search((int) $p->id, $accessoryIds, true))->values();

        // Frequently bought together: the nightly pairs (insights:compute-pairs); before the first run,
        // what else was in the orders that had this product
        $boughtTogetherIds = app(\App\Services\SuggestionService::class)->pairedIds([$product->id]);
        $orderIds = $boughtTogetherIds->isEmpty() ? OrderItem::where('product_id', $product->id)->pluck('order_id') : collect();
        $boughtTogetherIds = $orderIds->isEmpty() ? $boughtTogetherIds : OrderItem::whereIn('order_id', $orderIds)
            ->where('product_id', '!=', $product->id)
            ->selectRaw('product_id, count(*) as together')
            ->groupBy('product_id')
            ->orderByDesc('together')
            ->take(10)
            ->pluck('product_id');
        $boughtTogether = $boughtTogetherIds->isEmpty() ? collect() : $cards($reaching())->whereIn('id', $boughtTogetherIds)->inStock()->get()
            ->sortBy(fn ($p) => $boughtTogetherIds->search($p->id))->take(3)->values();
        if ($boughtTogether->isNotEmpty()) {
            app(\App\Services\SuggestionService::class)->record('product', 'shown');
        }

        $reviews = $product->reviews;
        $ratingBreakdown = collect([5, 4, 3, 2, 1])->mapWithKeys(fn ($stars) => [$stars => $reviews->where('rating', $stars)->count()]);

        // The list can be narrowed to reviews with photos and re-sorted; the summary above it always covers all reviews.
        $reviewSort = in_array($request->query('sort'), ['newest', 'highest', 'lowest'], true) ? $request->query('sort') : 'helpful';
        $reviewPhotosOnly = $request->boolean('photos');
        $reviewList = $reviewPhotosOnly ? $reviews->filter(fn ($r) => $r->photos->isNotEmpty()) : $reviews;
        $reviewList = match ($reviewSort) {
            'newest' => $reviewList->sortByDesc('id'),
            'highest' => $reviewList->sortBy([['rating', 'desc'], ['id', 'desc']]),
            'lowest' => $reviewList->sortBy([['rating', 'asc'], ['id', 'desc']]),
            default => $reviewList,
        };
        $reviewList = $reviewList->values();
        $myReview = $request->user() ? $reviews->firstWhere('user_id', $request->user()->id) : null;
        $votedReviewIds = $request->user()
            ? \Illuminate\Support\Facades\DB::table('review_votes')->where('user_id', $request->user()->id)->whereIn('product_review_id', $reviews->pluck('id'))->pluck('product_review_id')->all()
            : [];

        $questions = $product->questions()->with('user')->latest()->get();
        $isOwner = $request->user() && ($request->user()->id === $product->seller_id || \App\Support\CurrentShop::worksFor($request->user(), (int) $product->seller_id, 'seller.questions') || $request->user()->hasRole('admin'));

        // Recently viewed, newest first; this product goes to the front for the next page.
        $viewed = collect($request->session()->get('recently_viewed', []))->reject(fn ($id) => $id === $product->id);
        $recentlyViewed = $viewed->isEmpty() ? collect() : $cards(Product::query())->whereIn('id', $viewed)->get()
            ->sortBy(fn ($p) => $viewed->search($p->id))->values();
        $request->session()->put('recently_viewed', $viewed->prepend($product->id)->take(12)->values()->all());

        $delivery = [
            'male' => (float) Setting::get('delivery_fee_greater_male'),
            'islands' => (float) Setting::get('delivery_fee_islands'),
            'free_over' => (float) Setting::get('free_delivery_over'),
        ];

        $whatsapp = preg_replace('/[^0-9]/', '', (string) Setting::get('whatsapp_number'));

        if (! $preview) {
            \App\Services\FunnelService::record('view_product', $product->id);
        }

        return view('products.show', compact(
            'product', 'relatedProducts', 'moreFromSeller', 'recentlyViewed', 'delivery', 'boughtTogether', 'accessories',
            'ratingBreakdown', 'myReview', 'votedReviewIds', 'questions', 'isOwner', 'whatsapp',
            'reviewList', 'reviewSort', 'reviewPhotosOnly', 'preview'
        ));
    }

    /** Staff, or the shop the product belongs to (its owner or its team). */
    protected function maySeePreview(?\App\Models\User $user, Product $product): bool
    {
        if (! $user) {
            return false;
        }

        return $user->isStaff()
            || ($product->seller_id && $user->id === (int) $product->seller_id)
            || \App\Support\CurrentShop::worksFor($user, (int) $product->seller_id, 'seller.products.index');
    }
}
