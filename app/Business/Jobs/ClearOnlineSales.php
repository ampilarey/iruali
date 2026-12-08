<?php

namespace App\Business\Jobs;

use App\Business\Models\Account;
use App\Business\Models\EntryLine;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Services\PaymentService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\OrderItem;
use App\Models\SellerOrder;
use App\Models\SellerPayout;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * A payout was paid (part 10): what iruali owed the shop for the linked lines of the paid parts (their
 * price less iruali's commission, less anything put back) is recorded as received into the bank,
 * once per payout.
 */
class ClearOnlineSales implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public int $payoutId) {}

    public function handle(PaymentService $payments): void
    {
        $payout = SellerPayout::query()->with('seller')->find($this->payoutId);
        if ($payout === null || $payout->seller === null || $payout->status !== 'paid') {
            return;
        }
        BusinessContext::for($payout->seller, function () use ($payout, $payments) {
            $reference = 'Payout #'.$payout->id;
            $iruali = Party::query()->where('name', 'iruali (online sales)')->first();
            if ($iruali === null || Payment::query()->where('party_id', $iruali->getKey())->where('reference', $reference)->exists()) {
                return;
            }
            $orderIds = SellerOrder::query()->where('payout_id', $payout->id)->where('seller_id', $payout->seller_id)->pluck('order_id');
            $lineIds = OrderItem::query()->whereIn('order_id', $orderIds)->whereHas('product', fn ($q) => $q->where('seller_id', $payout->seller_id))->pluck('id');
            $net = EntryLine::query()->where('party_id', $iruali->getKey())
                ->whereIn('entry_id', fn ($q) => $q->select('id')->from('biz_entries')->where('shop_id', $payout->seller_id)->where('source_type', 'order_item')->whereIn('source_id', $lineIds))
                ->get()->sum(fn (EntryLine $l) => Num::toInt((string) $l->debit, Num::MONEY) - Num::toInt((string) $l->credit, Num::MONEY));
            $bank = Account::query()->where('key', 'bank')->first();
            if ($net > 0 && $bank !== null) {
                $payments->record($iruali, 'in', (int) $net, $payout->paid_at ?? now(), $bank, 'transfer', $reference, __('iruali payout'));
            }
        });
    }
}
