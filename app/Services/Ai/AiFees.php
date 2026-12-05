<?php

namespace App\Services\Ai;

use App\Models\AiListing;
use App\Models\SellerAdjustment;
use App\Models\User;
use App\Support\OwnShop;
use Illuminate\Support\Facades\DB;

/**
 * The listing helper's fee for shops other than iruali's own (docs/AI_LISTING_BUILD.md, Part 5).
 *
 * When a draft becomes ready, a free try is used if the shop has one left; otherwise the fee set in Admin →
 * Listing helper is recorded as a deduction (SellerAdjustment, a negative amount) that the shop's next payout
 * settles, like a return deduction, and that shows on the shop's earnings page. A failed read is never
 * charged, iruali's own shop never is, and a listing is charged at most once (ai_listings.fee is set once,
 * under a row lock; seller_adjustments.ai_listing_id is unique).
 */
class AiFees
{
    public function __construct(protected AiSettings $settings) {}

    public function charge(AiListing $listing): void
    {
        DB::transaction(function () use ($listing) {
            $row = AiListing::whereKey($listing->id)->lockForUpdate()->first();
            if (! $row || $row->fee !== null || $row->status !== AiListing::READY) {
                return;
            }
            $shop = User::whereKey($row->seller_id)->lockForUpdate()->first();
            if (! $shop || OwnShop::is($shop)) {
                return;
            }
            if ($shop->ai_listing_free_left > 0) {
                $shop->forceFill(['ai_listing_free_left' => $shop->ai_listing_free_left - 1])->save();
                $row->forceFill(['fee' => 0])->save();

                return;
            }
            $fee = $this->settings->feeFor($shop); // the shop's own fee when it has one
            if ($fee > 0) {
                SellerAdjustment::create([
                    'seller_id' => $shop->id,
                    'amount' => -$fee,
                    'reason' => mb_substr('Listing helper: '.$row->title(), 0, 255),
                    'ai_listing_id' => $row->id,
                ]);
            }
            $row->forceFill(['fee' => $fee])->save();
        });
    }

    /** MVR of the shop's helper fees not yet settled in a payout. */
    public function unpaid(User $shop): float
    {
        return round(abs((float) SellerAdjustment::where('seller_id', $shop->id)->whereNotNull('ai_listing_id')->whereNull('payout_id')->sum('amount')), 2);
    }

    /** Whether unpaid fees stop new uploads for this shop. */
    public function overUnpaidLimit(User $shop): bool
    {
        $limit = $this->settings->unpaidLimitFor($shop);

        return $limit > 0 && ! OwnShop::is($shop) && $this->unpaid($shop) >= $limit;
    }
}
