<?php

namespace App\Console\Commands;

use App\Business\Billing\BusinessBilling;
use Illuminate\Console\Command;

/**
 * Business tools fees (docs/BUSINESS_TOOLS_BUILD.md, part 1), daily: new charges, charges settled by a
 * paid payout, features turned read-only for an unpaid charge (with a warning three days before),
 * and back on once paid.
 */
class BusinessBill extends Command
{
    protected $signature = 'business:bill';

    protected $description = 'Charge Business tools fees, and pause or resume features by what is paid';

    public function handle(BusinessBilling $billing): int
    {
        $counts = $billing->run();
        $this->info("Charged {$counts['charged']}, paid {$counts['paid']}, warned {$counts['warned']}, read-only {$counts['paused']}, back on {$counts['resumed']}.");

        return self::SUCCESS;
    }
}
