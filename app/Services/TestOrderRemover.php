<?php

namespace App\Services;

use App\Models\EsimOrder;
use App\Models\Order;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Admin → Sample data → Test orders: delete, for good, orders placed while the site was being tried out.
 * An admin ticks them one by one and types DELETE; there is no undo.
 *
 * An order goes with everything that exists only because of it: its lines, each shop's part of it, card
 * payment attempts, refund records, returns, disputes, its conversations and their messages, shop
 * adjustments, its eSIM record, feedback and the transfer slip. What belongs to the customer or to the
 * books is left as it is and only loses its link to the order: loyalty points and wallet entries (balances
 * are not changed), gift cards it bought, bank statement lines. Stock is not put back, a voucher's use is not
 * given back, and an eSIM already issued stays issued at eSIM Access. Nobody is sent a message.
 *
 * An order whose shop part is already in a payout is never deleted: that money went to a shop.
 */
class TestOrderRemover
{
    /**
     * What an admin should know before ticking this order: why it cannot be deleted (or null), and warnings.
     *
     * @return array{blocked: ?string, warnings: list<string>}
     */
    public function describe(Order $order): array
    {
        $parts = DB::table('seller_orders')->where('order_id', $order->id)->get(['payout_id', 'invoice_number', 'deposit_invoice_number']);
        $blocked = $parts->contains(fn ($p) => $p->payout_id !== null) ? 'In a shop payout: cannot be deleted' : null;

        $warnings = [];
        if (in_array($order->payment_status, ['paid', 'deposit_paid'], true)) {
            $warnings[] = 'Paid';
        }
        if ($order->refund_status === 'due') {
            $warnings[] = 'Refund due';
        }
        if ($parts->contains(fn ($p) => $p->invoice_number !== null || $p->deposit_invoice_number !== null)) {
            $warnings[] = 'Has an invoice number';
        }
        $esim = DB::table('esim_orders')->where('order_id', $order->id)->value('status');
        if (in_array($esim, [EsimOrder::READY, EsimOrder::ORDERING], true)) {
            $warnings[] = 'eSIM issued';
        }

        return ['blocked' => $blocked, 'warnings' => $warnings];
    }

    /** Needs the extra tick: real money or a real eSIM may be behind it. */
    public function sensitive(Order $order): bool
    {
        return $this->describe($order)['warnings'] !== [];
    }

    /** Delete the order and what hangs on it. False when it may not be deleted. */
    public function remove(Order $order): bool
    {
        if ($this->describe($order)['blocked'] !== null) {
            return false;
        }

        $slip = $order->payment_slip_path;
        $record = ['order_number' => $order->order_number, 'total' => (float) $order->total_amount, 'payment_method' => $order->payment_method, 'payment_status' => $order->payment_status, 'status' => $order->status, 'placed' => (string) $order->created_at];

        DB::transaction(function () use ($order) {
            $id = $order->id;
            $parts = DB::table('seller_orders')->where('order_id', $id)->pluck('id')->all();
            $returns = DB::table('return_requests')->where('order_id', $id)->pluck('id')->all();

            DB::table('seller_adjustments')->where(fn ($q) => $q->whereIn('seller_order_id', $parts)->orWhereIn('return_request_id', $returns))->delete();
            DB::table('disputes')->where(fn ($q) => $q->where('order_id', $id)->orWhereIn('seller_order_id', $parts))->delete();
            DB::table('return_requests')->where('order_id', $id)->delete(); // their items go with them
            DB::table('refunds')->where('order_id', $id)->delete();
            DB::table('payment_transactions')->where('order_id', $id)->delete();
            $conversations = DB::table('conversations')->where(fn ($q) => $q->where('order_id', $id)->orWhereIn('seller_order_id', $parts))->pluck('id')->all();
            DB::table('messages')->whereIn('conversation_id', $conversations)->delete();
            DB::table('conversations')->whereIn('id', $conversations)->delete();
            DB::table('seller_orders')->where('order_id', $id)->delete();
            DB::table('order_items')->where('order_id', $id)->delete();
            // The eSIM record, feedback and shop-discount uses go with the order row (database cascade)
            DB::table('orders')->where('id', $id)->delete();
        });

        if ($slip) {
            Storage::disk(ManualPaymentService::SLIP_DISK)->delete($slip);
        }
        Audit::record('order.test_removed', null, $record);

        return true;
    }
}
