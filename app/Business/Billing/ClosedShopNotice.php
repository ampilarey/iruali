<?php

namespace App\Business\Billing;

use App\Business\Notifications\ClosedShopRecords;
use App\Events\ShopClosed;
use App\Models\User;
use Throwable;

/**
 * A shop was closed (App\Events\ShopClosed, after commit): when it has Business tools records, it is told
 * they are still its own and where to see and download them (My Account → Business records), and until
 * when. Registered in AppServiceProvider; a failure here never undoes the closing.
 */
class ClosedShopNotice
{
    public function handle(ShopClosed $event): void
    {
        try {
            $shop = User::query()->find($event->shopId);
            if ($shop === null) {
                return;
            }
            // Its tools are switched off now (ListingFollower does the same; doing it twice changes nothing),
            // so the 90 days are counted from today whichever of the two hears the event first
            BusinessAccess::shopClosed($shop);
            if (BusinessAccess::keepsRecords($shop)) {
                $shop->notify(new ClosedShopRecords($shop->status === 'suspended' ? null : BusinessAccess::keptUntil($shop)));
            }
        } catch (Throwable $e) {
            report($e);
        }
    }
}
