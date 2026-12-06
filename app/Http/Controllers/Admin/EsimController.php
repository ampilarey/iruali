<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EsimLocation;
use App\Models\EsimPackage;
use App\Models\Setting;
use App\Services\Esim\EsimAccessClient;
use App\Services\Esim\EsimAccessException;
use App\Services\Esim\EsimCatalogue;
use App\Services\Esim\EsimPricing;
use App\Support\Audit;
use App\Support\OwnShop;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * Admin → eSIM (docs/ESIM_PLAN.md, step 1): the eSIM Access keys and balance, the exchange rate and
 * margin, the destinations shown first, and every plan with its cost, price and profit.
 */
class EsimController extends Controller
{
    public function index(Request $request, EsimAccessClient $client, EsimPricing $pricing)
    {
        $configured = EsimAccessClient::configured();
        $balance = null;
        $balanceError = null;
        if ($configured) {
            try {
                // Asked at most once a minute: the page is opened often, the balance changes with sales
                $balance = Cache::remember('esim.balance', 60, fn () => $client->balance());
            } catch (EsimAccessException $e) {
                $balanceError = $e->getMessage();
            }
        }

        $locations = EsimLocation::where('available', true)->orderBy('type')->orderBy('name')->get();
        $code = strtoupper((string) $request->query('destination', ''));
        $current = $code !== '' ? $locations->firstWhere('code', $code) : null;
        $current ??= $locations->firstWhere('code', EsimCatalogue::featured()[0] ?? '') ?? $locations->first();

        return view('admin.esim.index', [
            'configured' => $configured,
            'savedInAdmin' => (string) Setting::get('esim_access_code') !== '',
            'balance' => $balance,
            'balanceError' => $balanceError,
            'ownShop' => OwnShop::get(),
            'enabled' => (bool) Setting::get('esim_enabled'),
            'rate' => EsimPricing::usdRate(),
            'margin' => EsimPricing::marginPercent(),
            'roundTo' => EsimPricing::roundTo(),
            'margins' => (string) Setting::get('esim_margins'),
            'sale' => EsimPricing::salePercent(),
            'featured' => implode(', ', EsimCatalogue::featured()),
            'common' => implode(', ', EsimCatalogue::common()),
            'syncedAt' => Setting::get('esim_synced_at') ? \Illuminate\Support\Carbon::parse((string) Setting::get('esim_synced_at')) : null,
            'counts' => ['packages' => EsimPackage::where('available', true)->count(), 'locations' => $locations->count()],
            'locations' => $locations,
            'current' => $current,
            'packages' => $current ? EsimPackage::where('location_code', $current->code)->where('available', true)->orderBy('data_type')->orderBy('volume')->orderBy('duration')->get() : collect(),
            'pricing' => $pricing,
            'lowBalance' => \App\Services\Esim\EsimCare::lowBalance(),
            'notifications' => (string) Setting::get('esim_webhook_key') !== '',
            'sold' => \App\Models\EsimOrder::whereIn('status', [\App\Models\EsimOrder::ORDERING, \App\Models\EsimOrder::READY, \App\Models\EsimOrder::FAILED, \App\Models\EsimOrder::CANCELLED])->with(['order', 'parent'])->latest('id')->limit(30)->get(),
            'month' => \App\Models\EsimOrder::where('status', \App\Models\EsimOrder::READY)->where('issued_at', '>=', now()->startOfMonth())
                ->selectRaw('COUNT(*) as sold, COALESCE(SUM(price), 0) as revenue, COALESCE(SUM(cost), 0) as cost')->toBase()->first(),
        ]);
    }

