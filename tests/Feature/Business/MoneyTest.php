<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\DocService;
use App\Business\Services\MoneyService;
use App\Business\Services\PaymentService;
use App\Business\Services\Reports;
use App\Business\Support\BusinessContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Business tools → Money and reports (docs/BUSINESS_TOOLS_BUILD.md, part 6): on a seeded month the
 * profit report equals sales less cost less expenses worked out by hand; what the shop owns equals
 * what it owes plus the owner's money; the CSV carries the same totals; receipts stay private.
 */
class MoneyTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Books $books;

    protected MoneyService $money;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-01 09:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['stock', 'buying', 'selling', 'money'] as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'fishing']);
        $this->books = app(Books::class);
        $this->books->ensureAccounts();
        $this->money = app(MoneyService::class);
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * March: the owner puts in 10,000.00; buys 100 kg of tuna at 30.00 (3,000.00, owed); sells 60 kg at
     * 55.00 (3,300.00; cost 1,800.00); pays fuel 450.00 in cash and ice 120.00 owed; moves 2,000.00 to
     * the bank; the customer pays 1,000.00.
     * By hand: sales 3,300.00 − cost 1,800.00 = 1,500.00 gross; expenses 570.00; net 930.00.
     */
    protected function seedMonth(): void
    {
        $cash = $this->books->account('cash');
        $this->money->transfer('owner_in', null, $cash, 1000000, '2027-03-01');
        $supplier = Party::query()->create(['name' => 'Ali Boat', 'is_supplier' => true]);
        $customer = Party::query()->create(['name' => 'Resort Kitchen', 'is_customer' => true]);
        $tuna = Item::query()->create(['name' => 'Tuna', 'unit' => 'kg', 'kind' => 'goods']);
        app(DocService::class)->purchase($supplier, '2027-03-02', [['item_id' => $tuna->id, 'quantity' => 100000, 'unit_price' => 3000]]);
        app(DocService::class)->sale($customer, '2027-03-05', [['item_id' => $tuna->id, 'quantity' => 60000, 'unit_price' => 5500]]);
        $this->money->expense($this->books->account('expense.fuel'), 45000, '2027-03-06', $cash);
        $this->money->expense($this->books->account('expense.ice'), 12000, '2027-03-07', null, $supplier);
        $this->money->transfer('transfer', $cash, $this->books->account('bank'), 200000, '2027-03-08');
        app(PaymentService::class)->record($customer, 'in', 100000, '2027-03-10', $this->books->account('bank'));
    }

    public function test_the_profit_report_equals_the_month_worked_out_by_hand(): void
    {
        $this->seedMonth();
        $profit = app(Reports::class)->profit('2027-03-01', '2027-03-31');
        $this->assertSame(330000, $profit['sales']);
        $this->assertSame(180000, $profit['cogs']);
        $this->assertSame(150000, $profit['gross']);
        $this->assertSame(57000, $profit['total_expenses']);
        $this->assertSame(93000, $profit['net']);
        // Nothing in February
        $this->assertSame(0, app(Reports::class)->profit('2027-02-01', '2027-02-28')['net']);
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_what_the_shop_owns_equals_what_it_owes_plus_the_owners_money(): void
    {
        $this->seedMonth();
        $p = app(Reports::class)->position('2027-03-31');
        $this->assertSame($p['total_liabilities'] + $p['total_equity'], $p['total_assets']);
        // Cash 10,000 − 450 − 2,000 = 7,550; bank 2,000 + 1,000 = 3,000; owed to me 2,300; stock 40 kg = 1,200
        $this->assertSame(755000 + 300000 + 230000 + 120000, $p['total_assets']);
        // Owed to suppliers 3,000 + 120 = 3,120
        $this->assertSame(312000, $p['total_liabilities']);
        $this->assertSame(93000, $p['profit']);
        $this->assertSame(1000000 + 93000, $p['total_equity']);

        $money = collect(app(Reports::class)->money('2027-03-01', '2027-03-31'))->keyBy('name');
        $this->assertSame(755000, $money['Cash']['closing']);
        $this->assertSame(300000, $money['Bank']['closing']);
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_the_csv_and_the_pages_carry_the_same_totals(): void
    {
        $this->seedMonth();
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.reports.show', ['report' => 'profit', 'from' => '2027-03-01', 'to' => '2027-03-31']))
            ->assertOk()->assertSee('data-net="93000"', false)->assertSee('data-gross="150000"', false);
        $csv = $this->actingAs($this->shop)->get(route('seller.business.reports.show', ['report' => 'profit', 'from' => '2027-03-01', 'to' => '2027-03-31', 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('"Net profit",,930.00', $csv);
        $this->assertStringContainsString('"Gross profit",,1500.00', $csv);
        $all = $this->actingAs($this->shop)->get(route('seller.business.reports.show', ['report' => 'everything', 'from' => '2027-03-01', 'to' => '2027-03-31', 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('Resort Kitchen', $all);
        $this->actingAs($this->shop)->get(route('seller.business.reports.show', ['report' => 'position', 'to' => '2027-03-31']))->assertOk()->assertSee('data-assets="1405000"', false);
        $this->actingAs($this->shop)->get(route('seller.business.reports.show', 'money'))->assertOk();
        // An unregistered shop has no GST report
        $this->actingAs($this->shop)->get(route('seller.business.reports.show', 'gst'))->assertNotFound();
        $this->actingAs($this->shop)->get(route('seller.business.reports.show', 'nonsense'))->assertNotFound();

        Carbon::setTestNow('2027-03-20 09:00:00');
        $this->actingAs($this->shop)->get(route('seller.business.dashboard'))->assertOk()
            ->assertSee('data-tile="cash" data-value="1055000"', false)->assertSee('data-tile="owed" data-value="230000"', false)->assertSee('data-tile="profit" data-value="93000"', false);
        $this->actingAs($this->shop)->get(route('seller.business.money.accounts'))->assertOk()->assertSee('Owner put in');
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_expenses_with_a_receipt_stay_private_and_undo_cleanly(): void
    {
        Storage::fake('local');
        $cash = $this->books->account('cash')->id;
        $fuel = $this->books->account('expense.fuel')->id;
        BusinessContext::clear();
        $this->actingAs($this->shop)->post(route('seller.business.expenses.store'), [
            'account_id' => $fuel, 'amount' => '450', 'date' => today()->toDateString(), 'paid_from_id' => $cash,
            'receipt' => UploadedFile::fake()->image('receipt.jpg', 800, 1200), 'note' => 'Diesel',
        ])->assertSessionHasNoErrors();
        $expense = BusinessContext::for($this->shop, fn () => Expense::query()->firstOrFail());
        $this->assertStringStartsWith('business/'.$this->shop->id.'/receipts/', (string) $expense->receipt_path);
        Storage::disk('local')->assertExists((string) $expense->receipt_path);
        $this->actingAs($this->shop)->get(route('seller.business.expenses.receipt', $expense->id))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $other = $this->staffedShop('Other');
        ShopFeature::create(['shop_id' => $other->id, 'feature' => 'money', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        BusinessContext::for($other, fn () => Setting::query()->create(['kind' => 'shop']));
        $this->actingAs($other)->get(route('seller.business.expenses.receipt', $expense->id))->assertNotFound();
        $this->actingAs($this->shop)->get(route('seller.business.expenses.index'))->assertOk()->assertSee('Diesel');

        $this->actingAs($this->shop)->post(route('seller.business.expenses.void', $expense->id))->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertSame(0, $this->books->balance('expense.fuel'));
        $this->assertSame(0, $this->books->balance('cash'));
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_transfers_need_two_money_accounts_and_undo(): void
    {
        $cash = $this->books->account('cash');
        $this->money->transfer('owner_in', null, $cash, 50000, today());
        $move = $this->money->transfer('transfer', $cash, $this->books->account('bank'), 20000, today());
        $this->assertSame(30000, $this->books->balance('cash'));
        $this->money->voidTransfer($move);
        $this->assertSame(50000, $this->books->balance('cash'));
        $this->assertSame(-50000, $this->books->balance('owner'));
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));

        $this->expectException(BooksException::class);
        $this->money->transfer('transfer', $cash, $cash, 100, today());
    }
}
