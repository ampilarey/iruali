<?php

namespace App\Business\Http\Controllers\Admin;

use App\Business\Billing\BusinessAccess;
use App\Business\Billing\BusinessBilling;
use App\Business\Billing\ShopFeature;
use App\Business\Billing\ShopFeatureCharge;
use App\Business\Support\Num;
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

        // How many shops use each feature, and the charges due and paid by month (part 13)
        $months = [];
        foreach (ShopFeatureCharge::query()->where('period_from', '>=', now()->startOfMonth()->subMonths(11)->toDateString())->get(['period_from', 'amount', 'status']) as $charge) {
            $month = $charge->period_from->format('Y-m');
            $months[$month] ??= ['due' => 0, 'paid' => 0];
            if (isset($months[$month][$charge->status])) {
                $months[$month][$charge->status] += Num::toInt((string) $charge->amount, Num::MONEY);
            }
        }
        krsort($months);

        return view('admin.business.index', [
            'usage' => $this->usage($rows),
            'months' => array_map(fn (array $sums) => array_map(fn (int $laari) => Num::toDecimal($laari, Num::MONEY), $sums), $months),
            'shops' => $rows->groupBy('shop_id')->map(fn ($features) => ['shop' => $features->first()->shop, 'features' => $features])->filter(fn ($row) => $row['shop'] !== null)->values(),
            'due' => $due,
            'sellers' => User::where('is_seller', true)->where('seller_approved', true)->orderByRaw('COALESCE(business_name, name)')->get(['id', 'name', 'business_name']),
        ]);
    }

    /**
     * How many shops have each feature on (of them, on a trial) or read-only, as the shops themselves have
     * it (BusinessAccess): "people" as the paid features make it, a feature switched off counted read-only while
     * it stays readable; a suspended or closed shop, and iruali's own, not counted.
     *
     * @param  \Illuminate\Support\Collection<int, ShopFeature>  $rows
     * @return array<string, array<string, int>>
     */
    protected function usage(\Illuminate\Support\Collection $rows): array
    {
        $usage = [];
        foreach ($rows->groupBy('shop_id') as $features) {
            $shop = $features->first()?->shop;
            if ($shop === null || ! $shop->isSeller() || OwnShop::is($shop)) {
                continue;
            }
            $byKey = $features->keyBy('feature');
            foreach (BusinessAccess::statesOf($features) as $key => $state) {
                if ($state === ShopFeature::OFF) {
                    continue;
                }
                $usage[$key][$state] = ($usage[$key][$state] ?? 0) + 1;
                if ($state === ShopFeature::ON && $byKey->get($key)?->onTrial()) {
                    $usage[$key]['trial'] = ($usage[$key]['trial'] ?? 0) + 1;
                }
            }
        }

        return $usage;
    }

    public function shop(User $seller, BusinessBilling $billing): View
    {
        abort_unless($seller->isSeller(), 404);
        $billing->settleFromPayouts($seller->id);

        return view('admin.business.shop', [
            'shop' => $seller,
            'ownShop' => OwnShop::is($seller),
            'rows' => ShopFeature::where('shop_id', $seller->id)->get()->keyBy('feature'),
            'charges' => ShopFeatureCharge::where('shop_id', $seller->id)->with('adjustment.payout', 'shopFeature')->latest('period_from')->latest('id')->limit(60)->get(),
        ]);
    }

    public function save(Request $request, User $seller): RedirectResponse
    {
        abort_unless($seller->isSeller(), 404);
        $keys = array_keys(array_diff_key((array) config('business.features'), ['people' => true]));
        $free = array_fill_keys(array_map(fn (string $key) => 'features.'.$key.'.price.max', ShopFeature::FREE), 'This feature stays free: it has no price.');
        $data = $request->validate([
            'features' => ['required', 'array'],
            'features.*.state' => ['required', Rule::in(ShopFeature::STATES)],
            'features.*.billing' => ['nullable', Rule::in([ShopFeature::ONE_TIME, ShopFeature::MONTHLY])],
            'features.*.price' => ['nullable', 'decimal:0,2', 'min:0', 'max:999999'],
            // Trade connections stay free (docs/BUSINESS_TOOLS_PLAN.md)
            ...array_fill_keys(array_map(fn (string $key) => 'features.'.$key.'.price', ShopFeature::FREE), ['nullable', 'decimal:0,2', 'max:0']),
            'features.*.trial_until' => ['nullable', 'date'],
            'features.*.note' => ['nullable', 'string', 'max:255'],
        ], $free);

        $today = now()->startOfDay();
        $graceDays = (int) config('business.grace_days', 14);
        $changed = 0;
        $kept = [];
        foreach ($keys as $key) {
            $input = $data['features'][$key] ?? null;
            if ($input === null) {
                continue;
            }
            $row = ShopFeature::firstOrNew(['shop_id' => $seller->id, 'feature' => $key]);
            $before = $row->exists ? $row->only(['state', 'billing', 'price', 'trial_until', 'note']) : null;
            $price = in_array($key, ShopFeature::FREE, true) ? 0 : Num::toInt(isset($input['price']) ? (string) $input['price'] : null, Num::MONEY);
            $values = [
                'state' => $input['state'],
                'billing' => $price > 0 ? ($input['billing'] ?? ShopFeature::MONTHLY) : null,
                'price' => Num::toDecimal($price, Num::MONEY),
                'trial_until' => $input['trial_until'] ?? null,
                'note' => isset($input['note']) ? trim((string) $input['note']) ?: null : null,
            ];
            if (! $row->exists && $values['state'] === ShopFeature::OFF && $price === 0 && $values['trial_until'] === null && $values['note'] === null) {
                continue; // nothing to keep for a feature never switched on
            }
            $wasCharged = $row->exists && $row->chargeable();
            $row->fill($values);
            if ($values['state'] !== ShopFeature::OFF) {
                $row->billing_from ??= $today;
                // Asked and answered: switched on, or given another state. A read-only tool left as it was
                // while the form saves other tools is still asked for
                if ($row->state === ShopFeature::ON || $row->isDirty('state')) {
                    $row->asked_at = null;
                }
            }
            // Charging starts today when the feature starts to be charged for (switched on with a price, a
            // price put on a free one, on again after being off or read-only) or is charged another way, or
            // its trial is changed: never for the days before, so a trial cleared or cut short never charges
            // the months that were free. A month already charged is not charged again (BusinessBilling goes
            // on from billed_until).
            if ($row->chargeable() && (! $wasCharged || $row->isDirty('billing') || $row->isDirty('trial_until'))) {
                $row->billing_from = $row->billing_from !== null && $row->billing_from->gt($today) ? $row->billing_from : $today;
            }
            // An admin choosing the state answers for it: an unpaid-fee pause no longer applies. Switched on
            // while a fee is unpaid, it stays on for the grace days from today; still unpaid then, it turns
            // read-only again (BusinessBilling)
            if ($row->isDirty('state')) {
                $row->held_at = null;
                $row->grace_until = null;
                if ($row->exists && $row->state === ShopFeature::ON && $row->charges()->where('status', ShopFeatureCharge::DUE)->exists()) {
                    $row->grace_until = $today->copy()->addDays($graceDays);
                    $kept[] = $row->name().' stays on until '.$row->grace_until->format('j M Y').' while its fee is unpaid; then it turns read-only again unless the fee is paid.';
                }
            }
            if (! $row->isDirty()) {
                continue;
            }
            $row->changed_by = $request->user()->id;
            $row->save();
            $changed++;
            Audit::record('business.feature.changed', $row, ['shop_id' => $seller->id, 'shop' => $seller->shopName(), 'feature' => $key, 'before' => $before, 'after' => $row->only(['state', 'billing', 'price', 'trial_until', 'note', 'grace_until'])]);
        }

        return back()->with('success', $changed === 0 ? 'Nothing changed.' : trim('Saved '.$changed.' feature(s) for '.$seller->shopName().'. '.implode(' ', $kept)));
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

    /**
     * Open one shop's Business tools as support (part 13): read-only figures, never a form, and written
     * to the audit log every time. Also a closed shop for the 90 days it keeps its records, and a
     * suspended one while it is suspended (BusinessAccess::keepsRecords()), to help them in that time.
     */
    public function support(User $seller): View
    {
        abort_unless($seller->isSeller() || BusinessAccess::keepsRecords($seller), 404);
        Audit::record('business.support.opened', $seller, ['shop_id' => $seller->id, 'shop' => $seller->shopName()]);

        return \App\Business\Support\BusinessContext::for($seller, function () use ($seller) {
            $settings = \App\Business\Models\Setting::current();

            return view('admin.business.support', [
                'shop' => $seller,
                'open' => $seller->isSeller(),
                'until' => $seller->isSeller() || $seller->status === 'suspended' ? null : BusinessAccess::keptUntil($seller),
                'settings' => $settings,
                'counts' => $settings === null ? [] : [
                    'People' => \App\Business\Models\Party::query()->count(),
                    'Stock items' => \App\Business\Models\Item::query()->count(),
                    'Purchases' => \App\Business\Models\Doc::query()->where('kind', 'purchase')->count(),
                    'Invoices' => \App\Business\Models\Doc::query()->where('kind', 'sale')->count(),
                    'Payments' => \App\Business\Models\Payment::query()->count(),
                    'Expenses' => \App\Business\Models\Expense::query()->count(),
                    'Trips' => \App\Business\Models\Trip::query()->count(),
                    'Book entries' => \App\Business\Models\Entry::query()->count(),
                ],
                'position' => $settings === null ? null : app(\App\Business\Services\Reports::class)->position(today()),
                'problems' => $settings === null ? [] : app(\App\Business\Services\BooksCheck::class)->problems(),
                'recent' => $settings === null ? collect() : \App\Business\Models\Entry::query()->latest('id')->limit(15)->get(),
            ]);
        });
    }
}
