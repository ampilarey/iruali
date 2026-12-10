<?php

namespace App\Business\Http\Controllers;

use App\Business\Models\Item;
use App\Business\Models\StockCount;
use App\Business\Models\StockMove;
use App\Business\Services\BooksException;
use App\Business\Services\StockService;
use App\Business\Support\Num;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Business tools → Stock (docs/BUSINESS_TOOLS_BUILD.md, part 3): items and units, the stock list with
 * its value, an item's history, opening stock, adjustments, waste and stock counts.
 */
class StockController extends BusinessController
{
    public function index(Request $request): View
    {
        $settings = $this->settings();
        $search = trim((string) $request->query('q', ''));
        $items = Item::query()->where('archived', $request->boolean('archived'))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('name_dv', 'like', '%'.$search.'%')->orWhere('code', 'like', '%'.$search.'%')))
            ->when($request->boolean('low'), fn ($q) => $q->whereNotNull('reorder_level')->whereColumn('stock_qty', '<=', 'reorder_level'))
            ->orderBy('name')->paginate(40)->withQueryString();
        $total = Num::toInt((string) (Item::query()->toBase()->selectRaw('COALESCE(SUM(stock_value), 0) AS v')->value('v') ?? '0'), Num::MONEY);

        return view('seller.business.stock.index', ['items' => $items, 'total' => $total, 'search' => $search, 'settings' => $settings]);
    }

    public function create(): View
    {
        $settings = $this->settings();

        return view('seller.business.stock.form', ['item' => new Item(['unit' => $settings->unitList()[0] ?? 'kg', 'kind' => 'goods', 'tracks_stock' => true, 'gst_applies' => true]), 'units' => $settings->unitList(), 'examples' => (array) config('business.kinds.'.$settings->kind.'.examples', []), 'gst' => \App\Business\Services\DocService::gstBasis()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $settings = $this->settings();
        $item = Item::query()->create($this->validated($request, $settings->unitList()));

        return redirect()->route('seller.business.items.show', $item)->with('success', __(':name was added.', ['name' => $item->name]));
    }

    public function show(int $item): View
    {
        $this->settings();
        $row = Item::query()->findOrFail($item);

        return view('seller.business.stock.show', [
            'item' => $row,
            'moves' => StockMove::query()->where('item_id', $row->getKey())->orderByDesc('date')->orderByDesc('id')->paginate(30),
            'hasOpening' => StockService::hasOpening((int) $row->getKey()),
            'undone' => StockMove::query()->where('item_id', $row->getKey())->where('key', 'like', 'undo:move:%')->pluck('key')->map(fn (string $key) => (int) substr($key, 10))->all(),
            'listings' => \App\Business\Models\ItemListing::query()->with(['product', 'variant'])->where('item_id', $row->getKey())->get(),
            'products' => \App\Models\Product::query()->where('seller_id', $this->shop()->id)->with('variants')->orderBy('id', 'desc')->limit(200)->get(),
        ]);
    }

    /** Link one of the shop's listings to this item: Business tools then sets its stock (part 10). */
    public function link(Request $request, int $item): RedirectResponse
    {
        $this->settings();
        $row = Item::query()->findOrFail($item);
        $data = $request->validate([
            'listing' => ['required', 'string', 'regex:/^(p|v):\d+$/'],
            'units' => ['required', 'numeric', 'gt:0', 'max:999999'],
        ]);
        [$kind, $id] = explode(':', $data['listing']);
        $variant = $kind === 'v' ? \App\Models\ProductVariant::query()->whereKey((int) $id)->whereHas('product', fn ($q) => $q->where('seller_id', $this->shop()->id))->first() : null;
        $product = \App\Models\Product::query()->where('seller_id', $this->shop()->id)->find($variant ? $variant->product_id : (int) $id);
        abort_if($product === null || ($kind === 'v' && $variant === null), 404);
        if (! $row->tracks_stock) {
            return back()->withErrors(['stock' => __(':item does not keep stock.', ['item' => $row->name])]);
        }
        // Only a number the listing really has can follow the item: a product's own stock (no options, or
        // options sharing one stock), or an option that keeps its own
        if ($variant === null && $product->has_variants && ! $product->sharesStock()) {
            return back()->withErrors(['stock' => __('Each option of this product keeps its own stock: link the options one by one.')]);
        }
        if ($variant !== null && $product->sharesStock()) {
            return back()->withErrors(['stock' => __('The options of this product share one stock: link the product.')]);
        }
        $units = \App\Business\Support\Num::toInt((string) $data['units'], \App\Business\Support\Num::QUANTITY);
        if ($units <= 0) {
            return back()->withErrors(['units' => __('One listing unit must be at least 0.001 :unit.', ['unit' => $row->unit])]);
        }
        // One item per listing: the product as a whole, or its options, never both
        if (\App\Business\Models\ItemListing::query()->where('product_id', $product->id)->where(fn ($q) => $variant === null ? $q : $q->where('product_variant_id', $variant->id)->orWhereNull('product_variant_id'))->exists()) {
            return back()->withErrors(['stock' => __('That listing already follows an item.')]);
        }
        \App\Business\Models\ItemListing::query()->create(['item_id' => $row->getKey(), 'product_id' => $product->id, 'product_variant_id' => $variant?->id, 'units' => \App\Business\Support\Num::toDecimal($units, \App\Business\Support\Num::QUANTITY)]);
        \App\Business\Jobs\SyncListingStock::dispatch($this->shop()->id, (int) $row->getKey())->afterCommit();

        return back()->with('success', __('Linked: the listing\'s stock now follows this item.'));
    }

    public function unlink(int $item, int $listing): RedirectResponse
    {
        $this->settings();
        \App\Business\Models\ItemListing::query()->where('item_id', $item)->findOrFail($listing)->delete();

        return back()->with('success', __('Unlinked: the listing\'s stock is set on the stock page again.'));
    }

    public function edit(int $item): View
    {
        $settings = $this->settings();

        return view('seller.business.stock.form', ['item' => Item::query()->findOrFail($item), 'units' => $settings->unitList(), 'examples' => [], 'gst' => \App\Business\Services\DocService::gstBasis()]);
    }

    public function update(Request $request, int $item): RedirectResponse
    {
        $settings = $this->settings();
        $row = Item::query()->findOrFail($item);
        $data = $this->validated($request, $settings->unitList());
        // An item's unit and stock-keeping cannot change once stock has moved: its history is in that unit
        if (StockMove::query()->where('item_id', $row->getKey())->exists()) {
            unset($data['unit'], $data['tracks_stock']);
        }
        $row->fill($data)->save();

        return redirect()->route('seller.business.items.show', $row)->with('success', __('Saved.'));
    }

    public function opening(Request $request, int $item, StockService $stock): RedirectResponse
    {
        $this->settings();
        // Opening stock is booked against the owner's money: the owner's or a manager's (part 11)
        abort_unless(PeopleController::maySetOpenings(), 403);
        $row = Item::query()->findOrFail($item);
        $data = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'unit_cost' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
        ]);

        return $this->done(fn () => $stock->opening($row, Num::toInt((string) $data['quantity'], Num::QUANTITY), Num::toInt((string) $data['unit_cost'], Num::COST), $data['date'], $request->user()), __('Opening stock saved.'));
    }

    public function adjust(Request $request, int $item, StockService $stock): RedirectResponse
    {
        $this->settings();
        $row = Item::query()->findOrFail($item);
        $data = $request->validate([
            'direction' => ['required', 'in:add,remove,waste'],
            'quantity' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'unit_cost' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'reason' => ['required', 'string', 'max:200'],
            'date' => ['required', 'date', 'before_or_equal:today'],
        ]);
        $quantity = Num::toInt((string) $data['quantity'], Num::QUANTITY);
        $cost = isset($data['unit_cost']) ? Num::toInt((string) $data['unit_cost'], Num::COST) : null;

        return $this->done(fn () => match ($data['direction']) {
            'add' => $stock->adjust($row, $quantity, $data['reason'], $data['date'], $cost, 'adjust', $request->user()),
            'remove' => $stock->adjust($row, -$quantity, $data['reason'], $data['date'], null, 'adjust', $request->user()),
            default => $stock->waste($row, $quantity, $data['reason'], $data['date'], $request->user()),
        }, __('Stock updated.'));
    }

    /** A unit of the shop's own (bundle, crate, string of fish...). */
    public function storeUnit(Request $request): RedirectResponse
    {
        $settings = $this->settings();
        $data = $request->validate(['unit' => ['required', 'string', 'max:20', 'regex:/^[\pL\pN .\-]+$/u']]);
        $unit = mb_strtolower(trim($data['unit']));
        if (! in_array($unit, $settings->unitList(), true)) {
            $settings->forceFill(['units' => array_values(array_merge((array) $settings->units, [$unit]))])->save();
        }

        return back()->with('success', __('Unit :unit added.', ['unit' => $unit]));
    }

    public function counts(): View
    {
        $this->settings();

        return view('seller.business.stock.counts', ['counts' => StockCount::query()->withCount('lines')->latest('date')->latest('id')->paginate(20)]);
    }

    public function startCount(Request $request, StockService $stock): RedirectResponse
    {
        $this->settings();
        $data = $request->validate(['date' => ['required', 'date', 'before_or_equal:today']]);
        $count = $stock->startCount($data['date'], null, $request->user());

        return redirect()->route('seller.business.counts.show', $count);
    }

    public function showCount(int $count): View
    {
        $this->settings();
        $row = StockCount::query()->findOrFail($count);

        return view('seller.business.stock.count', ['count' => $row, 'lines' => $row->lines()->with('item')->get()->sortBy(fn ($line) => $line->item?->name)->values()]);
    }

    public function saveCount(Request $request, int $count): RedirectResponse
    {
        $this->settings();
        $row = StockCount::query()->findOrFail($count);
        abort_unless($row->status === 'draft', 404);
        $data = $request->validate(['counted' => ['array'], 'counted.*' => ['nullable', 'numeric', 'min:0', 'max:99999999']]);
        foreach ($row->lines()->get() as $line) {
            $value = $data['counted'][$line->getKey()] ?? null;
            $line->forceFill(['counted' => $value === null || $value === '' ? null : Num::toDecimal(Num::toInt((string) $value, Num::QUANTITY), Num::QUANTITY)])->save();
        }

        if (! $request->boolean('review')) {
            return back()->with('success', __('Saved.'));
        }
        $moved = app(StockService::class)->reviewCount($row);

        return redirect()->route('seller.business.counts.show', ['count' => $row, 'review' => 1])->with('moved', $moved);
    }

    public function postCount(Request $request, int $count, StockService $stock): RedirectResponse
    {
        $this->settings();
        $row = StockCount::query()->findOrFail($count);
        try {
            $changed = $stock->postCount($row, $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['count' => $e->getMessage()]);
        }

        return redirect()->route('seller.business.counts.show', $row)->with('success', trans_choice('Count posted: :count item changed.|Count posted: :count items changed.', $changed, ['count' => $changed]));
    }

    /** Archive an item no longer used (off the list and out of new counts), or bring it back. */
    public function archive(int $item): RedirectResponse
    {
        $this->settings();
        $row = Item::query()->findOrFail($item);
        if (! $row->archived && Num::toInt((string) $row->stock_qty, Num::QUANTITY) !== 0) {
            return back()->withErrors(['stock' => __('Only an item with no stock can be archived.')]);
        }
        $row->forceFill(['archived' => ! $row->archived])->save();

        return back()->with('success', $row->archived ? __('Archived.') : __('Back on the list.'));
    }

    public function undoMove(Request $request, int $move, StockService $stock): RedirectResponse
    {
        $this->settings();
        $row = StockMove::query()->findOrFail($move);
        // Opening stock is booked against the owner's money: the owner's or a manager's to undo, as to enter
        abort_if($row->kind === 'opening' && ! PeopleController::maySetOpenings(), 403);

        return $this->done(fn () => $stock->undoMove($row, $request->user()), __('Undone.'));
    }

    public function undoCount(Request $request, int $count, StockService $stock): RedirectResponse
    {
        $this->settings();
        $row = StockCount::query()->findOrFail($count);

        return $this->done(fn () => $stock->undoCount($row, $request->user()), __('The count is undone.'));
    }

    /** The owner's choice: may stock go below zero (sold before it is entered as bought)? */
    public function belowZero(Request $request): RedirectResponse
    {
        abort_unless($request->user()?->is($this->shop()), 403);
        $settings = $this->settings();
        $settings->forceFill(['allow_negative_stock' => $request->boolean('allow')])->save();

        return back()->with('success', __('Saved.'));
    }

    protected function done(\Closure $action, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (BooksException $e) {
            return back()->withInput()->withErrors(['stock' => $e->getMessage()]);
        }

        return back()->with('success', $message);
    }

    /**
     * @param  list<string>  $units
     * @return array<string, mixed>
     */
    protected function validated(Request $request, array $units): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'name_dv' => ['nullable', 'string', 'max:150'],
            'code' => ['nullable', 'string', 'max:60'],
            'unit' => ['required', Rule::in($units)],
            'kind' => ['required', Rule::in(Item::KINDS)],
            'reorder_level' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'sale_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
        ]);
        $data['tracks_stock'] = $request->boolean('tracks_stock');
        $data['gst_applies'] = $request->boolean('gst_applies');

        return $data;
    }
}
