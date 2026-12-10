<?php

use Illuminate\Support\Facades\Schedule;

// Everything here needs the Laravel scheduler cron on the server:
//   * * * * * cd /path/to/iruali && php artisan schedule:run >> /dev/null 2>&1

// Card orders nobody paid for are cancelled after 24 hours and their stock released
Schedule::command('orders:cancel-unpaid-card')->hourly()->withoutOverlapping(60);
// Bank transfer orders with no transfer slip in time (Admin → Settings → Payment methods)
Schedule::command('orders:cancel-unpaid-transfer')->hourly()->withoutOverlapping(60);

// Database backup every night (config/backup.php says where it goes), old ones cleaned up
Schedule::command('backup:clean')->dailyAt('01:30');
Schedule::command('backup:run --only-db')->dailyAt('02:00')->withoutOverlapping(120);
// Every week, the uploaded files (photos, documents, slips: storage/app), under a backup name and folder
// of their own, cleaned up on their own (App\Console\Commands\BackupFiles): in the database backups'
// series they took the weekly, monthly and yearly places meant for a database dump
Schedule::command('backup:files --clean')->dailyAt('01:40');
Schedule::command('backup:files')->weeklyOn(0, '03:00')->timezone('Indian/Maldives')->withoutOverlapping(240)->name('backup-files');

// Once a month, prove the backups restore: newest backup into DB_DRILL_DATABASE, counts compared, report mailed
Schedule::command('backup:restore-drill')->monthlyOn(1, '04:00')->withoutOverlapping(120);

// Expired API tokens
Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Abandoned-cart nudges: 3 h and 48 h after a signed-in customer last touched the cart (Settings can switch it off)
Schedule::command('marketing:cart-reminders')->hourly()->withoutOverlapping(60);

// Loyalty points older than Settings → points_expire_months go on the 1st; a warning goes a month ahead
Schedule::command('rewards:expire-points')->monthlyOn(1, '04:00')->withoutOverlapping(120);

// Gift cards past their 12 months are marked expired
Schedule::call(fn () => app(\App\Services\GiftCardService::class)->expireOld())->dailyAt('03:30')->name('expire-gift-cards');

// Bulk quotes past their valid-until day are marked expired (their cart lines go when the cart is next opened)
Schedule::command('quotes:expire')->hourly()->withoutOverlapping(60);

// Paused or hidden shop applications reopen on their reopening day; the waiting list is emailed
Schedule::command('sellers:applications-reopen')->hourly()->withoutOverlapping(60);

// Guest carts nobody has touched for a month (and their lines) are dropped
Schedule::call(function () {
    \App\Models\Cart::whereNull('user_id')->where('updated_at', '<', now()->subDays(30))
        ->each(fn ($cart) => $cart->delete());
})->dailyAt('03:00')->name('prune-guest-carts');

// Queued mail (every notification implements ShouldQueue) is sent by a short-lived worker the
// scheduler starts each minute, so no long-running process is needed on shared hosting.
// With QUEUE_CONNECTION=sync (local, tests) jobs run inline and the worker is not started.
if (config('queue.default') !== 'sync') {
    // A short lock (5 minutes): a worker killed by the host (restart, memory) must not leave the lock
    // behind for Laravel's default 24 hours, which would stop every email and SMS for a day
    Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=5 --backoff=60,300,900,1800')->everyMinute()->withoutOverlapping(5)->runInBackground()->name('queue-worker'); // up to 50 s: not in the way of the other tasks. A failed job waits 1, 5, 15 then 30 minutes before trying again (a mail server refusing for a while), and only then lands in failed_jobs
}
Schedule::command('queue:prune-failed --hours=168')->daily();
// Tables that only grow otherwise: the database cache keeps an expired row until that exact key is read
// again (every rate limit, alert flag and lock leaves one), and spent one-time codes are of no use
Schedule::call(function () {
    \Illuminate\Support\Facades\DB::table(config('cache.stores.database.table') ?: 'cache')->where('expiration', '<', time())->delete();
    \Illuminate\Support\Facades\DB::table(config('cache.stores.database.lock_table') ?: 'cache_locks')->where('expiration', '<', time())->delete();
    \App\Models\OTP::where('created_at', '<', now()->subDay())->delete();
})->dailyAt('03:30')->timezone('Indian/Maldives')->name('prune-cache-and-codes')->withoutOverlapping(30);