    /**
     * The access code and secret key from the eSIM Access console (Developer). Checked by asking for
     * the balance, kept encrypted, never shown again and never written to the audit log.
     */
    public function saveKeys(Request $request, EsimAccessClient $client)
    {
        $data = $request->validate([
            'access_code' => ['required', 'string', 'min:8', 'max:120', 'regex:/^\S+$/'],
            'secret_key' => ['required', 'string', 'min:8', 'max:200', 'regex:/^\S+$/'],
        ]);
        try {
            $balance = $client->balance($data['access_code'], $data['secret_key']);
        } catch (EsimAccessException $e) {
            return back()->withErrors(['access_code' => 'eSIM Access did not accept these keys: '.$e->getMessage()]);
        }

        Setting::set(['esim_access_code' => Crypt::encryptString($data['access_code']), 'esim_secret_key' => Crypt::encryptString($data['secret_key'])]);
        Cache::put('esim.balance', $balance, 60);
        Audit::record('settings.esim', null, ['action' => 'keys_saved']);

        return redirect()->route('admin.esim')->with('success', 'Connected to eSIM Access. Balance: USD '.number_format($balance, 2).'. Press "Refresh plans" to load the plans.');
    }

    public function removeKeys()
    {
        Setting::set(['esim_access_code' => '', 'esim_secret_key' => '', 'esim_enabled' => 0, 'esim_webhook_key' => '']);
        Cache::forget('esim.balance');
        Audit::record('settings.esim', null, ['action' => 'keys_removed']);

        return redirect()->route('admin.esim')->with('success', 'The eSIM Access keys were removed and selling is switched off.');
    }

    public function saveSettings(Request $request)
    {
        $data = $request->validate([
            'esim_enabled' => ['sometimes', 'boolean'],
            'esim_usd_rate' => ['required', 'numeric', 'min:1', 'max:1000'],
            'esim_margin_percent' => ['required', 'numeric', 'min:0', 'max:500'],
            'esim_round_to' => ['required', 'numeric', 'in:0.01,0.5,1,5,10'],
            'esim_margins' => ['nullable', 'string', 'max:2000', 'regex:/^(\s*[A-Za-z0-9!-]{2,30}\s*[=:\s]\s*[0-9]+(\.[0-9]+)?\s*%?\s*(\R|$))*\s*$/'],
            'esim_featured' => ['nullable', 'string', 'max:300', 'regex:/^\s*([A-Za-z0-9!-]{2,30}\s*(,\s*|$))*$/'],
            'esim_common' => ['nullable', 'string', 'max:600', 'regex:/^\s*([A-Za-z0-9!-]{2,30}\s*(,\s*|$))*$/'],
            'esim_low_balance' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'esim_sale_percent' => ['nullable', 'numeric', 'min:0', 'max:90'],
            'esim_daily_enabled' => ['sometimes', 'boolean'],
        ], [
            'esim_margins.regex' => 'Write one destination per line, like "IN 30".',
            'esim_featured.regex' => 'Write destination codes separated by commas, like "SA, IN, MY, LK".',
            'esim_common.regex' => 'Write country codes separated by commas, like "LK, TH, SG, AE".',
        ]);
        $enable = $request->boolean('esim_enabled');
        if ($enable && (! EsimAccessClient::configured() || ! OwnShop::get())) {
            return back()->withInput()->withErrors(['esim_enabled' => 'Selling needs the eSIM Access keys and iruali\'s own shop (Admin → Settings → Payments) first.']);
        }

        Setting::set([
            'esim_enabled' => $enable ? 1 : 0,
            'esim_usd_rate' => (float) $data['esim_usd_rate'],
            'esim_margin_percent' => (float) $data['esim_margin_percent'],
            'esim_round_to' => (float) $data['esim_round_to'],
            'esim_margins' => trim((string) ($data['esim_margins'] ?? '')),
            'esim_featured' => implode(',', array_filter(array_map(fn ($c) => strtoupper(trim($c)), explode(',', (string) ($data['esim_featured'] ?? ''))))),
            'esim_common' => implode(',', array_filter(array_map(fn ($c) => strtoupper(trim($c)), explode(',', (string) ($data['esim_common'] ?? ''))))),
            'esim_low_balance' => ($data['esim_low_balance'] ?? null) === null ? '' : (float) $data['esim_low_balance'],
            'esim_sale_percent' => (float) ($data['esim_sale_percent'] ?? 0),
            'esim_daily_enabled' => $request->boolean('esim_daily_enabled') ? 1 : 0,
        ]);
        Audit::record('settings.esim', null, ['action' => 'settings', 'enabled' => $enable, 'usd_rate' => (float) $data['esim_usd_rate'], 'margin' => (float) $data['esim_margin_percent']]);

        return redirect()->route('admin.esim')->with('success', 'eSIM settings saved.');
    }

