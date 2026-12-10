<?php

namespace App\Services;

use App\Models\OrderItem;
use App\Models\ReturnRequest;
use App\Models\SellerAdjustment;
use App\Models\SellerOrder;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\ReturnRequested;
use App\Notifications\ReturnUpdated;
use App\Support\Company;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Returns and refunds.
 *
 * requested → approved (refund amount set, stock optionally returned, the shop's share taken back
 * from its earnings) → refunded (money sent back, reference recorded); or → rejected.
 */
class ReturnService
{
    public const DISK = 'local';

    /**
     * Can the customer ask to return items from this shop's part? Delivered, within the return
     * window, nothing already open for it, and something left to return.
     */
    public function canRequest(SellerOrder $part, User $user): bool
    {
        // A travel eSIM is not something that can be sent back
        if ($part->order?->isEsimOrder()) {
            return false;
        }

        return $part->order?->user_id === $user->id
            && $part->order->payment_status === 'paid' // nothing to give back yet on an unpaid order (pay later, cash not recorded)
            && $part->status === 'delivered'
            && $this->withinWindow($part)
            && ! $part->returnRequests()->whereIn('status', ['requested', 'approved'])->exists()
            && ! $part->disputes()->open()->exists() // the dispute decides first: both could refund the same items
            && $this->returnableItems($part)->isNotEmpty();
    }

    public function withinWindow(SellerOrder $part): bool
    {
        $delivered = $part->delivered_at ?? $part->updated_at;
        // An order paid after it was delivered (cash recorded later, a pay-later invoice): a return can only
        // be asked for once it is paid (canRequest()), so the days count from the payment
        $paidAt = $part->order?->paid_at;
        if ($delivered && $paidAt && $paidAt->gt($delivered)) {
            $delivered = $paidAt;
        }

        return $delivered && $delivered->copy()->addDays(Company::returnWindowDays())->endOfDay()->isFuture();
    }

    /**
     * This shop's order items with how many can still be returned (not in an earlier, non-rejected request).
     *
     * @return Collection<int, array{item: \App\Models\OrderItem, max: int}>
     */
    public function returnableItems(SellerOrder $part): Collection
    {
        $returned = DB::table('return_request_items')
            ->join('return_requests', 'return_requests.id', '=', 'return_request_items.return_request_id')
            ->where('return_requests.seller_order_id', $part->id)
            ->where('return_requests.status', '!=', 'rejected')
            ->selectRaw('order_item_id, sum(quantity) as qty')
            ->groupBy('order_item_id')
            ->pluck('qty', 'order_item_id');

        return $part->items()->with('product')->get()
            ->map(fn ($item) => ['item' => $item, 'max' => max(0, $item->quantity - (int) ($returned[$item->id] ?? 0))])
            ->filter(fn ($row) => $row['max'] > 0)
            ->values();
    }

    /**
     * @param  array<int, int>  $quantities  order_item_id => quantity to return
     */
    public function request(SellerOrder $part, User $user, array $quantities, string $reason, ?string $details, ?UploadedFile $photo): ?ReturnRequest
    {
        $returnable = $this->returnableItems($part)->keyBy(fn ($row) => $row['item']->id);
        $lines = collect($quantities)
            ->map(fn ($qty, $itemId) => ['id' => (int) $itemId, 'qty' => (int) $qty])
            ->filter(fn ($l) => $l['qty'] > 0 && isset($returnable[$l['id']]))
            ->map(fn ($l) => ['id' => $l['id'], 'qty' => min($l['qty'], $returnable[$l['id']]['max'])]);

        if ($lines->isEmpty()) {
            return null;
        }

        // What the customer actually paid for these units: the shop's discounts are shared over them
        $lines = $lines->map(fn ($l) => $l + ['value' => $this->unitsValue($returnable[$l['id']]['item'], $l['qty'])]);
        $value = $lines->sum('value');

        $request = DB::transaction(function () use ($part, $user, $lines, $reason, $details, $photo, $value) {
            // The part locked and checked again: two requests sent at the same moment can't both be opened
            // (one open request per part), so the same items can't be asked for twice
            SellerOrder::whereKey($part->id)->lockForUpdate()->first(['id']);
            if (! $this->canRequest($part->fresh(), $user)) {
                return null;
            }

            $request = ReturnRequest::create([
                'order_id' => $part->order_id,
                'seller_order_id' => $part->id,
                'user_id' => $user->id,
                'status' => 'requested',
                'reason' => $reason,
                'details' => $details,
                'photo_path' => $photo?->storeAs('return-photos', $part->order->order_number.'-'.Str::random(8).'.'.$photo->extension(), self::DISK),
                'items_value' => round($value, 2),
            ]);
            foreach ($lines as $line) {
                $request->items()->create(['order_item_id' => $line['id'], 'quantity' => $line['qty'], 'refund_value' => $line['value']]);
            }

            return $request;
        });
        if (! $request) {
            return null;
        }

        $this->notifyRequested($request);

        return $request;
    }

