<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Asset;
use App\Business\Models\Doc;
use App\Business\Models\Entry;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Models\StockCount;
use App\Business\Models\StockMove;
use App\Business\Models\TripOutput;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\DocService;
use App\Business\Services\ProcessingService;
use App\Business\Services\StockService;
use App\Business\Services\TripService;
use App\Business\Support\BusinessContext;
use App\Business\Support\HelpGuide;
use App\Business\Support\Num;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Business tools → Stock, the final review. Every undo that takes stock back out at the value it came
 * in at keeps the stock account equal to the stock moves, also when some of that stock went out since
 * at a mixed average (a batch, a trip's catch line, opening stock, an adjustment, a count). Undoing a
 * move that brought an item back from below zero undoes its value correction too, so with nothing
 * moved since the item is back exactly as it was. Opening stock is the owner's or a manager's to undo;
 * a count entered on Telegram can be undone; a refused count undo says why on the count page.
 */
class FinalStockTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Books $books;

    protected StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['stock', 'selling', 'money', 'trips', 'processing'] as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'fishing']);
        $this->books = app(Books::class);
        $this->books->ensureAccounts();
        $this->stock = app(StockService::class);
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function item(string $name, array $attributes = []): Item
    {
        return Item::query()->create($attributes + ['name' => $name, 'unit' => 'kg', 'kind' => 'goods', 'sale_price' => '20.00']);
    }

    /** @return array{int, int} the item's quantity (thousandths) and value (laari) */
    protected function state(Item $item): array
    {
        $item->refresh();

        return [Num::toInt((string) $item->stock_qty, Num::QUANTITY), Num::toInt((string) $item->stock_value, Num::MONEY)];
    }

    /** A cash sale of $quantity thousandths at 20.00 a unit: the stock goes out at its share of the value. */
    protected function sell(Item $item, int $quantity): void
    {
        app(DocService::class)->sale(null, today(), [['item_id' => $item->id, 'quantity' => $quantity, 'unit_price' => 2000, 'gst' => false]], null, null, ['paid' => 0, 'account' => $this->books->account('cash')]);
    }

    protected function supplier(): Party
    {
        return Party::query()->firstOrCreate(['name' => 'Ali Ice Plant'], ['is_supplier' => true]);
    }

    protected function belowZero(): void
    {
        Setting::current()->forceFill(['allow_negative_stock' => true])->save();
    }

    protected function assertBooksRight(): void
    {
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    // ---- final-0: a batch undone after some of its output was sold -------------------------------------

    /**
     * Tuna 10 kg = 1,000.00 and loin 10 kg = 50.00. The batch makes 10 kg of loin from the tuna: loin is
     * 20 kg = 1,050.00. Selling $sold kg of loin takes its share at that mixed average. Undoing the batch
     * puts the tuna back at 1,000.00, but the loin can only go out at its share of what is left: the
     * difference is a stock gain, so the stock account still equals the moves.
     *
     * @return array{Item, Item}
     */
    protected function batchThenSell(int $sold): array
    {
        $tuna = $this->item('Whole tuna');
        $loin = $this->item('Tuna loin');
        $this->stock->opening($tuna, 10000, 1000000, today());
        $this->stock->opening($loin, 10000, 50000, today());
        $batch = app(ProcessingService::class)->post(today(), [['item' => $tuna, 'quantity' => 10000]], [['item' => $loin, 'quantity' => 10000]]);
        $this->assertSame([20000, 105000], $this->state($loin));
        $this->sell($loin, $sold);
        $this->assertBooksRight();

        app(ProcessingService::class)->void($batch);

        return [$tuna, $loin];
    }

    public function test_undoing_a_batch_after_all_the_loin_left_was_sold_keeps_the_books_right(): void
    {
        [$tuna, $loin] = $this->batchThenSell(10000); // 525.00 out: 10 kg = 525.00 left
        $this->assertSame([10000, 100000], $this->state($tuna));
        $this->assertSame([0, 0], $this->state($loin), 'The loin went out at its share (525.00), not the 1,000.00 it came in at');
        $this->assertSame(-47500, $this->books->balance('stock_change'), 'The 475.00 between them is a stock gain');
        $this->assertBooksRight();
    }

    public function test_undoing_a_batch_after_part_of_the_loin_was_sold_keeps_the_books_right(): void
    {
        [$tuna, $loin] = $this->batchThenSell(5000); // 262.50 out: 15 kg = 787.50 left
        $this->assertSame([10000, 100000], $this->state($tuna));
        $this->assertSame([5000, 26250], $this->state($loin), '10 kg of 15 went out at 525.00, less than the 1,000.00 it came in at');
        $this->assertSame(-47500, $this->books->balance('stock_change'));
        $this->assertBooksRight();
    }

    // ---- final-1: a trip's catch line removed after some of that fish was sold -------------------------

    /** @return array{TripService, \App\Business\Models\Trip, TripOutput, \App\Business\Models\Trip, TripOutput, Item} */
    protected function twoCatches(int $firstPrice, int $secondPrice): array
    {
        $trips = app(TripService::class);
        $boat = Asset::query()->create(['name' => 'Dhoni Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 1]]);
        $fish = $this->item('Skipjack');
        $first = $trips->start($boat, 'Trip 1', today());
        $second = $trips->start($boat, 'Trip 2', today());
        $one = $trips->output($first, $fish, '', 10000, $firstPrice, 'stock');
        $two = $trips->output($second, $fish, '', 10000, $secondPrice, 'stock');
        $this->assertBooksRight();

        return [$trips, $first, $one, $second, $two, $fish];
    }

    public function test_removing_a_catch_line_after_the_fish_was_sold_at_a_mixed_average_keeps_the_books_right(): void
    {
        // 10 kg at 10.00 and 10 kg at 5.00: 20 kg = 150.00; 10 kg sold takes 75.00
        [$trips, $first, $one, , , $fish] = $this->twoCatches(1000, 500);
        $this->sell($fish, 10000);
        $trips->voidOutput($first, $one);
        $this->assertSame([0, 0], $this->state($fish), 'Out at its share (75.00), not the 100.00 it came in at');
        $this->assertSame(-2500, $this->books->balance('stock_change'), 'The 25.00 between them is a stock gain: the 10 kg sold had cost 75.00 at the mixed average, 25.00 more than the second catch alone');
        $this->assertSame(-5000, $this->books->balance('trip_income'), 'Only the second catch is income now');
        $this->assertBooksRight();
    }

    public function test_removing_a_catch_line_with_some_fish_left_and_less_value_than_it_came_in_at_keeps_the_books_right(): void
    {
        // 10 kg at 10.00 and 10 kg free: 20 kg = 100.00; 8 kg sold takes 40.00, leaving 12 kg = 60.00
        [$trips, $first, $one, , , $fish] = $this->twoCatches(1000, 0);
        $this->sell($fish, 8000);
        $trips->voidOutput($first, $one);
        $this->assertSame([2000, 1000], $this->state($fish), '10 kg of 12 went out at 50.00, not 100.00');
        $this->assertBooksRight();
    }

    public function test_removing_a_free_catch_line_after_the_fish_was_sold_keeps_the_books_right(): void
    {
        // 10 kg at 10.00 and 10 kg at 0: the free line has no entry, but goes out at its share (50.00)
        [$trips, , , $second, $two, $fish] = $this->twoCatches(1000, 0);
        $this->sell($fish, 10000);
        $trips->voidOutput($second, $two);
        $this->assertSame([0, 0], $this->state($fish));
        $this->assertBooksRight();
    }

    // ---- final-2: undoing a move that brought an item back from below zero -----------------------------

    /**
     * By hand: 5 kg sold before any stock was entered goes out at no cost (-5 kg = 0.00). Opening stock of
     * 10 kg at 1.00 is 10.00, and the 5 kg it fills are valued at what came in: a correction of -5.00, so
     * 5 kg = 5.00. Undoing the opening undoes the correction (+5.00: 5 kg = 10.00), then takes the 10 kg
     * out at 10.00: -5 kg = 0.00, the stock, gain or loss and owner's accounts all back at nothing.
     */
    public function test_undoing_opening_stock_entered_after_selling_below_zero_puts_everything_back(): void
    {
        $this->belowZero();
        $ice = $this->item('Ice');
        $this->sell($ice, 5000);
        $this->assertSame([-5000, 0], $this->state($ice));
        $this->stock->opening($ice, 10000, 10000, today());
        $this->assertSame([5000, 500], $this->state($ice));
        $this->assertSame(500, $this->books->balance('stock_change'));
        $this->assertBooksRight();

        $opening = StockMove::query()->where('kind', 'opening')->firstOrFail();
        $this->stock->undoMove($opening);
        $this->assertSame([-5000, 0], $this->state($ice), 'Back exactly as before the opening');
        $this->assertSame(0, $this->books->balance('stock'));
        $this->assertSame(0, $this->books->balance('stock_change'));
        $this->assertSame(0, $this->books->balance('owner'));
        $revalue = StockMove::query()->where('kind', 'revalue')->where('source_id', $opening->id)->firstOrFail();
        $this->assertTrue(StockService::undone($revalue), 'The value correction is undone with it');
        $this->assertFalse(StockService::hasOpening((int) $ice->id));
        $this->assertBooksRight();

        // Entered again, it is corrected again, and undoing that is right too
        $this->stock->opening($ice, 10000, 10000, today());
        $this->assertSame([5000, 500], $this->state($ice));
        $this->assertBooksRight();
    }

    /**
     * By hand: +1 kg at 1.00 (1 kg = 1.00), 6 kg wasted (its 1.00 and 5 kg at 1.00: -5 kg = -5.00),
     * +10 kg at 2.00 (20.00, then the 5 kg filled are corrected by -5.00 to 2.00 each: 5 kg = 10.00).
     * Undoing the +10: the correction back (+5.00: 5 kg = 15.00), then 10 kg out at 20.00: -5 kg = -5.00,
     * as after the waste. Counting 0 then brings 5 kg in at the average (2.00, 10.00) with its own
     * correction (-5.00): 0 kg = 0.00. Undoing the count puts -5 kg = -5.00 back the same way.
     */
    public function test_undoing_an_adjustment_and_a_count_that_brought_stock_back_from_below_zero_puts_it_back(): void
    {
        $this->belowZero();
        $ice = $this->item('Ice');
        $this->stock->adjust($ice, 1000, 'Found', today(), 10000);
        $this->stock->waste($ice, 6000, 'Melted', today());
        $this->assertSame([-5000, -500], $this->state($ice));
        $this->assertSame(500, $this->books->balance('stock_change'));
        $this->stock->adjust($ice, 10000, 'Found', today(), 20000);
        $this->assertSame([5000, 1000], $this->state($ice));
        $this->assertBooksRight();

        $this->stock->undoMove(StockMove::query()->where('kind', 'adjust')->where('quantity', '10.000')->firstOrFail());
        $this->assertSame([-5000, -500], $this->state($ice), 'Back exactly as after the waste');
        $this->assertSame(500, $this->books->balance('stock_change'));
        $this->assertBooksRight();

        $count = $this->stock->startCount(today());
        $count->lines()->where('item_id', $ice->id)->update(['counted' => '0.000']);
        $this->stock->postCount($count);
        $this->assertSame([0, 0], $this->state($ice));
        $this->assertSame(1, StockMove::query()->where('kind', 'revalue')->where('source_id', StockMove::query()->where('kind', 'count')->value('id'))->count());
        $this->assertBooksRight();

        $this->stock->undoCount($count);
        $this->assertSame([-5000, -500], $this->state($ice), 'Back exactly as before the count');
        $this->assertSame(500, $this->books->balance('stock_change'));
        $this->assertBooksRight();
    }

    /**
     * With stock moved since at a mixed average: -5 kg = 0.00, opening 10 kg at 1.00 (5 kg = 5.00 after
     * its -5.00 correction), 10 kg bought at 3.00 (15 kg = 35.00), 12 kg sold at the average (28.00: 3 kg
     * = 7.00). Undoing the opening: the correction back (3 kg = 12.00), 10 kg out at 10.00: -7 kg = 2.00.
     */
    public function test_undoing_opening_stock_from_below_zero_after_more_was_bought_and_sold_keeps_the_books_right(): void
    {
        $this->belowZero();
        $ice = $this->item('Ice');
        $this->sell($ice, 5000);
        $this->stock->opening($ice, 10000, 10000, today());
        app(DocService::class)->purchase($this->supplier(), today(), [['item_id' => $ice->id, 'quantity' => 10000, 'unit_price' => 300, 'gst' => false]]);
        $this->assertSame([15000, 3500], $this->state($ice));
        $this->sell($ice, 12000);
        $this->assertSame([3000, 700], $this->state($ice));

        $this->stock->undoMove(StockMove::query()->where('kind', 'opening')->firstOrFail());
        $this->assertSame([-7000, 200], $this->state($ice));
        $this->assertSame(0, $this->books->balance('owner'));
        $this->assertBooksRight();
    }

    /**
     * When the correction was a gain larger than all the stock is worth now, undoing it would leave stock
     * worth less than nothing: the undo is refused with a plain reason and nothing moves. By hand: 1 kg at
     * 10.00, 6 kg wasted (-5 kg = -50.00), opening 10 kg at 1.00 (10.00, corrected by +45.00: 5 kg = 5.00),
     * 10 kg found at 0.10 (15 kg = 6.00). Undoing the correction would leave 15 kg = -39.00.
     */
    public function test_undoing_a_move_from_below_zero_is_refused_when_its_correction_cannot_be_undone(): void
    {
        $this->belowZero();
        $ice = $this->item('Ice');
        $this->stock->adjust($ice, 1000, 'Found', today(), 100000);
        $this->stock->waste($ice, 6000, 'Melted', today());
        $this->stock->opening($ice, 10000, 10000, today());
        $this->assertSame([5000, 500], $this->state($ice));
        $this->stock->adjust($ice, 10000, 'Found', today(), 1000);
        $this->assertSame([15000, 600], $this->state($ice));
        $moves = StockMove::query()->count();
        $entries = Entry::query()->count();

        try {
            $this->stock->undoMove(StockMove::query()->where('kind', 'opening')->firstOrFail());
            $this->fail('The undo left stock worth less than nothing.');
        } catch (BooksException $e) {
            $this->assertStringContainsString('Ice', $e->getMessage());
        }
        $this->assertSame([15000, 600], $this->state($ice));
        $this->assertSame([$moves, $entries], [StockMove::query()->count(), Entry::query()->count()]);
        $this->assertBooksRight();
    }

    /** A purchase voided after it brought stock back from below zero: its correction goes too. */
    public function test_voiding_a_purchase_that_brought_stock_back_from_below_zero_puts_it_back(): void
    {
        $this->belowZero();
        $ice = $this->item('Ice');
        $this->sell($ice, 5000);
        $doc = app(DocService::class)->purchase($this->supplier(), today(), [['item_id' => $ice->id, 'quantity' => 10000, 'unit_price' => 100, 'gst' => false]]);
        $this->assertSame([5000, 500], $this->state($ice));
        app(DocService::class)->void($doc, 'Wrong supplier');
        $this->assertSame([-5000, 0], $this->state($ice));
        $this->assertSame(0, $this->books->balance('stock_change'));
        $this->assertBooksRight();
    }

    /**
     * A batch whose output brought it back from below zero: 5 kg of loin sold at no cost (-5 kg = 0.00),
     * then 10 kg made from tuna worth 1,000.00, the 5 kg filled corrected by -500.00 (5 kg = 500.00).
     * Undoing the batch: the correction back (5 kg = 1,000.00), 10 kg out at 1,000.00: -5 kg = 0.00.
     */
    public function test_undoing_a_batch_whose_output_brought_stock_back_from_below_zero_puts_it_back(): void
    {
        $this->belowZero();
        $tuna = $this->item('Whole tuna');
        $loin = $this->item('Tuna loin');
        $this->stock->opening($tuna, 10000, 1000000, today());
        $this->sell($loin, 5000);
        $batch = app(ProcessingService::class)->post(today(), [['item' => $tuna, 'quantity' => 10000]], [['item' => $loin, 'quantity' => 10000]]);
        $this->assertSame([5000, 50000], $this->state($loin));
        app(ProcessingService::class)->void($batch);
        $this->assertSame([-5000, 0], $this->state($loin));
        $this->assertSame([10000, 100000], $this->state($tuna));
        $this->assertSame(0, $this->books->balance('stock_change'));
        $this->assertBooksRight();
    }

    // ---- r3 review: a correction a later one has replaced is not undone (it would count twice) ---------

    /**
     * Two receipts while below zero: 5 kg sold at no cost (-5 kg = 0.00); P1 2 kg at 4.00 (8.00: -3 kg,
     * corrected by -20.00 to 4.00 each, -3 kg = -12.00); P2 10 kg at 1.00 (10.00: 7 kg, corrected by
     * +9.00 to 1.00 each, 7 kg = 7.00). P2's correction revalued all the stock at its cost, so P1's no
     * longer counts in the item's value. Undoing P1 leaves its correction standing: the 2 kg go out at
     * their share (2.00), and the 6.00 between that and what they came in at is a stock gain.
     *
     * @return array{Item, Doc, Doc}
     */
    protected function twoReceiptsBelowZero(): array
    {
        $this->belowZero();
        $ice = $this->item('Ice');
        $this->sell($ice, 5000);
        $p1 = app(DocService::class)->purchase($this->supplier(), today(), [['item_id' => $ice->id, 'quantity' => 2000, 'unit_price' => 400, 'gst' => false]]);
        $this->assertSame([-3000, -1200], $this->state($ice));
        $p2 = app(DocService::class)->purchase($this->supplier(), today(), [['item_id' => $ice->id, 'quantity' => 10000, 'unit_price' => 100, 'gst' => false]]);
        $this->assertSame([7000, 700], $this->state($ice));
        $this->assertBooksRight();

        return [$ice, $p1, $p2];
    }

    public function test_voiding_the_first_of_two_purchases_made_below_zero_values_the_stock_left_at_what_it_cost(): void
    {
        [$ice, $p1] = $this->twoReceiptsBelowZero();
        $revalue = StockMove::query()->where('kind', 'revalue')->whereNull('key')->orderBy('id')->firstOrFail();

        app(DocService::class)->void($p1, 'Wrong supplier');
        $this->assertSame([5000, 500], $this->state($ice), 'The 5 kg left came in at 1.00');
        $this->assertSame('1.0000', (string) $ice->avg_cost);
        $this->assertSame(500, $this->books->balance('stock_change'), '10.00 bought, 5.00 left: the 5 kg sold cost 5.00');
        $this->assertFalse(StockService::undone($revalue), 'P2 replaced P1\'s correction, so it stays');
        $this->assertBooksRight();
    }

    public function test_undoing_opening_stock_after_a_later_purchase_below_zero_values_the_stock_left_at_what_it_cost(): void
    {
        $this->belowZero();
        $ice = $this->item('Ice');
        $this->sell($ice, 5000);
        $this->stock->opening($ice, 2000, 40000, today());
        $this->assertSame([-3000, -1200], $this->state($ice));
        app(DocService::class)->purchase($this->supplier(), today(), [['item_id' => $ice->id, 'quantity' => 10000, 'unit_price' => 100, 'gst' => false]]);
        $this->assertSame([7000, 700], $this->state($ice));

        $this->stock->undoMove(StockMove::query()->where('kind', 'opening')->firstOrFail());
        $this->assertSame([5000, 500], $this->state($ice));
        $this->assertSame(500, $this->books->balance('stock_change'));
        $this->assertSame(0, $this->books->balance('owner'));
        $this->assertBooksRight();
    }

    /**
     * Still below zero: 5 kg sold (-5 kg = 0.00), +2 kg at 4.00 (-3 kg = -12.00), +3 kg at 1.00 (0 kg =
     * 0.00 after its +9.00 correction). Undoing the +2 takes them out at the 8.00 they came in at: -2 kg
     * = -8.00, short and never shown as worth something. Stock below zero has no settled value; the next
     * stock coming in values it at its own cost (2 kg at 1.00: 0 kg = 0.00, and the gain or loss is 2.00,
     * the 5 kg sold at 1.00 less the 3 kg found at 1.00).
     */
    public function test_undoing_the_first_of_two_adjustments_made_below_zero_does_not_value_a_shortage_as_stock(): void
    {
        $this->belowZero();
        $ice = $this->item('Ice');
        $this->sell($ice, 5000);
        $this->stock->adjust($ice, 2000, 'Found', today(), 40000);
        $this->stock->adjust($ice, 3000, 'Found', today(), 10000);
        $this->assertSame([0, 0], $this->state($ice));

        $this->stock->undoMove(StockMove::query()->where('kind', 'adjust')->where('quantity', '2.000')->firstOrFail());
        $this->assertSame([-2000, -800], $this->state($ice));
        $this->assertBooksRight();

        app(DocService::class)->purchase($this->supplier(), today(), [['item_id' => $ice->id, 'quantity' => 2000, 'unit_price' => 100, 'gst' => false]]);
        $this->assertSame([0, 0], $this->state($ice));
        $this->assertSame(200, $this->books->balance('stock_change'));
        $this->assertBooksRight();
    }

    /** Once the later purchase is voided (its correction undone), the first one's correction is the one standing again. */
    public function test_voiding_both_purchases_made_below_zero_latest_first_puts_everything_back(): void
    {
        [$ice, $p1, $p2] = $this->twoReceiptsBelowZero();

        app(DocService::class)->void($p2, 'Wrong supplier');
        $this->assertSame([-3000, -1200], $this->state($ice), 'Back as after P1');
        app(DocService::class)->void($p1, 'Wrong supplier');
        $this->assertSame([-5000, 0], $this->state($ice), 'Back as after the sale');
        $this->assertSame(0, $this->books->balance('stock'));
        $this->assertSame(0, $this->books->balance('stock_change'));
        $this->assertBooksRight();
    }

    // ---- final-5: undoing opening stock is the owner's or a manager's ----------------------------------

    public function test_only_the_owner_or_a_manager_can_undo_opening_stock(): void
    {
        $ice = $this->item('Ice');
        $this->stock->opening($ice, 1000000, 5000, today()); // 1,000 kg at 0.50
        $opening = StockMove::query()->where('kind', 'opening')->firstOrFail();
        $this->stock->adjust($ice, -1000, 'Spilt', today());
        $adjust = StockMove::query()->where('kind', 'adjust')->firstOrFail();
        BusinessContext::clear();

        $storekeeper = $this->staffMember($this->shop, 'storekeeper');
        $this->actingAs($storekeeper)->get(route('seller.business.items.show', $ice->id))->assertOk()
            ->assertDontSee('data-undo-move="'.$opening->id.'"', false)->assertSee('data-undo-move="'.$adjust->id.'"', false);
        $this->actingAs($storekeeper)->post(route('seller.business.items.undo', $opening->id))->assertForbidden();
        $this->assertFalse(BusinessContext::for($this->shop, fn () => StockService::undone($opening)));
        $this->actingAs($storekeeper)->post(route('seller.business.items.undo', $adjust->id))->assertSessionHasNoErrors();
        $this->assertTrue(BusinessContext::for($this->shop, fn () => StockService::undone($adjust)), 'An adjustment is still the storekeeper\'s to undo');

        $manager = $this->staffMember($this->shop, 'manager');
        $this->actingAs($manager)->get(route('seller.business.items.show', $ice->id))->assertOk()->assertSee('data-undo-move="'.$opening->id.'"', false);
        $this->actingAs($manager)->post(route('seller.business.items.undo', $opening->id))->assertSessionHasNoErrors();
        $this->assertTrue(BusinessContext::for($this->shop, fn () => StockService::undone($opening)));
        $this->assertSame(0, BusinessContext::for($this->shop, fn () => $this->books->balance('owner')));
        $this->assertBooksRight();
    }

    // ---- final-8: a count entered on Telegram can be undone --------------------------------------------

    public function test_a_count_entered_on_telegram_can_be_undone_on_the_items_page(): void
    {
        Notification::fake();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 1]]));
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $this->shop->id, 'shop_id' => $this->shop->id, 'scope' => TelegramLink::SHOP_OWNER, 'chat_id' => '500', 'chat_type' => 'private', 'active' => true])->save();
        $ice = $this->item('Block ice');
        $this->stock->opening($ice, 100000, 15000, today());
        BusinessContext::clear();

        $update = 1;
        $chat = ['id' => 500, 'type' => 'private'];
        app(TelegramInbox::class)->receive(['update_id' => $update++, 'message' => ['text' => '✅ Count', 'chat' => $chat, 'from' => ['id' => 500]]]);
        app(TelegramInbox::class)->receive(['update_id' => $update++, 'callback_query' => ['id' => 'cb1', 'from' => ['id' => 500], 'data' => 'bf:i'.$ice->id, 'message' => ['message_id' => 77, 'chat' => $chat]]]);
        app(TelegramInbox::class)->receive(['update_id' => $update++, 'message' => ['text' => '97.5', 'chat' => $chat, 'from' => ['id' => 500]]]);
        app(TelegramInbox::class)->receive(['update_id' => $update++, 'callback_query' => ['id' => 'cb2', 'from' => ['id' => 500], 'data' => 'bf:ok', 'message' => ['message_id' => 77, 'chat' => $chat]]]);
        $move = BusinessContext::for($this->shop, fn () => StockMove::query()->where('reason', 'Counted on Telegram')->firstOrFail());
        $this->assertSame([97500, 14625], BusinessContext::for($this->shop, fn () => $this->state($ice)));

        $this->actingAs($this->shop)->get(route('seller.business.items.show', $ice->id))->assertOk()->assertSee('data-undo-move="'.$move->id.'"', false)->assertSee('Counted on Telegram');
        $this->actingAs($this->shop)->post(route('seller.business.items.undo', $move->id))->assertSessionHasNoErrors();
        $this->assertSame([100000, 15000], BusinessContext::for($this->shop, fn () => $this->state($ice)));
        $this->assertBooksRight();
    }

    // ---- final-17: a refused count undo says why on the count page -------------------------------------

    public function test_a_refused_count_undo_shows_why_on_the_count_page(): void
    {
        $ice = $this->item('Ice');
        $this->stock->opening($ice, 50000, 20000, '2027-03-01');
        $count = $this->stock->startCount('2027-03-02');
        $count->lines()->where('item_id', $ice->id)->update(['counted' => '45.000']);
        $this->stock->postCount($count);
        $this->books->closeThrough('2027-03-10');
        BusinessContext::clear();

        $page = route('seller.business.counts.show', $count->id);
        $this->actingAs($this->shop)->from($page)->followingRedirects()->post(route('seller.business.counts.undo', $count->id))
            ->assertOk()->assertSee('The books are closed through 10 Mar 2027: no stock can move on or before that day.');
        $this->assertSame('posted', BusinessContext::for($this->shop, fn () => StockCount::query()->findOrFail($count->id)->status));
        $this->assertBooksRight();
    }

    // ---- final-20: the help does not promise "exactly" -------------------------------------------------

    public function test_the_stock_help_does_not_promise_an_undo_puts_the_books_back_exactly(): void
    {
        $notes = implode(' ', HelpGuide::tools()['stock']['notes']);
        $this->assertStringNotContainsString('exactly', $notes);
        $this->assertStringContainsString('stock gain or loss', $notes);
    }
}
