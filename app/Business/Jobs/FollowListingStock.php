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
                    // iruali's commission on the line (its share of the shop part's commission) is the shop's expense
                    $commission = $this->commission($line, $price);
                    if ($commission > 0) {
                        $lines[] = ['account' => 'expense.iruali', 'debit' => $commission];
                        $lines[] = ['account' => 'receivable', 'party' => $iruali, 'credit' => $commission];
                    }
                    if ($price > 0 || $cost > 0) {
                        $books->post(today(), $label, array_values(array_filter($lines, fn ($l) => ($l['debit'] ?? $l['credit'] ?? 0) > 0)), 'order_item', $line->id);
                    }

                    return;
                }
                // Back: at the cost these units left at (their share of what the line issued, at checkout or as pre-order stock)
                $outs = StockMove::query()->where('source_type', 'order_item')->where('source_id', $line->id)->where('quantity', '<', 0)->get();
                $outQty = abs($outs->sum(fn ($m) => Num::toInt((string) $m->quantity, Num::QUANTITY)));
                $outValue = abs($outs->sum(fn ($m) => Num::toInt((string) $m->value, Num::MONEY)));
                $cost = $outQty > 0 ? Num::divideRounded($outValue * min($quantity, $outQty), $outQty) : null;
                $ledger->move($listing->item, $quantity, 'receipt', today(), null, $this->key, $label, 'order_item', $line->id, null, null, $cost);
                $cost ??= 0;
                $commission = $this->commission($line, $price);
                $lines = [['account' => 'sales', 'debit' => $price], ['account' => 'receivable', 'party' => $iruali, 'credit' => $price - $commission]];
                if ($commission > 0) {
                    $lines[] = ['account' => 'expense.iruali', 'credit' => $commission];
                }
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

    /** iruali's commission on these units: the shop part's commission shared by the line's price, in laari. */
    protected function commission(OrderItem $line, int $price): int
    {
        $part = \App\Models\SellerOrder::query()->where('order_id', $line->order_id)->where('seller_id', $line->product?->seller_id)->first();
        $commission = Num::toInt((string) ($part->commission_amount ?? '0'), Num::MONEY);
        $subtotal = Num::toInt((string) ($part->subtotal ?? '0'), Num::MONEY);

        return $commission > 0 && $subtotal > 0 ? min($price, Num::divideRounded($commission * $price, $subtotal)) : 0;
    }
}
