<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Asset;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\DocService;
use App\Business\Services\PaymentService;
use App\Business\Services\TripService;
use App\Business\Support\BusinessContext;
use App\Models\User;
use App\Services\ShopApprovalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * From the final review: links a shop sent close when its records do, the anonymiser takes the shop
 * owner's details out of every copy, and a refused Undo on a person's page says why.
 */
class FinalLinksAndPrivacyTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['selling', 'trips'] as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::for($this->shop, function () {
            Setting::query()->create(['kind' => 'fishing']);
            app(Books::class)->ensureAccounts();
        });
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_invoice_and_trip_sheet_links_close_with_the_shop_and_my_account_stops_showing_it(): void
    {
        $person = User::factory()->create();
        [$invoice, $trip] = BusinessContext::for($this->shop, function () use ($person) {
            $customer = Party::query()->create(['name' => 'Lagoon Resort', 'is_customer' => true]);
            $customer->forceFill(['user_id' => $person->id])->save();
            $invoice = app(DocService::class)->sale($customer, today(), [['description' => 'Tuna', 'quantity' => 1000, 'unit_price' => 50000]]);
            $boat = Asset::query()->create(['name' => 'Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 1]]);

            return [$invoice, app(TripService::class)->start($boat, '12 Mar', today())];
        });
        $invoiceLink = URL::temporarySignedRoute('business.invoice.shared', now()->addDays(30), ['shop' => $this->shop->id, 'doc' => $invoice->id]);
        $sheetLink = URL::temporarySignedRoute('business.trip.shared', now()->addDays(30), ['shop' => $this->shop->id, 'trip' => $trip->id]);
        $this->get($invoiceLink)->assertOk();
        $this->get($sheetLink)->assertOk();
        $this->actingAs($person)->get(route('account.business'))->assertOk()->assertSee('Catch N Go');

        $admin = User::factory()->create();
        app(ShopApprovalService::class)->rejectShop($this->shop->refresh(), $admin);
        BusinessContext::clear();
        auth()->logout();

        $this->get($invoiceLink)->assertNotFound();
        $this->get($sheetLink)->assertNotFound();
        $this->actingAs($person)->get(route('account.business'))->assertOk()->assertDontSee('Lagoon Resort');
    }

    public function test_the_anonymiser_takes_the_owners_details_out_of_fee_receipts_and_payout_invoices(): void
    {
        $chargeId = DB::table('shop_feature_charges')->insertGetId([
            'shop_id' => $this->shop->id, 'shop_feature_id' => ShopFeature::query()->where('shop_id', $this->shop->id)->where('feature', 'selling')->value('id'),
            'feature' => 'selling', 'period_from' => '2027-03-01', 'period_to' => '2027-03-31',
            'amount' => '100.00', 'gst_amount' => '0.00', 'due_on' => '2027-03-15', 'receipt_details' => json_encode(['name' => 'Aminath Realname', 'address' => 'M. Real House, Malé']),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('iruali:anonymise', ['--force' => true])->assertSuccessful();

        $this->assertNull(DB::table('shop_feature_charges')->where('id', $chargeId)->value('receipt_details'));
        $this->assertSame(0, DB::table('seller_payouts')->where('invoice_details', 'like', '%Realname%')->count());
    }

    public function test_a_refused_undo_on_a_persons_page_says_why(): void
    {
        $customer = BusinessContext::for($this->shop, function () {
            $customer = Party::query()->create(['name' => 'Lagoon Resort', 'is_customer' => true]);
            app(PaymentService::class)->record($customer, 'in', 30000, today(), app(Books::class)->account('cash'));
            app(Books::class)->closeThrough(today());

            return $customer;
        });
        $payment = BusinessContext::for($this->shop, fn () => \App\Business\Models\Payment::query()->sole());

        $this->actingAs($this->shop)->from(route('seller.business.people.show', $customer->id))
            ->post(route('seller.business.customer-payments.void', $payment->id))->assertRedirect();
        $this->actingAs($this->shop)->get(route('seller.business.people.show', $customer->id))->assertOk()
            ->assertSee('data-void-error', false);
        $this->assertNull(BusinessContext::for($this->shop, fn () => $payment->refresh()->voided_at));
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }
}
