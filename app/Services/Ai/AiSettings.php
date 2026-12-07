<?php

namespace App\Services\Ai;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * The listing helper's settings (Admin → Listing helper, docs/AI_LISTING_BUILD.md): the main switch,
 * the Claude and Google Gemini keys, which service reads and writes, the models and the limits.
 *
 * A key typed in Admin is kept encrypted in the settings table and never sent back to a page (only its
 * last four characters); the .env key (config/ai.php) is used when none is typed. After every check of a
 * key, its result is remembered ("ok" or "refused"), so the ready checks and the page can say a key was
 * refused without calling the service. Shaped like Bake & Grill's BillReaderSettings.
 */
class AiSettings
{
    public const SERVICES = [
        'claude' => [
            'label' => 'Claude (Anthropic)',
            'where' => 'console.anthropic.com → API keys',
        ],
        'gemini' => [
            'label' => 'Google Gemini',
            'where' => 'aistudio.google.com → Get API key',
        ],
    ];

    /** Defaults for the limits (Admin → Listing helper → Limits). */
    public const MONTHLY_LIMIT_USD = 30;

    public const DAILY_PER_SHOP = 30;

    /** As many as a product shows: its main image and ProductEditService::MAX_GALLERY more */
    public const PHOTOS_PER_LISTING = 9;

    /** Defaults for other shops (Admin → Listing helper → Shops and fees). */
    public const FEE_MVR = 10;

    public const FREE_TRIES = 5;

    public const UNPAID_LIMIT_MVR = 200;

    public function enabled(): bool
    {
        return (bool) Setting::get('ai_enabled', 0);
    }

    /** Switched on, and the service that does the work has a key that was not refused. */
    public function on(): bool
    {
        return $this->enabled() && $this->usable($this->service());
    }

    public function usable(string $service): bool
    {
        return $this->key($service) !== '' && $this->keyStatus($service) !== 'refused';
    }

    /** The service that reads the photos and writes the listing. */
    public function service(): string
    {
        $picked = (string) Setting::get('ai_service', 'claude');

        return isset(self::SERVICES[$picked]) ? $picked : 'claude';
    }

    /** The key to use: the one typed in Admin, else the one in .env. */
    public function key(string $service): string
    {
        $typed = $this->typedKey($service);

        return $typed !== '' ? $typed : trim((string) config("ai.keys.{$service}", ''));
    }

    public function typedKey(string $service): string
    {
        $stored = (string) Setting::get("ai_key_{$service}", '');
        if ($stored === '') {
            return '';
        }
        try {
            return trim(Crypt::decryptString($stored));
        } catch (Throwable) {
            return ''; // encrypted under another APP_KEY (a copied database): as good as not set
        }
    }

    public function savedInAdmin(string $service): bool
    {
        return $this->typedKey($service) !== '';
    }

    /** "…AB12", never more of the key. */
    public function keyHint(string $service): ?string
    {
        $key = $this->key($service);

        return $key === '' ? null : '…'.mb_substr($key, -4);
    }

    /** "ok", "refused" or "" (never checked). */
    public function keyStatus(string $service): string
    {
        $status = (string) Setting::get("ai_key_{$service}_status", '');

        return in_array($status, ['ok', 'refused'], true) ? $status : '';
    }

    public function setKey(string $service, string $key): void
    {
        $key = trim($key);
        Setting::set([
            "ai_key_{$service}" => $key === '' ? '' : Crypt::encryptString($key),
            "ai_key_{$service}_status" => $key === '' ? '' : 'ok',
        ]);
    }

    public function markKey(string $service, string $status): void
    {
        if ($this->keyStatus($service) !== $status) {
            Setting::set(["ai_key_{$service}_status" => $status]);
        }
    }

    public function model(string $service): string
    {
        $typed = trim((string) Setting::get("ai_model_{$service}", ''));

        return $typed !== '' ? $typed : $this->defaultModel($service);
    }

    public function defaultModel(string $service): string
    {
        return (string) config("ai.models.{$service}");
    }

    public function typedModel(string $service): string
    {
        return trim((string) Setting::get("ai_model_{$service}", ''));
    }

    /** US dollars a month; 0 means no limit. */
    public function monthlyLimit(): float
    {
        return max(0.0, (float) Setting::get('ai_monthly_limit_usd', self::MONTHLY_LIMIT_USD));
    }

    public function dailyPerShop(): int
    {
        return max(1, (int) Setting::get('ai_daily_per_shop', self::DAILY_PER_SHOP));
    }

