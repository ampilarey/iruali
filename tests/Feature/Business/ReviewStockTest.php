<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Item;
use App\Business\Models\Setting;
use App\Business\Models\StockMove;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\StockService;
use App\Business\Support\BusinessContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/** The reviewer's own checks of Business tools → Stock. */
class ReviewStockTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->staffedShop('Catch N Go');
        ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => 'stock'], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'fishing']);
        app(Books::class)->ensureAccounts();
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        parent::tearDown();
    }

    public function test_an_undo_is_not_itself_undone(): void
    {
        $item = Item::query()->create(['name' => 'Ice', 'unit' => 'kg', 'kind' => 'goods']);
        $stock = app(StockService::class);
        $stock->adjust($item, 10000, 'Found', now(), 20000);
        $move = StockMove::query()->where('kind', 'adjust')->firstOrFail();
        $stock->undoMove($move);
        $undo = StockMove::query()->where('key', 'undo:move:'.$move->getKey())->firstOrFail();

        $this->actingAs($this->shop)->post(route('seller.business.items.undo', $undo->getKey()))->assertSessionHasErrors('stock');
        BusinessContext::set($this->shop);

        $this->assertSame('0.000', (string) $item->fresh()->stock_qty);
        $this->assertSame([], app(BooksCheck::class)->problems());
    }
}