    /**
     * What the customer paid for $count more units of an order item: the line's total after the
     * shop's discounts (multi-buy, shop code), pro rata to the units. It is the value of every unit
     * returned so far plus these, round(net × units / quantity), less what earlier returns of the
     * line already took, so returning all the units, at once or in several requests, gives back
     * exactly the line's net total.
     */
    public function unitsValue(OrderItem $item, int $count): float
    {
        $quantity = max(1, (int) $item->quantity);
        // What was actually paid: after the shop's discounts and the line's share of the iruali voucher and points
        $net = ShopDiscountService::toLaari($item->paidTotal());

        // Returns from before refund values were kept were valued at the item's price
        $earlier = DB::table('return_request_items')
            ->join('return_requests', 'return_requests.id', '=', 'return_request_items.return_request_id')
            ->join('order_items', 'order_items.id', '=', 'return_request_items.order_item_id')
            ->where('return_request_items.order_item_id', $item->id)
            ->where('return_requests.status', '!=', 'rejected')
            ->selectRaw('COALESCE(SUM(return_request_items.quantity), 0) AS units, COALESCE(SUM(COALESCE(return_request_items.refund_value, return_request_items.quantity * order_items.price)), 0) AS value')
            ->first();
        $units = min($quantity, (int) ($earlier->units ?? 0) + $count);
        $taken = ShopDiscountService::toLaari($earlier->value ?? 0);

        // Round half up, in laari: net × units / quantity
        $upTo = intdiv(2 * $net * $units + $quantity, 2 * $quantity);

        return max(0, $upTo - $taken) / 100;
    }

    /**
     * The refund we suggest: the items, plus delivery when the shop was at fault: its own delivery
     * charge when it delivered the part itself, else the order's delivery fee when it is the only
     * shop in the order. Admins can change it.
     */
    public function suggestedRefund(ReturnRequest $request): float
    {
        $order = $request->order;
        if ($order->payment_status !== 'paid') {
            return 0.0; // nothing was paid, so nothing to send back
        }
        $part = $request->sellerOrder;
        // The items, less what earlier refunds on the part (a dispute) already gave back for them
        $refund = $part ? min((float) $request->items_value, \App\Support\RefundSplit::goodsLeft($part, 'return', (int) $request->id)) : (float) $request->items_value;

        if (in_array($request->reason, ReturnRequest::SHOP_FAULT, true)) {
            if ($part?->delivery_fee_to_shop) {
                $refund += $part->shopDeliveryCharge();
            } elseif ($order->sellerOrders()->count() === 1) {
                $refund += (float) $order->shipping_amount;
            }
        }

        return round(min($refund, $this->refundableLeft($request)), 2);
    }

