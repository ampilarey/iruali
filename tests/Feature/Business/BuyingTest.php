<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Account;
use App\Business\Models\Doc;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Models\Setting;
use App\Business\Services\Balances;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\DocService;
use App\Business\Services\PaymentService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\ShopTaxProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Business tools → Buying (docs/BUSINESS_TOOLS_BUILD.md, part 4): a purchase receives stock at what it
 * cost and is owed to the supplier; part payments leave the right balance; a void takes the stock
 * back out at its cost and clears the debt; "What I owe" equals the books; business:check proves it.
 */
class BuyingTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Books $books;

    protected DocService $docs;

    protected PaymentService $payments;

    protected Party $supplier;

    protected Item $ice;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['stock', 'buying'] as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'fishing']);
        $this->books = app(Books::class);
        $this->books->ensureAccounts();
        $this->docs = app(DocService::class);
        $this->payments = app(PaymentService::class);
        $this->supplier = Party::query()->create(['name' => 'Ali Ice Plant', 'is_supplier' => true, 'terms_days' => 14]);
        $this->ice = Item::query()->create(['name' => 'Block ice', 'unit' => 'kg', 'kind' => 'supply']);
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

    protected function cash(): Account
    {
        return $this->books->account('cash');
    }

    /** 100 kg of ice at 1.37 (137.00) and a plain line: rope 2 × 45.50 */
    protected function buy(?array $paidNow = null): Doc
    {
        return $this->docs->purchase($this->supplier, today(), [
            ['item_id' => $this->ice->id, 'quantity' => 100000, 'unit_price' => 137],
            ['description' => 'Rope', 'quantity' => 2000, 'unit_price' => 4550],
        ], null, 'B-55', null, $paidNow);
    }

    public function test_a_purchase_receives_stock_at_its_cost_and_is_owed_to_the_supplier(): void
    {
        $doc = $this->buy();
        $this->assertSame('P-000001', $doc->number);
        $this->assertSame(22800, $doc->totalLaari());
        $this->assertSame('2027-03-29', $doc->due_date->toDateString());
        $this->assertSame(13700, Num::toInt((string) $this->ice->refresh()->stock_value, Num::MONEY));
        $this->assertSame(100000, Num::toInt((string) $this->ice->stock_qty, Num::QUANTITY));
        $this->assertSame(13700, $this->books->balance('stock'));
        $this->assertSame(9100, $this->books->balance('expense.other'));
        $this->assertSame(-22800, $this->books->balance('payable'));
        $this->assertSame(-22800, $this->books->partyBalance($this->supplier));
        // An unregistered shop never books GST
        $this->assertSame(0, $this->books->balance('gst_purchases'));
        $this->assertSame('P-000002', $this->buy()->number);
        $this->assertBooksRight();
    }

    public function test_a_purchase_paid_in_two_parts_shows_the_right_balance_after_each(): void
    {
        $doc = $this->buy();
        $this->payments->record($this->supplier, 'out', 10000, today(), $this->cash());
        $this->assertSame(12800, $doc->refresh()->openLaari());
        $this->assertSame(-12800, $this->books->partyBalance($this->supplier));
        $this->assertBooksRight();

        $this->payments->record($this->supplier, 'out', 12800, today(), $this->cash());
        $this->assertSame(0, $doc->refresh()->openLaari());
        $this->assertSame(0, $this->books->partyBalance($this->supplier));
        $this->assertSame(-22800, $this->books->balance('cash'));

        // Paying more stays as credit, and pays the next purchase
        $this->payments->record($this->supplier, 'out', 5000, today(), $this->cash());
        $this->assertSame(5000, $this->books->partyBalance($this->supplier));
        $next = $this->buy();
        $this->assertSame(17800, $next->refresh()->openLaari());
        $this->assertSame(-17800, $this->books->partyBalance($this->supplier));
        $this->assertBooksRight();
    }

    public function test_paid_now_and_payments_go_oldest_first_unless_one_is_picked(): void
    {
        $paid = $this->buy(['paid' => 22800, 'account' => $this->cash()]);
        $this->assertSame(0, $paid->refresh()->openLaari());
        $this->assertNull($paid->due_date);

        $first = $this->buy();
        Carbon::setTestNow('2027-03-16 10:00:00');
        $second = $this->buy();
        $this->payments->record($this->supplier, 'out', 1000, today(), $this->cash());
        $this->assertSame(21800, $first->refresh()->openLaari());
        $this->payments->record($this->supplier, 'out', 1000, today(), $this->cash(), 'cash', null, null, [$second->id]);
        $this->assertSame(21800, $second->refresh()->openLaari());

        // Undoing a payment opens its purchase again
        $payment = Payment::query()->latest('id')->firstOrFail();
        $this->payments->void($payment);
        $this->assertSame(22800, $second->refresh()->openLaari());
        $this->assertBooksRight();

        $this->expectException(BooksException::class);
        $this->payments->record($this->supplier, 'out', 1000, today(), $this->books->account('stock'));
    }

    public function test_voiding_takes_the_stock_back_out_at_its_cost_and_clears_the_debt(): void
    {
        // Some ice already there at another price, so the average differs from this purchase's cost
        app(\App\Business\Services\StockService::class)->opening($this->ice, 50000, 20000, today());
        $doc = $this->buy();
        $this->payments->record($this->supplier, 'out', 5000, today(), $this->cash());
        $this->docs->void($doc, 'Wrong supplier');

        $this->assertSame('void', $doc->refresh()->status);
        $this->assertSame(50000, Num::toInt((string) $this->ice->refresh()->stock_qty, Num::QUANTITY));
        $this->assertSame(10000, Num::toInt((string) $this->ice->stock_value, Num::MONEY));
        $this->assertSame(10000, $this->books->balance('stock'));
        $this->assertSame(0, $this->books->balance('expense.other'));
        // The 50.00 paid stays with the supplier as credit
        $this->assertSame(5000, $this->books->partyBalance($this->supplier));
        $this->assertBooksRight();

        $this->expectException(BooksException::class);
        $this->docs->void($doc, 'Again');
    }

    public function test_a_void_is_refused_when_the_stock_has_been_used(): void
    {
        $doc = $this->buy();
        app(\App\Business\Services\StockService::class)->waste($this->ice, 60000, 'Melted', today());
        try {
            $this->docs->void($doc, 'Wrong');
            $this->fail('Voided with the stock gone.');
        } catch (BooksException) {
            $this->assertSame('posted', $doc->refresh()->status);
        }
        $this->assertBooksRight();
    }

    public function test_a_registered_shop_books_gst_on_lines_that_have_it(): void
    {
        ShopTaxProfile::create(['user_id' => $this->shop->id, 'gst_registered' => true, 'tin' => '1012345GST501', 'registered_name' => 'Catch N Go']);
        if (DocService::gstBasis() === 0) {
            $this->markTestSkipped('The test TIN is not a valid one.');
        }
        $doc = $this->docs->purchase($this->supplier, today(), [
            ['item_id' => $this->ice->id, 'quantity' => 100000, 'unit_price' => 100, 'gst' => true],
            ['description' => 'Rope', 'quantity' => 1000, 'unit_price' => 1000, 'gst' => false],
        ]);
        $gst = Num::divideRounded(10000 * DocService::gstBasis(), 10000);
        $this->assertSame($gst, $this->books->balance('gst_purchases'));
        $this->assertSame(11000 + $gst, $doc->totalLaari());
        $this->assertSame(10000, $this->books->balance('stock'));
        $this->assertBooksRight();
    }

    public function test_what_i_owe_equals_the_books_and_the_pages_work(): void
    {
        $other = Party::query()->create(['name' => 'Bait Hassan', 'is_supplier' => true]);
        $this->buy();
        $this->docs->purchase($other, today()->subDays(40), [['description' => 'Bait', 'quantity' => 1000, 'unit_price' => 50000]], today()->subDays(30));
        $rows = app(Balances::class)->owedToSuppliers();
        $this->assertSame(-$this->books->balance('payable'), $rows->sum('owed'));
        $this->assertSame('Bait Hassan', $rows->first()['party']->name);
        $this->assertSame(30, $rows->first()['late']);
        $cash = $this->cash()->id;
        BusinessContext::clear();

        $this->actingAs($this->shop)->get(route('seller.business.owe'))->assertOk()->assertSee('Bait Hassan')->assertSee('30 days late')->assertSee('data-owe-total="72800"', false);
        $this->actingAs($this->shop)->get(route('seller.business.purchases.create'))->assertOk()->assertSee('Ali Ice Plant')->assertDontSee('GST 8');
        $this->actingAs($this->shop)->post(route('seller.business.purchases.store'), [
            'party_id' => $this->supplier->id, 'date' => today()->toDateString(),
            'lines' => [['item_id' => $this->ice->id, 'quantity' => '10', 'unit_price' => '1.5'], ['description' => '', 'quantity' => '', 'unit_price' => '']],
            'paid' => '5', 'account_id' => $cash, 'method' => 'cash',
        ])->assertRedirect();
        $doc = BusinessContext::for($this->shop, fn () => Doc::query()->latest('id')->firstOrFail());
        $this->assertSame(1000, BusinessContext::for($this->shop, fn () => $doc->openLaari()));
        $this->actingAs($this->shop)->get(route('seller.business.purchases.show', $doc->id))->assertOk()->assertSee('P-000003')->assertSee('MVR 10.00 to pay');
        $this->actingAs($this->shop)->get(route('seller.business.purchases.index'))->assertOk()->assertSee('P-000002');
        $this->actingAs($this->shop)->get(route('seller.business.supplier-payments.create', ['party' => $this->supplier->id]))->assertOk()->assertSee('You owe Ali Ice Plant');
        $this->actingAs($this->shop)->post(route('seller.business.supplier-payments.store'), ['party_id' => $this->supplier->id, 'amount' => '10', 'date' => today()->toDateString(), 'account_id' => $cash, 'method' => 'transfer', 'docs' => [$doc->id]])
            ->assertRedirect(route('seller.business.owe'));
        $this->assertSame(0, BusinessContext::for($this->shop, fn () => $doc->refresh()->openLaari()));
        $this->actingAs($this->shop)->post(route('seller.business.purchases.void', $doc->id), ['reason' => 'Typo'])->assertSessionHasNoErrors();
        $this->assertSame('void', BusinessContext::for($this->shop, fn () => $doc->refresh()->status));

        // Another shop's purchase is a 404
        $stranger = $this->staffedShop('Other');
        $theirs = BusinessContext::for($stranger, function () {
            Setting::query()->create(['kind' => 'shop']);
            $party = Party::query()->create(['name' => 'X', 'is_supplier' => true]);

            return app(DocService::class)->purchase($party, today(), [['description' => 'Thing', 'quantity' => 1000, 'unit_price' => 100]]);
        });
        $this->actingAs($this->shop)->get(route('seller.business.purchases.show', $theirs->id))->assertNotFound();
        BusinessContext::set($this->shop);
        $this->assertBooksRight();
        $this->artisan('business:check')->assertSuccessful();
    }
}