    public function photosPerListing(): int
    {
        return max(1, min(10, (int) Setting::get('ai_photos_per_listing', self::PHOTOS_PER_LISTING)));
    }

    /** Shops other than iruali's own may use the helper (each one still allowed by an admin). */
    public function vendorsEnabled(): bool
    {
        return (bool) Setting::get('ai_vendors_enabled', 0);
    }

    /** MVR per listing made, for shops other than iruali's own. */
    public function fee(): float
    {
        return round(max(0.0, (float) Setting::get('ai_fee_mvr', self::FEE_MVR)), 2);
    }

    /** Free listings a shop gets when an admin allows it. */
    public function freeTries(): int
    {
        return max(0, (int) Setting::get('ai_free_tries', self::FREE_TRIES));
    }

    /** MVR of helper fees not yet settled in a payout after which a shop's new uploads stop; 0 means no limit. */
    public function unpaidLimit(): float
    {
        return round(max(0.0, (float) Setting::get('ai_unpaid_limit_mvr', self::UNPAID_LIMIT_MVR)), 2);
    }

    /** Listings a shop may make in a month; 0 means no limit. */
    public function monthlyPerShop(): int
    {
        return max(0, (int) Setting::get('ai_monthly_per_shop', 0));
    }

    /**
     * A Dhivehi name, description and key points drafted with every listing. Off unless an admin turns it on:
     * a shop asks for Dhivehi with the product form's "Translate to Dhivehi" button instead (ListingTranslator),
     * and reads it before saving. It does not depend on the site's own Dhivehi switch.
     */
    public function writeDhivehi(): bool
    {
        return (bool) Setting::get('ai_write_dhivehi', 0);
    }

    /** Products are looked up online after the label is read (it is the costliest step). */
    public function webLookup(): bool
    {
        return (bool) Setting::get('ai_web_lookup', 1);
    }

    /*
     * One shop's settings. Each is the shop's own value when an admin set one on the shop's page (Admin →
     * Sellers → the shop → Listing helper), and the common setting above when it is empty.
     */

    /** The settings a shop can have of its own: column => what it is called on the admin pages. */
    public const SHOP_SETTINGS = [
        'ai_fee_mvr' => 'Fee per listing',
        'ai_daily_limit' => 'Listings a day',
        'ai_monthly_listings' => 'Listings a month',
        'ai_unpaid_limit_mvr' => 'Unpaid fees limit',
        'ai_photos_per_listing' => 'Photos per listing',
        'ai_web_lookup' => 'Look products up online',
    ];

    public function feeFor(User $shop): float
    {
        return $shop->ai_fee_mvr !== null ? round(max(0.0, (float) $shop->ai_fee_mvr), 2) : $this->fee();
    }

    public function dailyFor(User $shop): int
    {
        return $shop->ai_daily_limit !== null ? max(1, (int) $shop->ai_daily_limit) : $this->dailyPerShop();
    }

    /** 0 means no limit. */
    public function monthlyListingsFor(User $shop): int
    {
        return $shop->ai_monthly_listings !== null ? max(0, (int) $shop->ai_monthly_listings) : $this->monthlyPerShop();
    }

    /** 0 means no limit. */
    public function unpaidLimitFor(User $shop): float
    {
        return $shop->ai_unpaid_limit_mvr !== null ? round(max(0.0, (float) $shop->ai_unpaid_limit_mvr), 2) : $this->unpaidLimit();
    }

    public function photosFor(User $shop): int
    {
        return $shop->ai_photos_per_listing !== null ? max(1, min(10, (int) $shop->ai_photos_per_listing)) : $this->photosPerListing();
    }

    public function webLookupFor(?User $shop): bool
    {
        return $shop !== null && $shop->ai_web_lookup !== null ? (bool) $shop->ai_web_lookup : $this->webLookup();
    }

    /**
     * The settings this shop has of its own (not following the common ones), by column.
     *
     * @return list<string>
     */
    public function ownSettings(User $shop): array
    {
        return array_values(array_filter(array_keys(self::SHOP_SETTINGS), fn (string $column) => $shop->getAttribute($column) !== null));
    }

    /** What the admin page's status card says is missing, or null when the helper is working. */
    public function nextStep(): ?string
    {
        $service = $this->service();
        $label = self::SERVICES[$service]['label'];
        if ($this->key($service) === '') {
            return "Add a {$label} key below, then switch the helper on.";
        }
        if ($this->keyStatus($service) === 'refused') {
            return "The {$label} key was refused. Save a new key or press Test.";
        }
        if (! $this->enabled()) {
            return 'Switch the helper on below when you are ready.';
        }

        return null;
    }
}
