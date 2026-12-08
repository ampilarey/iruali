<?php

namespace Tests\Feature\Business;

use App\Business\Models\Item;
use App\Business\Models\Setting;
use App\Business\Models\StockMove;
use App\Business\Services\StockLedger;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Part 3 "Done when": moves of the same item landing at the same moment (separate PHP processes, real
 * transactions) all land and the level is right; the last units go once; a repeated key moves once.
 */
class StockConcurrencyTest extends TestCase
{
    use RefreshDatabase;

    /** No wrapping transaction: the worker processes must see these rows, so the test removes them itself. */
    protected array $connectionsToTransact = [];

    /** @return array<string, array{0: string, 1: int, 2: int}> mode, opening kg (thousandths), kg at the end */
    public static function races(): array
    {
        return [
            'interleaved moves all land' => ['mix', 5000, 5000 + 4 * 5000],
            'the last units go once' => ['last', 5000, 0],
            'a repeated key moves once' => ['keys', 0, 10000],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('races')]
    public function test_moves_landing_together(string $mode, int $opening, int $end): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true) || ! function_exists('proc_open')) {
            $this->markTestSkipped('Needs MySQL/MariaDB row locks and proc_open.');
        }
        $shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Race Boat']);

        try {
            $item = BusinessContext::for($shop, function () use ($opening) {
                Setting::query()->create(['kind' => 'fishing']);
                $item = Item::query()->create(['name' => 'Tuna', 'unit' => 'kg', 'kind' => 'goods']);
                if ($opening > 0) {
                    app(StockLedger::class)->move($item, $opening, 'opening', today(), 20000);
                }

                return $item;
            });

            $start = microtime(true) + 3;
            $workers = [];
            foreach (range(1, 4) as $n) {
                $process = proc_open([PHP_BINARY, base_path('tests/Support/business-stock-worker.php'), (string) $start, (string) $shop->id, (string) $item->id, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), $this->workerEnvironment());
                $this->assertIsResource($process);
                $workers[] = [$process, $pipes];
            }
            $done = 0;
            foreach ($workers as [$process, $pipes]) {
                $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $this->assertSame(0, proc_close($process), $output);
                $this->assertMatchesRegularExpression('/^done \d+$/', trim($output), $output);
                $done += (int) substr(trim($output), 5);
            }

            BusinessContext::for($shop, function () use ($item, $mode, $end, $done) {
                $fresh = Item::query()->findOrFail($item->id);
                $this->assertSame($end, Num::toInt((string) $fresh->stock_qty, Num::QUANTITY));
                $moves = StockMove::query()->where('item_id', $item->id)->get();
                $this->assertSame($end, $moves->sum(fn (StockMove $move) => Num::toInt((string) $move->quantity, Num::QUANTITY)), 'The level is the sum of its moves');
                $this->assertSame(Num::toInt((string) $fresh->stock_value, Num::MONEY), $moves->sum(fn (StockMove $move) => Num::toInt((string) $move->value, Num::MONEY)), 'The value is the sum of its moves');
                if ($mode === 'last') {
                    $this->assertSame(5, $done, 'Exactly the five units there were went out');
                }
                if ($mode === 'keys') {
                    $this->assertSame(10, $moves->count(), 'Each key moved once');
                }
            });
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            foreach (DB::select("SELECT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'shop_id' AND TABLE_NAME LIKE 'biz\\\\_%'") as $row) {
                DB::table($row->t)->where('shop_id', $shop->id)->delete();
            }
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            User::withTrashed()->whereKey($shop->id)->forceDelete();
        }
    }

    /** @return array<string, string> */
    protected function workerEnvironment(): array
    {
        $name = config('database.default');
        $connection = config("database.connections.{$name}");

        return array_merge(getenv(), [
            'APP_ENV' => 'testing', 'DB_CONNECTION' => (string) $name,
            'DB_HOST' => (string) ($connection['host'] ?? '127.0.0.1'), 'DB_PORT' => (string) ($connection['port'] ?? '3306'),
            'DB_DATABASE' => (string) $connection['database'], 'DB_USERNAME' => (string) ($connection['username'] ?? 'root'), 'DB_PASSWORD' => (string) ($connection['password'] ?? ''),
            'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array',
        ]);
    }
}
