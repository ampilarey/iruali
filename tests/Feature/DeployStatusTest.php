<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Support\DeployStatus;
use App\Support\ReadyChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * The "Version" row of the admin dashboard's System status: which commit is live and whether the
 * last deploy went through (App\Support\DeployStatus).
 */
class DeployStatusTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    /** @var array<string, string|null> the real files, put back afterwards */
    private array $saved = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/deploy-status-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        config(['app.timezone' => 'Indian/Maldives']);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dir.'/*') ?: []);
        @rmdir($this->dir);
        foreach ($this->saved as $path => $content) {
            $content === null ? @unlink($path) : file_put_contents($path, $content);
        }
        Cache::forget(ReadyChecks::CACHE_KEY);
        parent::tearDown();
    }

    private function stamp(string $short = 'f92a554', string $at = '2026-12-02T12:49:04Z'): string
    {
        file_put_contents($this->dir.'/stamp.json', json_encode(['commit' => $short.'0000', 'commit_short' => $short, 'branch' => 'HEAD', 'tag' => '', 'deployed_at' => $at]));

        return $this->dir.'/stamp.json';
    }

    private function log(string ...$lines): string
    {
        file_put_contents($this->dir.'/deploys.log', implode("\n", $lines)."\n");

        return $this->dir.'/deploys.log';
    }

    private const STARTED = '2026-12-02T03:01:01Z deploy tag=main@f92a554 commit=f92a554 previous=dc36031 previous_name=dc36031 status=started by=iruali@sg-s2';

    private const ROLLED_BACK = '2026-12-02T03:01:17Z deploy tag=main@f92a554 commit=f92a554 previous=dc36031 status=rolled-back reason="health check or smoke test" by=iruali@sg-s2';

    private const OK = '2026-12-02T12:49:04Z deploy tag=main@f92a554 commit=f92a554 previous=dc36031 previous_name=dc36031 status=ok by=iruali@sg-s2';

    public function test_a_deploy_that_went_through_shows_the_live_commit_and_time(): void
    {
        $check = (new DeployStatus($this->stamp(), $this->log(self::STARTED, self::ROLLED_BACK, self::STARTED, self::OK)))->check();

        $this->assertSame('pass', $check['status']);
        $this->assertSame('Running f92a554, deployed 2 Dec 2026 17:49. Last deploy went through (2 Dec 2026 17:49).', $check['detail']); // Maldives time
    }

    public function test_a_rolled_back_last_deploy_is_a_failing_check_in_plain_words(): void
    {
        // The last line is half of the next deploy: the last one that finished counts
        $check = (new DeployStatus($this->stamp('dc36031', '2026-12-01T10:00:00Z'), $this->log(self::OK, self::STARTED, self::ROLLED_BACK, self::STARTED)))->check();

        $this->assertSame('fail', $check['status']);
        $this->assertStringContainsString('The last deploy was rolled back (2 Dec 2026 08:01): health check or smoke test. Still running dc36031, deployed 1 Dec 2026 15:00.', $check['detail']);
        $this->assertSame("The last deploy was rolled back: the site is still on the older version. Send the deploy's last lines to whoever looks after the site.", $check['fix']);

        // Without a stamp it still reads as a sentence
        $bare = (new DeployStatus($this->dir.'/none.json', $this->log(self::ROLLED_BACK)))->check();
        $this->assertSame('The last deploy was rolled back (2 Dec 2026 08:01): health check or smoke test.', $bare['detail']);
    }

    public function test_a_deploy_that_failed_or_could_not_roll_back_fails_too(): void
    {
        foreach (['failed', 'rollback-failed'] as $status) {
            $line = '2026-12-02T03:01:17Z deploy tag=main@x commit=abc1234 previous=dc36031 status='.$status.' reason="maintenance mode" by=iruali@sg-s2';
            $check = (new DeployStatus($this->stamp(), $this->log(self::OK, $line)))->check();

            $this->assertSame('fail', $check['status']);
            $this->assertStringContainsString('did not finish ('.$status.': maintenance mode)', $check['detail']);
        }
    }

    public function test_missing_files_read_as_not_recorded_not_as_an_error(): void
    {
        $check = (new DeployStatus($this->dir.'/none.json', $this->dir.'/none.log'))->check();
        $this->assertSame(['skip', 'Version not recorded. No deploy recorded yet.'], [$check['status'], $check['detail']]);

        // A stamp without a log (the test site writes only the stamp), or a broken stamp
        $this->assertSame('pass', (new DeployStatus($this->stamp(), $this->dir.'/none.log'))->check()['status']);
        file_put_contents($this->dir.'/broken.json', '{not json');
        $this->assertSame('skip', (new DeployStatus($this->dir.'/broken.json', $this->dir.'/none.log'))->check()['status']);
    }

    public function test_admins_see_the_version_row_and_a_rolled_back_deploy_counts_in_the_badge_staff_do_not(): void
    {
        foreach (['app/deploy-stamp.json', 'app/deploys.log'] as $file) {
            $path = storage_path($file);
            $this->saved[$path] = is_file($path) ? (string) file_get_contents($path) : null;
        }
        file_put_contents(storage_path('app/deploy-stamp.json'), (string) file_get_contents($this->stamp('dc36031')));
        file_put_contents(storage_path('app/deploys.log'), self::OK."\n".self::ROLLED_BACK."\n");

        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $before = ReadyChecks::failures((new ReadyChecks(offline: true))->run());

        $page = $this->actingAs($admin)->get('/admin/dashboard')->assertOk()
            ->assertSee('data-status="fail" data-check="version"', false)
            ->assertSee('The last deploy was rolled back')
            ->getContent();
        // The badge counts it: one more problem than with a deploy that went through
        file_put_contents(storage_path('app/deploys.log'), self::ROLLED_BACK."\n".self::OK."\n");
        $this->assertSame($before - 1, ReadyChecks::failures((new ReadyChecks(offline: true))->run()));
        $this->assertStringContainsString('Not ready: '.$before.' problem(s)', $page);

        // Other staff do not get the System status panel at all
        Cache::forget(ReadyChecks::CACHE_KEY);
        $support = User::factory()->create(['two_factor_enabled' => true]);
        $support->roles()->attach(Role::firstOrCreate(['name' => 'support'], ['display_name' => 'Support'])->id);
        $this->actingAs($support)->withSession(['2fa_passed' => true])->get('/admin/dashboard')->assertOk()
            ->assertDontSee('data-check="version"', false)->assertDontSee('System status');

        // And the public health page still does not name the commit
        $this->getJson('/api/health')->assertOk()->assertJsonMissingPath('commit');
    }
}
