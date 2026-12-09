<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Item;
use App\Business\Models\Setting;
use App\Business\Models\StockCount;
use App\Business\Models\StockLevel;
use App\Business\Models\StockMove;
use App\Business\Notifications\BusinessLowStock;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\StockLedger;
use App\Business\Services\StockService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Business tools → Stock (docs/BUSINESS_TOOLS_BUILD.md, part 3): moves are the only way stock changes;
 * a repeated key moves nothing; the moving average is right through receipts at different prices and
 * issues in between; a count posts once; the books and the stock agree (business:check).
 */
class StockTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected StockLedger $ledger;

    protected StockService $stock;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => 'stock'], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'fishing']);
        app(Books::class)->ensureAccounts();
        $this->ledger = app(StockLedger::class);
        $this->stock = app(StockService::class);
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function item(array $attributes = []): Item
    {
        return Item::query()->create($attributes + ['name' => 'Ice', 'unit' => 'kg', 'kind' => 'supply']);
    }

    protected function qty(string $decimal): int
    {
        return Num::toInt($decimal, Num::QUANTITY);
    }

    protected function cost(string $decimal): int
    {
        return Num::toInt($decimal, Num::COST);
    }

    /**
     * business:check's problems apart from the stock account: moves made straight on the ledger here have
     * no book entry (buying and selling post theirs from part 4 on).
     *
     * @return list<string>
     */
    protected function stockProblems(): array
    {
        return array_values(array_filter(app(BooksCheck::class)->problems(), fn (string $p) => ! str_starts_with($p, 'The stock account')));
    }

    public function test_the_moving_average_follows_receipts_at_different_prices_with_an_issue_between(): void
    {
        $item = $this->item();
        $this->ledger->move($item, $this->qty('10'), 'receipt', today(), $this->cost('2.00'));   // 10 at 2.00 = 20.00
        $this->ledger->move($item, $this->qty('-4'), 'issue', today());                         // 6 left, 12.00
        $this->ledger->move($item, $this->qty('6'), 'receipt', today(), $this->cost('3.00'));    // +18.00 → 12 kg, 30.00
        $item->refresh();
        $this->assertSame(12000, Num::toInt((string) $item->stock_qty, Num::QUANTITY));
        $this->assertSame(3000, Num::toInt((string) $item->stock_value, Num::MONEY));
        $this->assertSame('2.5000', number_format((float) $item->avg_cost, 4, '.', ''));

        // A third out: 1/3 of 1 kg each time; the last unit takes whatever value is left, so it ends at zero
        $this->ledger->move($item, $this->qty('-0.333'), 'issue', today());
        $this->ledger->move($item, $this->qty('-11.667'), 'issue', today());
        $item->refresh();
        $this->assertSame(0, Num::toInt((string) $item->stock_qty, Num::QUANTITY));
        $this->assertSame(0, Num::toInt((string) $item->stock_value, Num::MONEY));
        $this->assertSame(0, Num::toInt((string) StockMove::query()->sum('value'), Num::MONEY));
        $this->assertSame([], app(BooksCheck::class)->problems());
    }

    public function test_a_repeated_key_moves_nothing_and_stock_cannot_go_below_zero(): void
    {
        $item = $this->item();
        $first = $this->ledger->move($item, $this->qty('5'), 'receipt', today(), $this->cost('1'), 'doc:7:1');
        $again = $this->ledger->move($item, $this->qty('5'), 'receipt', today(), $this->cost('1'), 'doc:7:1');
        $this->assertSame($first->getKey(), $again->getKey());
        $this->assertSame(1, StockMove::query()->count());
        $this->assertSame(5000, Num::toInt((string) $item->refresh()->stock_qty, Num::QUANTITY));

        try {
            $this->ledger->move($item, $this->qty('-6'), 'issue', today());
            $this->fail('Stock went below zero.');
        } catch (BooksException) {
            $this->assertSame(1, StockMove::query()->count());
        }
        Setting::current()->forceFill(['allow_negative_stock' => true])->save();
        $this->ledger->move($item, $this->qty('-6'), 'issue', today());
        $this->assertSame(-1000, Num::toInt((string) $item->refresh()->stock_qty, Num::QUANTITY));
        $this->assertSame([], $this->stockProblems());
    }

    public function test_moves_one_after_another_on_a_stale_copy_still_add_up(): void
    {
        $item = $this->item();
        $stale = Item::query()->findOrFail($item->getKey());
        $this->ledger->move($item, $this->qty('3'), 'receipt', today(), $this->cost('1'));
        // The ledger locks and re-reads the item: a copy loaded before the first move does not undo it
        $this->ledger->move($stale, $this->qty('2'), 'receipt', today(), $this->cost('1'));
        $this->assertSame(5000, Num::toInt((string) $item->refresh()->stock_qty, Num::QUANTITY));
        $this->assertSame(5000, Num::toInt((string) StockLevel::query()->value('quantity'), Num::QUANTITY));
        $this->assertSame([], $this->stockProblems());
    }

    public function test_opening_adjustments_and_waste_post_to_the_books_and_need_a_reason(): void
    {
        $item = $this->item();
        $this->stock->opening($item, $this->qty('100'), $this->cost('1.50'), today());
        $books = app(Books::class);
        $this->assertSame(15000, $books->balance('stock'));
        $this->assertSame(-15000, $books->balance('owner'));

        $this->stock->waste($item, $this->qty('10'), 'Melted', today());
        $this->assertSame(13500, $books->balance('stock'));
        $this->assertSame(1500, $books->balance('stock_change'));

        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));

        $this->expectException(BooksException::class);
        $this->stock->adjust($item, $this->qty('1'), ' ', today());
    }

    public function test_a_count_sets_stock_to_what_was_counted_and_posts_once(): void
    {
        $ice = $this->item();
        $bait = $this->item(['name' => 'Bait', 'unit' => 'kg']);
        $this->stock->opening($ice, $this->qty('50'), $this->cost('2'), today());
        $this->stock->opening($bait, $this->qty('20'), $this->cost('5'), today());

        $count = $this->stock->startCount(today());
        $this->assertSame(2, $count->lines()->count());
        $count->lines()->where('item_id', $ice->getKey())->update(['counted' => '45.000']);
        $count->lines()->where('item_id', $bait->getKey())->update(['counted' => '21.000']);

        $this->assertSame(2, $this->stock->postCount($count));
        $this->assertSame(45000, Num::toInt((string) $ice->refresh()->stock_qty, Num::QUANTITY));
        $this->assertSame(21000, Num::toInt((string) $bait->refresh()->stock_qty, Num::QUANTITY));
        $this->assertSame('posted', $count->refresh()->status);
        $this->assertNotNull($count->entry_id);
        // 100.00 + 100.00 opening; -5 kg of ice at 2.00 = -10.00; +1 kg of bait at 5.00 = +5.00
        $this->assertSame(10000 + 10000 - 1000 + 500, app(Books::class)->balance('stock'));

        try {
            $this->stock->postCount($count);
            $this->fail('A count was posted twice.');
        } catch (BooksException) {
            $this->assertSame(2, StockMove::query()->where('kind', 'count')->count());
        }
        $this->assertSame([], app(BooksCheck::class)->problems());
        $this->artisan('business:check')->assertSuccessful();
    }

    public function test_low_stock_alerts_once_until_it_is_back_above(): void
    {
        Notification::fake();
        $item = $this->item(['reorder_level' => '10.000']);
        $this->ledger->move($item, $this->qty('20'), 'receipt', today(), $this->cost('1'));
        $this->ledger->move($item, $this->qty('-12'), 'issue', today());
        $this->ledger->move($item, $this->qty('-1'), 'issue', today());
        Notification::assertSentToTimes($this->shop, BusinessLowStock::class, 1);
        $this->ledger->move($item, $this->qty('10'), 'receipt', today(), $this->cost('1'));
        $this->ledger->move($item, $this->qty('-10'), 'issue', today());
        Notification::assertSentToTimes($this->shop, BusinessLowStock::class, 2);
        $this->assertSame([], $this->stockProblems()); // ledger moves alone post no entry, so not the stock account
    }

    public function test_stock_pages_work_and_only_show_this_shops_items(): void
    {
        BusinessContext::clear();
        $other = $this->staffedShop('Other Shop');
        BusinessContext::for($other, fn () => Item::query()->create(['name' => 'Secret Tuna', 'unit' => 'kg', 'kind' => 'goods']));

        $this->actingAs($this->shop)->post(route('seller.business.items.store'), ['name' => 'Ice', 'unit' => 'kg', 'kind' => 'supply', 'tracks_stock' => 1, 'reorder_level' => '5'])->assertRedirect();
        $ice = BusinessContext::for($this->shop, fn () => Item::query()->firstOrFail());
        $this->actingAs($this->shop)->post(route('seller.business.items.opening', $ice->getKey()), ['quantity' => '30', 'unit_cost' => '2', 'date' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.items.adjust', $ice->getKey()), ['direction' => 'remove', 'quantity' => '2', 'reason' => '', 'date' => today()->toDateString()])->assertSessionHasErrors('reason');
        $this->actingAs($this->shop)->post(route('seller.business.items.adjust', $ice->getKey()), ['direction' => 'waste', 'quantity' => '2', 'reason' => 'Melted', 'date' => today()->toDateString()])->assertSessionHasNoErrors();

        $this->actingAs($this->shop)->get(route('seller.business.items.index'))->assertOk()->assertSee('Ice')->assertDontSee('Secret Tuna');
        $this->actingAs($this->shop)->get(route('seller.business.items.show', $ice->getKey()))->assertOk()->assertSee('Melted')->assertSee('data-item-qty="28.000"', false);
        $secret = BusinessContext::for($other, fn () => Item::query()->firstOrFail());
        $this->actingAs($this->shop)->get(route('seller.business.items.show', $secret->getKey()))->assertNotFound();

        $this->actingAs($this->shop)->post(route('seller.business.counts.store'), ['date' => today()->toDateString()])->assertRedirect();
        $count = BusinessContext::for($this->shop, fn () => StockCount::query()->with('lines')->firstOrFail());
        $line = $count->lines->first();
        $this->actingAs($this->shop)->put(route('seller.business.counts.update', $count->getKey()), ['counted' => [$line->getKey() => '25'], 'review' => 1])
            ->assertRedirect(route('seller.business.counts.show', ['count' => $count->getKey(), 'review' => 1]));
        $this->actingAs($this->shop)->get(route('seller.business.counts.show', ['count' => $count->getKey(), 'review' => 1]))->assertOk()->assertSee('data-difference="-3000"', false);
        $this->actingAs($this->shop)->post(route('seller.business.counts.post', $count->getKey()))->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.counts.post', $count->getKey()))->assertSessionHasErrors('count');
        $this->assertSame(25000, BusinessContext::for($this->shop, fn () => Num::toInt((string) $ice->refresh()->stock_qty, Num::QUANTITY)));

        // Read-only: pages open, changes are refused
        ShopFeature::where('shop_id', $this->shop->id)->update(['state' => 'read_only']);
        $this->actingAs($this->shop)->get(route('seller.business.items.index'))->assertOk();
        $this->actingAs($this->shop)->post(route('seller.business.items.store'), ['name' => 'Bait', 'unit' => 'kg', 'kind' => 'supply'])->assertSessionHas('error');
        $this->assertSame(1, BusinessContext::for($this->shop, fn () => Item::query()->count()));
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }
}
