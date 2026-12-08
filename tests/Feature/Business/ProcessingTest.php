<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Batch;
use App\Business\Models\BatchLine;
use App\Business\Models\Item;
use App\Business\Models\Setting;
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
    }
}