// Yesterday's errors (new ones and the most frequent), mailed only when there is something to say
Schedule::command('errors:digest')->dailyAt('07:00')->timezone('Indian/Maldives');

// Loyalty: tiers follow the last 12 months of spending, balances must match the points ledger, and
// birthday vouchers go out in the morning (each only when switched on in Admin → Settings)
Schedule::command('rewards:refresh-tiers')->dailyAt('02:30')->timezone('Indian/Maldives')->withoutOverlapping(120);
Schedule::command('rewards:check-balances')->dailyAt('02:45')->timezone('Indian/Maldives')->withoutOverlapping(120);
Schedule::command('marketing:birthday-offers')->dailyAt('09:30')->timezone('Indian/Maldives')->withoutOverlapping(120);

// Open card payments are checked with BML, in case both the return and the webhook were lost
Schedule::command('payments:reconcile-bml')->everyFiveMinutes()->withoutOverlapping(10)->name('payments-reconcile-bml');

// SMS held back by quiet hours (Admin → SMS) go out when they end; the SMS log keeps 180 days
Schedule::command('sms:release-held')->everyMinute()->withoutOverlapping(5)->name('sms-release-held');
Schedule::command('sms:prune')->dailyAt('03:15')->timezone('Indian/Maldives');

// Telegram (docs/TELEGRAM_PLAN.md): what people sent the bot (connect codes, /stop, the bot removed
// from a group) is read every minute; the site asks Telegram, there is no webhook. The log is pruned daily.
Schedule::command('telegram:poll')->everyMinute()->withoutOverlapping(5)->when(fn () => \App\Services\Telegram::configured());
Schedule::command('telegram:poll --prune')->dailyAt('03:20')->timezone('Indian/Maldives');

// Travel eSIMs (docs/ESIM_PLAN.md): the plans and wholesale prices are read from eSIM Access a few times a day
Schedule::command('esim:sync')->cron('17 */'.max(1, (int) config('esim.sync_hours', 6)).' * * *')->withoutOverlapping(30)
    ->when(fn () => \App\Services\Esim\EsimAccessClient::configured());

// Paid eSIMs not issued yet (normally done within seconds by the job and the order page)
Schedule::command('esim:provision')->everyMinute()->withoutOverlapping(5)->when(fn () => \App\Services\Esim\EsimAccessClient::configured());
// Accounts made at an eSIM purchase and never signed in to, once their eSIMs are over (after 180 days)
Schedule::command('accounts:purge-provisional')->dailyAt('04:20')->withoutOverlapping(60)->name('accounts-purge-provisional');
Schedule::command('ai:prune-listings')->dailyAt('04:35')->withoutOverlapping(60)->name('ai-prune-listings'); // listing helper drafts not used within 30 days (docs/AI_LISTING_BUILD.md)

// Overseeing the shops (team alerts): shops with many cancellations and popular products out of stock
// each morning; the day's summary each evening
Schedule::command('iruali:oversight')->dailyAt('09:00')->timezone('Indian/Maldives')->withoutOverlapping(60);
Schedule::command('iruali:oversight --summary')->dailyAt('21:00')->timezone('Indian/Maldives')->withoutOverlapping(60);

// The ready check (php artisan iruali:ready, admin dashboard) uses this to prove the cron is running
Schedule::call(fn () => \Illuminate\Support\Facades\Cache::forever('scheduler.heartbeat', now()->toIso8601String()))->everyMinute()->name('heartbeat');

// Shops get one low-stock email a day, in the morning Maldives time (only when something is low)
Schedule::command('seller:low-stock-digest')->dailyAt('08:00')->timezone('Indian/Maldives')->withoutOverlapping(120);

