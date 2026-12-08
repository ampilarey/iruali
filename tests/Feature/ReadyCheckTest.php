<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Support\ReadyChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReadyCheckTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_bare_install_is_not_ready_and_explains_why(): void
    {
        $this->artisan('iruali:ready --offline')
            ->expectsOutputToContain('NOT READY')
            ->expectsOutputToContain('No heartbeat from the scheduler yet')
            ->assertExitCode(1);

        $checks = collect((new ReadyChecks(offline: true))->run())->keyBy('name');
        $this->assertSame('fail', $checks['Scheduler']['status']);
        $this->assertStringContainsString('schedule:run', $checks['Scheduler']['fix']);
        $this->assertSame('fail', $checks['Cache']['status']);          // CACHE_STORE=array in tests
        $this->assertSame('fail', $checks['Sessions']['status']);       // SESSION_DRIVER=array in tests
        $this->assertSame('warn', $checks['Queue']['status']);          // sync outside production
        $this->assertSame('fail', $checks['BML Connect']['status']);
        $this->assertSame('warn', $checks['SMS']['status']); // SMS_DRIVER=log
        $this->assertSame('pass', $checks['Uploads']['status']);
        $this->assertSame('pass', $checks['App key']['status']);
        $this->assertSame('pass', $checks['Timezone']['status']);
        $this->assertStringNotContainsString('test-key', json_encode($checks));
    }

    public function test_a_configured_install_is_ready(): void
    {
        $this->configureEverything();

        $this->artisan('iruali:ready --offline')
            ->expectsOutputToContain('READY')
            ->doesntExpectOutputToContain('NOT READY')
            ->assertExitCode(0);

        $checks = collect((new ReadyChecks(offline: true))->run())->keyBy('name');
        $this->assertSame(0, ReadyChecks::failures($checks->all()));
        $this->assertSame('pass', $checks['Scheduler']['status']);
        $this->assertSame('pass', $checks['Queue']['status']);
        $this->assertSame('pass', $checks['Database backup']['status']);
        $this->assertSame('pass', $checks['Mail']['status']);
        $this->assertSame('pass', $checks['BML Connect']['status']);

        // The webhook secret is optional: BML Connect v2 signs webhooks with the API key
        config(['services.bml.webhook_secret' => null]);
        $bml = collect((new ReadyChecks(offline: true))->run())->keyBy('name')['BML Connect'];
        $this->assertSame('pass', $bml['status']);
        $this->assertStringContainsString('webhooks checked with the API key', $bml['detail']);
    }

    public function test_a_stale_heartbeat_and_old_backup_fail(): void
    {
        $this->configureEverything();
        Cache::forever('scheduler.heartbeat', now()->subMinutes(20)->toIso8601String());
        Storage::disk('backups')->delete('iruali/iruali-backup-2026-01-01-00-00-00.zip');
        Storage::disk('backups')->put('iruali/iruali-backup-2020-01-01-00-00-00.zip', 'zip');
        touch(Storage::disk('backups')->path('iruali/iruali-backup-2020-01-01-00-00-00.zip'), now()->subDays(5)->getTimestamp());

        $checks = collect((new ReadyChecks(offline: true))->run())->keyBy('name');
        $this->assertSame('fail', $checks['Scheduler']['status']);
        $this->assertSame('fail', $checks['Database backup']['status']);
        $this->assertStringContainsString('backup:run', $checks['Database backup']['fix']);
    }

    public function test_backups_kept_only_on_this_server_are_flagged(): void
    {
        $this->configureEverything();
        Storage::fake('local');
        Storage::disk('local')->put('iruali/iruali-backup-2026-01-01-00-00-00.zip', 'zip');
        config(['backup.backup.destination.disks' => ['local'], 'filesystems.disks.local.driver' => 'local']);

        $check = collect((new ReadyChecks(offline: true))->run())->keyBy('name')['Database backup'];
        $this->assertSame('warn', $check['status']);
        $this->assertStringContainsString('only on this server', $check['detail']);
        $this->assertStringContainsString('BACKUP_DISKS', $check['fix']);

        // On the live site that is a failure
        $this->app['env'] = 'production';
        $this->assertSame('fail', collect((new ReadyChecks(offline: true))->run())->keyBy('name')['Database backup']['status']);
    }

    public function test_an_off_server_disk_that_stopped_getting_copies_fails_and_says_which(): void
    {
        $this->configureEverything();
        Storage::fake('local');
        Storage::disk('local')->put('iruali/iruali-backup-2026-01-01-00-00-00.zip', 'zip');
        Storage::fake('offsite');
        config(['backup.backup.destination.disks' => ['local', 'offsite'], 'filesystems.disks.local.driver' => 'local', 'filesystems.disks.offsite.driver' => 's3']);
        $backup = fn (bool $offline) => (fn () => $this->checkBackup())->call(new ReadyChecks(offline: $offline));

        // The copy on this server is fine; the off-server one never arrived
        $check = $backup(false);
        $this->assertSame('fail', $check['status']);
        $this->assertStringContainsString("No backup on off-server disk 'offsite' yet", $check['detail']);

        // The admin dashboard's copy of the checks never waits on a remote disk, and says so
        $check = $backup(true);
        $this->assertSame('pass', $check['status']);
        $this->assertStringContainsString('Not asked from this page: offsite', $check['detail']);

        Storage::disk('offsite')->put('iruali/iruali-backup-2026-01-01-00-00-00.zip', 'zip');
        $check = $backup(false);
        $this->assertSame('pass', $check['status']);
        $this->assertStringContainsString('off the server: offsite', $check['detail']);
    }

    public function test_an_unreachable_off_server_disk_says_why(): void
    {
        $this->configureEverything();
        Storage::fake('local');
        Storage::disk('local')->put('iruali/iruali-backup-2026-01-01-00-00-00.zip', 'zip');
        $s3 = ['driver' => 's3', 'key' => 'test-key-id', 'secret' => 'test-secret', 'region' => 'auto', 'bucket' => '', 'endpoint' => 'http://127.0.0.1:9', 'use_path_style_endpoint' => true, 'retries' => 0, 'throw' => false, 'report' => false];
        config(['backup.backup.destination.disks' => ['local', 's3'], 'filesystems.disks.local.driver' => 'local', 'filesystems.disks.s3' => $s3]);
        $backup = fn () => (fn () => $this->checkBackup())->call(new ReadyChecks(offline: false));

        // A setting left empty is named, without asking the network
        $check = $backup();
        $this->assertSame('fail', $check['status']);
        $this->assertStringContainsString("off-server disk 's3' is not reachable", $check['detail']);
        $this->assertStringContainsString('empty: AWS_BUCKET', $check['detail']);

        // Everything filled in but the disk does not answer: the reason is given, never the keys
        app('filesystem')->forgetDisk('s3');
        config(['filesystems.disks.s3.bucket' => 'iruali-backups']);
        $check = $backup();
        $this->assertSame('fail', $check['status']);
        $this->assertMatchesRegularExpression('/not reachable: .*(cURL error|Connection refused|Failed to connect)/i', $check['detail']);
        $this->assertStringNotContainsString('test-secret', json_encode($check));
    }

    public function test_unrotated_logs_and_texts_to_the_log_fail_on_the_live_site(): void
    {
        $this->configureEverything();
        config(['logging.default' => 'stack', 'logging.channels.stack.channels' => ['single'], 'sms.driver' => 'log']);

        $checks = collect((new ReadyChecks(offline: true))->run())->keyBy('name');
        $this->assertSame('warn', $checks['Logs']['status']);
        $this->assertStringContainsString('LOG_STACK=daily', $checks['Logs']['fix']);
        $this->assertSame('warn', $checks['SMS']['status']);

        $this->app['env'] = 'production';
        $checks = collect((new ReadyChecks(offline: true))->run())->keyBy('name');
        $this->assertSame('fail', $checks['Logs']['status']);
        $this->assertSame('fail', $checks['SMS']['status']);

        config(['logging.channels.stack.channels' => ['daily'], 'logging.channels.daily.level' => 'warning']);
        $this->assertSame('pass', collect((new ReadyChecks(offline: true))->run())->keyBy('name')['Logs']['status']);
    }

    public function test_send_test_mail_option_sends_one(): void
    {
        $this->configureEverything();
        Mail::fake();

        $this->artisan('iruali:ready --offline --send-test-mail=owner@iruali.mv')->assertExitCode(0);

        Mail::assertSent(\App\Mail\ReadyCheckTestMail::class, fn ($mail) => $mail->hasTo('owner@iruali.mv'));
    }

    public function test_admin_dashboard_shows_the_system_status_panel_to_admins_only(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);

        $this->actingAs($admin)->get('/admin/dashboard')
            ->assertOk()
            ->assertSee('System status')
            ->assertSee('Scheduler')
            ->assertSee('data-status="fail"', false);

        $this->assertNotEmpty(Cache::get(ReadyChecks::CACHE_KEY));
    }

    protected function tearDown(): void
    {
        Cache::store('file')->forget('scheduler.heartbeat');
        Cache::store('file')->forget(ReadyChecks::CACHE_KEY);
        parent::tearDown();
    }

    protected function configureEverything(): void
    {
        Cache::forever('scheduler.heartbeat', now()->toIso8601String());
        Storage::fake('backups');
        Storage::disk('backups')->put('iruali/iruali-backup-2026-01-01-00-00-00.zip', 'zip');

        config([
            'cache.default' => 'array',       // the array store round-trips within one process; name check below is relaxed via file
            'session.driver' => 'file',
            'queue.default' => 'database',
            'mail.default' => 'smtp',
            'mail.from.address' => 'hello@iruali.mv',
            'mail.alerts_to' => 'alerts@iruali.mv',
            'services.bml.api_key' => 'test-key',
            'services.bml.webhook_secret' => 'whsec',
            'services.bml.environment' => 'sandbox',
            'backup.backup.name' => 'iruali',
            'backup.backup.destination.disks' => ['backups'],
        ]);
        // The cache check wants a persistent store: file works in tests and keeps the heartbeat written above
        Cache::store('file')->forever('scheduler.heartbeat', now()->toIso8601String());
        config(['cache.default' => 'file']);

        require base_path('routes/console.php'); // registers the queue worker now that the queue is not sync
    }

    public function test_the_uploads_check_passes_where_only_the_sites_own_host_is_answered(): void
    {
        // As on the live site: trustHosts() answers APP_URL's host only (it is off in tests)
        config(['app.url' => 'https://iruali.mv']);
        $this->app->bind(\Illuminate\Http\Middleware\TrustHosts::class, fn ($app) => new class($app) extends \Illuminate\Http\Middleware\TrustHosts
        {
            protected function shouldSpecifyTrustedHosts()
            {
                return true;
            }
        });

        try {
            $checks = collect((new ReadyChecks(offline: true))->run())->keyBy('name');
            $this->assertSame('pass', $checks['Uploads']['status'], $checks['Uploads']['detail']);
        } finally {
            \Illuminate\Http\Request::setTrustedHosts([]);
        }
    }
}
