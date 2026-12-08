<?php

namespace App\Business\Jobs;

use App\Business\Models\ItemListing;
use App\Business\Models\Party;
use App\Business\Models\StockMove;
use App\Business\Services\Books;
use App\Business\Services\StockLedger;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\OrderItem;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

/**
 * A marketplace order line moved a linked listing's stock (ListingFollower): the item follows. Out:
 * issued at its average cost (cost of goods sold) and the line's price booked as a sale owed by iruali
 * until the payout. Back: received again at the cost it left at, and the sale undone for those units.
 * The stock move's key makes a repeat change nothing.
 */
class FollowListingStock implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public function __construct(public int $orderItemId, public string $direction, public int $quantity, public string $key) {}

    public function handle(StockLedger $ledger, Books $books): void
    {
        $line = OrderItem::query()->with(['product.seller', 'variant'])->find($this->orderItemId);
        $shop = $line?->product?->seller;
        if ($line === null || $shop === null) {
            return;
        }
        BusinessContext::for($shop, function () use ($line, $ledger, $books) {
            $listing = ItemListing::query()->with('item')->where('product_id', $line->product_id)
                ->where(fn ($q) => $q->where('product_variant_id', $line->product_variant_id)->orWhereNull('product_variant_id'))
                ->orderByRaw('product_variant_id IS NULL')->first();
            if ($listing === null || $listing->item === null || StockMove::query()->where('key', $this->key)->exists()) {
                return; // unlinked since, or done already
            }
            // Item units: listing units × the item's units in one; a shared-stock option counts its own units
            $perListing = Num::toInt((string) $listing->units, Num::QUANTITY);
            $optionUnits = $listing->product_variant_id === null && $line->variant !== null && $line->product?->sharesStock() ? max(1, (int) $line->variant->units) : 1;
            $quantity = $this->quantity * $optionUnits * $perListing;
            $price = Num::toInt((string) $line->price, Num::MONEY) * $this->quantity;
            $iruali = Party::query()->firstOrCreate(['name' => 'iruali (online sales)'], ['is_customer' => true]);

            DB::transaction(function () use ($listing, $line, $ledger, $books, $quantity, $price, $iruali) {
                $label = __('Online order :number', ['number' => (string) \App\Models\Order::query()->whereKey($line->order_id)->value('order_number')]);
                if ($this->direction === 'out') {
                    $move = $ledger->move($listing->item, -$quantity, 'issue', today(), null, $this->key, $label, 'order_item', $line->id);
                    $cost = abs(Num::toInt((string) $move->value, Num::MONEY));
                    $lines = [['account' => 'receivable', 'party' => $iruali, 'debit' => $price], ['account' => 'sales', 'credit' => $price]];
                    if ($cost > 0) {
                        $lines[] = ['account' => 'cogs', 'debit' => $cost];
                        $lines[] = ['account' => 'stock', 'credit' => $cost];
                    }
                    if ($price > 0 || $cost > 0) {
                        $books->post(today(), $label, array_values(array_filter($lines, fn ($l) => ($l['debit'] ?? $l['credit'] ?? 0) > 0)), 'order_item', $line->id);
                    }

                    return;
                }
                // Back: at the cost these units left at (their share of the line's issue)
                $out = StockMove::query()->where('key', 'order-item:'.$line->id.':out')->first();
                $outQty = $out ? abs(Num::toInt((string) $out->quantity, Num::QUANTITY)) : 0;
                $cost = $out && $outQty > 0 ? Num::divideRounded(abs(Num::toInt((string) $out->value, Num::MONEY)) * min($quantity, $outQty), $outQty) : null;
                $ledger->move($listing->item, $quantity, 'receipt', today(), null, $this->key, $label, 'order_item', $line->id, null, null, $cost);
                $cost ??= 0;
                $lines = [['account' => 'sales', 'debit' => $price], ['account' => 'receivable', 'party' => $iruali, 'credit' => $price]];
                if ($cost > 0) {
                    $lines[] = ['account' => 'stock', 'debit' => $cost];
                    $lines[] = ['account' => 'cogs', 'credit' => $cost];
                }
                if ($price > 0) {
                    $books->post(today(), __('Back from :label', ['label' => $label]), $lines, 'order_item', $line->id);
                }
            });
        });
    }
}
