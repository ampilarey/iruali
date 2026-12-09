<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Doc;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Balances;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\CreditLimitException;
use App\Business\Services\DocService;
use App\Business\Services\InvoiceReminders;
use App\Business\Services\PaymentService;
use App\Business\Services\StockService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\ShopTaxProfile;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\GstService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Business tools → Selling on invoice (docs/BUSINESS_TOOLS_BUILD.md, part 5): the profit is the price
 * less the average cost when the stock left; part-paid invoices age; a void brings the stock back at
 * the cost it left at; a registered shop's invoices share its iruali series and carry GST, an
 * unregistered shop's never do; reminders at most weekly; the shared link opens without an account.
 */
class SellingTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Books $books;

    protected DocService $docs;

    protected Party $resort;

    protected Item $tuna;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        config(['sms.driver' => 'log']);
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['stock', 'selling'] as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'fishing']);
        $this->books = app(Books::class);
        $this->books->ensureAccounts();
        $this->docs = app(DocService::class);
        $this->resort = Party::query()->create(['name' => 'Resort Kitchen', 'phone' => '7771234', 'is_customer' => true, 'terms_days' => 30]);
        $this->tuna = Item::query()->create(['name' => 'Yellowfin tuna', 'unit' => 'kg', 'kind' => 'goods', 'sale_price' => '95.00']);
        // 100 kg at 40.00, then 100 kg at 60.00: an average of 50.00
        app(StockService::class)->opening($this->tuna, 100000, 400000, today());
        app(StockService::class)->adjust($this->tuna, 100000, 'Second lot', today(), 600000); // opening stock goes in once
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function assertBooksRight(): void
    {
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    /** 20 kg of tuna at its sale price (95.00) and a plain line: delivery 150.00 */
    protected function sell(?Party $customer = null, ?array $paidNow = null): Doc
    {
        return $this->docs->sale($customer ?? $this->resort, today(), [
            ['item_id' => $this->tuna->id, 'quantity' => 20000, 'unit_price' => null, 'gst' => true],
            ['description' => 'Delivery to the resort', 'quantity' => 1000, 'unit_price' => 15000],
        ], null, null, $paidNow);
    }

    public function test_the_profit_is_the_price_less_the_average_cost_when_it_left(): void
    {
        $doc = $this->sell();
        $this->assertSame('S-000001', $doc->number);
        $this->assertNull($doc->tax_sequence);
        $this->assertSame(205000, $doc->totalLaari());
        $this->assertSame(0, Num::toInt((string) $doc->gst, Num::MONEY));
        $this->assertSame(100000, Num::toInt((string) $doc->lines->first()->cost, Num::MONEY)); // 20 kg × 50.00
        $this->assertSame(205000 - 100000, DocService::profit($doc));
        $this->assertSame(-205000, $this->books->balance('sales'));
        $this->assertSame(100000, $this->books->balance('cogs'));
        $this->assertSame(205000, $this->books->partyBalance($this->resort));
        $this->assertSame(0, $this->books->balance('gst_sales'));
        $this->assertSame('2027-04-14', $doc->due_date->toDateString());
        $this->assertBooksRight();
    }

    public function test_a_part_paid_invoice_ages_and_payments_clear_it(): void
    {
        $doc = $this->sell();
        app(PaymentService::class)->record($this->resort, 'in', 100000, today(), $this->books->account('bank'));
        $this->assertSame(105000, $doc->refresh()->openLaari());
        $this->assertSame(0, $doc->daysLate());

        Carbon::setTestNow('2027-04-24 10:00:00');
        $this->assertSame(10, $doc->refresh()->daysLate());
        $row = app(Balances::class)->owedByCustomers()->first();
        $this->assertSame(105000, $row['owed']);
        $this->assertSame(10, $row['late']);

        app(PaymentService::class)->record($this->resort, 'in', 105000, today(), $this->books->account('cash'));
        $this->assertSame(0, $doc->refresh()->openLaari());
        $this->assertTrue(app(Balances::class)->owedByCustomers()->isEmpty());
        $this->assertBooksRight();
    }

    public function test_a_void_brings_the_stock_back_at_the_cost_it_left_at(): void
    {
        $doc = $this->sell();
        // A purchase after the sale changes the average; the void still brings back 1,000.00
        app(StockService::class)->adjust($this->tuna, 20000, 'Found', today(), 1000000);
        $this->docs->void($doc, 'Customer cancelled');
        $this->assertSame(220000, Num::toInt((string) $this->tuna->refresh()->stock_qty, Num::QUANTITY));
        $this->assertSame(400000 + 600000 + 200000, Num::toInt((string) $this->tuna->stock_value, Num::MONEY));
        $this->assertSame(0, $this->books->balance('sales'));
        $this->assertSame(0, $this->books->balance('cogs'));
        $this->assertSame(0, $this->books->partyBalance($this->resort));
        $this->assertSame('S-000002', $this->sell()->number); // the voided number stays used
        $this->assertBooksRight();
    }

    public function test_a_cash_sale_is_paid_in_full_into_the_account(): void
    {
        $doc = $this->docs->sale(null, today(), [['item_id' => $this->tuna->id, 'quantity' => 1000, 'unit_price' => null]], null, null, ['paid' => 0, 'account' => $this->books->account('cash')]);
        $this->assertNull($doc->party_id);
        $this->assertSame(0, $doc->openLaari());
        $this->assertSame(9500, $this->books->balance('cash'));
        $this->assertBooksRight();

        $this->expectException(BooksException::class);
        $this->docs->sale(null, today(), [['description' => 'Ice', 'quantity' => 1000, 'unit_price' => 100]]);
    }

    public function test_over_the_credit_limit_needs_a_yes(): void
    {
        $this->resort->forceFill(['credit_limit' => '1000.00'])->save();
        try {
            $this->sell();
            $this->fail('Went over the limit without a yes.');
        } catch (CreditLimitException $e) {
            $this->assertStringContainsString('over their limit of MVR 1,000.00', $e->getMessage());
        }
        $this->assertSame(0, Doc::query()->count());
        $doc = $this->docs->sale($this->resort, today(), [['description' => 'Ice', 'quantity' => 1000, 'unit_price' => 500000]], null, null, null, true);
        $this->assertSame('posted', $doc->status);
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_a_registered_shop_shares_its_iruali_invoice_series_and_books_gst(): void
    {
        ShopTaxProfile::create(['user_id' => $this->shop->id, 'gst_registered' => true, 'tin' => '1012345GST501', 'registered_name' => 'Catch N Go Pvt Ltd', 'business_address' => 'Malé']);
        $basis = DocService::gstBasis();
        $this->assertGreaterThan(0, $basis);
        $first = $this->sell();
        $gst = Num::divideRounded(190000 * $basis, 10000); // only the tuna line has GST
        $this->assertSame($gst, Num::toInt((string) $first->gst, Num::MONEY));
        $this->assertSame(-$gst, $this->books->balance('gst_sales'));
        $this->assertSame(1, $first->tax_sequence);
        $this->assertSame(app(GstService::class)->shopInvoiceNumber($this->shop->id, 1), $first->number);
        // The next storefront invoice of the shop takes the next number of the same series
        $next = app(GstService::class)->withShopInvoiceNumber($this->shop->id, fn (int $sequence) => $sequence);
        $this->assertSame(2, $next);
        $this->assertSame(3, $this->sell()->tax_sequence);
        $this->assertBooksRight();

        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.invoices.print', $first->id))->assertOk()->assertSee('Tax invoice')->assertSee('1012345GST501')->assertSee('GST');
    }

    public function test_an_unregistered_shop_shows_no_gst_anywhere(): void
    {
        $doc = $this->sell();
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.invoices.create'))->assertOk()->assertDontSee('GST 8');
        $this->actingAs($this->shop)->get(route('seller.business.invoices.show', $doc->id))->assertOk()->assertDontSee('Before GST');
        $this->actingAs($this->shop)->get(route('seller.business.invoices.print', $doc->id))->assertOk()->assertSee('Invoice')->assertDontSee('Tax invoice')->assertDontSee('GST');
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_reminders_go_at_most_weekly_and_the_shared_link_opens_without_an_account(): void
    {
        $doc = $this->sell();
        $reminders = app(InvoiceReminders::class);
        $this->assertNotNull($reminders->send($this->resort, $this->shop)); // nothing overdue yet
        Carbon::setTestNow('2027-04-20 11:00:00');
        $this->assertNull($reminders->send($this->resort->refresh(), $this->shop));
        $sms = SmsMessage::query()->latest('id')->firstOrFail();
        $this->assertStringContainsString('Catch N Go: invoice S-000001 for MVR 2,050.00 was due on 14 Apr.', $sms->message);
        $this->assertStringContainsString('was reminded on 20 Apr', (string) $reminders->send($this->resort->refresh(), $this->shop));
        Carbon::setTestNow('2027-04-28 11:00:00');
        $this->assertNull($reminders->send($this->resort->refresh(), $this->shop));
        $this->assertSame(2, SmsMessage::query()->count());

        preg_match('/https?:\/\/\S+/', $sms->message, $m);
        BusinessContext::clear();
        $this->get($m[0])->assertOk()->assertSee('S-000001')->assertSee('Resort Kitchen')->assertSee('Still to pay');
        $this->get(str_replace('/'.$doc->id.'?', '/'.($doc->id + 1).'?', $m[0]))->assertForbidden();

        // Automatic reminders: only shops that switched them on
        Carbon::setTestNow('2027-05-06 11:00:00');
        $this->artisan('business:remind')->expectsOutputToContain('Reminders sent: 0.');
        BusinessContext::for($this->shop, fn () => Setting::current()->forceFill(['auto_remind' => true])->save());
        $this->artisan('business:remind')->expectsOutputToContain('Reminders sent: 1.');
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_the_selling_pages_work(): void
    {
        $cash = $this->books->account('cash')->id;
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.invoices.create'))->assertOk()->assertSee('Resort Kitchen')->assertSee('Cash sale');
        $this->actingAs($this->shop)->post(route('seller.business.invoices.store'), [
            'party_id' => $this->resort->id, 'date' => today()->toDateString(),
            'lines' => [['item_id' => $this->tuna->id, 'quantity' => '2', 'unit_price' => ''], ['description' => '', 'quantity' => '', 'unit_price' => '']],
            'paid' => '50', 'account_id' => $cash, 'method' => 'cash',
        ])->assertRedirect();
        $doc = BusinessContext::for($this->shop, fn () => Doc::query()->latest('id')->firstOrFail());
        $this->actingAs($this->shop)->get(route('seller.business.invoices.show', $doc->id))->assertOk()->assertSee('S-000001')->assertSee('MVR 140.00 to pay')->assertSee('data-profit="9000"', false);
        $this->actingAs($this->shop)->get(route('seller.business.invoices.index'))->assertOk()->assertSee('Resort Kitchen');
        $this->actingAs($this->shop)->get(route('seller.business.owed'))->assertOk()->assertSee('data-owed-total="14000"', false);
        $this->actingAs($this->shop)->get(route('seller.business.customer-payments.create', ['party' => $this->resort->id]))->assertOk()->assertSee('Resort Kitchen owes you MVR 140.00');
        $this->actingAs($this->shop)->post(route('seller.business.customer-payments.store'), ['party_id' => $this->resort->id, 'amount' => '140', 'date' => today()->toDateString(), 'account_id' => $cash, 'method' => 'transfer'])
            ->assertRedirect(route('seller.business.owed'));
        $this->assertSame(0, BusinessContext::for($this->shop, fn () => $doc->refresh()->openLaari()));
        // Over the limit: refused, then saved with the owner's yes
        BusinessContext::for($this->shop, fn () => $this->resort->forceFill(['credit_limit' => '10.00'])->save());
        $line = [['description' => 'Fish', 'quantity' => '1', 'unit_price' => '500']];
        $this->actingAs($this->shop)->post(route('seller.business.invoices.store'), ['party_id' => $this->resort->id, 'date' => today()->toDateString(), 'lines' => $line])->assertSessionHasErrors('over_limit');
        $this->actingAs($this->shop)->post(route('seller.business.invoices.store'), ['party_id' => $this->resort->id, 'date' => today()->toDateString(), 'lines' => $line, 'over_limit_ok' => 1])->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.owed.auto'), ['auto_remind' => 1])->assertSessionHas('success');
        $this->assertTrue(BusinessContext::for($this->shop, fn () => Setting::current()->auto_remind));
        $this->actingAs($this->shop)->post(route('seller.business.invoices.void', $doc->id), ['reason' => 'Typo'])->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertBooksRight();
    }
}
