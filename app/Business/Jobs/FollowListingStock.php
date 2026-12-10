<?php

namespace App\Business\Jobs;

use App\Business\Billing\BusinessAccess;
use App\Business\Listings\OnlineSales;
use App\Business\Models\Item;
use App\Business\Models\ItemListing;
use App\Business\Models\StockMove;
use App\Business\Services\Books;
use App\Business\Services\StockLedger;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\SellerOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A marketplace order line moved a linked listing's stock (ListingFollower): the item follows, while
 * the shop's stock feature is on.
 *
 * Out: the listing is linked now, so the item is issued for those units at its average cost (cost of
 * goods sold). Back (a cancel or a return): only what went out for the line and has not come back yet
 * is received again, at its share of what it left at, found from the line's own moves (so it still
 * comes back after the listing was unlinked); nothing went out, nothing comes back. The stock move's
 * key, checked under the item's lock, makes a repeat (or a copy running at the same moment) change
 * nothing, and the entry is written only with a move that is new. The part's online sale then follows
 * (OnlineSales::sync()). Dated today, or the first open day when the books are closed through today
 * (OnlineSales::bookingDay()): the order is not refused, so neither is the item's move.
 */
class FollowListingStock implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public int $orderItemId, public string $direction, public int $quantity, public string $key) {}

    public function handle(StockLedger $ledger, Books $books, OnlineSales $sales): void
    {
        $line = OrderItem::query()->with(['product' => fn ($q) => $q->withTrashed()->with('seller'), 'variant'])->find($this->orderItemId);
        $shop = $line?->product?->seller;
        if ($line === null || $shop === null || $this->quantity <= 0 || ! BusinessAccess::on($shop, 'stock')) {
            return; // read-only or off: Business tools cannot act, and the listing is the shop's to set
        }
        BusinessContext::for($shop, function () use ($line, $ledger, $books, $sales, $shop) {
            $part = SellerOrder::query()->where('order_id', $line->order_id)->where('seller_id', $shop->id)->first();
            $label = __('Online order :number', ['number' => (string) Order::withTrashed()->whereKey($line->order_id)->value('order_number')]);
            $day = $sales->bookingDay(); // today, or the first open day when the books are closed through today
            $this->direction === 'out' ? $this->out($line, $part, $label, $ledger, $books, $day) : $this->back($line, $label, $ledger, $books, $day);
            if ($part !== null) {
                $sales->sync($part);
            }
        });
    }

    protected function out(OrderItem $line, ?SellerOrder $part, string $label, StockLedger $ledger, Books $books, Carbon $day): void
    {
        // An order or shop part cancelled before this ran took nothing in the end
        $order = Order::withTrashed()->find($line->order_id);
        if ($order === null || $order->status === 'cancelled' || $part?->cancelled_alone_at !== null) {
            return;
        }
        $listing = ItemListing::query()->with('item')->where('product_id', $line->product_id)
            ->where(fn ($q) => $q->where('product_variant_id', $line->product_variant_id)->orWhereNull('product_variant_id'))
            ->orderByRaw('product_variant_id IS NULL')->first();
        if ($listing === null || $listing->item === null) {
            return; // not linked
        }
        // Item units: listing units × the item's units in one; a shared-stock option counts its own units
        $perListing = Num::toInt((string) $listing->units, Num::QUANTITY);
        $optionUnits = $listing->product_variant_id === null && $line->variant !== null && $line->product?->sharesStock() ? max(1, (int) $line->variant->units) : 1;
        $quantity = $this->quantity * $optionUnits * $perListing;
        if ($quantity <= 0) {
            return;
        }
        $item = $listing->item;
        DB::transaction(function () use ($item, $quantity, $line, $label, $ledger, $books, $day) {
            $move = $ledger->move($item, -$quantity, 'issue', $day, null, $this->key, $label, 'order_item', (int) $line->id);
            $cost = abs(Num::toInt((string) $move->value, Num::MONEY));
            if ($move->wasRecentlyCreated && $cost > 0) {
                $books->post($day, $label, [['account' => 'cogs', 'debit' => $cost], ['account' => 'stock', 'credit' => $cost]], 'order_item', (int) $line->id);
            }
        });
    }

    protected function back(OrderItem $line, string $label, StockLedger $ledger, Books $books, Carbon $day): void
    {
        $itemId = OnlineSales::lineMoves((int) $line->id)['item_id'];
        $item = $itemId !== null ? Item::query()->find($itemId) : null;
        if ($item === null) {
            return; // nothing went out for this line: nothing comes back
        }
        DB::transaction(function () use ($item, $line, $label, $ledger, $books, $day) {
            // Read the line's moves under the item's lock, so two put-backs at once never both take the same units
            Item::query()->whereKey($item->getKey())->lockForUpdate()->first();
            if (StockMove::query()->where('key', $this->key)->exists()) {
                return; // done already
            }
            $moves = OnlineSales::lineMoves((int) $line->id);
            $left = $moves['out'] - $moves['back'];
            $taken = OnlineSales::taken($line);
            if ($left <= 0) {
                return;
            }
            // These listing units in item units, as they went out for this line; never more than is still out
            $quantity = $taken > 0 ? min($left, Num::divideRounded($this->quantity * $moves['out'], $taken)) : $left;
            if ($quantity <= 0) {
                return;
            }
            $cost = Num::divideRounded(max(0, $moves['out_value'] - $moves['back_value']) * $quantity, $left);
            $move = $ledger->move($item, $quantity, 'receipt', $day, null, $this->key, __('Back from :label', ['label' => $label]), 'order_item', (int) $line->id, null, null, $cost);
            if ($move->wasRecentlyCreated && $cost > 0) {
                $books->post($day, __('Back from :label', ['label' => $label]), [['account' => 'stock', 'debit' => $cost], ['account' => 'cogs', 'credit' => $cost]], 'order_item', (int) $line->id);
            }
        });
    }
}