    /**
     * Most that can still be refunded on the order: its total minus other approved returns and
     * dispute refunds (those go to the order's "refund due"). Nothing once the order was cancelled
     * (its whole payment is refunded then).
     */
    public function refundableLeft(ReturnRequest $request): float
    {
        if ($request->order->status === 'cancelled') {
            return 0.0;
        }
        $taken = (float) ReturnRequest::where('order_id', $request->order_id)
            ->whereIn('status', ['approved', 'refunded'])->whereKeyNot($request->id)->sum('refund_amount');
        $taken += (float) \App\Models\Dispute::where('order_id', $request->order_id)->whereNotNull('amount_resolved')->sum('amount_resolved');
        $taken += (float) \App\Models\SellerOrder::where('order_id', $request->order_id)->sum('cancelled_refund'); // a shop's part cancelled on its own

        return max(0, round((float) $request->order->total_amount - $taken, 2));
    }

    public function approve(ReturnRequest $request, float $refund, bool $restock, ?string $note, User $admin): bool
    {
        if ($request->status !== 'requested' || $refund < 0 || $refund > $this->refundableLeft($request) + 0.001) {
            return false;
        }
        // Nor more than is left on this shop's part: its items and delivery as paid, less returns and
        // dispute refunds already decided on it
        if ($request->sellerOrder && $refund > app(DisputeService::class)->maxClaim($request->sellerOrder) + 0.001) {
            return false;
        }
        // No money back, and nothing taken from the shop, on an order that was never paid (a card
        // order left unpaid, cash not yet confirmed): the items can still come back with a refund of 0
        $paid = $request->order->payment_status === 'paid';
        if (! $paid && $refund > 0) {
            return false;
        }

        $approved = DB::transaction(function () use ($request, $refund, $restock, $note, $admin, $paid) {
            // The caps again under the order's lock (DisputeService::resolve() takes the same one): a
            // dispute decided on the part at the same moment is counted, not refunded a second time
            \App\Models\Order::whereKey($request->order_id)->lockForUpdate()->first();
            if ($refund > $this->refundableLeft($request) + 0.001
                || ($request->sellerOrder && $refund > app(DisputeService::class)->maxClaim($request->sellerOrder) + 0.001)) {
                return false;
            }

            // Only from "requested", in one statement: a second approval at the same moment changes
            // no row and stops here (no second restock or shop deduction)
            $changes = [
                'status' => 'approved',
                'refund_amount' => round($refund, 2),
                'restocked' => $restock,
                'admin_note' => $note,
                'resolved_by' => $admin->id,
                'resolved_at' => now(),
            ];
            if (ReturnRequest::whereKey($request->id)->where('status', 'requested')->update($changes) === 0) {
                return false;
            }
            $request->forceFill($changes)->syncOriginal();

            if ($restock) {
                foreach ($request->items()->with('orderItem.product')->get() as $line) {
                    if ($line->orderItem?->product) {
                        app(OrderService::class)->restock($line->orderItem->product, $line->orderItem->product_variant_id, $line->quantity);
                        \App\Events\OrderStockPutBack::dispatch((int) $line->orderItem->id, (int) $line->quantity, 'return:'.$line->id);
                    }
                }
            }

            // Points the customer spent on these items go back to them (iruali's to give: nothing to send
            // by bank or card, so it happens with the decision)
            $points = $this->pointsFor($request, (float) $refund);
            if ($points > 0 && $request->order->user) {
                ReturnRequest::whereKey($request->id)->update(['points_returned' => $points]);
                $request->forceFill(['points_returned' => $points])->syncOriginal();
                app(PointsService::class)->record($request->order->user, $points, 'refund', $request->order, __('Redeemed points returned'));
            }

            // Take back what the shop earned on the returned items: their value after its own discounts
            // (the voucher and points were iruali's) less commission, for the part of them refunded, and
            // its own delivery charge refunded beyond the items (App\Support\RefundSplit)
            $part = $request->sellerOrder;
            if ($paid && $part?->seller_id) {
                $shopShare = \App\Support\RefundSplit::of($part, (float) $refund, (float) $request->items_value, $request->itemsNetValue(), \App\Support\RefundSplit::others($part, 'return', (int) $request->id))['shop_gives_back'];
                if ($shopShare > 0) {
                    SellerAdjustment::create([
                        'seller_id' => $part->seller_id,
                        'amount' => -$shopShare,
                        'reason' => 'Return on order '.$request->order->order_number,
                        'return_request_id' => $request->id,
                    ]);
                }
            }

            return true;
        });
        if (! $approved) {
            return false;
        }
        if ($refund > 0) {
            app(OrderService::class)->takeBackEarnedPoints($request->order->fresh());
        }

        $this->notifyCustomer($request->fresh());

        return true;
    }

