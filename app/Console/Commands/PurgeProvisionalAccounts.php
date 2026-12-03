<?php

namespace App\Console\Commands;

use App\Models\EsimOrder;
use App\Models\Order;
use App\Models\User;
use App\Services\CustomerAccountService;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Accounts made for someone who bought a travel eSIM without signing in (App\Services\Esim\EsimAccount,
 * users.provisional_at) that were never signed in to, and whose eSIMs are all over: after --days their
 * name, email and mobile serve nobody. Their orders stay as guest orders (the private link still opens
 * them, with what was typed at checkout), then the account is erased the usual way
 * (CustomerAccountService::erase()). Daily, from routes/console.php.
 */
class PurgeProvisionalAccounts extends Command
{
    protected $signature = 'accounts:purge-provisional
                            {--days=180 : Only accounts made this many days ago or more}
                            {--dry-run : List what would be cleared, change nothing}';

    protected $description = 'Clear accounts made at an eSIM purchase that were never signed in to';

    public function handle(CustomerAccountService $accounts): int
    {
        $days = max(1, (int) $this->option('days'));
        $dry = (bool) $this->option('dry-run');
        $cleared = 0;
        $kept = 0;

        User::whereNotNull('provisional_at')->whereNull('erased_at')
            ->where('provisional_at', '<', now()->subDays($days))
            ->orderBy('id')
            ->lazyById(100)
            ->each(function (User $user) use ($accounts, $dry, &$cleared, &$kept) {
                $why = $this->keep($user, $accounts);
                if ($why !== null) {
                    $kept++;
                    $this->line("Kept #{$user->id}: {$why}");

                    return;
                }
                if ($dry) {
                    $cleared++;
                    $this->line("Would clear #{$user->id}");

                    return;
                }
                try {
                    DB::transaction(function () use ($user, $accounts) {
                        // The orders become guest orders again first, so erasing the account leaves them as they are
                        $orders = Order::where('user_id', $user->id)->pluck('id');
                        Order::whereKey($orders)->update(['user_id' => null]);
                        EsimOrder::whereIn('order_id', $orders)->update(['user_id' => null]);
                        // Its mobile was never proven: if someone else has proven it since, the texts to it are theirs
                        if (filled($user->phone) && User::findByVerifiedPhone($user->phone)?->isNot($user)) {
                            $user->forceFill(['phone' => null])->save();
                        }
                        if ($problem = $accounts->erase($user, null, 'account made at an eSIM purchase, never signed in')) {
                            throw new \RuntimeException($problem);
                        }
                    });
                    $cleared++;
                } catch (Throwable $e) {
                    report($e);
                    $kept++;
                    $this->warn("Kept #{$user->id}: {$e->getMessage()}");
                }
            });

        if (! $dry && $cleared > 0) {
            Audit::record('accounts.provisional_purged', null, ['count' => $cleared, 'days' => $days]); // a count, no personal details
        }
        $this->info(($dry ? 'Would clear' : 'Cleared')." {$cleared} account(s); kept {$kept}.");

        return self::SUCCESS;
    }

    /** Why this account stays, or null when it can go. */
    protected function keep(User $user, CustomerAccountService $accounts): ?string
    {
        if ($problem = $accounts->notACustomer($user)) {
            return $problem;
        }
        if ((float) $user->wallet_balance > 0 || (int) $user->loyalty_points > 0) {
            return 'wallet or points';
        }
        $orders = Order::where('user_id', $user->id)->with('esim')->get();
        foreach ($orders as $order) {
            $esim = $order->esim;
            if ($esim === null) {
                return 'an order that is not an eSIM';
            }
            if ($order->refund_status === 'due') {
                return 'a refund still due';
            }
            $finished = in_array($esim->status, [EsimOrder::CANCELLED, EsimOrder::FAILED], true)
                || ($esim->status === EsimOrder::READY && ($esim->isTopUp() || $esim->isOver()));
            if (! $finished) {
                return 'an eSIM still running or being prepared';
            }
        }

        return null;
    }
}
