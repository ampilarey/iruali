<?php

namespace App\Business\Http\Controllers\Admin;

use App\Business\Billing\BusinessBilling;
use App\Business\Billing\ShopFeature;
use App\Business\Billing\ShopFeatureCharge;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Audit;
use App\Support\OwnShop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

/**
 * Admin → Business tools (docs/BUSINESS_TOOLS_BUILD.md, part 1): shops and their features; per shop,
 * each feature's state, price, billing, trial end and note; the charges with "record a transfer",
 * "waive" and "void". Every change is in the audit log.
 */
class BusinessAdminController extends Controller
{
    public function index(BusinessBilling $billing): View
    {
        $billing->settleFromPayouts();
        $rows = ShopFeature::with('shop')->orderByRaw('asked_at IS NULL')->orderByDesc('asked_at')->orderBy('shop_id')->get();
        $due = ShopFeatureCharge::where('status', ShopFeatureCharge::DUE)->selectRaw('shop_id, SUM(amount) AS total, MIN(due_on) AS oldest')->groupBy('shop_id')->get()->keyBy('shop_id');

        return view('admin.business.index', [
            'shops' => $rows->groupBy('shop_id')->map(fn ($features) => ['shop' => $features->first()->shop, 'features' => $features])->filter(fn ($row) => $row['shop'] !== null)->values(),
            'due' => $due,
            'sellers' => User::where('is_seller', true)->where('seller_approved', true)->orderByRaw('COALESCE(business_name, name)')->get(['id', 'name', 'business_name']),
        ]);
    }

    public function shop(User $seller, BusinessBilling $billing): View
    {
        abort_unless($seller->isSeller(), 404);
        $billing->settleFromPayouts();

        return view('admin.business.shop', [
            'shop' => $seller,
            'ownShop' => OwnShop::is($seller),
            'rows' => ShopFeature::where('shop_id', $seller->id)->get()->keyBy('feature'),
            'charges' => ShopFeatureCharge::where('shop_id', $seller->id)->with('adjustment.payout')->latest('period_from')->latest('id')->limit(60)->get(),
        ]);
    }

    public function save(Request $request, User $seller): RedirectResponse
    {
        abort_unless($seller->isSeller(), 404);
        $keys = array_keys(array_diff_key((array) config('business.features'), ['people' => true]));
        $data = $request->validate([
            'features' => ['required', 'array'],
            'features.*.state' => ['required', Rule::in(ShopFeature::STATES)],
            'features.*.billing' => ['nullable', Rule::in([ShopFeature::ONE_TIME, ShopFeature::MONTHLY])],
            'features.*.price' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'features.*.trial_until' => ['nullable', 'date'],
            'features.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        $changed = 0;
        foreach ($keys as $key) {
            $input = $data['features'][$key] ?? null;
            if ($input === null) {
                continue;
            }
            $row = ShopFeature::firstOrNew(['shop_id' => $seller->id, 'feature' => $key]);
            $before = $row->exists ? $row->only(['state', 'billing', 'price', 'trial_until', 'note']) : null;
            $price = round((float) ($input['price'] ?? 0), 2);
            $values = [
                'state' => $input['state'],
                'billing' => $price > 0 ? ($input['billing'] ?? ShopFeature::MONTHLY) : null,
                'price' => $price,
                'trial_until' => $input['trial_until'] ?? null,
                'note' => isset($input['note']) ? trim((string) $input['note']) ?: null : null,
            ];
            if (! $row->exists && $values['state'] === ShopFeature::OFF && $price == 0 && $values['trial_until'] === null && $values['note'] === null) {
                continue; // nothing to keep for a feature never switched on
            }
            $wasCharged = $row->exists && $row->chargeable();
            $row->fill($values);
            if ($values['state'] !== ShopFeature::OFF) {
                $row->asked_at = null; // asked and answered
                $row->billing_from ??= now()->startOfDay();
            }
            // Charging starts today when the feature starts to be charged for (switched on with a price, a
            // price put on a free one, on again after being off) or is charged another way: never for the
            // days before. A month already charged is not charged again (BusinessBilling goes on from
            // billed_until).
            if ($row->chargeable() && (! $wasCharged || $row->isDirty('billing'))) {
                $row->billing_from = now()->startOfDay();
            }
            // An admin choosing the state answers for it: an unpaid-fee pause no longer applies
            if ($row->isDirty('state')) {
                $row->held_at = null;
            }
            if (! $row->isDirty()) {
                continue;
            }
            $row->changed_by = $request->user()->id;
            $row->save();
            $changed++;
            Audit::record('business.feature.changed', $row, ['shop_id' => $seller->id, 'shop' => $seller->shopName(), 'feature' => $key, 'before' => $before, 'after' => $row->only(['state', 'billing', 'price', 'trial_until', 'note'])]);
        }

        return back()->with('success', $changed === 0 ? 'Nothing changed.' : 'Saved '.$changed.' feature(s) for '.$seller->shopName().'.');
    }

    public function transfer(Request $request, ShopFeatureCharge $charge, BusinessBilling $billing): RedirectResponse
    {
        $data = $request->validate(['reference' => ['nullable', 'string', 'max:100']]);

        return $this->close(fn () => $billing->recordTransfer($charge, $request->user(), $data['reference'] ?? null), 'Transfer recorded.');
    }

    public function waive(Request $request, ShopFeatureCharge $charge, BusinessBilling $billing): RedirectResponse
    {
        return $this->close(fn () => $billing->waive($charge, $request->user()), 'Charge waived.');
    }

    public function void(Request $request, ShopFeatureCharge $charge, BusinessBilling $billing): RedirectResponse
    {
        return $this->close(fn () => $billing->void($charge, $request->user()), 'Charge void.');
    }

    protected function close(\Closure $action, string $done): RedirectResponse
    {
        try {
            $action();
        } catch (RuntimeException $e) {
            return back()->withErrors(['charge' => $e->getMessage()]);
        }

        return back()->with('success', $done);
    }

    public function receipt(ShopFeatureCharge $charge): View
    {
        abort_unless($charge->status === ShopFeatureCharge::PAID, 404);
        app(\App\Services\GstService::class)->numberBusinessReceipt($charge);

        return view('business.receipt', ['charge' => $charge->fresh() ?? $charge, 'back' => route('admin.business.shop', $charge->shop_id)]);
    }
}
