<?php

namespace App\Business\Http\Controllers;

use App\Business\Billing\BusinessAccess;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\TripService;
use App\Models\ShopTaxProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The first page of Business tools (docs/BUSINESS_TOOLS_BUILD.md, part 2): the shop's kind of business,
 * asked once (it sets the words, units and expense categories it sees). GST follows the shop's existing
 * GST setting (Seller Centre → Settings → Tax), shown here and not asked again.
 */
class SetupController extends BusinessController
{
    public function show(): View
    {
        return view('seller.business.setup', [
            'settings' => Setting::current(),
            'kinds' => (array) config('business.kinds'),
            'gstRegistered' => (bool) ShopTaxProfile::forUser($this->shop()->id)?->isRegistered(),
            'trips' => BusinessAccess::readable($this->shop(), 'trips'),
        ]);
    }

    /** The owner's (set-up is owner-only): the kind of business and, with trips, what happens to a trip's loss. */
    public function store(Request $request, Books $books): RedirectResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(array_keys((array) config('business.kinds')))],
            'loss_rule' => ['nullable', Rule::in(TripService::LOSS_RULES)],
        ]);
        $settings = Setting::current() ?? new Setting;
        // Picked once: after anything is posted the words and accounts stay as they are
        if ($settings->exists && $settings->kindLocked() && $settings->kind !== $data['kind']) {
            return back()->withErrors(['kind' => __('The kind of business is set once, and your books have started. It stays :kind.', ['kind' => __((string) config('business.kinds.'.$settings->kind.'.name'))])]);
        }
        $settings->fill(['kind' => $data['kind']] + (isset($data['loss_rule']) ? ['loss_rule' => $data['loss_rule']] : []))->save();
        $books->ensureAccounts(); // the starting accounts, and the expense categories for this kind

        return redirect()->route('seller.business.people.index')->with('success', __('Business tools are set up for your shop.'));
    }
}
