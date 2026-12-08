<?php

namespace App\Business\Http\Middleware;

use App\Business\Billing\BusinessAccess;
use App\Business\Billing\ShopFeature;
use App\Business\Support\BusinessContext;
use App\Support\CurrentShop;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The `business` middleware on every Seller Centre → Business tools route (routes/web/business.php),
 * after role:seller, which has chosen the shop (CurrentShop):
 *
 * - `business:stock`: a feature that is off for the shop is a 404; one that is read-only lets pages
 *   be opened (GET, HEAD) and answers anything that would change something with a plain message;
 * - `business` alone (the Business tools page itself): open to every shop.
 *
 * It then sets BusinessContext to the shop, and clears it once the response has been sent.
 */
class BusinessArea
{
    public function handle(Request $request, Closure $next, ?string $feature = null): Response
    {
        $shop = CurrentShop::get();

        if ($feature !== null) {
            $state = BusinessAccess::state($shop, $feature);
            abort_if($state === ShopFeature::OFF, 404);

            if ($state === ShopFeature::READ_ONLY && ! $request->isMethodSafe()) {
                $held = ShopFeature::where('shop_id', $shop->id)->where('feature', $feature)->whereNotNull('held_at')->exists();
                $message = $held
                    ? __('This feature is read-only until its fee is paid. You can still see and download everything.')
                    : __('This feature is read-only: you can see and download everything, but not change it.');

                return $request->expectsJson()
                    ? response()->json(['message' => $message], 403)
                    : back()->with('error', $message);
            }
        }

        BusinessContext::set($shop);

        return $next($request);
    }

    public function terminate(): void
    {
        BusinessContext::clear();
    }
}
