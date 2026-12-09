<?php

namespace Tests\Feature\Business;

use App\Business\Models\Account;
use App\Business\Models\Entry;
use App\Business\Models\EntryLine;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Support\BusinessContext;
use App\Models\ErrorEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * A shop's books (docs/BUSINESS_TOOLS_BUILD.md, part 2): an entry balances or is refused; it is undone
 * by a reversing entry, never changed; closed days refuse both; a person's statement adds up; one
 * shop's books never touch another's; business:check proves it.
 */
class BooksTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Books $books;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        $this->books = app(Books::class);
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'fishing']);
        $this->books->ensureAccounts();
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_starting_accounts_follow_the_kind_of_business(): void
    {
        $keys = Account::query()->pluck('key')->all();
        foreach (['cash', 'bank', 'receivable', 'stock', 'payable', 'gst_sales', 'gst_purchases', 'wages_owed', 'shares_owed', 'owner', 'sales', 'cogs', 'stock_change', 'shares', 'expense.wages', 'expense.fuel', 'expense.ice', 'expense.bait'] as $key) {
            $this->assertContains($key, $keys);
        }
        $count = Account::query()->count();
        $this->books->ensureAccounts();
        $this->assertSame($count, Account::query()->count(), 'made once');
        $this->assertTrue($this->books->account('cash')->is_money);
    }

    public function test_an_entry_balances_or_is_refused(): void
    {
        $boat = Party::query()->create(['name' => 'Ali Boat', 'is_supplier' => true]);
        $entry = $this->books->post('2027-03-01', 'Bought skipjack', [
            ['account' => 'expense.fuel', 'debit' => '1250.50'],
            ['account' => 'payable', 'party' => $boat, 'credit' => 125050],
        ]);
        $this->assertSame(2, $entry->lines->count());
        $this->assertSame(125050, $this->books->balance('expense.fuel'));
        $this->assertSame(-125050, $this->books->partyBalance($boat), 'the shop owes the boat');

        $refused = [
            'not balanced' => [['account' => 'cash', 'debit' => 100], ['account' => 'owner', 'credit' => 99]],
            'one line' => [['account' => 'cash', 'debit' => 100]],
            'both sides' => [['account' => 'cash', 'debit' => 100, 'credit' => 100], ['account' => 'owner', 'credit' => 0]],
            'zero' => [['account' => 'cash', 'debit' => 0], ['account' => 'owner', 'credit' => 0]],
            'negative' => [['account' => 'cash', 'debit' => -100], ['account' => 'owner', 'credit' => -100]],
            'no such account' => [['account' => 'nonsense', 'debit' => 100], ['account' => 'owner', 'credit' => 100]],
        ];
        foreach ($refused as $why => $lines) {
            try {
                $this->books->post('2027-03-02', $why, $lines);
                $this->fail("'{$why}' should be refused");
            } catch (BooksException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(1, Entry::query()->count(), 'nothing half-written');
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_an_entry_is_undone_by_its_opposite_once(): void
    {
        $entry = $this->books->post('2027-03-01', 'Owner put money in', [['account' => 'bank', 'debit' => 500000], ['account' => 'owner', 'credit' => 500000]]);
        $reversal = $this->books->reverse($entry);
        $this->assertSame(0, $this->books->balance('bank'));
        $this->assertSame($entry->id, $reversal->reverses_id);
        $this->assertSame($reversal->id, $entry->fresh()->reversed_by_id);
        $this->assertSame('2027-03-01', $reversal->date->toDateString());
        $this->assertThrows(fn () => $this->books->reverse($entry->fresh()), BooksException::class);
        $this->assertThrows(fn () => $this->books->reverse($reversal), BooksException::class);
        $this->assertSame(2, Entry::query()->count());
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_closed_days_refuse_posting_and_undoing(): void
    {
        $march = $this->books->post('2027-02-27', 'February sale', [['account' => 'cash', 'debit' => 1000], ['account' => 'sales', 'credit' => 1000]]);
        $this->books->closeThrough('2027-02-28');
        $this->assertTrue($this->books->isClosed('2027-02-28'));
        $this->assertFalse($this->books->isClosed('2027-03-01'));

        $this->assertThrows(fn () => $this->books->post('2027-02-28', 'Late', [['account' => 'cash', 'debit' => 1], ['account' => 'sales', 'credit' => 1]]), BooksException::class);
        $this->assertThrows(fn () => $this->books->reverse($march), BooksException::class);
        $this->books->post('2027-03-01', 'March', [['account' => 'cash', 'debit' => 1], ['account' => 'sales', 'credit' => 1]]);

        // Never closed through a later day than today, nor moved back
        $this->assertThrows(fn () => $this->books->closeThrough('2027-04-01'), BooksException::class);
        $this->assertThrows(fn () => $this->books->closeThrough('2027-01-31'), BooksException::class);
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_a_statement_adds_up(): void
    {
        $customer = Party::query()->create(['name' => 'Resort Kitchen', 'is_customer' => true]);
        $this->books->post('2027-01-20', 'Opening', [['account' => 'receivable', 'party' => $customer, 'debit' => 30000], ['account' => 'owner', 'credit' => 30000]]);
        $this->books->post('2027-03-02', 'Invoice 1', [['account' => 'receivable', 'party' => $customer, 'debit' => 125000], ['account' => 'sales', 'credit' => 125000]]);
        $this->books->post('2027-03-05', 'Paid', [['account' => 'bank', 'debit' => 100000], ['account' => 'receivable', 'party' => $customer, 'credit' => 100000]]);
        $this->books->post('2027-03-20', 'Invoice 2 (after the period)', [['account' => 'receivable', 'party' => $customer, 'debit' => 5000], ['account' => 'sales', 'credit' => 5000]]);

        $statement = $this->books->statement($customer, '2027-03-01', '2027-03-15');
        $this->assertSame(30000, $statement['opening']);
        $this->assertSame([155000, 55000], array_column($statement['rows'], 'balance'));
        $this->assertSame(55000, $statement['closing']);
        $this->assertSame($statement['opening'] + array_sum(array_column($statement['rows'], 'debit')) - array_sum(array_column($statement['rows'], 'credit')), $statement['closing']);
        $this->assertSame(60000, $this->books->partyBalance($customer));
        $this->assertSame(55000, $this->books->partyBalance($customer, '2027-03-15'));
        $this->assertSame(-125000, $this->books->balance('sales', null, '2027-03-15'), 'sales are credits; the 20 March invoice is after that day');
        $this->assertSame(-5000, $this->books->balance('sales', '2027-03-16'));
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_one_shops_books_never_touch_anothers(): void
    {
        $mine = Party::query()->create(['name' => 'My supplier', 'is_supplier' => true]);
        $myCash = $this->books->account('cash');
        $this->books->post('2027-03-01', 'Mine', [['account' => 'cash', 'debit' => 700], ['account' => 'owner', 'credit' => 700]]);

        $other = $this->staffedShop('Reef Traders');
        BusinessContext::for($other, function () use ($mine, $myCash) {
            Setting::query()->create(['kind' => 'shop']);
            $this->books->ensureAccounts();
            $this->assertSame(0, $this->books->balance('cash'), 'its own cash account, empty');
            // The other shop's account or person cannot be used, even holding the record
            $this->assertThrows(fn () => $this->books->post('2027-03-01', 'Sneaky', [['account' => $myCash, 'debit' => 1], ['account' => 'owner', 'credit' => 1]]), BooksException::class);
            $this->assertThrows(fn () => $this->books->post('2027-03-01', 'Sneaky', [['account' => 'receivable', 'party' => $mine, 'debit' => 1], ['account' => 'owner', 'credit' => 1]]), BooksException::class);
            $this->assertSame(0, Entry::query()->count());
            $this->assertNull(Party::query()->find($mine->id));
        });
        $this->assertSame(700, $this->books->balance('cash'));
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_business_check_proves_the_books_and_reports_a_shop_that_does_not_add_up(): void
    {
        $this->books->post('2027-03-01', 'Fine', [['account' => 'cash', 'debit' => 700], ['account' => 'owner', 'credit' => 700]]);
        BusinessContext::clear();
        $this->artisan('business:check')->expectsOutputToContain('all good')->assertSuccessful();

        // A line changed behind the books' back (as a broken import might): found and reported
        $line = BusinessContext::for($this->shop, fn () => EntryLine::query()->where('debit', '>', 0)->firstOrFail());
        DB::table('biz_entry_lines')->where('id', $line->id)->update(['debit' => '7.01']);
        $this->artisan('business:check')->expectsOutputToContain('Entries that do not balance')->assertFailed();
        $this->assertSame(1, ErrorEvent::count());

        // Stock in the books with no stock moves to match (until part 3 adds them) is a problem too
        DB::table('biz_entry_lines')->where('id', $line->id)->update(['debit' => '7.00']);
        BusinessContext::for($this->shop, fn () => $this->books->post('2027-03-02', 'Stock out of nowhere', [['account' => 'stock', 'debit' => 100], ['account' => 'owner', 'credit' => 100]]));
        $this->artisan('business:check', ['shop' => $this->shop->id])->expectsOutputToContain('stock account')->assertFailed();
    }
}
