<?php

namespace App\Support;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\Backup\BackupDestination\BackupDestination;
use Throwable;

/**
 * Is this install ready to run unattended? Used by `php artisan iruali:ready` and the admin
 * dashboard's "System status" panel. Every check answers pass / warn / fail with a one-line fix.
 *
 * @phpstan-type Check array{name: string, status: 'pass'|'warn'|'fail'|'skip', detail: string, fix: string}
 */
class ReadyChecks
{
    public const CACHE_KEY = 'ready.checks';

    public function __construct(
        protected bool $offline = false,
        protected ?string $sendTestMailTo = null,
    ) {}

    /**
     * The checks as the admin dashboard shows them: offline (no network) and cached for 5 minutes.
     *
     * @return array<int, Check>
     */
    public static function cached(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, 300, fn () => (new self(offline: true))->run());
        } catch (Throwable) {
            return (new self(offline: true))->run();
        }
    }

    /** @return array<int, Check> */
    public function run(): array
    {
        $checks = [];
        foreach ($this->checkMethods() as $name => $method) {
            try {
                $checks[] = ['name' => $name] + $this->$method();
            } catch (Throwable $e) {
                $checks[] = ['name' => $name, 'status' => 'fail', 'detail' => Str::limit(get_class($e).': '.$e->getMessage(), 160), 'fix' => 'Fix the error above, then run the check again.'];
            }
        }

        return $checks;
    }

    /** @param  array<int, Check>  $checks */
    public static function failures(array $checks): int
    {
        return count(array_filter($checks, fn ($c) => $c['status'] === 'fail'));
    }

    /** @return array<string, string> check label => method */
    protected function checkMethods(): array
    {
        return [
            'Version' => 'checkVersion',
            'App key' => 'checkAppKey',
            'Database' => 'checkDatabase',
            'Environment' => 'checkEnvironment',
            'Timezone' => 'checkTimezone',
            'Scheduler' => 'checkScheduler',
            'Cache' => 'checkCache',
            'Sessions' => 'checkSession',
            'Queue' => 'checkQueue',
            'Mail' => 'checkMail',
            'BML Connect' => 'checkBml',
            'Database backup' => 'checkBackup',
            'Uploads' => 'checkUploads',
            'Error alerts' => 'checkAlerts',
            'SMS' => 'checkSms',
            'Listing helper' => 'checkListingHelper',
            'Logs' => 'checkLogs',
        ];
    }

    /** Which version is live, and whether the last deploy went through or was rolled back (DeployStatus). */
    protected function checkVersion(): array
    {
        return (new DeployStatus)->check();
    }

    protected function pass(string $detail, string $fix = ''): array
    {
        return ['status' => 'pass', 'detail' => $detail, 'fix' => $fix];
    }

    protected function warn(string $detail, string $fix): array
    {
        return ['status' => 'warn', 'detail' => $detail, 'fix' => $fix];
    }

    protected function fail(string $detail, string $fix): array
    {
        return ['status' => 'fail', 'detail' => $detail, 'fix' => $fix];
    }

    protected function skip(string $detail): array
    {
        return ['status' => 'skip', 'detail' => $detail, 'fix' => ''];
    }

    protected function production(): bool
    {
        return app()->environment('production');
    }

    protected function checkAppKey(): array
    {
        return filled(config('app.key'))
            ? $this->pass('APP_KEY is set')
            : $this->fail('APP_KEY is empty', 'Run php artisan key:generate (sessions and 2FA secrets depend on it).');
    }

    protected function checkDatabase(): array
    {
        $connection = (string) config('database.default');
        try {
            \Illuminate\Support\Facades\DB::connection()->getPdo();
            $migrated = \Illuminate\Support\Facades\Schema::hasTable('migrations');
        } catch (Throwable $e) {
            return $this->fail("Cannot connect to the {$connection} database: ".Str::limit($e->getMessage(), 120), 'Check DB_CONNECTION, DB_DATABASE, DB_USERNAME and DB_PASSWORD in .env.');
        }

        return $migrated
            ? $this->pass("Connected to {$connection}")
            : $this->fail("Connected to {$connection} but it has no tables", 'Run php artisan migrate --force.');
    }

    protected function checkEnvironment(): array
    {
        $env = (string) config('app.env');
        if (! $this->production()) {
            return $this->warn("APP_ENV={$env}, APP_DEBUG=".var_export((bool) config('app.debug'), true), 'Fine for development. On the live site set APP_ENV=production and APP_DEBUG=false in .env.');
        }

        $problems = [];
        if (config('app.debug')) {
            $problems[] = 'APP_DEBUG is true (stack traces would be shown to visitors)';
        }
        if (! str_starts_with((string) config('app.url'), 'https://')) {
            $problems[] = 'APP_URL is not https';
        }

        return $problems
            ? $this->fail(implode('; ', $problems), 'In .env set APP_DEBUG=false and APP_URL=https://iruali.mv, then php artisan config:cache.')
            : $this->pass('APP_ENV=production, APP_DEBUG=false, APP_URL='.config('app.url'));
    }

    protected function checkTimezone(): array
    {
        $tz = (string) config('app.timezone');

        return $tz === 'Indian/Maldives'
            ? $this->pass('Indian/Maldives')
            : $this->warn("APP_TIMEZONE={$tz}", 'Set APP_TIMEZONE=Indian/Maldives so order times and the daily schedule use Maldives time.');
    }

    protected function checkScheduler(): array
    {
        $seen = Cache::get('scheduler.heartbeat');
        $fix = 'Add the cron on the server: * * * * * cd '.base_path().' && php artisan schedule:run >> /dev/null 2>&1';

        if (! $seen) {
            return $this->fail('No heartbeat from the scheduler yet', $fix);
        }

        $at = Carbon::parse($seen);
        if ($at->lt(now()->subMinutes(5))) {
            return $this->fail('Last heartbeat '.$at->diffForHumans(), $fix.' (it stopped running)');
        }

        return $this->pass('Last heartbeat '.$at->diffForHumans());
    }

    protected function checkCache(): array
    {
        $store = (string) config('cache.default');
        if (in_array($store, ['array', 'null'], true)) {
            return $this->fail("CACHE_STORE={$store} forgets everything between requests", 'Set CACHE_STORE=database (the cache table exists) or file in .env.');
        }

        $probe = Str::random(12);
        Cache::put('ready.probe', $probe, 60);
        $back = Cache::get('ready.probe');
        Cache::forget('ready.probe');

        return $back === $probe
            ? $this->pass("CACHE_STORE={$store}, values round-trip")
            : $this->fail("CACHE_STORE={$store} did not return the value just written", 'Check the cache table / storage/framework/cache permissions, or switch CACHE_STORE.');
    }

    protected function checkSession(): array
    {
        $driver = (string) config('session.driver');
        if (in_array($driver, ['array', 'null'], true)) {
            return $this->fail("SESSION_DRIVER={$driver}: nobody could stay signed in", 'Set SESSION_DRIVER=database (or file) in .env.');
        }

        return $this->pass("SESSION_DRIVER={$driver}");
    }

    protected function checkQueue(): array
    {
        $connection = (string) config('queue.default');
        if ($connection === 'sync') {
            return $this->production()
                ? $this->fail('QUEUE_CONNECTION=sync: emails are sent during the request and a mail outage breaks checkout', 'Set QUEUE_CONNECTION=database in .env; the scheduler then runs the worker every minute.')
                : $this->warn('QUEUE_CONNECTION=sync (jobs run inline)', 'Use QUEUE_CONNECTION=database on the live site.');
        }

        return $this->workerScheduled()
            ? $this->pass("QUEUE_CONNECTION={$connection}, queue:work scheduled every minute")
            : $this->fail("QUEUE_CONNECTION={$connection} but no queue worker is scheduled", 'routes/console.php must schedule queue:work --stop-when-empty (it is skipped only for the sync queue).');
    }

    protected function workerScheduled(): bool
    {
        try {
            app(ConsoleKernel::class)->bootstrap(); // loads routes/console.php when called from a web request
            foreach (app(Schedule::class)->events() as $event) {
                if (str_contains((string) $event->command, 'queue:work')) {
                    return true;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    protected function checkMail(): array
    {
        $mailer = (string) config('mail.default');
        $from = (string) config('mail.from.address');
        $fix = 'Set MAIL_MAILER=smtp with the host, port, username, password and MAIL_FROM_ADDRESS in .env, then run php artisan iruali:ready --send-test-mail=you@iruali.mv.';

        if (in_array($mailer, ['log', 'array'], true)) {
            return $this->production()
                ? $this->fail("MAIL_MAILER={$mailer}: no email leaves the server", $fix)
                : $this->warn("MAIL_MAILER={$mailer} (emails go to the log)", $fix);
        }
        if ($from === '' || str_contains($from, 'example.com')) {
            return $this->fail("MAIL_FROM_ADDRESS is '{$from}'", 'Set MAIL_FROM_ADDRESS to a real mailbox on your domain (e.g. hello@iruali.mv).');
        }

        $detail = "MAIL_MAILER={$mailer}, from {$from}";
        if ($this->sendTestMailTo) {
            try {
                Mail::to($this->sendTestMailTo)->send(new \App\Mail\ReadyCheckTestMail);
                $detail .= '; test mail sent to '.$this->sendTestMailTo;
            } catch (Throwable $e) {
                return $this->fail($detail.'; sending failed: '.Str::limit($e->getMessage(), 120), $fix);
            }
        }

        return $this->pass($detail);
    }

    protected function checkBml(): array
    {
        $missing = [];
        if (blank(config('services.bml.api_key'))) {
            $missing[] = 'BML_API_KEY';
        }
        $environment = (string) config('services.bml.environment');
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            $missing[] = 'BML_ENVIRONMENT (sandbox or production)';
        }
        if ($missing) {
            return $this->fail('Missing: '.implode(', ', $missing), 'Set them in .env from the BML merchant portal (docs/PAYMENTS_BML.md). Card payment is hidden until BML_API_KEY is set.');
        }

        // The webhook secret is optional: BML Connect v2 signs webhooks with the API key (BmlConnect::verifyWebhook())
        $detail = "environment={$environment}, API key set, webhooks checked with ".(blank(config('services.bml.webhook_secret')) ? 'the API key' : 'the webhook secret');
        if ($this->production() && $environment !== 'production') {
            return $this->warn($detail, 'The live site is still on the BML sandbox: set BML_ENVIRONMENT=production and the live key once BML approves go-live.');
        }
        if ($this->offline) {
            return $this->pass($detail.' (network check skipped)');
        }

        $base = rtrim((string) config('services.bml.base_uri'), '/');
        try {
            $status = Http::timeout(10)->get($base)->status();
        } catch (Throwable $e) {
            return $this->fail($detail.'; '.$base.' unreachable: '.Str::limit($e->getMessage(), 100), 'Allow outbound HTTPS from the server to the BML API host (firewall / cPanel outbound rules).');
        }

        return $status < 500
            ? $this->pass($detail.", {$base} answered HTTP {$status}")
            : $this->fail($detail.", {$base} answered HTTP {$status}", 'BML is returning server errors; try again shortly and check status with BML.');
    }

    protected function checkBackup(): array
    {
        $disks = array_values(array_filter(array_map('strval', (array) config('backup.backup.destination.disks', ['local']))));
        $disks = $disks === [] ? ['local'] : $disks;
        $fix = 'Run php artisan backup:run --only-db once by hand, and make sure the scheduler cron runs (it backs up nightly). Set BACKUP_DISKS=local,s3 to keep copies off the server (docs/SERVERS.md → Off-server backups).';

        // Every disk is checked, not only the first: an off-server copy that stopped arriving is the one that matters
        $newestOverall = null;
        $notAsked = [];
        foreach ($disks as $disk) {
            $where = $this->isOffServer($disk) ? "off-server disk '{$disk}'" : "disk '{$disk}'";
            // The admin dashboard's copy of these checks never waits on the network: a real remote
            // disk is asked only by `php artisan iruali:ready`
            if ($this->offline && $this->isRemote($disk)) {
                $notAsked[] = $disk;

                continue;
            }
            // Settings left empty are named without asking the network
            $empty = $this->emptySettings($disk);
            $destination = null;
            $reason = $empty === [] ? null : 'these settings are empty: '.implode(', ', $empty);
            if ($reason === null) {
                try {
                    $destination = BackupDestination::create($disk, (string) config('backup.backup.name'));
                    if (! $destination->isReachable()) {
                        $reason = $this->why($destination->connectionError);
                    }
                } catch (\Throwable $e) {
                    $reason = $this->why($e);
                }
            }
            if ($reason !== null || $destination === null) {
                return $this->fail("Backup {$where} is not reachable: ".$reason, $this->isOffServer($disk)
                    ? "Check the {$disk} disk's settings in .env (for s3: AWS_ACCESS_KEY_ID, AWS_SECRET_ACCESS_KEY, AWS_DEFAULT_REGION, AWS_BUCKET, AWS_ENDPOINT), then php artisan config:cache (docs/SERVERS.md → Off-server backups)."
                    : 'Check the disk in config/filesystems.php and that storage/ is writable.');
            }

            $newest = $destination->newestBackup();
            if (! $newest) {
                return $this->fail("No backup on {$where} yet", $fix);
            }
            $age = $newest->date();
            if ($age->lt(now()->subHours(48))) {
                return $this->fail("Newest backup on {$where} is from ".$age->diffForHumans(), $fix);
            }
            $newestOverall = $newestOverall === null || $age->gt($newestOverall) ? $age : $newestOverall;
        }

        // Copies only on this server go with it if the hosting account is lost
        $offServer = array_values(array_filter($disks, fn ($name) => $this->isOffServer($name)));
        if ($offServer === []) {
            $detail = "Backups are kept only on this server ('".implode("', '", $disks)."'): an account or disk loss takes them too";
            $offFix = 'Set BACKUP_DISKS=local,s3 (or another off-server disk) in .env, with that disk\'s keys, then php artisan config:cache (docs/SERVERS.md → Off-server backups).';

            return app()->isProduction() ? $this->fail($detail, $offFix) : $this->warn($detail, $offFix);
        }

        return $this->pass(($newestOverall === null ? 'Backups' : 'Newest backup '.$newestOverall->diffForHumans()).', on '.count($disks).' disk(s): '.implode(', ', $disks).' (off the server: '.implode(', ', $offServer).')'
            .($notAsked === [] ? '' : '. Not asked from this page: '.implode(', ', $notAsked).' (php artisan iruali:ready does)'));
    }

    /**
     * The .env names of an S3 disk's settings that are empty (only the s3 disk's own settings have names
     * the owner typed: AWS_*).
     *
     * @return list<string>
     */
    protected function emptySettings(string $disk): array
    {
        if ($disk !== 's3' || config('filesystems.disks.s3.driver') !== 's3') {
            return [];
        }
        $names = ['key' => 'AWS_ACCESS_KEY_ID', 'secret' => 'AWS_SECRET_ACCESS_KEY', 'region' => 'AWS_DEFAULT_REGION', 'bucket' => 'AWS_BUCKET'];

        return array_values(array_filter($names, fn (string $name, string $key) => blank(config("filesystems.disks.s3.{$key}")), ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Why a disk did not answer, in one short line: the storage's own error code and message when it
     * gave one (AccessDenied, NoSuchBucket, InvalidAccessKeyId...), else the first line of the deepest
     * error (a name that does not resolve, a refused connection). Never a key: the storage does not
     * repeat the secret, and the access key id it may echo in its XML is left out.
     */
    protected function why(?Throwable $error): string
    {
        $deepest = null;
        for ($e = $error; $e !== null; $e = $e->getPrevious()) {
            if ($e instanceof \Aws\Exception\AwsException && $e->getAwsErrorCode() !== null) {
                return Str::limit(trim($e->getAwsErrorCode().': '.$e->getAwsErrorMessage(), ': '), 200);
            }
            $deepest = $e;
        }
        if ($deepest === null) {
            return 'no answer';
        }
        $line = strtok(trim($deepest->getMessage()), "\n");

        return Str::limit(trim(preg_replace('/<\?xml.*$/s', '', $line === false ? '' : $line) ?? ''), 200) ?: class_basename($deepest);
    }

    /** A disk reached over the network (anything but local files and the in-memory test disks) */
    protected function isRemote(string $disk): bool
    {
        return in_array(config("filesystems.disks.{$disk}.driver"), ['s3', 'ftp', 'sftp'], true);
    }

    /** A backup disk that does not live on this server's own disk */
    protected function isOffServer(string $disk): bool
    {
        return config("filesystems.disks.{$disk}.driver") !== 'local';
    }

    protected function checkUploads(): array
    {
        if (! Route::has('storage.file')) {
            return $this->fail('The /storage/{path} route is missing', 'Restore the storage.file route in routes/web.php (StorageController).');
        }

        $disk = Storage::disk('public');
        $name = 'ready-check-'.Str::random(8).'.txt';
        $probe = Str::random(16);
        if (! $disk->put($name, $probe) || $disk->get($name) !== $probe) {
            return $this->fail('storage/app/public is not writable', 'mkdir -p storage/app/public and give the web server write access (chmod -R 775 storage).');
        }

        try {
            // From the command line (not inside a web request) also fetch it the way a browser would
            if (app()->runningInConsole() && app('request')->route() === null) {
                $original = app('request');
                try {
                    // At the site's own address: only APP_URL's host is answered (trustHosts), so a
                    // request for "localhost" would be refused with 400 on the live site
                    $response = app(HttpKernel::class)->handle(Request::create(rtrim((string) config('app.url'), '/').'/storage/'.$name, 'GET'));
                } finally {
                    app()->instance('request', $original);
                }
                if ($response->getStatusCode() !== 200) {
                    return $this->fail('GET /storage/'.$name.' answered HTTP '.$response->getStatusCode(), 'StorageController must serve files from the public disk; check .htaccess rewrites reach index.php.');
                }
            }
        } finally {
            $disk->delete($name);
        }

        return $this->pass('storage/app/public is writable and served at /storage/…');
    }

    protected function checkAlerts(): array
    {
        $to = config('mail.alerts_to') ?: \App\Models\Setting::get('contact_email');

        return filled($to)
            ? $this->pass('Error alerts and the daily digest go to '.$to)
            : $this->warn('No address for error alerts', 'Set ALERTS_EMAIL in .env (or a contact email in Admin → Settings).');
    }

    protected function checkSms(): array
    {
        if (! is_array(config('sms'))) {
            return $this->skip('No SMS configuration in this install');
        }

        $driver = (string) config('sms.driver', 'log');

        if ($driver === 'log') {
            // On the live site nobody gets their sign-in code, and the codes sit in the log file
            $detail = 'SMS driver is log (codes are written to the log, not sent)';
            $fix = 'Set the SMS driver and credentials in config/sms.php / .env.';

            return app()->isProduction() ? $this->fail($detail, $fix) : $this->warn($detail, $fix);
        }
        if ($driver === 'dhiraagu' && (blank(config('sms.dhiraagu.username')) || blank(config('sms.dhiraagu.password')))) {
            return $this->fail('SMS driver dhiraagu, but the username or password is missing', 'Set SMS_DHIRAAGU_USERNAME and SMS_DHIRAAGU_PASSWORD in .env, then php artisan config:cache.');
        }
        if (! \App\Services\Sms\SmsManager::enabled()) {
            return $this->warn("SMS driver {$driver}, but all SMS are switched off", 'Switch SMS back on in Admin → SMS → Switches and limits.');
        }
        if (\App\Services\Sms\SmsManager::limitReached()) {
            return $this->warn("SMS driver {$driver}, monthly limit reached (only codes go out)", 'Raise or remove the limit in Admin → SMS.');
        }

        return $this->pass("SMS driver {$driver}");
    }

    /** Informational only (docs/AI_LISTING_BUILD.md): never fails a deploy or the ready check. */
    protected function checkListingHelper(): array
    {
        $settings = app(\App\Services\Ai\AiSettings::class);
        $service = $settings->service();
        $label = $service === 'gemini' ? 'Gemini' : 'Claude';
        if (! $settings->enabled()) {
            return $this->pass('Listing helper: off');
        }
        if ($settings->key($service) === '' || $settings->keyStatus($service) === 'refused') {
            return $this->warn("Listing helper: on but the {$label} key is refused or missing", 'Save a working key in Admin → Listing helper, or switch the helper off there.');
        }

        return $this->pass("Listing helper: on ({$label})");
    }

    /**
     * Logs rotate (a single laravel.log grows until the hosting quota is full, and then uploads,
     * sessions, backups and deploys fail together) and are not at debug level on the live site.
     */
    protected function checkLogs(): array
    {
        $channel = (string) config('logging.default');
        $channels = $channel === 'stack' ? (array) config('logging.channels.stack.channels', []) : [$channel];
        $single = array_values(array_filter($channels, fn ($name) => config("logging.channels.{$name}.driver") === 'single'));
        $debug = array_values(array_filter($channels, fn ($name) => config("logging.channels.{$name}.level", 'debug') === 'debug'));
        $size = collect(glob(storage_path('logs/*.log')) ?: [])->sum(fn ($file) => (int) @filesize($file));
        $mb = round($size / 1048576, 1);

        if ($single !== []) {
            $detail = 'Logs go to one file that is never rotated ('.implode(', ', $single)."), {$mb} MB now";
            $fix = 'Set LOG_STACK=daily (and LOG_DAILY_DAYS=14) in .env, then php artisan config:cache.';

            return app()->isProduction() ? $this->fail($detail, $fix) : $this->warn($detail, $fix);
        }
        if ($debug !== [] && app()->isProduction()) {
            return $this->warn("Logs are at debug level ({$mb} MB)", 'Set LOG_LEVEL=warning in .env, then php artisan config:cache.');
        }
        if ($mb > 200) {
            return $this->warn("The log files take {$mb} MB", 'Lower LOG_DAILY_DAYS or LOG_LEVEL, or look at what is being logged so much.');
        }

        return $this->pass('Logs rotate daily ('.implode(', ', $channels)."), {$mb} MB");
    }
}
