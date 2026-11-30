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
            'featured' => implode(', ', EsimCatalogue::featured()),
            'syncedAt' => Setting::get('esim_synced_at') ? \Illuminate\Support\Carbon::parse((string) Setting::get('esim_synced_at')) : null,
            'counts' => ['packages' => EsimPackage::where('available', true)->count(), 'locations' => $locations->count()],
            'locations' => $locations,
            'current' => $current,
            'packages' => $current ? EsimPackage::where('location_code', $current->code)->where('available', true)->orderBy('data_type')->orderBy('volume')->orderBy('duration')->get() : collect(),
            'pricing' => $pricing,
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
        Setting::set(['esim_access_code' => '', 'esim_secret_key' => '', 'esim_enabled' => 0]);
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
        ], [
            'esim_margins.regex' => 'Write one destination per line, like "IN 30".',
            'esim_featured.regex' => 'Write destination codes separated by commas, like "SA, IN, MY, LK".',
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
        ]);
        Audit::record('settings.esim', null, ['action' => 'settings', 'enabled' => $enable, 'usd_rate' => (float) $data['esim_usd_rate'], 'margin' => (float) $data['esim_margin_percent']]);

        return redirect()->route('admin.esim')->with('success', 'eSIM settings saved.');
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
}