// Shopping funnel rows (Admin → Analytics) are kept for 90 days
Schedule::call(fn () => \App\Services\FunnelService::prune())->dailyAt('03:30')->name('prune-funnel-events');
// Visitor statistics (Admin → Analytics → Visitors) are kept for 90 days too
Schedule::call(fn () => \App\Services\VisitorStats::prune())->dailyAt('03:35')->name('prune-page-views');
// Business tools fees: charges made, settled from payouts, features paused or resumed (docs/BUSINESS_TOOLS_BUILD.md)
Schedule::command('business:bill')->dailyAt('06:20')->timezone('Indian/Maldives')->withoutOverlapping(30);
// Business tools books: every shop's proofs, nightly (a failure is reported)
Schedule::command('business:remind')->dailyAt('10:35')->timezone('Indian/Maldives')->withoutOverlapping(30);
Schedule::command('business:listings-check')->dailyAt('04:25')->timezone('Indian/Maldives')->withoutOverlapping(30);
Schedule::command('business:check')->dailyAt('04:10')->timezone('Indian/Maldives')->withoutOverlapping(60);

// Brand followers get one email a day with what those brands put on sale (only when there is news)
Schedule::command('brands:notify-followers')->dailyAt('09:00')->timezone('Indian/Maldives')->withoutOverlapping(120);

// Wishlist price-drop alerts: one email (and push) a day per customer, only when something got cheaper
Schedule::command('wishlist:price-drops')->dailyAt('10:00')->timezone('Indian/Maldives')->withoutOverlapping(120);

// Pre-orders more than a week past their expected date go to Admin → Inbox ("Late pre-orders")
Schedule::command('preorders:flag-late')->dailyAt('06:45')->timezone('Indian/Maldives')->withoutOverlapping(120);

// Pre-orders with a booking fee: a reminder before the balance is due, and overdue balances to the team
Schedule::command('preorders:balance-reminders')->dailyAt('09:40')->timezone('Indian/Maldives')->withoutOverlapping(120);

// "Coming soon" products whose launch day has come go on sale, and those who asked are emailed
Schedule::command('products:launch')->dailyAt('00:05')->timezone('Indian/Maldives')->withoutOverlapping(120);

// Complaints left open without an update go to the team daily; a complaints and ratings summary on Mondays
Schedule::command('complaints:remind')->dailyAt('09:15')->timezone('Indian/Maldives')->withoutOverlapping(120);
Schedule::command('complaints:weekly-summary')->weeklyOn(1, '08:15')->timezone('Indian/Maldives');

// Ordering paused (Admin → Settings → Ordering): those who asked are emailed once it is back
Schedule::command('ordering:notify-back')->everyFiveMinutes()->withoutOverlapping(120)->name('ordering-notify-back');

// Shop parts not started in time after payment, or past their delivery date: the shop and the team are told once
Schedule::command('orders:alert-late')->hourly()->withoutOverlapping(60);

// Yesterday's refunds and those still due, to the alerts inbox every morning
Schedule::command('refunds:daily-summary')->dailyAt('07:45')->timezone('Indian/Maldives');

// Pay later: reminders before an invoice is due, and overdue ones marked and alerted
Schedule::command('credit:reminders')->dailyAt('09:05')->timezone('Indian/Maldives')->withoutOverlapping(120);

// "Frequently bought together" and cart suggestions, from the last year of paid orders
Schedule::command('insights:compute-pairs')->dailyAt('03:45')->timezone('Indian/Maldives')->withoutOverlapping(120);

// SMS campaigns whose time has come (Admin → SMS campaigns)
// In the background: a long campaign must not hold up the rest of the minute's tasks
Schedule::command('sms:send-campaigns')->everyMinute()->withoutOverlapping(120)->runInBackground()->name('sms-send-campaigns');

// Approved social posts go out (Admin → Social posts)
Schedule::command('social:publish')->everyFiveMinutes()->withoutOverlapping(120)->name('social-publish');

// Monthly expenses copied into the new month (Admin → Finance)
Schedule::command('finance:recurring-expenses')->monthlyOn(1, '00:30')->timezone('Indian/Maldives');

// GST return reminder (Settings: gst_reminder_day) until last month is locked as filed
Schedule::command('gst:filing-reminder')->dailyAt('09:20')->timezone('Indian/Maldives');

// Every withoutOverlapping() above has its own lock time: a run killed by the host leaves its lock
// behind, and Laravel's default (24 hours) would skip that job for a day.
// The queue worker proves it is alive every 5 minutes; ops:watch alerts on failed jobs or a stopped worker
Schedule::job(new \App\Jobs\QueueHeartbeat)->everyFiveMinutes()->name('queue-heartbeat');
Schedule::command('ops:watch')->everyTenMinutes()->withoutOverlapping(10)->name('ops-watch');
