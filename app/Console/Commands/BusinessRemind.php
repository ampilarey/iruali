<?php

namespace App\Console\Commands;

use App\Business\Billing\BusinessAccess;
use App\Business\Models\Setting;
use App\Business\Services\Balances;
use App\Business\Services\InvoiceReminders;
use App\Business\Support\BusinessContext;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Business tools automatic payment reminders (part 5): for each shop that switched them on and can use
 * Selling, an SMS to each customer with an overdue invoice, at most once a week each (InvoiceReminders).
 */
class BusinessRemind extends Command
{
    protected $signature = 'business:remind';

    protected $description = 'Send Business tools payment reminders for overdue invoices (shops that switched them on)';

    public function handle(InvoiceReminders $reminders): int
    {
        $shops = User::query()->whereIn('id', fn ($q) => $q->select('shop_id')->from('biz_settings')->where('auto_remind', true))->orderBy('id')->get();
        $sent = 0;
        foreach ($shops as $shop) {
            if (! BusinessAccess::on($shop, 'selling')) {
                continue;
            }
            $sent += BusinessContext::for($shop, function () use ($shop, $reminders): int {
                if (! Setting::current()?->auto_remind) {
                    return 0;
                }
                $count = 0;
                foreach (app(Balances::class)->owedByCustomers()->where('late', '>', 0) as $row) {
                    $count += $reminders->send($row['party'], $shop) === null ? 1 : 0;
                }

                return $count;
            });
        }
        $this->info("Reminders sent: {$sent}.");

        return self::SUCCESS;
    }
}
