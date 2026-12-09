<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\DocService;
use App\Business\Support\BusinessContext;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;
use ZipArchive;

/**
 * Business tools, part 13 (docs/BUSINESS_TOOLS_BUILD.md): a shop downloads everything, read-only
 * included, with nothing of another shop in it; the help page in both languages; the admin's usage,
 * charges and read-only support view, written to the audit log.
 */
class FinishingTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'selling', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        BusinessContext::for($this->shop, function () {
            Setting::query()->create(['kind' => 'fishing']);
            app(Books::class)->ensureAccounts();
            $party = Party::query()->create(['name' => 'Resort Kitchen', 'is_customer' => true]);
            app(DocService::class)->sale($party, today(), [['description' => '=HYPERLINK("x")', 'quantity' => 1000, 'unit_price' => 50000]]);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_a_shop_downloads_everything_even_read_only_and_nothing_of_another_shop(): void
    {
        $other = $this->staffedShop('Other Shop');
        BusinessContext::for($other, function () {
            Setting::query()->create(['kind' => 'shop']);
            Party::query()->create(['name' => 'Secret Supplier', 'is_supplier' => true]);
        });
        ShopFeature::where('shop_id', $this->shop->id)->update(['state' => 'read_only']);

        $response = $this->actingAs($this->shop)->get(route('seller.business.export'))->assertOk()->assertHeader('Content-Type', 'application/zip');
        $path = $response->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));
        $people = (string) $zip->getFromName('people.csv');
        $this->assertStringContainsString('Resort Kitchen', $people);
        $this->assertStringNotContainsString('Secret Supplier', $people);
        $this->assertStringNotContainsString('shop_id', $people);
        $lines = (string) $zip->getFromName('document_lines.csv');
        $this->assertStringContainsString("'=HYPERLINK", $lines); // never run as a formula
        $this->assertNotFalse($zip->getFromName('entry_lines.csv'));
        $zip->close();
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(\App\Business\Services\BooksCheck::class)->problems()));
    }

    public function test_the_help_page_in_both_languages(): void
    {
        $this->actingAs($this->shop)->get(route('seller.help.business'))->assertOk()->assertSee('Trips and shares')->assertSee('Download everything at any time');
        app()->setLocale('dv');
        $this->assertSame('ދަތުރުތަކާއި ބައިތައް', __('Trips and shares'));
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(\App\Business\Services\BooksCheck::class)->problems()));
    }

    public function test_the_admin_sees_usage_and_charges_and_opens_a_shop_read_only_with_an_audit_entry(): void
    {
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->withSession(['2fa_passed' => true]);
        $index = $this->get(route('admin.business.index'));
        $index->assertOk()->assertSee('data-feature-usage', false)->assertSee('data-usage="selling"', false);
        $this->get(route('admin.business.support', $this->shop))->assertOk()->assertSee('Read-only, opened as support')->assertSee('All proofs pass');
        $this->assertDatabaseHas('audit_logs', ['action' => 'business.support.opened', 'user_id' => $admin->id]);
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(\App\Business\Services\BooksCheck::class)->problems()));
    }

    public function test_a_switched_off_feature_stays_read_only_for_90_days_and_a_closed_shop_downloads_from_my_account(): void
    {
        $feature = ShopFeature::where('shop_id', $this->shop->id)->where('feature', 'selling')->firstOrFail();
        $feature->forceFill(['state' => 'off'])->save();
        $this->assertNotNull($feature->refresh()->turned_off_at);
        $this->assertSame('read_only', \App\Business\Billing\BusinessAccess::state($this->shop, 'selling'));
        $this->actingAs($this->shop)->get(route('seller.business.invoices.index'))->assertOk();
        Carbon::setTestNow(now()->addDays(91));
        $this->assertSame('off', \App\Business\Billing\BusinessAccess::state($this->shop->fresh(), 'selling'));
        Carbon::setTestNow('2027-03-15 10:00:00');

        // The shop closes: it cannot open the Seller Centre, but downloads its records from My Account
        $feature->forceFill(['state' => 'on', 'turned_off_at' => null])->save();
        $admin = User::factory()->create();
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        app(\App\Services\ShopApprovalService::class)->rejectShop($this->shop, $admin);
        $shop = $this->shop->fresh();
        $this->actingAs($shop)->get(route('account.business'))->assertOk()->assertSee('You can download everything until 13 Jun 2027');
        $this->actingAs($shop)->get(route('account.business.export'))->assertOk()->assertHeader('Content-Type', 'application/zip');
        $this->actingAs(User::factory()->create())->get(route('account.business.export'))->assertNotFound();
        Carbon::setTestNow('2027-07-01 10:00:00');
        $this->actingAs($shop)->get(route('account.business.export'))->assertNotFound();
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(\App\Business\Services\BooksCheck::class)->problems()));
    }

    public function test_managers_open_business_tools_but_not_the_owners_pages_and_help_has_a_page_per_tool(): void
    {
        $manager = $this->staffMember($this->shop, 'manager');
        $this->actingAs($manager)->get(route('seller.business.invoices.index'))->assertOk();
        $this->actingAs($manager)->get(route('seller.business.setup'))->assertForbidden();
        $this->actingAs($manager)->post(route('seller.business.books.close'), ['closed_through' => today()->toDateString()])->assertForbidden();
        $this->assertNull(BusinessContext::for($this->shop, fn () => Setting::current()?->closed_through));
        $this->actingAs($this->shop)->get(route('seller.help.business', ['feature' => 'trips']))->assertOk()
            ->assertSee('data-help-feature="trips"', false)->assertSee('the captain 2')->assertSee('A farm: a harvest shared');
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(\App\Business\Services\BooksCheck::class)->problems()));
    }
}
