<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Doc;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Balances;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\DocService;
use App\Business\Services\MoneyService;
use App\Business\Services\StockService;
use App\Business\Services\WorkerService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Fixes from the full recheck of Business tools: voids that keep stock values sensible, documents
 * that belong to another record, and "what I owe" counting only what is owed to suppliers.
 */
class RecheckCoreTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Books $books;

    protected DocService $docs;

    protected Party $supplier;

    protected Item $tuna;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['stock', 'buying', 'selling', 'money', 'staff'] as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'fishing']);
        $this->books = app(Books::class);
        $this->books->ensureAccounts();
        $this->docs = app(DocService::class);
        $this->supplier = Party::query()->create(['name' => 'Ali Boat', 'is_supplier' => true]);
        $this->tuna = Item::query()->create(['name' => 'Tuna', 'unit' => 'kg', 'kind' => 'stock']);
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

    protected function buy(int $kg, int $laariPerKg): Doc
    {
        return $this->docs->purchase($this->supplier, today(), [['item_id' => $this->tuna->id, 'quantity' => $kg * 1000, 'unit_price' => $laariPerKg, 'gst' => false]]);
    }

    /** @return array{qty: int, value: int, avg: int} */
    protected function level(): array
    {
        $item = Item::query()->findOrFail($this->tuna->id);

        return ['qty' => Num::toInt((string) $item->stock_qty, Num::QUANTITY), 'value' => Num::toInt((string) $item->stock_value, Num::MONEY), 'avg' => Num::toInt((string) $item->avg_cost, Num::COST)];
    }

    public function test_voiding_a_purchase_after_cheaper_stock_went_out_empties_the_item_and_books_the_gain(): void
    {
        $this->buy(10, 1000);
        $dear = $this->buy(10, 2000);
        app(StockService::class)->waste($this->tuna, 10000, 'Spoilt', today()); // out at the average 15.00

        $this->docs->void($dear, 'Wrong supplier');

        $this->assertSame(['qty' => 0, 'value' => 0], array_slice($this->level(), 0, 2), 'Nothing left, and no value left over or below zero');
        // Only 10 kg at 10.00 were really bought, so the 15.00 a kg written off was 50.00 too much
        $this->assertSame(-5000, $this->books->balance('stock_change') - 15000);
        $this->assertSame(0, $this->books->partyBalanceIn('payable', $this->supplier) + 10000);
        $this->assertBooksRight();
    }

    public function test_voiding_a_purchase_that_would_leave_value_with_no_stock_books_the_rest_as_a_loss(): void
    {
        $cheap = $this->docs->purchase($this->supplier, today(), [['item_id' => $this->tuna->id, 'quantity' => 3000, 'unit_price' => 333, 'gst' => false]]); // 9.99
        $this->docs->purchase($this->supplier, today(), [['item_id' => $this->tuna->id, 'quantity' => 3000, 'unit_price' => 667, 'gst' => false]]); // 20.01
        app(StockService::class)->waste($this->tuna, 3000, 'Spoilt', today()); // 15.00 out

        $this->docs->void($cheap, 'Typed twice');

        $this->assertSame(['qty' => 0, 'value' => 0], array_slice($this->level(), 0, 2));
        $this->assertSame(1500 + 501, $this->books->balance('stock_change'), 'The 5.01 left over is a further loss');
        $this->assertBooksRight();
    }

    public function test_voiding_a_purchase_never_leaves_stock_with_a_value_below_zero(): void
    {
        $dear = $this->buy(2, 1500); // 30.00
        $this->buy(4, 100); // 4.00
        app(StockService::class)->waste($this->tuna, 3000, 'Spoilt', today());

        $this->docs->void($dear, 'Wrong price');

        $level = $this->level();
        $this->assertSame(1000, $level['qty']);
        $this->assertGreaterThanOrEqual(0, $level['value']);
        $this->assertGreaterThanOrEqual(0, $level['avg']);
        $this->assertBooksRight();
    }

    public function test_a_plain_purchase_void_still_takes_the_stock_out_at_what_it_cost(): void
    {
        $this->buy(10, 1000);
        $second = $this->buy(5, 2000);

        $this->docs->void($second, 'Wrong supplier');

        $this->assertSame(['qty' => 10000, 'value' => 10000], array_slice($this->level(), 0, 2));
        $this->assertSame(0, $this->books->balance('stock_change'));
        $this->assertBooksRight();
    }

    public function test_a_purchase_made_by_an_expense_is_undone_from_expenses_not_from_purchases(): void
    {
        $expense = app(MoneyService::class)->expense($this->books->account('expense.fuel'), 20000, today(), null, $this->supplier, false, 'Diesel');
        $doc = Doc::query()->findOrFail($expense->doc_id);

        $this->actingAs($this->shop)->post(route('seller.business.purchases.void', $doc), ['reason' => 'Wrong'])
            ->assertSessionHasErrors();
        BusinessContext::set($this->shop); // the request clears it when it ends
        $this->assertSame('posted', $doc->fresh()->status);

        try {
            $this->docs->void($doc->fresh(), 'Wrong');
            $this->fail('A document made by an expense is not voided on its own');
        } catch (BooksException) {
        }

        app(MoneyService::class)->voidExpense($expense);
        $this->assertNotNull(Expense::query()->findOrFail($expense->id)->voided_at);
        $this->assertSame('void', $doc->fresh()->status);
        $this->assertBooksRight();
    }

    public function test_what_i_owe_counts_only_what_is_owed_to_suppliers(): void
    {
        // A supplier who is also a worker: their wages are not owed to a supplier
        $moosa = Party::query()->create(['name' => 'Moosa', 'is_supplier' => true, 'is_worker' => true]);
        $this->docs->purchase($moosa, today(), [['description' => 'Bait', 'quantity' => 1000, 'unit_price' => 100000, 'gst' => false]]);
        app(WorkerService::class)->entry($moosa, 'wage', 50000, today(), 'March');
        // A supplier holding credit
        $credit = Party::query()->create(['name' => 'Credit Co', 'is_supplier' => true]);
        $this->docs->purchase($credit, today(), [['description' => 'Nets', 'quantity' => 1000, 'unit_price' => 10000, 'gst' => false]]);
        app(\App\Business\Services\PaymentService::class)->record($credit, 'out', 30000, today(), $this->books->account('cash'));
        // A supplier who is also a customer
        $both = Party::query()->create(['name' => 'Both Ways', 'is_supplier' => true, 'is_customer' => true]);
        $this->docs->purchase($both, today(), [['description' => 'Ice', 'quantity' => 1000, 'unit_price' => 100000, 'gst' => false]]);
        $this->docs->sale($both, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 30000, 'gst' => false]]);

        $owed = app(Balances::class)->owedToSuppliers()->mapWithKeys(fn (array $row) => [$row['party']->name => $row['owed']]);

        $this->assertSame(100000, $owed['Moosa'], 'Wages are not added to what is owed for the bait');
        $this->assertSame(100000, $owed['Both Ways'], 'What they owe me is not netted off');
        $this->assertArrayNotHasKey('Credit Co', $owed->all());
        $credits = app(Balances::class)->supplierCredits()->sum('credit');
        $this->assertSame(-$this->books->balance('payable'), $owed->sum() - $credits, 'What I owe less credit with suppliers equals the books');

        $this->actingAs($this->shop)->get(route('seller.business.supplier-payments.create', ['party' => $moosa->id]))->assertOk()->assertSee('1,000.00');
        $this->actingAs($this->shop)->get(route('seller.business.owe'))->assertOk()->assertSee('data-owe-credit="20000"', false);
        BusinessContext::set($this->shop);
        $this->assertBooksRight();
    }

    public function test_the_credit_limit_counts_only_what_the_customer_owes_on_invoices(): void
    {
        $customer = Party::query()->create(['name' => 'Resort', 'is_customer' => true, 'is_supplier' => true, 'credit_limit' => '1000.00']);
        // The shop owes them 900.00 for a purchase: that does not make room on their credit
        $this->docs->purchase($customer, today(), [['description' => 'Coconuts', 'quantity' => 1000, 'unit_price' => 90000, 'gst' => false]]);

        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));

        $this->expectException(\App\Business\Services\CreditLimitException::class);
        $this->docs->sale($customer, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 150000, 'gst' => false]]);
    }

    public function test_an_item_without_gst_is_not_charged_gst_when_the_line_does_not_say(): void
    {
        \App\Models\ShopTaxProfile::query()->create(['user_id' => $this->shop->id, 'gst_registered' => true, 'tin' => '1012345GST501', 'registered_name' => 'Catch N Go Pvt Ltd', 'business_address' => 'Malé']);
        $fresh = Item::query()->create(['name' => 'Fresh reef fish', 'unit' => 'kg', 'kind' => 'stock', 'gst_applies' => false]);
        $ice = Item::query()->create(['name' => 'Ice', 'unit' => 'kg', 'kind' => 'stock', 'gst_applies' => true]);

        $doc = $this->docs->purchase($this->supplier, today(), [
            ['item_id' => $fresh->id, 'quantity' => 1000, 'unit_price' => 10000],
            ['item_id' => $ice->id, 'quantity' => 1000, 'unit_price' => 10000],
        ]);

        $this->assertSame('8.00', (string) $doc->gst, 'Only the item that has GST is charged it');
        $this->assertBooksRight();
    }

    public function test_a_shop_not_registered_for_gst_sees_no_gst_wording(): void
    {
        $customer = Party::query()->create(['name' => 'Resort', 'is_customer' => true]);
        $doc = $this->docs->sale($customer, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 10000]]);

        $this->actingAs($this->shop)->get(route('seller.business.invoices.create'))->assertOk()->assertDontSee('before GST');
        $this->actingAs($this->shop)->get(route('seller.business.purchases.create'))->assertOk()->assertDontSee('before GST');
        $this->actingAs($this->shop)->get(route('seller.business.invoices.show', $doc))->assertOk()->assertDontSee('before GST');
        $this->actingAs($this->shop)->get(route('seller.business.items.create'))->assertOk()->assertDontSee('GST applies');
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_an_unticked_gst_box_stays_unticked_after_a_form_error(): void
    {
        \App\Models\ShopTaxProfile::query()->create(['user_id' => $this->shop->id, 'gst_registered' => true, 'tin' => '1012345GST501', 'registered_name' => 'Catch N Go Pvt Ltd', 'business_address' => 'Malé']);
        $customer = Party::query()->create(['name' => 'Resort', 'is_customer' => true, 'credit_limit' => '10.00']);

        $this->actingAs($this->shop)->from(route('seller.business.invoices.create'))->post(route('seller.business.invoices.store'), [
            'party_id' => $customer->id, 'date' => today()->toDateString(),
            'lines' => [['description' => 'Zero-rated fish', 'quantity' => '1', 'unit_price' => '500']],
        ])->assertSessionHasErrors('over_limit');

        $page = $this->actingAs($this->shop)->get(route('seller.business.invoices.create'))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/name="lines\[0\]\[gst\]" value="1"\s+checked/', $page);
        $this->assertMatchesRegularExpression('/name="lines\[1\]\[gst\]" value="1"\s+checked/', $page, 'An empty row still starts ticked');
    }

    public function test_a_count_posts_exactly_the_differences_the_seller_reviewed(): void
    {
        $stock = app(StockService::class);
        $stock->opening($this->tuna, 30000, 20000, today());
        $count = $stock->startCount(today());
        $line = $count->lines()->where('item_id', $this->tuna->id)->firstOrFail();
        $stock->waste($this->tuna, 5000, 'Sold off the books', today()); // something moves during the count

        $this->actingAs($this->shop)->put(route('seller.business.counts.update', $count->id), ['counted' => [$line->id => '28'], 'review' => '1'])
            ->assertRedirect()->assertSessionHas('moved');
        $page = $this->actingAs($this->shop)->get(route('seller.business.counts.show', ['count' => $count->id, 'review' => 1]))->assertOk();
        $page->assertSee('data-difference="3000"', false); // books now say 25, counted 28

        $this->actingAs($this->shop)->post(route('seller.business.counts.post', $count->id))->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertSame(28000, $this->level()['qty'], 'The +3 that was reviewed is what was posted');
        $this->assertBooksRight();
    }

    public function test_a_count_is_not_posted_when_stock_moved_after_the_review(): void
    {
        $stock = app(StockService::class);
        $stock->opening($this->tuna, 30000, 20000, today());
        $count = $stock->startCount(today());
        $line = $count->lines()->where('item_id', $this->tuna->id)->firstOrFail();
        $line->forceFill(['counted' => '28.000'])->save();
        $stock->reviewCount($count);
        $stock->waste($this->tuna, 1000, 'Spoilt', today());

        try {
            $stock->postCount($count);
            $this->fail('Stock moved since the review: the count is reviewed again first');
        } catch (BooksException $e) {
            $this->assertStringContainsString('Tuna', $e->getMessage());
        }
        $this->assertSame(29000, $this->level()['qty']);
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_the_anonymiser_takes_peoples_names_out_of_the_books(): void
    {
        $aminath = Party::query()->create(['name' => 'Aminath Realname', 'is_customer' => true]);
        $this->docs->sale($aminath, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 10000]]);
        $this->assertTrue(\Illuminate\Support\Facades\DB::table('biz_entries')->where('description', 'like', '%Aminath%')->exists());
        BusinessContext::clear();

        $this->artisan('iruali:anonymise', ['--force' => true])->assertSuccessful();

        // The real surname is gone (the made-up names that replace people's can be Aminath too)
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('biz_entries')->where('description', 'like', '%Realname%')->exists());
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('biz_parties')->where('name', 'like', '%Realname%')->exists());
        $this->assertFalse(\Illuminate\Support\Facades\DB::table('biz_docs')->where('issued_details', 'like', '%Realname%')->exists(), 'The frozen invoice details name the buyer too');
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_numbers_in_exponent_form_or_too_large_give_a_form_error_not_a_server_error(): void
    {
        app(StockService::class)->opening($this->tuna, 10000, 10000, today());

        $this->actingAs($this->shop)->post(route('seller.business.items.adjust', $this->tuna->id), ['direction' => 'remove', 'quantity' => '1e0', 'reason' => 'Spoilt', 'date' => today()->toDateString()])
            ->assertRedirect()->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertSame(9000, $this->level()['qty'], '1e0 is read as 1');

        $this->actingAs($this->shop)->post(route('seller.business.purchases.store'), [
            'party_id' => $this->supplier->id, 'date' => today()->toDateString(),
            'lines' => [['description' => 'Everything', 'quantity' => '99999999', 'unit_price' => '99999999']],
        ])->assertRedirect()->assertSessionHasErrors();
        BusinessContext::set($this->shop);

        $big = Item::query()->create(['name' => 'Gold', 'unit' => 'kg', 'kind' => 'stock']);
        $this->actingAs($this->shop)->post(route('seller.business.items.opening', $big->id), ['quantity' => '1000000', 'unit_cost' => '20000000', 'date' => today()->toDateString()])
            ->assertRedirect()->assertSessionHasErrors();
        BusinessContext::set($this->shop);
        $this->assertSame(0, Doc::query()->count());
        $this->assertBooksRight();
    }

    public function test_opening_stock_adjustments_and_waste_can_be_undone_once(): void
    {
        $stock = app(StockService::class);
        $stock->opening($this->tuna, 10000, 20000, today()); // 10 kg at 20.00
        $stock->waste($this->tuna, 2000, 'Spoilt', today());
        $waste = \App\Business\Models\StockMove::query()->where('kind', 'waste')->firstOrFail();

        $this->actingAs($this->shop)->post(route('seller.business.items.undo', $waste->id))->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertSame(['qty' => 10000, 'value' => 2000], array_slice($this->level(), 0, 2));
        $this->assertSame(0, $this->books->balance('stock_change'));

        $this->actingAs($this->shop)->post(route('seller.business.items.undo', $waste->id))->assertSessionHasErrors('stock');
        BusinessContext::set($this->shop);

        $opening = \App\Business\Models\StockMove::query()->where('kind', 'opening')->firstOrFail();
        $stock->undoMove($opening);
        $this->assertSame(['qty' => 0, 'value' => 0], array_slice($this->level(), 0, 2));
        $this->assertSame(0, $this->books->balance('owner'));
        $this->actingAs($this->shop)->get(route('seller.business.items.show', $this->tuna->id))->assertOk()->assertSee('Undone')->assertSee('data-opening-stock', false);
        BusinessContext::set($this->shop);
        $this->assertBooksRight();
    }

    public function test_opening_stock_is_entered_once(): void
    {
        $stock = app(StockService::class);
        $stock->opening($this->tuna, 10000, 20000, today());

        $this->actingAs($this->shop)->post(route('seller.business.items.opening', $this->tuna->id), ['quantity' => '10', 'unit_cost' => '20', 'date' => today()->toDateString()])
            ->assertSessionHasErrors('stock');
        BusinessContext::set($this->shop);
        $this->assertSame(10000, $this->level()['qty']);
        $this->assertBooksRight();
    }

    public function test_a_posted_count_can_be_undone(): void
    {
        $stock = app(StockService::class);
        $stock->opening($this->tuna, 30000, 20000, today());
        $count = $stock->startCount(today());
        $count->lines()->where('item_id', $this->tuna->id)->update(['counted' => '27.000']);
        $stock->postCount($count);
        $this->assertSame(27000, $this->level()['qty']);

        $this->actingAs($this->shop)->post(route('seller.business.counts.undo', $count->id))->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertSame(['qty' => 30000, 'value' => 6000], array_slice($this->level(), 0, 2));
        $this->assertSame('void', $count->fresh()->status);
        $this->assertSame(0, $this->books->balance('stock_change'));
        $this->assertBooksRight();
    }

    public function test_an_item_with_no_stock_can_be_archived_and_brought_back(): void
    {
        $this->actingAs($this->shop)->post(route('seller.business.items.archive', $this->tuna->id))->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertTrue((bool) Item::query()->findOrFail($this->tuna->id)->archived);
        $count = app(StockService::class)->startCount(today());
        $this->assertSame(0, $count->lines()->where('item_id', $this->tuna->id)->count(), 'An archived item is not in a new count');

        $this->actingAs($this->shop)->post(route('seller.business.items.archive', $this->tuna->id));
        BusinessContext::set($this->shop);
        $this->assertFalse((bool) Item::query()->findOrFail($this->tuna->id)->archived);

        app(StockService::class)->opening($this->tuna, 1000, 100, today());
        $this->actingAs($this->shop)->post(route('seller.business.items.archive', $this->tuna->id))->assertSessionHasErrors('stock');
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_stock_back_from_below_zero_is_valued_at_what_came_in(): void
    {
        $this->actingAs($this->shop)->post(route('seller.business.items.below-zero'), ['allow' => '1'])->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertTrue((bool) Setting::current()->allow_negative_stock);
        $stock = app(StockService::class);

        // 2 kg at 5.00, 5 kg out, 3 kg in at 6.00: nothing left, and no value left either
        $stock->opening($this->tuna, 2000, 50000, today());
        $stock->waste($this->tuna, 5000, 'Sold off the books', today());
        $this->docs->purchase($this->supplier, today(), [['item_id' => $this->tuna->id, 'quantity' => 3000, 'unit_price' => 600, 'gst' => false]]);
        $this->assertSame(['qty' => 0, 'value' => 0], array_slice($this->level(), 0, 2));

        // 1 kg at 10.00, 10 kg out, 11 kg in at 0.50: 2 kg worth 1.00, never below zero
        $stock->adjust($this->tuna, 1000, 'Found', today(), 100000);
        $stock->waste($this->tuna, 10000, 'Sold off the books', today());
        $this->docs->purchase($this->supplier, today(), [['item_id' => $this->tuna->id, 'quantity' => 11000, 'unit_price' => 50, 'gst' => false]]);
        $this->assertSame(['qty' => 2000, 'value' => 100, 'avg' => 5000], $this->level());
        $this->assertBooksRight();
    }

    public function test_only_the_owner_chooses_whether_stock_may_go_below_zero(): void
    {
        $this->asShopStaff($this->shop, 'storekeeper')->post(route('seller.business.items.below-zero'), ['allow' => '1'])->assertForbidden();
    }

    public function test_the_kind_of_business_is_picked_once(): void
    {
        $this->actingAs($this->shop)->post(route('seller.business.setup.store'), ['kind' => 'farming'])->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertSame('farming', Setting::current()->kind, 'Nothing posted yet: it can still change');

        $this->buy(1, 100);
        $this->actingAs($this->shop)->post(route('seller.business.setup.store'), ['kind' => 'shop'])->assertSessionHasErrors('kind');
        BusinessContext::set($this->shop);
        $this->assertSame('farming', Setting::current()->kind);
        $this->assertSame('bunch', Setting::current()->unitList()[2], "A farm's own starting units come first");
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_a_kinds_own_expense_name_wins(): void
    {
        $this->assertSame('Boat repairs', $this->books->expenseCategories()['repairs']);
    }

    public function test_a_purchase_is_a_draft_until_posted_and_posts_once(): void
    {
        $form = ['party_id' => $this->supplier->id, 'date' => today()->toDateString(), 'supplier_ref' => 'B-77', 'note' => 'Half done',
            'lines' => [['item_id' => $this->tuna->id, 'quantity' => '10', 'unit_price' => '25']]];

        $this->actingAs($this->shop)->post(route('seller.business.purchases.store'), $form + ['save_draft' => '1'])->assertRedirect(route('seller.business.purchases.index'));
        BusinessContext::set($this->shop);
        $draft = Doc::query()->where('kind', 'purchase')->sole();
        $this->assertSame('draft', $draft->status);
        $this->assertNull($draft->number);
        $this->assertSame(0, $this->level()['qty'], 'Nothing moves in stock for a draft');
        $this->assertSame(0, \App\Business\Models\Entry::query()->count(), 'Nothing is booked for a draft');

        // It opens again in the form, filled in, and saving again replaces its lines
        $this->actingAs($this->shop)->get(route('seller.business.purchases.show', $draft->id))->assertRedirect(route('seller.business.purchases.create', ['draft' => $draft->id]));
        $this->actingAs($this->shop)->get(route('seller.business.purchases.create', ['draft' => $draft->id]))->assertOk()
            ->assertSee('data-draft-note', false)->assertSee('value="B-77"', false)->assertSee('value="10"', false);
        $this->actingAs($this->shop)->get(route('seller.business.purchases.index'))->assertOk()->assertSee('data-draft-row', false);
        $form['lines'][0]['quantity'] = '12';
        $this->actingAs($this->shop)->post(route('seller.business.purchases.store'), $form + ['save_draft' => '1', 'draft_id' => $draft->id]);
        BusinessContext::set($this->shop);
        $this->assertSame('12.000', (string) $draft->lines()->sole()->quantity);

        // Posting it makes the real purchase with its number; the draft goes
        $this->actingAs($this->shop)->post(route('seller.business.purchases.store'), $form + ['draft_id' => $draft->id])->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $this->assertNull(Doc::query()->find($draft->id));
        $posted = Doc::query()->where('kind', 'purchase')->sole();
        $this->assertSame(['posted', 'P-000001'], [$posted->status, $posted->number]);
        $this->assertSame(12000, $this->level()['qty']);

        // The same draft sent again (a second press) is not posted again
        $this->actingAs($this->shop)->post(route('seller.business.purchases.store'), $form + ['draft_id' => $draft->id])->assertNotFound();
        BusinessContext::set($this->shop);
        $this->assertSame(1, Doc::query()->count());
        $this->assertBooksRight();
    }

    public function test_a_draft_invoice_is_never_printed_and_can_be_deleted(): void
    {
        $customer = Party::query()->create(['name' => 'Resort', 'is_customer' => true]);
        $this->actingAs($this->shop)->post(route('seller.business.invoices.store'), ['party_id' => $customer->id, 'date' => today()->toDateString(), 'save_draft' => '1',
            'lines' => [['description' => 'Fish', 'quantity' => '1', 'unit_price' => '100']]])->assertSessionHasNoErrors();
        BusinessContext::set($this->shop);
        $draft = Doc::query()->where('kind', 'sale')->sole();
        $this->assertSame('draft', $draft->status);

        $this->actingAs($this->shop)->get(route('seller.business.invoices.print', $draft->id))->assertNotFound();
        $this->actingAs($this->shop)->post(route('seller.business.invoices.void', $draft->id), ['reason' => 'x'])->assertSessionHasErrors();
        $this->actingAs($this->shop)->post(route('seller.business.invoices.drafts.destroy', $draft->id))->assertRedirect(route('seller.business.invoices.index'));
        BusinessContext::set($this->shop);
        $this->assertSame(0, Doc::query()->count());
        $this->assertBooksRight();
    }

    public function test_a_refused_post_keeps_the_draft(): void
    {
        $customer = Party::query()->create(['name' => 'Resort', 'is_customer' => true, 'credit_limit' => '10.00']);
        $draft = $this->docs->saveDraft('sale', $customer, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 50000]]);

        $this->actingAs($this->shop)->post(route('seller.business.invoices.store'), ['party_id' => $customer->id, 'date' => today()->toDateString(), 'draft_id' => $draft->id,
            'lines' => [['description' => 'Fish', 'quantity' => '1', 'unit_price' => '500']]])->assertSessionHasErrors('over_limit');
        BusinessContext::set($this->shop);
        $this->assertSame('draft', $draft->fresh()->status, 'Refused over the limit: still a draft to finish');
        $this->assertSame(1, Doc::query()->count());
        $this->assertBooksRight();
    }
}
