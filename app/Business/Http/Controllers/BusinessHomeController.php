<?php

namespace App\Business\Http\Controllers;

use App\Business\Billing\BusinessAccess;
use App\Business\Billing\BusinessBilling;
use App\Business\Billing\ShopFeature;
use App\Business\Billing\ShopFeatureCharge;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\CurrentShop;
use App\Support\OwnShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Seller Centre → Business tools (docs/BUSINESS_TOOLS_BUILD.md, part 1): every feature with what it
 * does, whether this shop has it, its price and next charge, "Ask iruali to switch this on", and the
 * shop's charges with their receipts.
 */
class BusinessHomeController extends Controller
{
    protected function shop(): User
    {
        return CurrentShop::get();
    }

    public function home(BusinessBilling $billing): View
    {
        $shop = $this->shop();
        $billing->settleFromPayouts($shop->id); // a payout paid since the last nightly run shows as paid now, and its feature is on
        $rows = ShopFeature::where('shop_id', $shop->id)->get()->keyBy('feature');

        $features = collect((array) config('business.features'))->map(fn (array $info, string $key) => [
            'key' => $key,
            'info' => $info,
            'state' => BusinessAccess::state($shop, $key),
            'row' => $rows->get($key),
        ]);

        return view('seller.business.home', [
            'shop' => $shop,
            'features' => $features,
            'ownShop' => OwnShop::is($shop),
            'charges' => ShopFeatureCharge::where('shop_id', $shop->id)->with('shopFeature')->latest('period_from')->latest('id')->limit(24)->get(),
            'due' => (float) ShopFeatureCharge::where('shop_id', $shop->id)->where('status', ShopFeatureCharge::DUE)->sum('amount'),
            // A shop with a tool switched on that has not chosen its kind of business yet is asked to
            'needsSetup' => BusinessAccess::readable($shop, 'people') && \App\Business\Models\Setting::current() === null,
        ]);
    }

    /** "Ask iruali to switch this on": at most once a week per feature; it shows in the admin inbox. */
    public function ask(string $feature): RedirectResponse
    {
        $shop = $this->shop();
        abort_unless(array_key_exists($feature, (array) config('business.features')) && $feature !== 'people', 404);
        if (BusinessAccess::on($shop, $feature)) {
            return back();
        }

        $row = ShopFeature::firstOrNew(['shop_id' => $shop->id, 'feature' => $feature]);
        if ($row->asked_at !== null && $row->asked_at->gt(now()->subWeek())) {
            return back()->with('success', __('You have already asked. iruali will let you know when it is switched on for your shop.'));
        }
        $row->forceFill(['asked_at' => now()] + ($row->exists ? [] : ['state' => ShopFeature::OFF]))->save();

        return back()->with('success', __('Thank you. iruali will look at your request and let you know.'));
    }

    public function receipt(int $charge): View
    {
        $row = ShopFeatureCharge::where('shop_id', $this->shop()->id)->where('status', ShopFeatureCharge::PAID)->findOrFail($charge);
        app(\App\Services\GstService::class)->numberBusinessReceipt($row);

        return view('business.receipt', ['charge' => $row->fresh() ?? $row, 'back' => route('seller.business.home')]);
    }

    /** Seller Centre → Help → Business tools (part 13). */
    public function help(\Illuminate\Http\Request $request): View
    {
        return view('seller.business.help', ['feature' => is_string($request->query('feature')) ? $request->query('feature') : null]);
    }
}