    /**
     * Points to give back with a return: the part of the order's redeemed points that was spent on
     * the units coming back (PaidShares), in the same proportion as the money refunded for them (a
     * return refunded at half its value returns half), and never more than the order still holds.
     * An unpaid order has no money to compare: the points spent on the items come back whole.
     */
    public function pointsFor(ReturnRequest $request, float $refund): int
    {
        $order = $request->order;
        $redeemed = (int) $order->points_redeemed;
        if ($redeemed <= 0) {
            return 0;
        }
        $shares = \App\Support\PaidShares::shares($order)['points'];
        $total = array_sum($shares);
        if ($total <= 0) {
            return 0;
        }

        $spent = 0.0; // laari of the points discount that sat on the returned units
        foreach ($request->items()->with('orderItem')->get() as $line) {
            $item = $line->orderItem;
            if ($item && isset($shares[$item->id])) {
                $spent += $shares[$item->id] * min(1, (int) $line->quantity / max(1, (int) $item->quantity));
            }
        }

        $value = (float) $request->items_value;
        $ratio = $order->payment_status === 'paid' && $value > 0 ? min(1, max(0, $refund) / $value) : 1;
        $left = $redeemed - (int) ReturnRequest::where('order_id', $order->id)->whereKeyNot($request->id)->sum('points_returned')
            - (int) \App\Models\Dispute::where('order_id', $order->id)->sum('points_returned');

        return max(0, min($left, (int) floor($redeemed * $spent * $ratio / $total)));
    }

    public function reject(ReturnRequest $request, ?string $note, User $admin): bool
    {
        if ($request->status !== 'requested') {
            return false;
        }

        // Only from "requested", in one statement: an approval at the same moment wins, and the return
        // is never left "rejected" with its refund, restock and points already done
        $changes = ['status' => 'rejected', 'admin_note' => $note, 'resolved_by' => $admin->id, 'resolved_at' => now()];
        if (ReturnRequest::whereKey($request->id)->where('status', 'requested')->update($changes) === 0) {
            return false;
        }
        $request->forceFill($changes)->syncOriginal();
        $this->notifyCustomer($request->fresh());

        return true;
    }

    public function markRefunded(ReturnRequest $request, string $reference): bool
    {
        // Only money that was paid, and an amount to send back
        if ($request->status !== 'approved' || $request->order->payment_status !== 'paid' || (float) $request->refund_amount <= 0) {
            return false;
        }

        // Only from "approved", in one statement: recorded once (the wallet is credited only when this changed a row)
        $changes = ['status' => 'refunded', 'refund_reference' => $reference, 'refunded_at' => now()];
        if (ReturnRequest::whereKey($request->id)->where('status', 'approved')->update($changes) === 0) {
            return false;
        }
        $request->forceFill($changes)->syncOriginal();
        $this->notifyCustomer($request->fresh());

        return true;
    }

    protected function notifyRequested(ReturnRequest $request): void
    {
        \App\Support\TeamAlerts::send('return_requested', 'iruali: return requested on '.$request->order?->order_number.($request->sellerOrder ? ' ('.$request->sellerOrder->shopName().')' : '').', '.\App\Support\Money::format($request->items_value).' of items.', route('admin.returns.show', $request), \App\Services\Telegram\TeamDecisions::returnButtons($request)); // the refund is decided later

        try {
            if ($seller = $request->sellerOrder?->seller) {
                $seller->notify(new ReturnRequested($request));
            }
            if ($email = trim((string) Setting::get('contact_email'))) {
                Notification::route('mail', $email)->notify(new ReturnRequested($request));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    protected function notifyCustomer(ReturnRequest $request): void
    {
        try {
            $request->user?->notify(new ReturnUpdated($request));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
