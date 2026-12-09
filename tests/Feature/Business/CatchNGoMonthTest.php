<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Account;
use App\Business\Models\Asset;
use App\Business\Models\Doc;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Models\StockLevel;
use App\Business\Models\StockMove;
use App\Business\Models\Trip;
use App\Business\Models\TripMember;
use App\Business\Services\Balances;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\DocService;
use App\Business\Services\MoneyService;
use App\Business\Services\PaymentService;
use App\Business\Services\ProcessingService;
use App\Business\Services\Reports;
use App\Business\Services\StockService;
use App\Business\Services\TripService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\ShopTaxProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Catch N Go's month (docs/BUSINESS_TOOLS_BUILD.md, part 13 "Done when"; docs/BUSINESS_TOOLS_PLAN.md
 * "How the pieces fit Catch N Go"), March 2027, through the services: a trip with crew and the boat,
 * its skipjack into the factory's stock and its yellowfin sold on invoice, yellowfin bought from
 * another boat (paid later, in part), processed into loins, a wholesale invoice paid in part, a cash
 * sale, the shares settled and paid, the factory's electricity, and a stock count at the month's end.
 * Every figure is worked by hand in the comments, then asserted; the books check and business:check
 * pass. The shop is GST-registered at 8%: loins and ice carry GST, fish sold whole does not.
 *
 * Then: the dashboard (its tiles and what needs attention) and the reports' CSVs carry the same
 * figures as their pages; and each of the books check's proofs names what was changed behind its back.
 */
class CatchNGoMonthTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Books $books;

    /** @var array<string, Party> */
    protected array $people = [];

    /** @var array<string, Item> */
    protected array $items = [];

    /** @var array<string, Doc> */
    protected array $docs = [];

    protected Trip $trip;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->at('2027-03-01');
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['stock', 'buying', 'selling', 'money', 'staff', 'processing', 'trips'] as $feature) {
            ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => $feature, 'state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        ShopTaxProfile::create(['user_id' => $this->shop->id, 'gst_registered' => true, 'tin' => '1012345GST501', 'registered_name' => 'Catch N Go Pvt Ltd', 'business_address' => 'M. Coral House, Malé']);
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'fishing']);
        $this->books = app(Books::class);
        $this->books->ensureAccounts();
        $this->assertSame(800, DocService::gstBasis(), 'GST at 8%');
        $this->month();
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function at(string $day): void
    {
        Carbon::setTestNow($day.' 10:00:00');
    }

    protected function account(string $key): Account
    {
        return $this->books->account($key);
    }

    /** The month, day by day. Amounts in laari (100 to the rufiyaa), quantities in grams (1000 to the kg). */
    protected function month(): void
    {
        $docs = app(DocService::class);
        $payments = app(PaymentService::class);
        $money = app(MoneyService::class);
        $trips = app(TripService::class);
        $cash = $this->account('cash');
        $bank = $this->account('bank');

        // 1 Mar: the owner puts in 10,000.00 cash and 50,000.00 in the bank (owner's money 60,000.00)
        $money->transfer('owner_in', null, $cash, 1000000, today());
        $money->transfer('owner_in', null, $bank, 5000000, today());
        $boat = Asset::query()->create(['name' => 'Dhoni Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 2, 'captain' => 2, 'crew' => 1]]);
        foreach (['Hassan', 'Ali', 'Moosa'] as $name) {
            $this->people[$name] = Party::query()->create(['name' => $name, 'is_worker' => true]);
        }
        // Moosa also sells the factory bait now and then: crew, and a supplier too
        $this->people['Moosa']->forceFill(['is_supplier' => true])->save();
        $this->people['Ibrahim'] = Party::query()->create(['name' => 'Ibrahim\'s boat', 'is_supplier' => true, 'is_customer' => true]);
        $this->people['Ice'] = Party::query()->create(['name' => 'Ali Ice Plant', 'is_supplier' => true]);
        $this->people['Lagoon'] = Party::query()->create(['name' => 'Lagoon Resort', 'is_customer' => true, 'terms_days' => 30]);
        $this->people['Market'] = Party::query()->create(['name' => 'Malé Fish Market', 'is_customer' => true]);
        $this->items['skipjack'] = Item::query()->create(['name' => 'Skipjack tuna', 'unit' => 'kg', 'kind' => 'raw', 'gst_applies' => false]);
        $this->items['yellowfin'] = Item::query()->create(['name' => 'Yellowfin tuna', 'unit' => 'kg', 'kind' => 'raw', 'gst_applies' => false]);
        $this->items['loin'] = Item::query()->create(['name' => 'Frozen tuna loin', 'unit' => 'kg', 'kind' => 'goods', 'gst_applies' => true]);
        $this->items['ice'] = Item::query()->create(['name' => 'Block ice', 'unit' => 'kg', 'kind' => 'supply', 'gst_applies' => true, 'reorder_level' => '500.000']);

        // 2 Mar: Trip 1 with Hassan (captain, 2 units), Ali and Moosa (crew, 1 unit each); the boat takes
        // 2 units: 6 units in all. Fuel 1,200.00 and bait 300.00 paid in cash (trip expenses 1,500.00)
        $this->at('2027-03-02');
        $this->trip = $trips->start($boat, 'Trip 1', today(), [$this->people['Hassan']->id => 'captain', $this->people['Ali']->id => 'crew', $this->people['Moosa']->id => 'crew']);
        $trips->expense($this->trip, $this->account('expense.fuel'), 120000, today(), $cash);
        $trips->expense($this->trip, $this->account('expense.bait'), 30000, today(), $cash);

        // 5 Mar: back with 800 kg of skipjack into the factory's stock at this trip's 15.00 a kg (12,000.00
        // trip income, stock worth 12,000.00), and 100 kg of yellowfin sold straight to the fish market on
        // invoice at 40.00 (4,000.00, fish carries no GST). Trip income 16,000.00 less 1,500.00 = profit
        // 14,500.00, no owner's cut (Catch N Go's rule), over 6 units: workers rounded down, the boat takes
        // the rest. Hassan 14,500 × 2/6 = 4,833.33; Ali and Moosa 14,500 / 6 = 2,416.66 each; the boat
        // 14,500.00 − 9,666.65 = 4,833.35 (the owner's). Shares owed to the crew: 9,666.65.
        $this->at('2027-03-05');
        $trips->output($this->trip, $this->items['skipjack'], '', 800000, 1500, 'stock');
        $sold = $trips->output($this->trip, $this->items['yellowfin'], '', 100000, 4000, 'sold', $this->people['Market']);
        $this->docs['market'] = Doc::query()->findOrFail($sold->doc_id);
        $trips->settle($this->trip);

        // 6 Mar: 200 kg of yellowfin bought from Ibrahim's boat at 35.00 (7,000.00, due 20 Mar, paid later);
        // 500 kg of block ice from the ice plant at 1.00 (500.00 + GST 40.00 = 540.00)
        $this->at('2027-03-06');
        $this->docs['ibrahim'] = $docs->purchase($this->people['Ibrahim'], today(), [['item_id' => $this->items['yellowfin']->id, 'quantity' => 200000, 'unit_price' => 3500, 'gst' => false]], Carbon::parse('2027-03-20'));
        $this->docs['ice'] = $docs->purchase($this->people['Ice'], today(), [['item_id' => $this->items['ice']->id, 'quantity' => 500000, 'unit_price' => 100, 'gst' => true]]);

        // 7 Mar: Ibrahim's boat takes 100 kg of ice for its own trip, on account: 200.00 + GST 16.00 =
        // 216.00, due the same day (no terms). The ice cost 100.00.
        $this->at('2027-03-07');
        $this->docs['ibrahim_ice'] = $docs->sale($this->people['Ibrahim'], today(), [['item_id' => $this->items['ice']->id, 'quantity' => 100000, 'unit_price' => 200, 'gst' => true]]);

        // 8 Mar: the 200 kg of yellowfin (7,000.00) processed into 140 kg of frozen loins, 60 kg of heads and
        // bones thrown away: the loins carry the whole cost, 7,000.00 / 140 = 50.00 a kg (yield 70%)
        $this->at('2027-03-08');
        app(ProcessingService::class)->post(today(), [['item' => $this->items['yellowfin'], 'quantity' => 200000]], [['item' => $this->items['loin'], 'quantity' => 140000]], [['description' => 'Heads and bones', 'quantity' => 60000]], 'weight');

        // 10 Mar: 3,000.00 to Ibrahim's boat from the bank (4,000.00 still owed to him)
        $this->at('2027-03-10');
        $payments->record($this->people['Ibrahim'], 'out', 300000, today(), $bank, 'transfer', null, null, [$this->docs['ibrahim']->id]);

        // 12 Mar: the ice plant paid 600.00 from the bank for a 540.00 bill: 60.00 is credit with them.
        // The wholesale invoice to Lagoon Resort (30 days): 100 kg of loins at 90.00 = 9,000.00 + GST 720.00,
        // and 300 kg of skipjack at 22.00 = 6,600.00: 15,600.00 + 720.00 = 16,320.00. Its cost: the loins
        // 100 × 50.00 = 5,000.00, the skipjack 300 × 15.00 = 4,500.00, 9,500.00 in all.
        $this->at('2027-03-12');
        $payments->record($this->people['Ice'], 'out', 60000, today(), $bank, 'transfer');
        $this->docs['lagoon'] = $docs->sale($this->people['Lagoon'], today(), [
            ['item_id' => $this->items['loin']->id, 'quantity' => 100000, 'unit_price' => 9000, 'gst' => true],
            ['item_id' => $this->items['skipjack']->id, 'quantity' => 300000, 'unit_price' => 2200, 'gst' => false],
        ]);

        // 14 Mar: a cash sale at the harbour, 50 kg of skipjack at 25.00 = 1,250.00 (cost 750.00)
        $this->at('2027-03-14');
        $this->docs['cash_sale'] = $docs->sale(null, today(), [['item_id' => $this->items['skipjack']->id, 'quantity' => 50000, 'unit_price' => 2500, 'gst' => false]], null, null, ['paid' => 0, 'account' => $cash]);

        // 15 Mar: the fish market pays its 4,000.00 in cash
        $this->at('2027-03-15');
        $payments->record($this->people['Market'], 'in', 400000, today(), $cash, 'cash', null, null, [$this->docs['market']->id]);

        // 16 Mar: shares paid: Hassan 4,833.33 and Ali 2,416.66 in cash, Moosa 1,416.66 from the bank
        // (1,000.00 still owed to Moosa)
        $this->at('2027-03-16');
        $payments->record($this->people['Hassan'], 'out', 483333, today(), $cash, 'cash', null, 'Share', [], null, 'shares_owed');
        $payments->record($this->people['Ali'], 'out', 241666, today(), $cash, 'cash', null, 'Share', [], null, 'shares_owed');
        $payments->record($this->people['Moosa'], 'out', 141666, today(), $bank, 'transfer', null, 'Share', [], null, 'shares_owed');

        // 18 Mar: the factory's electricity, 800.00 from the bank
        $this->at('2027-03-18');
        $money->expense($this->account('expense.utilities'), 80000, today(), $bank, null, false, 'STELCO March');

        // 20 Mar: Lagoon Resort pays 10,000.00 into the bank (6,320.00 still owed)
        $this->at('2027-03-20');
        $payments->record($this->people['Lagoon'], 'in', 1000000, today(), $bank, 'transfer', 'BML 4471', null, [$this->docs['lagoon']->id]);

        // 31 Mar: the stock count. Skipjack: 800 − 300 − 50 = 450 kg in the books, 445 kg counted: 5 kg short
        // at 15.00 = a loss of 75.00. Loins 140 − 100 = 40 kg and ice 500 − 100 = 400 kg, as counted.
        $this->at('2027-03-31');
        $stock = app(StockService::class);
        $count = $stock->startCount(today());
        foreach (['skipjack' => '445.000', 'loin' => '40.000', 'ice' => '400.000'] as $key => $counted) {
            $count->lines()->where('item_id', $this->items[$key]->id)->firstOrFail()->forceFill(['counted' => $counted])->save();
        }
        $this->assertSame(1, $stock->postCount($count));
    }

    public function test_catch_n_go_month_comes_to_the_figures_worked_by_hand(): void
    {
        // The trip: 16,000.00 in, 1,500.00 out, 14,500.00 profit, shared over 6 units
        $figures = app(TripService::class)->figures($this->trip);
        $this->assertSame([1600000, 150000, 1450000, 0], [$figures['income'], $figures['expenses'], $figures['profit'], $figures['owner_cut']]);
        $shares = [];
        foreach (TripMember::query()->where('trip_id', $this->trip->id)->with('party')->get() as $member) {
            $shares[$member->party?->name ?? 'boat'] = Num::toInt((string) $member->amount, Num::MONEY);
        }
        $this->assertSame(['boat' => 483335, 'Hassan' => 483333, 'Ali' => 241666, 'Moosa' => 241666], $shares);
        $this->assertSame(1450000, array_sum($shares));
        // Shares owed now: Hassan and Ali paid in full, Moosa 1,000.00
        $trips = app(TripService::class);
        $this->assertSame([0, 0, 100000], [$trips->sharesOwed($this->people['Hassan']), $trips->sharesOwed($this->people['Ali']), $trips->sharesOwed($this->people['Moosa'])]);

        // Profit for March. Income: sales 4,000.00 (fish market) + 200.00 (ice) + 15,600.00 (Lagoon) +
        // 1,250.00 (cash) = 21,050.00, and trip income 12,000.00: 33,050.00. Cost of goods sold: 100.00 +
        // 9,500.00 + 750.00 = 10,350.00 (the yellowfin sold from the trip never was in stock). Gross
        // 22,700.00. Expenses: fuel 1,200.00, bait 300.00, the crew's shares 9,666.65, electricity 800.00,
        // the count's 75.00: 12,041.65. Net 22,700.00 − 12,041.65 = 10,658.35 (the boat's 4,833.35, the
        // skipjack's margin 2,600.00, the loins' 4,000.00, the ice's 100.00, less 800.00 and 75.00).
        $profit = app(Reports::class)->profit('2027-03-01', '2027-03-31');
        $this->assertSame([3305000, 1035000, 2270000, 1204165, 1065835], [$profit['sales'], $profit['cogs'], $profit['gross'], $profit['total_expenses'], $profit['net']]);
        $this->assertEqualsCanonicalizing([['name' => 'Sales', 'amount' => 2105000], ['name' => 'Trip income', 'amount' => 1200000]], $profit['income']);

        // Stock at the end: skipjack 445 kg × 15.00 = 6,675.00, loins 40 × 50.00 = 2,000.00, ice 400 × 1.00 =
        // 400.00, yellowfin none: 9,075.00, in the books and in the items
        $this->assertSame(907500, $this->books->balance('stock'));
        $this->assertSame([667500, 200000, 40000, 0], array_map(fn (Item $item) => Num::toInt((string) $item->refresh()->stock_value, Num::MONEY), [$this->items['skipjack'], $this->items['loin'], $this->items['ice'], $this->items['yellowfin']]));
        $this->assertSame(445000, Num::toInt((string) StockLevel::query()->where('item_id', $this->items['skipjack']->id)->value('quantity'), Num::QUANTITY));

        // Money. Cash: 10,000.00 + 1,250.00 + 4,000.00 in; 1,200.00 + 300.00 + 4,833.33 + 2,416.66 out =
        // 6,500.01. Bank: 50,000.00 + 10,000.00 in; 3,000.00 + 600.00 + 1,416.66 + 800.00 out = 54,183.34.
        $this->assertSame([650001, 5418334], [$this->books->balance('cash'), $this->books->balance('bank')]);
        $money = collect(app(Reports::class)->money('2027-03-01', '2027-03-31'))->keyBy('name');
        $this->assertSame(['name' => 'Cash', 'opening' => 0, 'in' => 1525000, 'out' => 874999, 'closing' => 650001], $money['Cash']);
        $this->assertSame(['name' => 'Bank', 'opening' => 0, 'in' => 6000000, 'out' => 581666, 'closing' => 5418334], $money['Bank']);

        // What is owed. To the shop: Lagoon 16,320.00 − 10,000.00 = 6,320.00, Ibrahim 216.00 for the ice:
        // 6,536.00. By the shop: Ibrahim 7,000.00 − 3,000.00 = 4,000.00; the ice plant holds 60.00 of credit;
        // the books' owed to suppliers 3,940.00. Ibrahim is both: neither side is netted off the other; the
        // 1,000.00 of shares owed to Moosa (crew and a supplier) is not owed to a supplier.
        $balances = app(Balances::class);
        $owed = $balances->owedByCustomers()->mapWithKeys(fn (array $row) => [$row['party']->name => $row['owed']])->all();
        $this->assertEqualsCanonicalizing(['Lagoon Resort' => 632000, 'Ibrahim\'s boat' => 21600], $owed);
        $this->assertSame(653600, $this->books->balance('receivable'));
        $owe = $balances->owedToSuppliers()->mapWithKeys(fn (array $row) => [$row['party']->name => $row['owed']])->all();
        $this->assertSame(['Ibrahim\'s boat' => 400000], $owe);
        $credits = $balances->supplierCredits()->mapWithKeys(fn (array $row) => [$row['party']->name => $row['credit']])->all();
        $this->assertSame(['Ali Ice Plant' => 6000], $credits);
        // What I owe less the suppliers' credit is the books' owed to suppliers, with credit and two roles about
        $this->assertSame(-$this->books->balance('payable'), array_sum($owe) - array_sum($credits));
        $this->assertSame(394000, -$this->books->balance('payable'));

        // What the shop owns and owes at the end of March. Owned: money 60,683.35, owed by customers
        // 6,536.00, stock 9,075.00, GST paid on purchases 40.00 = 76,334.35. Owed: to suppliers 3,940.00,
        // GST on sales 16.00 + 720.00 = 736.00, shares 1,000.00 = 5,676.00. The owner's: 60,000.00 put in +
        // 10,658.35 profit = 70,658.35. 5,676.00 + 70,658.35 = 76,334.35.
        $position = app(Reports::class)->position('2027-03-31');
        $this->assertSame([7633435, 567600, 1065835, 7065835], [$position['total_assets'], $position['total_liabilities'], $position['profit'], $position['total_equity']]);
        $this->assertSame($position['total_assets'], $position['total_liabilities'] + $position['total_equity']);

        // GST for March: 736.00 on sales, 40.00 on purchases, 696.00 due
        $this->assertSame(['sales' => 73600, 'purchases' => 4000, 'due' => 69600], app(Reports::class)->gst('2027-03-01', '2027-03-31'));

        // Every document is paid as its payments say
        $this->assertSame([400000, 54000, 1000000, 125000, 0], array_map(fn (string $key) => Num::toInt((string) $this->docs[$key]->refresh()->paid, Num::MONEY), ['market', 'ice', 'lagoon', 'cash_sale', 'ibrahim_ice']));
        $this->assertSame(300000, Num::toInt((string) $this->docs['ibrahim']->refresh()->paid, Num::MONEY));

        $this->assertSame([], app(BooksCheck::class)->problems());
        BusinessContext::clear();
        $this->artisan('business:check')->expectsOutputToContain('Shop '.$this->shop->id.': all good.')->assertExitCode(0);
    }

    public function test_the_dashboard_and_each_reports_csv_carry_the_figures_of_their_pages(): void
    {
        BusinessContext::clear();
        // The tiles: money 60,683.35, owed to the shop 6,536.00, owed by it 5,676.00 (all it owes, as the position
        // report: suppliers 3,940.00, GST 736.00, shares 1,000.00), stock 9,075.00, March's profit 10,658.35
        $dashboard = $this->actingAs($this->shop)->get(route('seller.business.dashboard'))->assertOk();
        foreach (['cash' => 6068335, 'owed' => 653600, 'owe' => 567600, 'stock' => 907500, 'profit' => 1065835] as $tile => $value) {
            $dashboard->assertSee('data-tile="'.$tile.'" data-value="'.$value.'"', false);
        }
        // Needs attention on 31 Mar: Ibrahim's ice (due 7 Mar) is an overdue invoice; his boat's bill (due 20 Mar,
        // 4,000.00 still owed) is 11 days late, an overdue bill, not one due within a week; the ice is down to
        // 400 kg, at or below its 500 kg reorder level. Lagoon's invoice is due 11 Apr.
        $dashboard->assertSeeInOrder(['data-attention', '1 invoice is overdue', '1 bill is overdue', '1 item is low on stock'], false)
            ->assertDontSee('due within a week')->assertDontSee('Nothing needs you right now.');
        // Bills from Ibrahim's boat (10 kg of yellowfin each) due on 31 Mar (today) and 3 Apr are due within the
        // week; one due on 8 Apr, eight days on, is not yet
        DB::beginTransaction();
        BusinessContext::for($this->shop, function () {
            foreach (['2027-03-31', '2027-04-03', '2027-04-08'] as $due) {
                app(DocService::class)->purchase($this->people['Ibrahim'], today(), [['item_id' => $this->items['yellowfin']->id, 'quantity' => 10000, 'unit_price' => 3500, 'gst' => false]], Carbon::parse($due));
            }
        });
        $this->actingAs($this->shop)->get(route('seller.business.dashboard'))->assertOk()
            ->assertSeeInOrder(['data-attention', '1 invoice is overdue', '1 bill is overdue', '2 bills are due within a week', '1 item is low on stock'], false);
        DB::rollBack();
        // All three dealt with: nothing needs the owner
        DB::beginTransaction();
        BusinessContext::for($this->shop, function () {
            $payments = app(PaymentService::class);
            $payments->record($this->people['Ibrahim'], 'in', 21600, today(), $this->account('cash'), 'cash', null, null, [$this->docs['ibrahim_ice']->id]);
            $payments->record($this->people['Ibrahim'], 'out', 400000, today(), $this->account('bank'), 'transfer', null, null, [$this->docs['ibrahim']->id]);
            $this->items['ice']->forceFill(['reorder_level' => '100.000'])->save();
        });
        $this->actingAs($this->shop)->get(route('seller.business.dashboard'))->assertOk()->assertSee('Nothing needs you right now.')
            ->assertDontSee('is overdue')->assertDontSee('due within a week')->assertDontSee('low on stock');
        DB::rollBack();

        $march = ['from' => '2027-03-01', 'to' => '2027-03-31'];
        $page = fn (string $report) => $this->actingAs($this->shop)->get(route('seller.business.reports.show', ['report' => $report] + $march))->assertOk();
        $csv = fn (string $report) => $this->csvRows($this->actingAs($this->shop)->get(route('seller.business.reports.show', ['report' => $report, 'format' => 'csv'] + $march))->assertOk()->streamedContent());

        // Profit: the page's gross and net, and the CSV's
        $page('profit')->assertSee('data-gross="2270000"', false)->assertSee('data-net="1065835"', false);
        $profit = $csv('profit');
        $this->assertContains(['Income', 'Sales', '21050.00'], $profit);
        $this->assertContains(['Income', 'Trip income', '12000.00'], $profit);
        $this->assertContains(['Cost of goods sold', '', '10350.00'], $profit);
        $this->assertContains(['Gross profit', '', '22700.00'], $profit);
        $this->assertContains(['Expenses', 'Crew and worker shares', '9666.65'], $profit);
        $this->assertContains(['Expenses', 'Stock gain or loss', '75.00'], $profit);
        $this->assertContains(['Net profit', '', '10658.35'], $profit);

        // What I own and owe: the page's three totals, and the CSV's, line by line
        $page('position')->assertSee('data-assets="7633435"', false)->assertSee('data-liabilities="567600"', false)->assertSee('data-equity="7065835"', false)
            ->assertSeeInOrder(['Cash', 'MVR 6,500.01', 'Bank', 'MVR 54,183.34', 'Owed by customers', 'MVR 6,536.00', 'Stock', 'MVR 9,075.00']);
        $position = $csv('position');
        foreach ([['Owned', 'Cash', '6500.01'], ['Owned', 'Bank', '54183.34'], ['Owned', 'Owed by customers', '6536.00'], ['Owned', 'Stock', '9075.00'], ['Owned', 'GST on purchases', '40.00'], ['Owned', 'Total', '76334.35'],
            ['Owed', 'Owed to suppliers', '3940.00'], ['Owed', 'GST on sales', '736.00'], ['Owed', 'Shares owed', '1000.00'], ['Owed', 'Total', '5676.00'],
            ['Owner', 'Owner\'s money', '60000.00'], ['Owner', 'Profit kept', '10658.35'], ['Owner', 'Total', '70658.35']] as $row) {
            $this->assertContains($row, $position);
        }

        // Money in and out: each account's row on the page and in the CSV
        $page('money')->assertSeeInOrder(['Cash', 'MVR 0.00', 'MVR 15,250.00', 'MVR 8,749.99', 'MVR 6,500.01', 'Bank', 'MVR 0.00', 'MVR 60,000.00', 'MVR 5,816.66', 'MVR 54,183.34']);
        $money = $csv('money');
        $this->assertSame(['Account', 'Opening', 'In', 'Out', 'Closing'], $money[0]);
        $this->assertContains(['Cash', '0.00', '15250.00', '8749.99', '6500.01'], $money);
        $this->assertContains(['Bank', '0.00', '60000.00', '5816.66', '54183.34'], $money);

        // GST: due 696.00 on the page and in the CSV
        $page('gst')->assertSee('data-gst-due="69600"', false)->assertSeeInOrder(['MVR 736.00', 'MVR 40.00', 'MVR 696.00']);
        $this->assertSame([['Line', 'Amount (MVR)'], ['GST on sales', '736.00'], ['GST on purchases', '40.00'], ['GST due', '696.00']], $csv('gst'));

        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_each_proof_names_what_was_changed_behind_the_books_back(): void
    {
        $this->assertSame([], app(BooksCheck::class)->problems());
        $skipjack = $this->items['skipjack'];
        $loin = $this->items['loin'];
        $move = StockMove::query()->where('item_id', $skipjack->id)->where('kind', 'count')->firstOrFail();

        $tampered = [
            // The stock account against the moves: a move's value raised by 1.00 (the item's value no longer its moves either)
            'a stock move\'s value' => [fn () => DB::table('biz_stock_moves')->where('id', $move->id)->update(['value' => '-74.00']), [
                'The stock account (9075.00) does not equal the value of the stock moves (9076.00).',
                'Item #'.$skipjack->id.' (Skipjack tuna): its quantity or value does not equal its moves.',
            ]],
            // A level against its moves: 41 kg of loins where the moves say 40
            'a stock level' => [fn () => DB::table('biz_stock_levels')->where('item_id', $loin->id)->update(['quantity' => '41.000']), [
                'Stock level of item #'.$loin->id.' (41.000) does not equal its moves (40.000).',
            ]],
            // An item's total against its moves
            'an item\'s quantity' => [fn () => DB::table('biz_items')->where('id', $loin->id)->update(['stock_qty' => '39.000']), [
                'Item #'.$loin->id.' (Frozen tuna loin): its quantity or value does not equal its moves.',
            ]],
            // A person: Ibrahim's bill made 100.00 bigger outside the books. Documents less payments:
            // −7,100.00 + 216.00 + 3,000.00 = −3,884.00; the books: −7,000.00 + 216.00 + 3,000.00 = −3,784.00
            'a document\'s total' => [fn () => DB::table('biz_docs')->where('id', $this->docs['ibrahim']->id)->update(['total' => '7100.00']), [
                'Person #'.$this->people['Ibrahim']->id.': documents less payments come to -3884.00, the books say -3784.00.',
            ]],
            // A document's paid amount against the payments shared to it: Lagoon paid 10,000.00, not 9,000.00
            'a document\'s paid amount' => [fn () => DB::table('biz_docs')->where('id', $this->docs['lagoon']->id)->update(['paid' => '9000.00']), [
                'Document '.$this->docs['lagoon']->number.': paid 9000.00 does not match the payments shared to it (10000.00).',
            ]],
            // A payment's share of a document against the payments: the fish market's share made 3,000.00
            'a payment\'s share of a document' => [fn () => DB::table('biz_payment_docs')->where('doc_id', $this->docs['market']->id)->update(['amount' => '3000.00']), [
                'Document '.$this->docs['market']->number.': paid 4000.00 does not match the payments shared to it (3000.00).',
            ]],
            // A payment's amount against the books: Moosa's share payment made 1,500.00. He has no documents,
            // so documents less payments come to 1,500.00; the books' payment entry says 1,416.66
            'a payment\'s amount' => [fn () => DB::table('biz_payments')->where('party_id', $this->people['Moosa']->id)->update(['amount' => '1500.00']), [
                'Person #'.$this->people['Moosa']->id.': documents less payments come to 1500.00, the books say 1416.66.',
            ]],
            // A cash sale's paid amount against its total
            'a cash sale\'s paid amount' => [fn () => DB::table('biz_docs')->where('id', $this->docs['cash_sale']->id)->update(['paid' => '1000.00']), [
                'Cash sale '.$this->docs['cash_sale']->number.': paid 1000.00 is not its total 1250.00.',
            ]],
        ];
        foreach ($tampered as $what => [$change, $expected]) {
            DB::beginTransaction();
            try {
                $change();
                $problems = app(BooksCheck::class)->problems();
                foreach ($expected as $problem) {
                    $this->assertContains($problem, $problems, "Changing {$what} was not found: ".json_encode($problems));
                }
                $this->assertCount(count($expected), $problems, "Changing {$what}: ".json_encode($problems));
                // business:check reports it and fails
                BusinessContext::clear();
                $this->artisan('business:check', ['shop' => $this->shop->id])->expectsOutputToContain($expected[0])->assertExitCode(1);
                BusinessContext::set($this->shop);
            } finally {
                DB::rollBack();
            }
        }
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    /** @return list<list<string>> the CSV's rows (its byte-order mark left off) */
    protected function csvRows(string $csv): array
    {
        $lines = preg_split('/\r?\n/', trim(str_replace("\xEF\xBB\xBF", '', $csv))) ?: [];

        return array_map(fn (string $line) => str_getcsv($line, ',', '"', '\\'), $lines);
    }
}
