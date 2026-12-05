<?php

namespace Tests\Feature;

use App\Mail\AiBudgetReached;
use App\Models\AiUsage;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\Ai\AiBudget;
use App\Services\Ai\AiSettings;
use App\Services\Ai\AiUnavailable;
use App\Services\Ai\Assistant;
use App\Support\OwnShop;
use App\Support\ReadyChecks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Fakes\FakeAssistant;
use Tests\TestCase;

/**
 * The listing helper, Part 1 (docs/AI_LISTING_BUILD.md): Admin → Listing helper, the keys, the switch,
 * the service and the limits, the usage log and the monthly spending limit. Claude is never called (the
 * FakeAssistant), Gemini only through Http::fake().
 */
class ListingHelperAdminTest extends TestCase
{
    use RefreshDatabase;

    protected const CLAUDE_KEY = 'sk-ant-api03-TESTKEY-abcdefghijklmnopqrstuvwxyz-AB12';

    protected FakeAssistant $fake;

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.keys.claude' => null, 'ai.keys.gemini' => null, 'mail.alerts_to' => 'team@iruali.test']);
        $this->fake = FakeAssistant::make();
        $this->app->instance(Assistant::class, $this->fake);
    }

    protected function admin(string $role = 'admin'): User
    {
        $user = User::factory()->create(['two_factor_enabled' => true]);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)])->id);

        return $user;
    }

    protected function asAdmin(?User $user = null): static
    {
        return $this->actingAs($user ?? $this->admin())->withSession(['2fa_passed' => true]);
    }

    protected function saveKey(string $key = self::CLAUDE_KEY): void
    {
        $this->asAdmin()->put('/admin/listing-helper/keys/claude', ['key' => $key])->assertRedirect('/admin/listing-helper');
    }

    public function test_the_page_opens_for_admins_and_is_listed_in_the_menu_and_on_settings(): void
    {
        $this->asAdmin()->get('/admin/listing-helper')->assertOk()
            ->assertSee('Listing helper')
            ->assertSee('data-helper-status="off"', false)
            ->assertSee('Add a Claude (Anthropic) key below, then switch the helper on.');
        $this->asAdmin()->get('/admin/settings')->assertOk()->assertSee(route('admin.listing-helper'), false)->assertSee('Claude and Gemini keys, who may use it, fees and limits');
    }

    public function test_the_page_says_what_is_missing_for_the_own_shops_add_from_photos_button(): void
    {
        // Nothing set: three things missing, each with where to fix it
        $page = $this->asAdmin()->get('/admin/listing-helper')->assertOk()->assertSee('data-own-shop-check="missing"', false);
        $this->assertSame(3, substr_count($page->getContent(), 'data-own-check="missing"'));
        $page->assertSee('Choose it in Admin')->assertDontSee('data-open-from-photos', false);

        // Key saved, switched on, own shop chosen: ready; an admin who is not the shop is told to sign in as it
        $this->saveKey();
        \App\Models\Setting::set(['ai_enabled' => 1]);
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'iruali Direct', 'email' => 'shop@iruali.test', 'two_factor_enabled' => true, 'onboarding_completed_at' => now()]);
        $shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        \App\Models\Setting::set(['own_shop_id' => $shop->id]);
        \App\Support\OwnShop::flush();
        $this->asAdmin()->get('/admin/listing-helper')->assertOk()->assertSee('data-own-shop-check="ready"', false)->assertDontSee('data-own-check="missing"', false)
            ->assertSee('data-own-other-account', false)->assertSee('shop@iruali.test')->assertDontSee('data-open-from-photos', false);

        // The shop's own account (also an admin) gets the button, and it is on its Products page
        $shop->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->asAdmin($shop->fresh())->get('/admin/listing-helper')->assertOk()->assertSee('data-open-from-photos', false)->assertDontSee('data-own-other-account', false);
        $this->get(route('seller.products.index'))->assertOk()->assertSee('data-add-from-photos', false);

        // The chosen shop stops being an approved shop: that line goes red
        $shop->forceFill(['seller_approved' => false])->save();
        \App\Support\OwnShop::flush();
        $this->asAdmin()->get('/admin/listing-helper')->assertSee('data-own-shop-check="missing"', false)->assertSee('no longer an approved shop');
    }

    public function test_other_staff_roles_cannot_open_or_change_it(): void
    {
        foreach (['support', 'finance', 'manager'] as $role) {
            $user = $this->admin($role);
            $this->asAdmin($user)->get('/admin/listing-helper')->assertForbidden();
            $this->asAdmin($user)->put('/admin/listing-helper/keys/claude', ['key' => self::CLAUDE_KEY])->assertForbidden();
            $this->asAdmin($user)->put('/admin/listing-helper/switch', ['ai_enabled' => 1])->assertForbidden();
        }
        $this->assertSame('', app(AiSettings::class)->key('claude'));
    }

    public function test_a_key_is_checked_first_and_kept_encrypted_and_only_its_last_four_characters_are_shown(): void
    {
        $this->saveKey();

        $this->assertSame([self::CLAUDE_KEY], $this->fake->checked);
        $stored = (string) DB::table('settings')->where('key', 'ai_key_claude')->value('value');
        $this->assertNotSame('', $stored);
        $this->assertStringNotContainsString('TESTKEY', $stored);
        $this->assertSame(self::CLAUDE_KEY, app(AiSettings::class)->key('claude'));

        $page = $this->asAdmin()->get('/admin/listing-helper')->assertOk()->assertSee('Set, ends …AB12');
        $this->assertStringNotContainsString('TESTKEY', $page->getContent());
        $this->assertStringNotContainsString('TESTKEY', AuditLog::query()->get()->toJson());
        $this->assertTrue(AuditLog::where('action', 'settings.listing_helper')->exists());
    }

    public function test_a_refused_key_is_not_saved(): void
    {
        $this->fake->acceptKey = false;
        $this->asAdmin()->from('/admin/listing-helper')->put('/admin/listing-helper/keys/claude', ['key' => self::CLAUDE_KEY])
            ->assertRedirect('/admin/listing-helper')
            ->assertSessionHasErrors(['key' => 'Anthropic did not accept this key. Copy the whole key from console.anthropic.com → API keys.']);

        $this->assertSame('', app(AiSettings::class)->key('claude'));
        $this->assertNull(DB::table('settings')->where('key', 'ai_key_claude')->value('value'));
    }

    public function test_a_gemini_key_is_checked_with_google_and_a_refused_one_is_not_saved(): void
    {
        $accept = false;
        Http::fake(function ($request) use (&$accept) {
            $this->assertStringContainsString('/v1beta/models/gemini-flash-latest', $request->url());
            $this->assertSame('AIzaSyTESTGEMINIKEY-1234567890abcdefWXYZ', $request->header('x-goog-api-key')[0] ?? null);

            return $accept ? Http::response(['name' => 'models/gemini-flash-latest']) : Http::response(['error' => ['message' => 'API key not valid. Please pass a valid API key.']], 400);
        });

        $this->asAdmin()->put('/admin/listing-helper/keys/gemini', ['key' => 'AIzaSyTESTGEMINIKEY-1234567890abcdefWXYZ'])->assertSessionHasErrors('key');
        $this->assertSame('', app(AiSettings::class)->key('gemini'));

        $accept = true;
        $this->asAdmin()->put('/admin/listing-helper/keys/gemini', ['key' => 'AIzaSyTESTGEMINIKEY-1234567890abcdefWXYZ'])->assertSessionHasNoErrors();
        $this->assertSame('AIzaSyTESTGEMINIKEY-1234567890abcdefWXYZ', app(AiSettings::class)->key('gemini'));
        Http::assertSentCount(2);
    }

    public function test_the_switch_cannot_go_on_without_a_working_key(): void
    {
        $this->asAdmin()->put('/admin/listing-helper/switch', ['ai_enabled' => 1])->assertSessionHasErrors('ai_enabled');
        $this->assertFalse(app(AiSettings::class)->enabled());

        $this->saveKey();
        $this->asAdmin()->put('/admin/listing-helper/switch', ['ai_enabled' => 1])->assertSessionHasNoErrors();
        $this->assertTrue(app(AiSettings::class)->on());

        // A key that was later refused: the switch stays where it is, but the helper does not count as on
        app(AiSettings::class)->markKey('claude', 'refused');
        $this->assertFalse(app(AiSettings::class)->on());
        $this->asAdmin()->put('/admin/listing-helper/switch', ['ai_enabled' => 0]);
        $this->asAdmin()->put('/admin/listing-helper/switch', ['ai_enabled' => 1])->assertSessionHasErrors('ai_enabled');
    }

    public function test_test_rechecks_the_saved_key_and_remembers_a_refusal(): void
    {
        $this->saveKey();
        $this->fake->acceptKey = false;
        $this->asAdmin()->post('/admin/listing-helper/keys/claude/test')->assertSessionHasErrors('key');
        $this->assertSame('refused', app(AiSettings::class)->keyStatus('claude'));
        $this->asAdmin()->get('/admin/listing-helper')->assertSee('Refused, ends …AB12');

        $this->fake->acceptKey = true;
        $this->asAdmin()->post('/admin/listing-helper/keys/claude/test')->assertSessionHas('success', 'The Claude (Anthropic) key works.');
        $this->assertSame('ok', app(AiSettings::class)->keyStatus('claude'));
    }

    public function test_remove_deletes_the_key_and_switches_the_helper_off_when_it_used_that_service(): void
    {
        $this->saveKey();
        $this->asAdmin()->put('/admin/listing-helper/switch', ['ai_enabled' => 1]);

        $this->asAdmin()->delete('/admin/listing-helper/keys/claude')->assertSessionHas('success', 'The Claude (Anthropic) key was removed. The listing helper is off.');
        $this->assertSame('', app(AiSettings::class)->key('claude'));
        $this->assertFalse(app(AiSettings::class)->enabled());
    }

    public function test_each_section_saves_only_its_own_values(): void
    {
        $this->saveKey();
        $this->asAdmin()->put('/admin/listing-helper/switch', ['ai_enabled' => 1]);
        $this->asAdmin()->put('/admin/listing-helper/limits', ['ai_monthly_limit_usd' => 55, 'ai_daily_per_shop' => 12, 'ai_photos_per_listing' => 4])->assertSessionHasNoErrors();
        $this->asAdmin()->put('/admin/listing-helper/service', ['ai_service' => 'claude', 'ai_model_claude' => 'claude-haiku-5-5', 'ai_model_gemini' => ''])->assertSessionHasNoErrors();

        $s = app(AiSettings::class);
        $this->assertTrue($s->enabled());
        $this->assertSame(55.0, $s->monthlyLimit());
        $this->assertSame(12, $s->dailyPerShop());
        $this->assertSame(4, $s->photosPerListing());
        $this->assertSame('claude-haiku-5-5', $s->model('claude'));
        $this->assertSame(self::CLAUDE_KEY, $s->key('claude'));

        // Saving the limits again leaves the switch, the service and the key alone, and the other way round
        $this->asAdmin()->put('/admin/listing-helper/limits', ['ai_monthly_limit_usd' => 0, 'ai_daily_per_shop' => 3, 'ai_photos_per_listing' => 6]);
        $this->asAdmin()->put('/admin/listing-helper/switch', ['ai_enabled' => 0]);
        $this->assertSame('claude-haiku-5-5', $s->model('claude'));
        $this->assertSame(self::CLAUDE_KEY, $s->key('claude'));
        $this->assertSame(0.0, $s->monthlyLimit());
        $this->assertSame(3, $s->dailyPerShop());
        $this->assertFalse($s->enabled());
    }

    public function test_switching_to_gemini_while_on_needs_a_gemini_key(): void
    {
        $this->saveKey();
        $this->asAdmin()->put('/admin/listing-helper/switch', ['ai_enabled' => 1]);
        $this->asAdmin()->put('/admin/listing-helper/service', ['ai_service' => 'gemini'])->assertSessionHasErrors('ai_service');
        $this->assertSame('claude', app(AiSettings::class)->service());
    }

    public function test_every_call_is_logged_with_an_estimated_cost(): void
    {
        $this->saveKey();
        $this->fake->answers = [['name' => 'Tuna'], new AiUnavailable('The helper is busy just now. Try again in a minute.', retry: true)];

        $answer = $this->fake->ask('read', 'Read the label.', 'What is it?', ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name'], 'additionalProperties' => false]);
        $this->assertSame(['name' => 'Tuna'], $answer->data);
        // 2,000 in and 500 out on claude-opus-5-5 ($4 / $20 a million): $0.008 + $0.01
        $this->assertEqualsWithDelta(0.018, $answer->cost, 0.00001);

        try {
            $this->fake->ask('read', 'Read the label.', 'What is it?', ['type' => 'object']);
            $this->fail('No failure');
        } catch (AiUnavailable $e) {
            $this->assertTrue($e->retry);
        }

        $rows = AiUsage::orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertTrue($rows[0]->ok);
        $this->assertSame(2000, $rows[0]->input_tokens);
        $this->assertFalse($rows[1]->ok);
        $this->assertSame('The helper is busy just now. Try again in a minute.', $rows[1]->failure);
        $this->asAdmin()->get('/admin/listing-helper')->assertSee('USD 0.02');
    }

    public function test_the_monthly_limit_stops_other_shops_not_the_own_shop_and_emails_once(): void
    {
        Mail::fake();
        Cache::flush();
        $own = User::factory()->create(['is_seller' => true, 'seller_approved' => true]);
        $vendor = User::factory()->create(['is_seller' => true, 'seller_approved' => true]);
        Setting::set(['own_shop_id' => $own->id, 'ai_monthly_limit_usd' => 1]);
        OwnShop::flush();
        $budget = app(AiBudget::class);

        $this->assertTrue($budget->allows($vendor));
        AiUsage::create(['user_id' => $vendor->id, 'step' => 'read', 'service' => 'claude', 'model' => 'claude-opus-5-5', 'cost_usd' => 1.20]);
        // Last month's spend does not count
        AiUsage::create(['step' => 'read', 'service' => 'claude', 'model' => 'claude-opus-5-5', 'cost_usd' => 50])->forceFill(['created_at' => now()->subMonthNoOverflow()->startOfMonth()])->save();

        $this->assertSame(1.2, $budget->spentThisMonth());
        $this->assertFalse($budget->allows($vendor));
        $this->assertTrue($budget->allows($own));
        $this->assertFalse($budget->allows(null));
        $budget->allows($vendor);
        Mail::assertQueued(AiBudgetReached::class, 1);

        Setting::set(['ai_monthly_limit_usd' => 0]);
        $this->assertTrue($budget->allows($vendor));
    }

    public function test_the_ready_check_line_is_informational(): void
    {
        $line = fn () => collect((new ReadyChecks(offline: true))->run())->firstWhere('name', 'Listing helper');

        $this->assertSame(['pass', 'Listing helper: off'], [$line()['status'], $line()['detail']]);
        $this->saveKey();
        $this->asAdmin()->put('/admin/listing-helper/switch', ['ai_enabled' => 1]);
        $this->assertSame(['pass', 'Listing helper: on (Claude)'], [$line()['status'], $line()['detail']]);
        app(AiSettings::class)->markKey('claude', 'refused');
        $this->assertSame('warn', $line()['status']);
    }

    public function test_with_no_key_and_the_switch_off_nothing_is_sent_and_the_helper_is_off(): void
    {
        Http::fake();
        $this->asAdmin()->get('/admin/listing-helper')->assertOk();
        $this->assertFalse(app(AiSettings::class)->on());
        $this->assertSame([], $this->fake->checked);
        $this->assertSame([], $this->fake->sent);
        Http::assertNothingSent();
        $this->assertSame(0, AiUsage::count());
    }
}
