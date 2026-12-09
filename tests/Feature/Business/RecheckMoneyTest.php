<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Account;
use App\Business\Models\Asset;
use App\Business\Models\Doc;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\ItemListing;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\DocService;
use App\Business\Services\InvoiceReminders;
use App\Business\Services\MoneyService;
use App\Business\Services\PaymentService;
use App\Business\Services\ProcessingService;
use App\Business\Services\Reports;
use App\Business\Services\StockService;
use App\Business\Services\TripService;
use App\Business\Services\WorkerService;
use App\Business\Support\BusinessContext;
use App\Events\PayoutPaid;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\SellerOrder;
use App\Models\SellerPayout;
use App\Models\ShopTaxProfile;
use App\Models\SmsMessage;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Round two of the Business tools recheck, money, selling, buying and people: what an expense may be
 * booked to and when its receipt is kept, the dashboard's figures and links, frozen invoice details,
 * one reminder at a time, undoing a payment that paid nothing, the shared statement and account links
 * closing when they should, closing the books against a post, and the average cost after a void.
 */
class RecheckMoneyTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Party $supplier;

    protected Party $customer;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        config(['sms.driver' => 'log']);
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['stock', 'buying', 'selling', 'money', 'staff', 'trips', 'processing'] as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        $this->in(function () {
            Setting::query()->create(['kind' => 'fishing']);
            app(Books::class)->ensureAccounts();
            $this->supplier = Party::query()->create(['name' => 'Ali Boat', 'is_supplier' => true]);
            $this->customer = Party::query()->create(['name' => 'Resort Kitchen', 'phone' => '7771234', 'address' => 'Hulhumalé', 'id_number' => 'C-0123', 'is_customer' => true, 'terms_days' => 30]);
        });
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    protected function in(\Closure $work): mixed
    {
        return BusinessContext::for($this->shop, $work);
    }

    protected function account(string $key): Account
    {
        return $this->in(fn () => app(Books::class)->account($key));
    }

    /** A feature's state; switched off, it stays readable for 90 days from $turnedOff (now when not given). */
    protected function feature(string $feature, string $state, ?Carbon $turnedOff = null): void
    {
        $row = ShopFeature::query()->where('shop_id', $this->shop->id)->where('feature', $feature)->firstOrFail();
        $row->forceFill(['state' => $state])->save();
        if ($turnedOff !== null) {
            $row->forceFill(['turned_off_at' => $turnedOff])->save();
        }
    }

    protected function assertBooksRight(): void
    {
        $this->assertSame([], $this->in(fn () => app(BooksCheck::class)->problems()));
    }

    // p6-F4: with buying off an owed expense could never be paid, and the dashboard linked to 404s
    public function test_with_buying_off_an_expense_is_paid_now_and_the_dashboard_links_only_pages_the_shop_has(): void
    {
        // A bill and an invoice from when buying and selling were on
        $this->in(function () {
            app(DocService::class)->purchase($this->supplier, today(), [['description' => 'Ice', 'quantity' => 1000, 'unit_price' => 10000]], today()->addDays(3));
            app(DocService::class)->sale($this->customer, today()->subDays(40), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 20000]], today()->subDays(10));
        });
        // Switched off long ago: no longer even readable
        $this->feature('buying', ShopFeature::OFF, now()->subDays(100));
        $this->feature('selling', ShopFeature::OFF, now()->subDays(100));

        $this->actingAs($this->shop)->get(route('seller.business.expenses.index'))->assertOk()->assertDontSee('Not paid yet');
        $this->actingAs($this->shop)->post(route('seller.business.expenses.store'), [
            'account_id' => $this->account('expense.fuel')->id, 'amount' => '50', 'date' => today()->toDateString(), 'paid_from_id' => '', 'party_id' => $this->supplier->id,
        ])->assertSessionHasErrors('expense');
        $this->assertSame(0, $this->in(fn () => Expense::query()->count()));

        $page = $this->actingAs($this->shop)->get(route('seller.business.dashboard'))->assertOk()
            ->assertSee('1 bill is due within a week')->assertSee('1 invoice is overdue');
        $page->assertDontSee(route('seller.business.owe'))->assertDontSee(route('seller.business.owed'));
        $this->actingAs($this->shop)->get(route('seller.business.owe'))->assertNotFound();

        // Buying read-only: what I owe can be seen, but nothing can be paid there, so nothing is left owed
        $this->feature('buying', ShopFeature::READ_ONLY);
        $this->actingAs($this->shop)->get(route('seller.business.expenses.index'))->assertOk()->assertDontSee('Not paid yet');
        $this->actingAs($this->shop)->get(route('seller.business.dashboard'))->assertOk()->assertSee(route('seller.business.owe'));

        // Buying on again: an expense can be left owed, and the bill links to what I owe
        $this->feature('buying', ShopFeature::ON);
        $this->actingAs($this->shop)->get(route('seller.business.expenses.index'))->assertOk()->assertSee('Not paid yet');
        $this->actingAs($this->shop)->get(route('seller.business.dashboard'))->assertOk()->assertSee(route('seller.business.owe'));
        $this->assertBooksRight();
    }

    // p6-F6: an expense goes to a real, current expense category only (the shop's own included)
    public function test_an_expense_is_booked_only_to_a_real_expense_category(): void
    {
        $cash = $this->account('cash');
        [$archived, $own] = $this->in(fn () => [
            Account::query()->create(['name' => 'Old boat', 'type' => 'expense', 'archived' => true]),
            Account::query()->create(['name' => 'Net mending', 'type' => 'expense']),
        ]);
        foreach (['cogs', 'stock_change', 'shares'] as $key) {
            $this->actingAs($this->shop)->post(route('seller.business.expenses.store'), [
                'account_id' => $this->account($key)->id, 'amount' => '10', 'date' => today()->toDateString(), 'paid_from_id' => $cash->id,
            ])->assertSessionHasErrors('expense');
            $this->assertSame(0, $this->in(fn () => app(Books::class)->balance($key)), $key);
        }
        $this->actingAs($this->shop)->post(route('seller.business.expenses.store'), [
            'account_id' => $archived->id, 'amount' => '10', 'date' => today()->toDateString(), 'paid_from_id' => $cash->id,
        ])->assertSessionHasErrors('expense');
        $this->assertThrows(fn () => $this->in(fn () => app(MoneyService::class)->expense($this->account('cogs'), 1000, today(), $cash)), BooksException::class);
        $this->assertSame(0, $this->in(fn () => Expense::query()->count()));

        // The shop's own category is offered and taken
        $this->actingAs($this->shop)->get(route('seller.business.expenses.index'))->assertOk()->assertSee('Net mending')->assertDontSee('Old boat')->assertDontSee('Cost of goods sold');
        $this->actingAs($this->shop)->post(route('seller.business.expenses.store'), [
            'account_id' => $own->id, 'amount' => '10', 'date' => today()->toDateString(), 'paid_from_id' => $cash->id,
        ])->assertSessionHasNoErrors();
        $this->assertSame(1000, $this->in(fn () => app(Books::class)->balance($own)));
        $this->assertBooksRight();
    }

    // p6-F7: the receipt is kept only for an expense that was saved, and stays when it is undone
    public function test_a_refused_expense_leaves_no_receipt_and_an_undone_one_keeps_it(): void
    {
        Storage::fake('local');
        $this->in(fn () => app(Books::class)->closeThrough(today()->subDays(5)));
        $form = ['account_id' => $this->account('expense.fuel')->id, 'amount' => '45', 'paid_from_id' => $this->account('cash')->id, 'note' => 'Diesel'];
        $this->actingAs($this->shop)->post(route('seller.business.expenses.store'), $form + [
            'date' => today()->subDays(6)->toDateString(), 'receipt' => UploadedFile::fake()->image('receipt.jpg', 600, 800),
        ])->assertSessionHasErrors('expense');
        $this->assertSame([], Storage::disk('local')->allFiles());

        $this->actingAs($this->shop)->post(route('seller.business.expenses.store'), $form + [
            'date' => today()->toDateString(), 'receipt' => UploadedFile::fake()->image('receipt.jpg', 600, 800),
        ])->assertSessionHasNoErrors();
        $expense = $this->in(fn () => Expense::query()->sole());
        Storage::disk('local')->assertExists((string) $expense->receipt_path);
        $this->assertCount(1, Storage::disk('local')->allFiles());

        $this->actingAs($this->shop)->post(route('seller.business.expenses.void', $expense->id))->assertSessionHasNoErrors();
        Storage::disk('local')->assertExists((string) $expense->receipt_path);
        $this->actingAs($this->shop)->get(route('seller.business.expenses.receipt', $expense->id))->assertOk();
        $this->assertBooksRight();
    }

    // p6-F9: "What I owe" agrees with "What I own and owe": suppliers, wages, shares and GST
    public function test_what_i_owe_counts_wages_shares_and_gst_owed(): void
    {
        $this->in(function () {
            app(DocService::class)->purchase($this->supplier, today(), [['description' => 'Ice', 'quantity' => 1000, 'unit_price' => 10000]]);
            $worker = Party::query()->create(['name' => 'Hassan', 'is_worker' => true]);
            app(WorkerService::class)->entry($worker, 'wage', 30000, today());
            app(Books::class)->post(today(), 'Shares', [['account' => 'shares', 'debit' => 71000], ['account' => 'shares_owed', 'party' => $worker, 'credit' => 71000]]);
            app(Books::class)->post(today(), 'GST on a sale', [['account' => 'cash', 'debit' => 800], ['account' => 'gst_sales', 'credit' => 800]]);
        });
        $owed = $this->in(fn () => app(Reports::class)->position(today())['total_liabilities']);
        $this->assertSame(10000 + 30000 + 71000 + 800, $owed);

        $this->actingAs($this->shop)->get(route('seller.business.dashboard'))->assertOk()
            ->assertSee('data-tile="owe" data-value="'.$owed.'"', false)
            ->assertSee('Shares owed')->assertSee('Wages owed')->assertSee('GST on sales')->assertSee('Owed to suppliers');
        $this->assertBooksRight();
    }

    // p5-F6: a tax invoice keeps the shop's and the buyer's details from the day it was issued
    public function test_a_tax_invoice_keeps_the_details_it_was_issued_with(): void
    {
        $profile = ShopTaxProfile::create(['user_id' => $this->shop->id, 'gst_registered' => true, 'tin' => '1012345GST501', 'registered_name' => 'Catch N Go Pvt Ltd', 'business_address' => 'Majeedhee Magu, Malé']);
        $doc = $this->in(fn () => app(DocService::class)->sale($this->customer, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 20000]]));
        $this->assertNotNull($doc->tax_sequence);
        $link = $this->in(fn () => app(InvoiceReminders::class)->link($doc));

        // Later the shop and the customer change their details
        $profile->update(['tin' => '1099999GST501', 'registered_name' => 'Renamed Pvt Ltd', 'business_address' => 'Hithadhoo, Addu']);
        $this->in(fn () => Party::query()->findOrFail($this->customer->id)->update(['name' => 'New Kitchen', 'address' => 'Fuvahmulah', 'id_number' => 'X-9']));

        foreach ([fn () => $this->actingAs($this->shop)->get(route('seller.business.invoices.print', $doc->id)), fn () => $this->get($link)] as $open) {
            $open()->assertOk()->assertSee('Tax invoice')
                ->assertSee('1012345GST501')->assertSee('Catch N Go Pvt Ltd')->assertSee('Majeedhee Magu, Malé')
                ->assertSee('Resort Kitchen')->assertSee('Hulhumalé')->assertSee('C-0123')
                ->assertDontSee('1099999GST501')->assertDontSee('Renamed Pvt Ltd')->assertDontSee('New Kitchen')->assertDontSee('X-9');
        }

        // An invoice issued before details were kept shows the details as they are now
        $this->in(fn () => Doc::query()->findOrFail($doc->id)->forceFill(['issued_details' => null])->save());
        $this->actingAs($this->shop)->get(route('seller.business.invoices.print', $doc->id))->assertOk()->assertSee('1099999GST501')->assertSee('New Kitchen');
        $this->assertBooksRight();
    }

    // p5-F7: a reminder is claimed before the SMS goes, so two presses at once send one
    public function test_a_reminder_is_claimed_before_the_sms_goes(): void
    {
        $this->in(fn () => app(DocService::class)->sale($this->customer, today()->subDays(40), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 20000]], today()->subDays(10)));
        // Two requests load the customer at the same moment, before either has sent anything
        [$first, $second] = $this->in(fn () => [Party::query()->findOrFail($this->customer->id), Party::query()->findOrFail($this->customer->id)]);
        $reminders = app(InvoiceReminders::class);
        $this->assertNull($this->in(fn () => $reminders->send($first, $this->shop)));
        $this->assertStringContainsString('one reminder a week at most', (string) $this->in(fn () => $reminders->send($second, $this->shop)));
        $this->assertSame(1, SmsMessage::query()->count());
        $this->assertNotNull($this->in(fn () => Party::query()->findOrFail($this->customer->id)->reminded_at));
        $this->assertBooksRight();
    }

    // p4-F6: a payment that paid no document (credit) can be undone from the person's page
    public function test_a_payment_that_paid_nothing_is_undone_from_the_persons_page(): void
    {
        $cash = $this->account('cash');
        $purchase = $this->in(fn () => app(DocService::class)->purchase($this->supplier, today(), [['description' => 'Ice', 'quantity' => 1000, 'unit_price' => 1000]], null, null, null, ['paid' => 1000, 'account' => $cash]));
        $paid = $this->in(fn () => Payment::query()->sole());
        $this->in(fn () => app(DocService::class)->void($purchase, 'Wrong supplier'));
        $this->assertSame(1000, $this->in(fn () => app(Books::class)->partyBalance($this->supplier))); // the money is with them as credit
        $credit = $this->in(fn () => app(PaymentService::class)->record($this->customer, 'in', 5000, today(), $cash));

        $undoPaid = route('seller.business.supplier-payments.void', $paid->id);
        $undoCredit = route('seller.business.customer-payments.void', $credit->id);
        $this->actingAs($this->shop)->get(route('seller.business.people.show', $this->supplier))->assertOk()->assertSee($undoPaid)->assertSee('MVR 10.00');
        $this->actingAs($this->shop)->get(route('seller.business.people.show', $this->customer))->assertOk()->assertSee($undoCredit);
        // Staff by their role: a buyer undoes supplier payments only, an accountant sees them without Undo
        $this->asShopStaff($this->shop, 'buyer')->get(route('seller.business.people.show', $this->supplier))->assertOk()->assertSee($undoPaid);
        $this->asShopStaff($this->shop, 'accountant')->get(route('seller.business.people.show', $this->customer))->assertOk()->assertSee('MVR 50.00')->assertDontSee($undoCredit);
        // Selling read-only: nothing can be undone there
        $this->feature('selling', ShopFeature::READ_ONLY);
        $this->actingAs($this->shop)->get(route('seller.business.people.show', $this->customer))->assertOk()->assertDontSee($undoCredit);
        $this->feature('selling', ShopFeature::ON);

        $this->actingAs($this->shop)->from(route('seller.business.people.show', $this->supplier))->post($undoPaid)->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->from(route('seller.business.people.show', $this->customer))->post($undoCredit)->assertSessionHasNoErrors();
        $this->assertNotNull($this->in(fn () => Payment::query()->findOrFail($paid->id)->voided_at));
        $this->assertSame(0, $this->in(fn () => app(Books::class)->partyBalance($this->supplier)));
        $this->assertSame(0, $this->in(fn () => app(Books::class)->partyBalance($this->customer)));
        $this->actingAs($this->shop)->get(route('seller.business.people.show', $this->supplier))->assertOk()->assertDontSee($undoPaid);
        $this->assertBooksRight();
    }

    // p2-F5: the shared statement stops opening when the shop's records are no longer readable
    public function test_the_shared_statement_link_closes_with_the_shop(): void
    {
        $url = (string) $this->actingAs($this->shop)->get(route('seller.business.people.show', $this->customer))->assertOk()->viewData('shareUrl');
        $this->get($url)->assertOk()->assertSee('Resort Kitchen');

        // Every feature switched off 10 days ago: still readable for 90 days
        foreach (['stock', 'buying', 'selling', 'money', 'staff', 'trips', 'processing'] as $feature) {
            $this->feature($feature, ShopFeature::OFF, now()->subDays(10));
        }
        $this->get($url)->assertOk();
        // ...and after 90 days, gone
        foreach (['stock', 'buying', 'selling', 'money', 'staff', 'trips', 'processing'] as $feature) {
            $this->feature($feature, ShopFeature::OFF, now()->subDays(100));
        }
        $this->get($url)->assertNotFound();

        // A shop that is no longer a seller
        $this->feature('selling', ShopFeature::ON);
        $this->get($url)->assertOk();
        $this->shop->forceFill(['is_seller' => false])->save();
        $this->get($url)->assertNotFound();
        $this->assertBooksRight();
    }

    // p2-F6: closing the books and posting cannot race: both read the settings row locked, in their transaction
    public function test_closing_and_posting_lock_the_settings_row(): void
    {
        $locks = [];
        DB::listen(function ($query) use (&$locks) {
            if (str_contains($query->sql, 'biz_settings') && preg_match('/for update|lock in share mode|for share/i', $query->sql)) {
                $locks[] = strtolower($query->sql);
            }
        });
        $this->in(fn () => app(Books::class)->post(today(), 'Owner put money in', [['account' => 'cash', 'debit' => 1000], ['account' => 'owner', 'credit' => 1000]]));
        $this->assertCount(1, $locks);
        $this->assertMatchesRegularExpression('/lock in share mode|for share/', $locks[0]);

        $this->in(fn () => app(Books::class)->closeThrough(today()));
        $this->assertCount(2, $locks);
        $this->assertStringContainsString('for update', $locks[1]);
        // ...and a post on the closed day is refused as before
        $this->assertThrows(fn () => $this->in(fn () => app(Books::class)->post(today(), 'Late', [['account' => 'cash', 'debit' => 1000], ['account' => 'owner', 'credit' => 1000]])), BooksException::class);
        $this->assertBooksRight();
    }

    // p2-F8: the opening-balance form shows each field's error
    public function test_the_opening_balance_form_shows_every_error(): void
    {
        $page = route('seller.business.people.show', $this->supplier);
        $this->actingAs($this->shop)->from($page)->post(route('seller.business.people.opening', $this->supplier), [
            'direction' => 'sideways', 'amount' => '10', 'date' => today()->addDay()->toDateString(),
        ])->assertSessionHasErrors(['date', 'direction']);
        $errors = session('errors');
        $this->actingAs($this->shop)->get($page)->assertOk()->assertSee($errors->first('date'))->assertSee($errors->first('direction'));
        $this->assertBooksRight();
    }

    // ro-F15: a void that empties an item sets its average back to its latest remaining receipt (or 0)
    public function test_a_void_that_empties_an_item_puts_its_average_cost_back(): void
    {
        [$fish, $fillet, $tuna] = $this->in(fn () => [
            Item::query()->create(['name' => 'Fish', 'unit' => 'kg', 'kind' => 'goods']),
            Item::query()->create(['name' => 'Fillet', 'unit' => 'kg', 'kind' => 'goods']),
            Item::query()->create(['name' => 'Tuna', 'unit' => 'kg', 'kind' => 'goods']),
        ]);
        $avg = fn (Item $item) => $this->in(fn () => [(string) Item::query()->findOrFail($item->id)->stock_qty, (string) Item::query()->findOrFail($item->id)->avg_cost]);

        // A batch into an item that had nothing, then undone: no cost is left behind
        $this->in(fn () => app(StockService::class)->opening($fish, 10000, 300000, today()));
        $batch = $this->in(fn () => app(ProcessingService::class)->post(today(), [['item' => $fish, 'quantity' => 3333]], [['item' => $fillet, 'quantity' => 2111]]));
        $this->assertNotSame('0.0000', $avg($fillet)[1]);
        $this->in(fn () => app(ProcessingService::class)->void($batch));
        $this->assertSame(['0.000', '0.0000'], $avg($fillet));
        $this->assertSame(['10.000', '30.0000'], $avg($fish));

        // Bought at 40.00 and all sold; bought again at 60.00 and that purchase voided: back to 40.00
        $this->in(fn () => app(StockService::class)->opening($tuna, 10000, 400000, today()));
        $this->in(fn () => app(DocService::class)->sale($this->customer, today(), [['item_id' => $tuna->id, 'quantity' => 10000, 'unit_price' => 5000]]));
        $again = $this->in(fn () => app(DocService::class)->purchase($this->supplier, today(), [['item_id' => $tuna->id, 'quantity' => 5000, 'unit_price' => 6000]]));
        $this->assertSame(['5.000', '60.0000'], $avg($tuna));
        $this->in(fn () => app(DocService::class)->void($again, 'Wrong supplier'));
        $this->assertSame(['0.000', '40.0000'], $avg($tuna));
        $this->assertBooksRight();
    }

    // Money, Expenses: no Undo on the expense of a settled trip (the click would be refused)
    public function test_the_expenses_page_offers_no_undo_on_a_settled_trips_expense(): void
    {
        $trips = app(TripService::class);
        [$trip, $expense] = $this->in(function () use ($trips) {
            $boat = Asset::query()->create(['name' => 'Dhoni Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 1, 'captain' => 1, 'crew' => 1]]);
            $crew = Party::query()->create(['name' => 'Hassan', 'is_worker' => true]);
            $tuna = Item::query()->create(['name' => 'Skipjack', 'unit' => 'kg', 'kind' => 'goods']);
            $trip = $trips->start($boat, 'Trip 1', today(), [$crew->id => 'crew']);
            $trips->output($trip, $tuna, '', 1000, 50000, 'stock');

            return [$trip, $trips->expense($trip, app(Books::class)->account('expense.fuel'), 5000, today(), app(Books::class)->account('cash'))];
        });
        $undo = route('seller.business.expenses.void', $expense->id);
        $this->actingAs($this->shop)->get(route('seller.business.expenses.index'))->assertOk()->assertSee($undo);
        $this->in(fn () => $trips->settle($trip));
        $this->actingAs($this->shop)->get(route('seller.business.expenses.index'))->assertOk()->assertDontSee($undo);
        $this->assertBooksRight();
    }

    // Account links: after the shop unlinks someone, a link sent before stops working
    public function test_an_old_account_link_stops_working_after_an_unlink(): void
    {
        $person = User::factory()->create(['name' => 'Hassan Ali']);
        $stranger = User::factory()->create(['name' => 'Someone Else']);
        $worker = $this->in(fn () => Party::query()->create(['name' => 'Hassan', 'is_worker' => true]));
        $this->actingAs($this->shop)->post(route('seller.business.people.account-link', $worker->id))->assertSessionHas('account_link');
        $old = (string) session('account_link');
        $this->actingAs($person)->post($old)->assertRedirect(route('account.business'));
        $this->actingAs($this->shop)->post(route('seller.business.people.account-unlink', $worker->id))->assertSessionHasNoErrors();

        // The old link, by the person or anyone it was forwarded to: dead
        foreach ([$person, $stranger] as $user) {
            $this->actingAs($user)->get($old)->assertOk()->assertSee('This link no longer works')->assertDontSee('Link my account');
            $this->actingAs($user)->post($old)->assertSessionHasErrors('link');
        }
        $this->assertNull($this->in(fn () => Party::query()->findOrFail($worker->id)->user_id));

        // A link made after the unlink works, once
        $this->actingAs($this->shop)->post(route('seller.business.people.account-link', $worker->id))->assertSessionHas('account_link');
        $new = (string) session('account_link');
        $this->actingAs($person)->get($new)->assertOk()->assertSee('Link my account');
        $this->actingAs($person)->post($new)->assertRedirect(route('account.business'));
        $this->assertSame($person->id, $this->in(fn () => (int) Party::query()->findOrFail($worker->id)->user_id));
        $this->actingAs($person)->post($new)->assertRedirect(route('account.business')); // pressed again: nothing changes
        $this->actingAs($stranger)->post($new)->assertSessionHasErrors('link');
        $this->assertBooksRight();
    }

    // Review of p4-F6: iruali's automatic payout has no Undo on its person's page either (the online invoice hides it)
    public function test_irualis_payout_cannot_be_undone_from_its_persons_page(): void
    {
        Notification::fake();
        $this->shop->forceFill(['commission_rate' => 10])->save();
        $pack = Product::factory()->create(['seller_id' => $this->shop->id, 'price' => 120, 'stock_quantity' => 50]);
        $this->in(function () use ($pack) {
            $fish = Item::query()->create(['name' => 'Reef fish', 'unit' => 'kg', 'kind' => 'goods']);
            app(StockService::class)->opening($fish, 10000, 400000, today());
            ItemListing::query()->create(['item_id' => $fish->id, 'product_id' => $pack->id, 'units' => '2.000']);
            app(StockService::class)->adjust($fish, 1, 'Sync', today()); // any move sets the listing
        });
        $buyer = User::factory()->create();
        $cart = Cart::factory()->create(['user_id' => $buyer->id, 'status' => 'active']);
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $pack->id, 'quantity' => 1, 'price' => 120]);
        $order = app(OrderService::class)->createOrderFromCart($buyer, [
            'shipping_address' => 'M. Blue House', 'shipping_city' => 'Hithadhoo', 'shipping_state' => 'Addu',
            'shipping_zip' => '19020', 'shipping_country' => 'Maldives', 'shipping_phone' => '7771234', 'payment_method' => 'bml',
        ], $cart)['order'];
        app(\App\Services\PaymentService::class)->confirm($order->fresh());
        $part = SellerOrder::query()->where('order_id', $order->id)->sole();
        $payout = SellerPayout::create(['seller_id' => $this->shop->id, 'amount' => 108, 'status' => 'paid', 'paid_at' => now()]);
        $part->forceFill(['payout_id' => $payout->id])->save();
        PayoutPaid::dispatch((int) $payout->id);
        [$iruali, $received, $online] = $this->in(fn () => [
            Party::query()->where('system_key', Party::ONLINE_SALES)->sole(),
            Payment::query()->where('reference', 'Payout #'.$payout->id)->sole(),
            Doc::query()->where('source_type', 'seller_order')->sole(),
        ]);
        $this->assertSame(10800, $this->in(fn () => app(Books::class)->balance('bank')));

        $undo = route('seller.business.customer-payments.void', $received->id);
        $this->actingAs($this->shop)->get(route('seller.business.invoices.show', $online->id))->assertOk()->assertDontSee($undo);
        $this->actingAs($this->shop)->get(route('seller.business.people.show', $iruali->id))->assertOk()->assertSee('MVR 108.00')->assertDontSee($undo);
        // Posted by hand all the same: refused, and the money that reached the bank stays
        $this->actingAs($this->shop)->from(route('seller.business.people.show', $iruali->id))->post($undo)->assertSessionHasErrors('void');
        $this->assertNull($this->in(fn () => Payment::query()->findOrFail($received->id)->voided_at));
        $this->assertSame(0, $this->in(fn () => app(Books::class)->partyBalance($iruali)));
        $this->assertSame(10800, $this->in(fn () => app(Books::class)->balance('bank')));
        $this->assertSame('108.00', $this->in(fn () => (string) Doc::query()->findOrFail($online->id)->paid));
        // Nor as a supplier payment
        $paidOut = $this->in(fn () => app(PaymentService::class)->record($iruali, 'out', 500, today(), $this->account('cash')));
        $this->actingAs($this->shop)->from(route('seller.business.people.show', $iruali->id))->post(route('seller.business.supplier-payments.void', $paidOut->id))->assertSessionHasErrors('void');
        $this->assertNull($this->in(fn () => Payment::query()->findOrFail($paidOut->id)->voided_at));
        $this->assertBooksRight();
    }

    // Review of p4-F6: a payment still holding credit can be undone from the person's page however old it is
    public function test_a_payment_holding_credit_is_listed_on_the_persons_page_however_old(): void
    {
        $cash = $this->account('cash');
        $invoices = [];
        for ($days = 31; $days >= 1; $days--) { // a regular customer pays each invoice as it is issued
            $invoices[] = $this->in(fn () => app(DocService::class)->sale($this->customer, today()->subDays($days), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 10000]], null, null, ['paid' => 10000, 'account' => $cash]));
        }
        $first = $this->in(fn () => Payment::query()->whereHas('docs', fn ($q) => $q->where('doc_id', $invoices[0]->id))->sole());
        // The oldest turns out to be a mistake: its payment is now credit
        $this->in(fn () => app(DocService::class)->void($invoices[0], 'Sent by mistake'));
        $this->assertSame(-10000, $this->in(fn () => app(Books::class)->partyBalance($this->customer)));

        $undo = route('seller.business.customer-payments.void', $first->id);
        $newest = route('seller.business.customer-payments.void', $this->in(fn () => Payment::query()->whereHas('docs', fn ($q) => $q->where('doc_id', $invoices[30]->id))->sole())->id);
        $this->actingAs($this->shop)->get(route('seller.business.people.show', $this->customer))->assertOk()
            ->assertSee($undo)->assertSee('MVR 100.00 of it is still credit')->assertSee($newest);
        $this->actingAs($this->shop)->from(route('seller.business.people.show', $this->customer))->post($undo)->assertSessionHasNoErrors();
        $this->assertSame(0, $this->in(fn () => app(Books::class)->partyBalance($this->customer)));
        $this->actingAs($this->shop)->get(route('seller.business.people.show', $this->customer))->assertOk()->assertDontSee($undo);
        $this->assertBooksRight();
    }
}
