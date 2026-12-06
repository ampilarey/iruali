<?php

namespace App\Services\Ai;

use App\Mail\AiBudgetReached;
use App\Models\AiUsage;
use App\Models\User;
use App\Support\ErrorTracker;
use App\Support\OwnShop;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * What the listing helper is estimated to cost this month, against the monthly limit set in
 * Admin → Listing helper → Limits. The estimate comes from each call's tokens (ai_usage) and the price
 * table in config/ai.php; it is not Anthropic's or Google's bill. When the limit is reached, other shops
 * stop and iruali's own shop keeps working, and the team gets one email that month.
 */
class AiBudget
{
    public function __construct(protected AiSettings $settings) {}

    /** US dollars for one call. */
    public function estimate(string $service, string $model, int $in, int $out, int $searches = 0): float
    {
        $prices = (array) config('ai.prices', []);
        [$pin, $pout] = $prices[$model] ?? $prices[(string) config("ai.models.{$service}")] ?? [0.0, 0.0];
        $cost = $in / 1_000_000 * (float) $pin + $out / 1_000_000 * (float) $pout
            + $searches / 1000 * (float) config('ai.web_search_per_1000', 0);

        return round($cost, 5);
    }

    public function spentThisMonth(): float
    {
        return round((float) AiUsage::where('created_at', '>=', now()->startOfMonth())->sum('cost_usd'), 2);
    }

    public function reached(): bool
    {
        $limit = $this->settings->monthlyLimit();

        return $limit > 0 && $this->spentThisMonth() >= $limit;
    }

    /** Whether this shop may start a listing as far as money goes: iruali's own shop always may. */
    public function allows(?User $shop): bool
    {
        if (! $this->reached()) {
            return true;
        }
        $this->alertIfReached();

        return $shop !== null && OwnShop::is($shop);
    }

    /** One email to the team, the first time the limit is reached in a month. */
    public function alertIfReached(): void
    {
        if (! $this->reached()) {
            return;
        }
        $to = ErrorTracker::alertsTo();
        if (! $to || ! Cache::add('ai-budget-alert:'.now()->format('Y-m'), true, now()->addDays(40))) {
            return;
        }
        \App\Support\TeamAlerts::send('ai_budget', 'iruali: the listing helper reached its monthly limit (USD '.number_format($this->settings->monthlyLimit(), 2).'). Other shops cannot use it until next month.', route('admin.listing-helper'));
        try {
            Mail::to($to)->send(new AiBudgetReached($this->spentThisMonth(), $this->settings->monthlyLimit()));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
