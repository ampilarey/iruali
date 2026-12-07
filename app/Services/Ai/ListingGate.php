<?php

namespace App\Services\Ai;

use App\Models\AiListing;
use App\Models\User;
use App\Support\Money;
use App\Support\OwnShop;

/**
 * Whether a shop can start another listing with the helper right now: its daily and monthly counts, its fees
 * not yet taken from a payout, and the helper's own monthly budget. The same answer on the website's form and
 * for a photo sent to the Telegram bot.
 */
class ListingGate
{
    public function __construct(protected AiSettings $settings, protected AiBudget $budget, protected AiFees $fees) {}

    /** Why not, in words for the shop; null when it can. */
    public function problem(User $shop): ?string
    {
        $today = AiListing::where('seller_id', $shop->id)->where('created_at', '>=', now()->startOfDay())->count();
        if ($today >= $this->settings->dailyFor($shop)) {
            return __('Your shop has used the listing helper :count times today, the most for one day. Try again tomorrow, or add the product yourself.', ['count' => $this->settings->dailyFor($shop)]);
        }
        $monthly = $this->settings->monthlyListingsFor($shop);
        if ($monthly > 0 && AiListing::where('seller_id', $shop->id)->where('created_at', '>=', now()->startOfMonth())->count() >= $monthly) {
            return __('Your shop has used the listing helper :count times this month, the most for one month. It works again on the 1st; meanwhile, add the product yourself.', ['count' => $monthly]);
        }
        if ($this->fees->overUnpaidLimit($shop)) {
            return __('Your listing helper fees not yet taken from a payout have reached :limit. It works again after your next payout.', ['limit' => Money::format($this->settings->unpaidLimitFor($shop))]);
        }
        if (! $this->budget->allows($shop)) {
            return __('The listing helper has reached its limit for this month. It works again on the 1st; meanwhile, add the product yourself.');
        }

        return null;
    }

    /** A shop that pays must have agreed (its owner, once, on the website) to what the helper costs. */
    public function mustAgree(User $shop): bool
    {
        return ! OwnShop::is($shop) && $shop->ai_listings_agreed_at === null;
    }
}
