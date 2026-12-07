<?php

namespace App\Http\Controllers\Seller;

use App\Http\Controllers\Controller;
use App\Http\Requests\Seller\ProductRequest;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductChangeRequest;
use App\Models\ProductVariant;
use App\Services\Ai\ListingDrafts;
use App\Services\ProductEditService;
use App\Services\ProductImportService;
use App\Services\ProductReviewService;
use App\Support\CurrentShop;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ProductController extends Controller
{
    public function index(Request $request)
    {
        $products = CurrentShop::get()->products()
            ->whereNull('item_request_id') // customers' item requests are run from Admin → Item requests
            ->notSystem()
            ->with(['category', 'variants', 'pendingChange'])
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.$request->q.'%';
                $q->where(fn ($w) => $w->where('name', 'like', $term)->orWhere('sku', 'like', $term));
            })
            ->when($request->status === 'active', fn ($q) => $q->where('is_active', true))
            ->when($request->status === 'pending', fn ($q) => $q->where('is_active', false))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        return view('seller.products.index', compact('products'));
    }

    public function create(Request $request, ProductImportService $imports)
    {
        $product = new Product(['stock_quantity' => 0, 'reorder_point' => 5, 'has_variants' => false]);
        $variants = collect();

        // Filled from a product's page abroad ("Import from a link"): a pre-order with stock 0
        $draft = $request->boolean('from_link') && CurrentShop::get()->allowsPreorders() ? $imports->draft() : null;
        if ($draft !== null) {
            $suggest = fn (?float $price) => $imports->suggestPrice($price, $draft['currency'], $draft['weight'])['price'] ?? null;
            $sku = 'IMP-'.strtoupper(Str::random(6));
            $product->setTranslation('name', 'en', $draft['name']);
            if ($draft['description']) {
                $product->setTranslation('description', 'en', $draft['description']);
            }
            $product->fill(['sku' => $sku, 'brand' => $draft['brand'], 'weight' => $draft['weight'], 'price' => $suggest($draft['price']), 'has_variants' => $draft['variants'] !== []]);
            $product->forceFill(['preorder_enabled' => true, 'source_url' => $draft['source_url']]);
            foreach ($draft['variants'] as $i => $row) {
                $variants->push(new ProductVariant(['attributes' => $row['attributes'], 'sku' => $sku.'-'.($i + 1), 'price' => $suggest($row['price']), 'stock_quantity' => 0, 'is_active' => true]));
            }
        }

        // Filled from photos by the listing helper (docs/AI_LISTING_BUILD.md): price and stock stay empty
        $aiListing = $draft === null && $request->filled('ai_listing') ? app(ListingDrafts::class)->forShop(CurrentShop::get(), $request->query('ai_listing')) : null;
        if ($aiListing !== null) {
            app(ListingDrafts::class)->fill($product, $aiListing);
            unset($product->stock_quantity); // the shop types the stock: the box starts empty
        }

        return view('seller.products.form', [
            'product' => $product,
            'categories' => $this->categories(),
            'variants' => $variants,
            'brandOptions' => \App\Models\Brand::orderBy('name')->pluck('name'),
            'imported' => $draft,
            'aiListing' => $aiListing,
            'aiMarks' => $aiListing ? app(ListingDrafts::class)->marks($aiListing) : [],
        ]);
    }

    public function store(ProductRequest $request, ProductEditService $editor, ProductReviewService $review)
    {
        // A listing-helper draft: photos from a web page were ticked, but not "I am allowed to use these photos".
        // Said here, before anything is saved, instead of leaving the photos out without a word.
        if ($request->filled('ai_listing') && array_filter((array) $request->input('ai_web_photos', []), 'is_numeric') !== [] && ! $request->boolean('ai_photos_allowed')) {
            return back()->withInput()->withErrors(['ai_photos_allowed' => __('You ticked photos from the web page. Tick "I am allowed to use these photos" to use them, or untick the photos.')]);
        }

        $product = new Product;
        $product->seller_id = CurrentShop::id();
        $product->is_active = false; // new listings wait for admin approval
        $aiListing = $request->filled('ai_listing') ? app(ListingDrafts::class)->forShop(CurrentShop::get(), $request->input('ai_listing')) : null;
        $editor->apply($product, $editor->formFromRequest($request));
        $this->attachImportedImages($request, $product, $editor);
        if ($aiListing !== null) {
            $keep = array_values(array_unique(array_map('intval', array_filter((array) $request->input('ai_photos', []), 'is_numeric'))));
            $keepWeb = array_values(array_unique(array_map('intval', array_filter((array) $request->input('ai_web_photos', []), 'is_numeric'))));
            app(ListingDrafts::class)->attach($product, $aiListing, $keep, $request->hasFile('main_image'), $editor, $keepWeb, $request->boolean('ai_photos_allowed'), is_string($request->input('ai_main')) ? $request->input('ai_main') : null);
        }
        app(\App\Services\OnboardingService::class)->refresh(CurrentShop::get()->fresh());

        // A trusted shop (an admin turned on auto-approval for it) goes live at once, except a product the
        // listing helper filled in: that always waits for an admin (docs/AI_LISTING_PLAN.md)
        if ($aiListing === null && $review->publishIfTrusted($product, CurrentShop::get())) {
            return redirect()->route('seller.products.index')
                ->with('success', __('Product published. It is live in the shop now.'));
        }

        \App\Support\TeamAlerts::send('product_review', 'iruali: new product to review: '.$product->getTranslation('name', 'en', false).' ('.CurrentShop::get()->shopName().'), '.\App\Support\Money::format((float) $product->price).'.', route('products.show', $product), \App\Services\Telegram\TeamActions::newProductButtons($product), null, \App\Services\Telegram\TeamDetails::product($product), \App\Services\Telegram\TeamDetails::photo($product));

        return redirect()->route('seller.products.index')
            ->with('success', 'Product submitted. It will be visible in the shop once an admin approves it.');
    }

    public function edit(Product $product, ProductReviewService $review)
    {
        $this->authorizeOwner($product);

        // An edit waiting for review: the form shows it, so saving again builds on it
        $pending = $product->pendingChange;
        if ($pending) {
            ['product' => $draft, 'variants' => $variants] = $review->preview($product, $pending);
        }

        return view('seller.products.form', [
            'product' => $draft ?? $product,
            'categories' => $this->categories(),
            'variants' => $variants ?? $product->variants()->ordered()->get(),
            'brandOptions' => \App\Models\Brand::orderBy('name')->pluck('name'),
            'pendingChange' => $pending,
            'lastReview' => $pending ? null : $product->changeRequests()->whereIn('status', [ProductChangeRequest::APPROVED, ProductChangeRequest::REJECTED])->latest('reviewed_at')->latest('id')->first(),
        ]);
    }

    public function update(ProductRequest $request, Product $product, ProductEditService $editor, ProductReviewService $review)
    {
        $this->authorizeOwner($product);

        $form = $editor->formFromRequest($request);
        // Stock as the difference from what the form showed when it opened: a sale while it was open
        // is not written over (StockEdits, the same rule as the stock page)
        // The same form sent twice (a double tap, Back then Save again) changes the stock once: the second
        // time the numbers on the form are old, so today's stock is kept
        $token = $request->input('stock_token');
        $first = ! is_string($token) || $token === '' || \Illuminate\Support\Facades\Cache::add('products.stock-form.'.$token, true, now()->addDay());
        $form = app(\App\Services\StockEdits::class)->fromProductForm($product, $form, (array) $request->input('original', []), $first);

        // An approved product of a shop that is not trusted: stock now, the rest waits for an admin
        if ($review->needsReview($product)) {
            $change = $review->submitForm($product, $form, $request->user());

            return redirect()->route('seller.products.index')->with('success', $change
                ? __('Saved. Your changes are waiting for review; shoppers see the current version until an admin approves them. Stock changes are live now.')
                : __('Product updated successfully.'));
        }

        // Never approved (not public yet), or a trusted shop: straight to the product
        $editor->apply($product, $form);
        if ($product->pendingChange) {
            $review->withdraw($product->pendingChange); // the form showed it and has now been saved over it
        }
        $published = $review->publishIfTrusted($product);
        // A product iruali did not approve, changed and saved: it is sent again
        if (! $published && $product->getAttribute('rejected_at') !== null) {
            $product->forceFill(['rejected_at' => null, 'rejection_reason' => null])->save();
            \App\Support\TeamAlerts::send('product_review', 'iruali: product sent again after changes: '.$product->getTranslation('name', 'en', false).' ('.$product->seller?->shopName().'), '.\App\Support\Money::format((float) $product->price).'.', route('products.show', $product), \App\Services\Telegram\TeamActions::newProductButtons($product), null, \App\Services\Telegram\TeamDetails::product($product), \App\Services\Telegram\TeamDetails::photo($product));
        }

        return redirect()->route('seller.products.index')
            ->with('success', $published ? __('Product published. It is live in the shop now.') : 'Product updated successfully.');
    }

    /**
     * Take back the edit waiting for review: the product stays as shoppers see it now.
     */
    public function withdrawChange(Product $product, ProductReviewService $review)
    {
        $this->authorizeOwner($product);

        if ($product->pendingChange) {
            $review->withdraw($product->pendingChange);
        }

        return redirect()->route('seller.products.edit', $product)
            ->with('success', __('Your waiting changes were withdrawn. The product stays as shoppers see it now.'));
    }

    public function destroy(Product $product)
    {
        $this->authorizeOwner($product);

        $product->delete();

        return redirect()->route('seller.products.index')
            ->with('success', 'Product deleted.');
    }

    /**
     * A product filled from a page abroad: the photos the shop kept go on it (the first is the main
     * image unless one was uploaded), and the import's other photos are deleted.
     */
    protected function attachImportedImages(Request $request, Product $product, ProductEditService $editor): void
    {
        $imports = app(ProductImportService::class);
        $draft = $request->boolean('from_link') ? $imports->draft() : null;
        if ($draft === null) {
            return;
        }

        $kept = array_values(array_intersect($draft['images'], array_map('strval', (array) $request->input('imported_images', []))));
        $extra = $kept;
        if (! $request->hasFile('main_image') && $kept !== []) {
            $editor->storeImage($product, array_shift($extra));
        }
        foreach ($extra as $i => $path) {
            $product->images()->create(['url' => Storage::url($path), 'alt_text' => $product->getTranslation('name', 'en', false), 'is_main' => false, 'sort_order' => $i + 1]);
        }
        $imports->forget($kept);
    }

    protected function authorizeOwner(Product $product): void
    {
        abort_unless((int) $product->seller_id === (int) CurrentShop::id(), 403);
        abort_if($product->item_request_id !== null, 404);
    }

    /**
     * The departments with their sub-categories, for the form's grouped category box (App\Support\CategoryOptions).
     *
     * @return \Illuminate\Support\Collection<int, Category>
     */
    protected function categories()
    {
        return \App\Support\CategoryOptions::grouped();
    }
}
