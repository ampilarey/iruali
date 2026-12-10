<?php

namespace App\Console\Commands;

use App\Business\Services\BooksCheck;
use App\Business\Support\BusinessContext;
use App\Models\User;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Proves each shop's Business tools books are right (App\Business\Services\BooksCheck): nightly, and
 * by hand for one shop (`php artisan business:check 12`). A shop that fails is reported (Admin →
 * Errors and the alert email) and the command ends with a failure.
 */
class BusinessCheck extends Command
{
    protected $signature = 'business:check {shop? : One shop\'s id}';

    protected $description = 'Prove that every shop\'s Business tools books add up';

    public function handle(): int
    {
        $shops = User::query()
            ->whereIn('id', fn ($q) => $q->select('shop_id')->from('biz_settings'))
            ->when($this->argument('shop'), fn ($q, $id) => $q->whereKey((int) $id))
            ->orderBy('id')->get();

        $failed = 0;
        foreach ($shops as $shop) {
            $problems = BusinessContext::for($shop, fn () => app(BooksCheck::class)->problems());
            if ($problems === []) {
                $this->line("Shop {$shop->id}: all good.");

                continue;
            }
            $failed++;
            $this->error("Shop {$shop->id} ({$shop->shopName()}): ".implode(' ', $problems));
            report(new RuntimeException("Business tools books of shop {$shop->id} do not add up: ".implode(' ', $problems)));
        }
        $this->info($shops->count().' shop(s) checked, '.$failed.' with problems.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
