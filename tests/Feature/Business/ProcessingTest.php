<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Batch;
use App\Business\Models\BatchLine;
use App\Business\Models\Item;
use App\Business\Models\Setting;
use App\Business\Models\StockMove;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\ProcessingService;
use App\Business\Services\StockService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Business tools → Processing (docs/BUSINESS_TOOLS_BUILD.md, part 9): the value in equals the value
 * out to the laari; a void restores both sides; inputs not in stock follow the "below zero" setting.
 */
class ProcessingTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected ProcessingService $processing;

    protected Item $tuna;

    protected Item $loin;

    protected Item $flakes;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['stock', 'processing'] as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'food']);
        app(Books::class)->ensureAccounts();
        $this->processing = app(ProcessingService::class);
        $this->tuna = Item::query()->create(['name' => 'Whole tuna', 'unit' => 'kg', 'kind' => 'raw']);
        $this->loin = Item::query()->create(['name' => 'Tuna loin', 'unit' => 'kg', 'kind' => 'goods']);
        $this->flakes = Item::query()->create(['name' => 'Tuna flakes', 'unit' => 'kg', 'kind' => 'goods']);
        app(StockService::class)->opening($this->tuna, 100000, 333333, today()); // 100 kg at 33.3333: 3,333.33
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function value(Item $item): int
    {
        return Num::toInt((string) $item->refresh()->stock_value, Num::MONEY);
    }

    public function test_the_value_in_equals_the_value_out_to_the_laari_by_weight(): void
    {
        $batch = $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 30000]], [
            ['item' => $this->loin, 'quantity' => 13000], ['item' => $this->flakes, 'quantity' => 7000],
        ], [['description' => 'Heads and bones', 'quantity' => 10000]]);
        $in = $batch->lines->where('direction', 'in')->sum(fn (BatchLine $l) => Num::toInt((string) $l->value, Num::MONEY));
        $out = $batch->lines->where('direction', 'out')->sum(fn (BatchLine $l) => Num::toInt((string) $l->value, Num::MONEY));
        $this->assertSame(100000, $in); // 30 kg of 3,333.33 for 100 kg
        $this->assertSame($in, $out);
        $this->assertSame(65000, $this->value($this->loin)); // 13/20 of 1,000.00
        $this->assertSame(35000, $this->value($this->flakes));
        $this->assertSame(66.7, ProcessingService::yield($batch));
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_by_share_and_rounding_still_adds_up(): void
    {
        $batch = $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 10000]], [
            ['item' => $this->loin, 'quantity' => 5000, 'share' => '1'], ['item' => $this->flakes, 'quantity' => 1000, 'share' => '2'],
        ], [], 'share');
        $values = $batch->lines->where('direction', 'out')->map(fn (BatchLine $l) => Num::toInt((string) $l->value, Num::MONEY))->values()->all();
        $this->assertSame(33333, array_sum($values));
        $this->assertSame([11111, 22222], $values);
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_a_void_restores_both_sides(): void
    {
        $before = $this->value($this->tuna);
        $batch = $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 30000]], [['item' => $this->loin, 'quantity' => 20000]]);
        $this->processing->void($batch);
        $this->assertSame($before, $this->value($this->tuna));
        $this->assertSame(100000, Num::toInt((string) $this->tuna->stock_qty, Num::QUANTITY));
        $this->assertSame(0, $this->value($this->loin));
        $this->assertSame('void', $batch->refresh()->status);
        $this->assertSame([], app(BooksCheck::class)->problems());
        $this->expectException(BooksException::class);
        $this->processing->void($batch);
    }

    public function test_inputs_not_in_stock_follow_the_below_zero_setting(): void
    {
        try {
            $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 150000]], [['item' => $this->loin, 'quantity' => 1000]]);
            $this->fail('Processed more than was in stock.');
        } catch (BooksException) {
            $this->assertSame(0, Batch::query()->count());
        }
        Setting::current()->forceFill(['allow_negative_stock' => true])->save();
        $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 150000]], [['item' => $this->loin, 'quantity' => 1000]]);
        $this->assertSame(-50000, Num::toInt((string) $this->tuna->refresh()->stock_qty, Num::QUANTITY));
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_the_pages_work(): void
    {
        BusinessContext::clear();
        $this->actingAs($this->shop)->get(route('seller.business.batches.index'))->assertOk()->assertSee('Whole tuna');
        $this->actingAs($this->shop)->post(route('seller.business.batches.store'), [
            'date' => today()->toDateString(), 'method' => 'weight',
            'in' => [['item_id' => $this->tuna->id, 'quantity' => '10']], 'out' => [['item_id' => $this->loin->id, 'quantity' => '6']],
            'waste_quantity' => '4', 'waste_description' => 'Bones',
        ])->assertRedirect();
        $batch = BusinessContext::for($this->shop, fn () => Batch::query()->firstOrFail());
        $this->actingAs($this->shop)->get(route('seller.business.batches.show', $batch->id))->assertOk()->assertSee('data-yield="60"', false)->assertSee('Bones');
        $this->actingAs($this->shop)->post(route('seller.business.batches.void', $batch->id))->assertSessionHasNoErrors();
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    /** @param  \Closure(): mixed  $work */
    protected function refused(\Closure $work, string $why): void
    {
        try {
            $work();
            $this->fail($why);
        } catch (BooksException) {
            $this->addToAssertionCount(1);
        }
    }

    /** @return array<string, array{int, int}> each item's quantity and value */
    protected function stock(Item ...$items): array
    {
        $out = [];
        foreach ($items as $item) {
            $item->refresh();
            $out[$item->name] = [Num::toInt((string) $item->stock_qty, Num::QUANTITY), Num::toInt((string) $item->stock_value, Num::MONEY)];
        }

        return $out;
    }

    /**
     * The auditor's case: below zero, then stock coming back at a lower cost, used to leave the input
     * worth less than nothing, and processing it made value from nothing. The ledger now values stock
     * coming back from below zero at what came in, so the input is never below zero and a batch of it
     * carries exactly its value. (ProcessingService still refuses an input that takes out less than
     * nothing, should one ever appear.)
     */
    public function test_an_input_back_from_below_zero_is_never_worth_less_than_nothing_and_carries_its_value(): void
    {
        Setting::current()->forceFill(['allow_negative_stock' => true])->save();
        $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 150000]], [['item' => $this->loin, 'quantity' => 1000]]);
        app(StockService::class)->adjust($this->tuna, 60000, 'Found', today(), 100000); // 60 kg at 10.00: 10 kg left
        $this->assertSame(10000, $this->value($this->tuna), 'The 10 kg left are worth what they came in at, 10.00 a kg');

        $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 5000]], [['item' => $this->flakes, 'quantity' => 5000]]);
        $this->assertSame(5000, $this->value($this->tuna));
        $this->assertSame(5000, $this->value($this->flakes), 'What went in is what came out, to the laari');
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_by_weight_needs_one_unit_and_the_yield_shows_only_when_the_units_match(): void
    {
        $oil = Item::query()->create(['name' => 'Fish oil', 'unit' => 'g', 'kind' => 'goods']);
        $this->refused(fn () => $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 10000]], [
            ['item' => $this->loin, 'quantity' => 6000], ['item' => $oil, 'quantity' => 500000],
        ]), 'Kilograms and grams were added up as one weight.');
        $this->assertSame(0, Batch::query()->count());

        $batch = $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 10000]], [
            ['item' => $this->loin, 'quantity' => 6000, 'share' => '9'], ['item' => $oil, 'quantity' => 500000, 'share' => '1'],
        ], [], 'share');
        $this->assertNull(ProcessingService::yield($batch->load('lines.item')));
        $this->assertSame([30000, 3333], $batch->lines->where('direction', 'out')->map(fn (BatchLine $l) => Num::toInt((string) $l->value, Num::MONEY))->values()->all());
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_closed_books_refuse_a_batch_and_its_undo(): void
    {
        $batch = $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 10000]], [['item' => $this->loin, 'quantity' => 10000]]);
        app(Books::class)->closeThrough(today());
        $before = $this->stock($this->tuna, $this->loin);
        $this->refused(fn () => $this->processing->void($batch), 'A batch on a closed day was undone.');
        $this->refused(fn () => $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 1000]], [['item' => $this->loin, 'quantity' => 1000]]), 'A batch was posted on a closed day.');
        $this->assertSame('posted', $batch->refresh()->status);
        $this->assertSame(1, Batch::query()->count());
        $this->assertSame($before, $this->stock($this->tuna, $this->loin));
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_a_void_after_other_moves_restores_both_sides_exactly(): void
    {
        $batch = $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 30000]], [
            ['item' => $this->loin, 'quantity' => 13000], ['item' => $this->flakes, 'quantity' => 7000],
        ]); // 1,000.00 in: 650.00 and 350.00 out
        // The same items move again afterwards, at other costs
        app(StockService::class)->adjust($this->tuna, 20000, 'Bought more', today(), 400000);
        $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 10000]], [['item' => $this->loin, 'quantity' => 5000]]);
        $before = $this->stock($this->tuna, $this->loin, $this->flakes);

        $this->processing->void($batch);
        $after = $this->stock($this->tuna, $this->loin, $this->flakes);
        $this->assertSame([$before['Whole tuna'][0] + 30000, $before['Whole tuna'][1] + 100000], $after['Whole tuna']);
        $this->assertSame([$before['Tuna loin'][0] - 13000, $before['Tuna loin'][1] - 65000], $after['Tuna loin']);
        $this->assertSame([$before['Tuna flakes'][0] - 7000, $before['Tuna flakes'][1] - 35000], $after['Tuna flakes']);
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_a_void_that_would_take_out_more_than_is_left_is_refused(): void
    {
        $batch = $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 10000]], [['item' => $this->loin, 'quantity' => 10000]]);
        app(StockService::class)->waste($this->loin, 8000, 'Spoiled', today()); // 2 kg of loin left
        $before = $this->stock($this->tuna, $this->loin);
        $this->refused(fn () => $this->processing->void($batch), 'More loin went out than there was.');
        $this->assertSame('posted', $batch->refresh()->status);
        $this->assertSame($before, $this->stock($this->tuna, $this->loin));
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_a_void_takes_the_outputs_back_out_before_the_inputs_come_back(): void
    {
        $batch = $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 10000]], [
            ['item' => $this->loin, 'quantity' => 6000], ['item' => $this->flakes, 'quantity' => 2000],
        ]);
        $this->processing->void($batch);
        $order = StockMove::query()->where('key', 'like', 'void:batch:%')->orderBy('id')->pluck('item_id')->all();
        $this->assertSame([$this->loin->id, $this->flakes->id, $this->tuna->id], $order);
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_a_rounding_remainder_goes_to_one_output_and_it_still_adds_up(): void
    {
        $batch = $this->processing->post(today(), [['item' => $this->tuna, 'quantity' => 20000]], [
            ['item' => $this->loin, 'quantity' => 1000], ['item' => $this->flakes, 'quantity' => 2000],
        ]); // 666.67 in over 1 : 2
        $values = $batch->lines->where('direction', 'out')->map(fn (BatchLine $l) => Num::toInt((string) $l->value, Num::MONEY))->values()->all();
        $this->assertSame([22222, 44445], $values);
        $this->assertSame(66667, array_sum($values));
        $this->processing->void($batch);
        $this->assertSame([100000, 333333], $this->stock($this->tuna)['Whole tuna']);
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_an_item_without_a_quantity_is_a_mistake_to_fix_not_a_row_dropped(): void
    {
        BusinessContext::clear();
        $this->actingAs($this->shop)->post(route('seller.business.batches.store'), [
            'date' => today()->toDateString(), 'method' => 'weight',
            'in' => [['item_id' => $this->tuna->id, 'quantity' => '10']],
            'out' => [['item_id' => $this->loin->id, 'quantity' => '6'], ['item_id' => $this->flakes->id, 'quantity' => '']],
        ])->assertSessionHasErrors('out.1.quantity');
        BusinessContext::set($this->shop);
        $this->assertSame(0, Batch::query()->count());
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }
}
