<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiListing;
use App\Models\AiUsage;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiSettings;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Assistant;
use App\Services\Ai\ListingPhotos;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

/**
 * Admin → Listing helper (docs/AI_LISTING_BUILD.md): the switch, the Claude and Gemini keys, which service
 * does the work, the limits, and this month's use. Each section is its own small form, so saving one never
 * changes another. A key is checked with its service before it is saved, kept encrypted, never shown again
 * (only its last four characters) and never written to the audit log. Admins only (config/staff.php).
 */
class ListingHelperController extends Controller
{
    public function __construct(protected AiSettings $settings) {}

    public function index(AiBudget $budget): View
    {
        $services = [];
        foreach (AiSettings::SERVICES as $service => $about) {
            $services[$service] = $about + [
                'has_key' => $this->settings->key($service) !== '',
                'hint' => $this->settings->keyHint($service),
                'in_admin' => $this->settings->savedInAdmin($service),
                'status' => $this->settings->keyStatus($service),
                'model' => $this->settings->typedModel($service),
                'default_model' => $this->settings->defaultModel($service),
            ];
        }

        $byShop = AiUsage::query()
            ->where('created_at', '>=', now()->startOfMonth())
            ->select('user_id', DB::raw('COUNT(*) AS calls'), DB::raw('SUM(CASE WHEN ok THEN 0 ELSE 1 END) AS failed'), DB::raw('SUM(cost_usd) AS cost'))
            ->groupBy('user_id')
            ->with('shop:id,name,business_name')
            ->get()
            ->sortByDesc('cost')
            ->values();

        $listings = AiListing::query()->where('created_at', '>=', now()->startOfMonth())
            ->select('seller_id', DB::raw("SUM(CASE WHEN status IN ('ready', 'used') THEN 1 ELSE 0 END) AS made"), DB::raw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed_listings"), DB::raw('SUM(COALESCE(fee, 0)) AS fees'))
            ->groupBy('seller_id')->toBase()->get()->keyBy('seller_id');

        return view('admin.listing-helper.index', [
            'listings' => $listings,
            'allowedShops' => User::where('ai_listings_allowed', true)->orderBy('business_name')->get(),
            'askingShops' => User::where('ai_listings_allowed', false)->whereNotNull('ai_listings_requested_at')->orderByDesc('ai_listings_requested_at')->get(['id', 'name', 'business_name', 'ai_listings_requested_at']),
            's' => $this->settings,
            'services' => $services,
            'on' => $this->settings->on(),
            'nextStep' => $this->settings->nextStep(),
            'spent' => $budget->spentThisMonth(),
            'limit' => $this->settings->monthlyLimit(),
            'calls' => (int) $byShop->sum('calls'),
            'byShop' => $byShop,
        ]);
    }

    /** Section 1: the main switch. It cannot go on while the chosen service has no working key. */
    public function saveSwitch(Request $request): RedirectResponse
    {
        $on = $request->boolean('ai_enabled');
        $service = $this->settings->service();
        if ($on && ! $this->settings->usable($service)) {
            return back()->withErrors(['ai_enabled' => 'Add a working '.AiSettings::SERVICES[$service]['label'].' key first, then switch the helper on.']);
        }
        Setting::set(['ai_enabled' => $on ? 1 : 0]);
        Audit::record('settings.listing_helper', null, ['changed' => ['ai_enabled'], 'on' => $on]);

        return redirect()->route('admin.listing-helper')->with('success', $on ? 'The listing helper is on.' : 'The listing helper is off.');
    }

    /** Sections 2 and 3: a key, checked with its service first. A refused key is not saved. */
    public function saveKey(Request $request, Assistant $assistant, string $service): RedirectResponse
    {
        $data = $request->validate(
            ['key' => ['required', 'string', 'regex:/^\S{20,300}$/']],
            ['key.regex' => 'That does not look like a key. Copy the whole key, with no spaces.'],
        );
        try {
            $warning = $assistant->check($service, $data['key']);
        } catch (AiUnavailable $e) {
            return back()->withErrors(['key' => $e->getMessage()]);
        }
        $this->settings->setKey($service, $data['key']);
        Audit::record('settings.listing_helper', null, ['changed' => ["key_{$service}"], 'action' => 'key_saved']);
        $label = AiSettings::SERVICES[$service]['label'];

        return redirect()->route('admin.listing-helper')
            ->with('success', "{$label} accepted the key and it is saved.".($warning ? ' '.$warning : ''));
    }

    /** Re-check the key in use with its service. */
    public function testKey(Assistant $assistant, string $service): RedirectResponse
    {
        $label = AiSettings::SERVICES[$service]['label'];
        $key = $this->settings->key($service);
        if ($key === '') {
            return back()->withErrors(['key' => "There is no {$label} key to test."]);
        }
        try {
            $warning = $assistant->check($service, $key);
        } catch (AiUnavailable $e) {
            if (! $e->retry) {
                $this->settings->markKey($service, 'refused');
            }

            return back()->withErrors(['key' => $e->getMessage()]);
        }
        $this->settings->markKey($service, 'ok');

        return redirect()->route('admin.listing-helper')->with('success', "The {$label} key works.".($warning ? ' '.$warning : ''));
    }

    /** Remove the key typed here (a .env key, if any, is used again). The helper goes off if it used this service. */
    public function removeKey(string $service): RedirectResponse
    {
        $this->settings->setKey($service, '');
        $off = $service === $this->settings->service() && $this->settings->enabled();
        if ($off) {
            Setting::set(['ai_enabled' => 0]);
        }
        Audit::record('settings.listing_helper', null, ['changed' => ["key_{$service}"], 'action' => 'key_removed']);
        $label = AiSettings::SERVICES[$service]['label'];

        return redirect()->route('admin.listing-helper')->with('success', "The {$label} key was removed.".($off ? ' The listing helper is off.' : ''));
    }

    /** Section 4: which service reads and writes, and (advanced) the models. */
    public function saveService(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ai_service' => ['required', 'in:'.implode(',', array_keys(AiSettings::SERVICES))],
            'ai_model_claude' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\/-]+$/'],
            'ai_model_gemini' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:\/-]+$/'],
        ], ['regex' => 'A model name has letters, numbers, dots and dashes only.']);
        if ($this->settings->enabled() && ! $this->settings->usable($data['ai_service'])) {
            return back()->withErrors(['ai_service' => AiSettings::SERVICES[$data['ai_service']]['label'].' has no working key. Add its key first, or switch the helper off.']);
        }
        Setting::set([
            'ai_service' => $data['ai_service'],
            'ai_model_claude' => trim((string) ($data['ai_model_claude'] ?? '')),
            'ai_model_gemini' => trim((string) ($data['ai_model_gemini'] ?? '')),
        ]);
        Audit::record('settings.listing_helper', null, ['changed' => ['ai_service', 'ai_model_claude', 'ai_model_gemini'], 'service' => $data['ai_service']]);

        return redirect()->route('admin.listing-helper')->with('success', AiSettings::SERVICES[$data['ai_service']]['label'].' now does the work.');
    }

    /** Section 6: other shops and the fee. */
    public function saveShops(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ai_vendors_enabled' => ['sometimes', 'boolean'],
            'ai_fee_mvr' => ['required', 'numeric', 'min:0', 'max:10000'],
            'ai_free_tries' => ['required', 'integer', 'min:0', 'max:1000'],
            'ai_unpaid_limit_mvr' => ['required', 'numeric', 'min:0', 'max:1000000'],
        ]);
        $data['ai_vendors_enabled'] = $request->boolean('ai_vendors_enabled') ? 1 : 0;
        Setting::set($data);
        Audit::record('settings.listing_helper', null, ['changed' => array_keys($data)]);

        return redirect()->route('admin.listing-helper')->with('success', 'Shops and fees are saved.');
    }

    /**
     * A shop allowed to use the helper, or not, from the shop's admin page (as pre-orders are allowed). Allowing
     * it gives it the free tries set under Shops and fees.
     */
    public function allowShop(Request $request, User $seller): RedirectResponse
    {
        abort_unless($seller->is_seller, 404);
        $on = (bool) $request->validate(['enabled' => 'required|boolean'])['enabled'];
        if ($on !== (bool) $seller->ai_listings_allowed) {
            $seller->forceFill($on
                ? ['ai_listings_allowed' => true, 'ai_listings_allowed_at' => now(), 'ai_listings_allowed_by' => $request->user()->id, 'ai_listing_free_left' => $this->settings->freeTries(), 'ai_listings_requested_at' => null]
                : ['ai_listings_allowed' => false, 'ai_listings_allowed_at' => null, 'ai_listings_allowed_by' => null])->save();
            Audit::record('seller.listing_helper_'.($on ? 'on' : 'off'), $seller, ['business_name' => $seller->business_name]);
        }

        return back()->with('success', $on
            ? $seller->shopName().' can now use the listing helper ('.$this->settings->freeTries().' free tries).'
            : $seller->shopName().' can no longer use the listing helper.');
    }

    /**
     * One shop's own listing-helper settings, from the shop's admin page. An empty box clears the shop's own
     * value, so the shop follows the common setting again. iruali's own shop pays no fee, so its fee, free
     * tries and unpaid limit are not taken.
     */
    public function saveShopSettings(Request $request, User $seller): RedirectResponse
    {
        abort_unless($seller->is_seller, 404);
        $data = $request->validate([
            'ai_fee_mvr' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'ai_daily_limit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'ai_monthly_listings' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'ai_unpaid_limit_mvr' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'ai_photos_per_listing' => ['nullable', 'integer', 'min:1', 'max:10'],
            'ai_web_lookup' => ['nullable', 'in:1,0'],
            'ai_listing_free_left' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);
        $own = \App\Support\OwnShop::is($seller);
        $values = [];
        foreach (array_keys(AiSettings::SHOP_SETTINGS) as $column) {
            $typed = $data[$column] ?? null;
            $values[$column] = $typed === null || $typed === '' ? null : ($column === 'ai_web_lookup' ? (bool) (int) $typed : $typed + 0);
        }
        if ($own) {
            $values['ai_fee_mvr'] = $values['ai_unpaid_limit_mvr'] = null;
        } elseif (($data['ai_listing_free_left'] ?? null) !== null) {
            $values['ai_listing_free_left'] = (int) $data['ai_listing_free_left'];
        }
        $before = $seller->only(array_keys($values));
        $seller->forceFill($values)->save();
        $changed = array_keys(array_filter($values, fn ($value, $column) => $before[$column] != $value || ($before[$column] === null) !== ($value === null), ARRAY_FILTER_USE_BOTH));
        if ($changed !== []) {
            Audit::record('seller.listing_helper_settings', $seller, ['business_name' => $seller->business_name, 'changed' => $changed, 'values' => array_intersect_key($values, array_flip($changed))]);
        }

        return back()->with('success', 'The listing helper settings for '.$seller->shopName().' are saved. Empty boxes follow the common settings.');
    }

    /**
     * "Made with the listing helper" for one product (docs/AI_LISTING_BUILD.md, Part 4): the shop's photos,
     * what was read, each fact found online with its page, where the product's photos came from, any
     * restricted mark and any difference between the label and the web.
     */
    public function product(Product $product): View
    {
        $listing = $product->ai_listing_id ? AiListing::find($product->ai_listing_id) : null;
        abort_if($listing === null, 404);
        $usedWeb = (array) ($listing->found['used_maker_photos'] ?? []);

        return view('admin.listing-helper.product', [
            'product' => $product,
            'listing' => $listing,
            'images' => $product->images()->orderBy('sort_order')->get()->map(fn ($image) => [
                'url' => $image->url,
                'from' => collect($usedWeb)->contains(fn ($path) => Storage::url((string) $path) === $image->url) ? 'maker' : 'shop',
            ]),
        ]);
    }

    /** One of a draft's private photos (kept 30 days), for the admin's panel. */
    public function photo(AiListing $listing, int $n, ListingPhotos $photos): Response
    {
        $list = (array) $listing->photos;
        $bytes = isset($list[$n]) ? $photos->bytes((string) $list[$n]) : null;
        abort_if($bytes === null, 404);

        return response($bytes, 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Section 5: the limits. */
    public function saveLimits(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ai_monthly_limit_usd' => ['required', 'numeric', 'min:0', 'max:100000'],
            'ai_daily_per_shop' => ['required', 'integer', 'min:1', 'max:1000'],
            'ai_photos_per_listing' => ['required', 'integer', 'min:1', 'max:10'],
            'ai_monthly_per_shop' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000'],
            'ai_web_lookup' => ['sometimes', 'boolean'],
            'ai_write_dhivehi' => ['sometimes', 'boolean'],
        ]);
        foreach (['ai_web_lookup', 'ai_write_dhivehi'] as $switch) {
            if ($request->has($switch)) {
                $data[$switch] = $request->boolean($switch) ? 1 : 0;
            }
        }
        Setting::set($data);
        Audit::record('settings.listing_helper', null, ['changed' => array_keys($data)]);

        return redirect()->route('admin.listing-helper')->with('success', 'The limits are saved.');
    }
}