    /** A short coverage note for one destination, shown on its page ("Not guaranteed in remote areas"). */
    public function saveNote(Request $request, EsimLocation $location)
    {
        $data = $request->validate(['note' => ['nullable', 'string', 'max:500']]);
        $location->forceFill(['note' => filled($data['note'] ?? null) ? trim((string) $data['note']) : null])->save();

        return redirect()->route('admin.esim', ['destination' => $location->code])->with('success', 'Note saved for '.$location->name.'.');
    }

    public function sync(EsimCatalogue $catalogue)
    {
        try {
            $result = $catalogue->sync();
        } catch (EsimAccessException $e) {
            return back()->with('error', 'The plans could not be refreshed: '.$e->getMessage());
        }

        return redirect()->route('admin.esim')->with('success', $result['packages'].' plans in '.$result['locations'].' destinations.');
    }

    /** Switch one plan off (or back on) for customers. */
    public function togglePackage(Request $request, EsimPackage $package)
    {
        $package->forceFill(['enabled' => $request->boolean('enabled')])->save();

        return redirect()->route('admin.esim', ['destination' => $package->location_code])->with('success', $package->name.' is '.($package->enabled ? 'on sale.' : 'switched off.'));
    }

    /**
     * Ask eSIM Access to tell iruali when an eSIM is ready, changes state or runs low. The address
     * holds a long random key (its calls are not signed); eSIM Access tests it before accepting it.
     */
    public function connectNotifications(EsimAccessClient $client)
    {
        $key = (string) Setting::get('esim_webhook_key');
        if ($key === '') {
            $key = \Illuminate\Support\Str::random(56);
            Setting::set(['esim_webhook_key' => $key]);
        }
        try {
            $client->saveWebhook(route('esim.webhook', $key));
        } catch (EsimAccessException $e) {
            Setting::set(['esim_webhook_key' => '']);

            return back()->with('error', 'eSIM Access did not accept the address: '.$e->getMessage().' Usage is still checked when a customer opens their eSIM.');
        }
        Audit::record('settings.esim', null, ['action' => 'notifications_connected']);

        return redirect()->route('admin.esim')->with('success', 'eSIM Access will now tell iruali when an eSIM is ready, in use or running low.');
    }

    /** Read one eSIM again from eSIM Access now. */
    public function refreshOrder(\App\Models\EsimOrder $esim, \App\Services\Esim\EsimCare $care, \App\Services\Esim\EsimProvisioner $provisioner)
    {
        if ($esim->status === \App\Models\EsimOrder::ORDERING) {
            $provisioner->advance($esim);
        } else {
            $care->refresh($esim->isTopUp() && $esim->parent ? $esim->parent : $esim, 0);
        }

        return redirect()->to(route('admin.esim').'#esim-sold')->with('success', 'Read again from eSIM Access.');
    }

    /** Cancel an eSIM the customer never installed: its cost returns to the balance and the customer's refund is raised. */
    public function cancelOrder(Request $request, \App\Models\EsimOrder $esim, \App\Services\Esim\EsimCare $care)
    {
        $problem = $care->cancelUnused($esim, $request->user());

        return redirect()->to(route('admin.esim').'#esim-sold')->with($problem === null ? 'success' : 'error', $problem ?? 'The eSIM is cancelled. Its cost is back in the eSIM Access balance, and the customer\'s refund is raised on the order.');
    }
}
