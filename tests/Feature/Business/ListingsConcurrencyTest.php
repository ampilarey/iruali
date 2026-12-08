<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Item;
use App\Business\Models\ItemListing;
use App\Business\Models\Setting;
use App\Business\Models\StockMove;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\StockService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Business tools → listings follow real stock (part 10): checkouts racing for the last units of a
 * linked listing, each in its own PHP process with real transactions. The marketplace sells only what
 * there is, and the item is issued once for each order that won, never below zero, with the books right.
 */
class ListingsConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** No wrapping transaction: the worker processes must see these rows, so the test removes them itself. */
    protected array $connectionsToTransact = [];

    public function test_three_checkouts_for_the_last_two_units_of_a_linked_listing(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) || ! function_exists('proc_open')) {
            $this->markTestSkipped('Needs MySQL/MariaDB row locks and proc_open.');
        }

        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Race Fish']);
        $shop->roles()->attach(Role::firstOrCreate(['name' => 'seller'], ['display_name' => 'Seller'])->id);
        $buyers = [];
        $carts = [];
        try {
            ShopFeature::create(['shop_id' => $shop->id, 'feature' => 'stock', 'state' => 'on', 'billing_from' => now()->toDateString()]);
            $pack = Product::factory()->create(['seller_id' => $shop->id, 'price' => 120, 'stock_quantity' => 0, 'is_active' => true]);
            $fish = BusinessContext::for($shop, function () use ($pack) {
                Setting::query()->create(['kind' => 'fishing']);
                app(Books::class)->ensureAccounts();
                $fish = Item::query()->create(['name' => 'Reef fish', 'unit' => 'kg', 'kind' => 'goods']);
                app(StockService::class)->opening($fish, 4000, 400000, today()); // 4 kg at 40.00: two 2 kg packs
                ItemListing::query()->create(['item_id' => $fish->id, 'product_id' => $pack->id, 'units' => '2.000']);
                app(StockService::class)->adjust($fish, 1, 'Sync', today());

                return $fish;
            });
            $this->assertSame(2, (int) $pack->fresh()->stock_quantity);

            foreach (range(1, 3) as $i) {
                $buyer = User::factory()->create();
                $cart = Cart::factory()->create(['user_id' => $buyer->id, 'status' => 'active']);
                CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $pack->id, 'quantity' => 1, 'price' => 120]);
                $buyers[] = $buyer;
                $carts[] = $cart;
            }

            $start = microtime(true) + 3;
            $workers = [];
            foreach ($buyers as $i => $buyer) {
                $command = [PHP_BINARY, base_path('tests/Support/preorder-checkout-worker.php'), (string) $start, (string) $buyer->id, (string) $carts[$i]->id];
                $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $this->workerEnvironment());
                $this->assertIsResource($process);
                $workers[] = [$process, $pipes];
            }
            $results = [];
            foreach ($workers as [$process, $pipes]) {
                $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame(0, proc_close($process), $output);
                $results[] = json_decode(trim($output), true);
            }

            $this->assertCount(2, array_filter($results, fn ($r) => is_array($r) && $r['success']), json_encode($results));
            $this->assertSame(0, (int) $pack->fresh()->stock_quantity);
            BusinessContext::for($shop, function () use ($fish) {
                $this->assertSame(1, Num::toInt((string) $fish->refresh()->stock_qty, Num::QUANTITY)); // the odd gram left over
                $this->assertSame(2, StockMove::query()->where('source_type', 'order_item')->count());
                $this->assertSame(16000, app(Books::class)->balance('cogs'));
                $this->assertSame([], app(BooksCheck::class)->problems());
            });
        } finally {
            $orderIds = Order::withTrashed()->whereIn('user_id', array_map(fn ($b) => $b->id, $buyers))->pluck('id');
            DB::table('seller_orders')->whereIn('order_id', $orderIds)->delete();
            DB::table('payment_transactions')->whereIn('order_id', $orderIds)->delete();
            OrderItem::whereIn('order_id', $orderIds)->delete();
            Order::withTrashed()->whereIn('id', $orderIds)->forceDelete();
            DB::table('points_transactions')->whereIn('user_id', array_map(fn ($b) => $b->id, $buyers))->delete();
            CartItem::whereIn('cart_id', array_map(fn ($c) => $c->id, $carts))->delete();
            Cart::whereIn('id', array_map(fn ($c) => $c->id, $carts))->delete();
            foreach (['biz_entry_lines', 'biz_entries', 'biz_item_listings', 'biz_stock_moves', 'biz_stock_levels', 'biz_items', 'biz_settings', 'biz_locations', 'biz_accounts', 'biz_parties'] as $table) {
                DB::table($table)->where('shop_id', $shop->id)->delete();
            }
            DB::table('shop_features')->where('shop_id', $shop->id)->delete();
            Product::withTrashed()->where('seller_id', $shop->id)->forceDelete();
            User::withTrashed()->whereIn('id', array_merge([$shop->id], array_map(fn ($b) => $b->id, $buyers)))->forceDelete();
        }
    }

    /**
     * The test's own database settings, so the workers use the same database.
     *
     * @return array<string, string>
     */
    protected function workerEnvironment(): array
    {
        $name = config('database.default');
        $connection = config("database.connections.{$name}");

        return array_merge(getenv(), [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => (string) $name,
            'DB_HOST' => (string) ($connection['host'] ?? '127.0.0.1'),
            'DB_PORT' => (string) ($connection['port'] ?? '3306'),
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) ($connection['username'] ?? 'root'),
            'DB_PASSWORD' => (string) ($connection['password'] ?? ''),
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
        ]);
    }
}
