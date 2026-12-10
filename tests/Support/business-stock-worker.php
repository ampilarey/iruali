<?php

/*
 * Run by Business\StockConcurrencyTest, several at once: boots the app, waits for the shared start
 * time, then moves one item's stock as a busy shop would, and prints what it managed.
 *
 *   php tests/Support/business-stock-worker.php <start unix time> <shop id> <item id> <mix|last|keys>
 */

use App\Business\Models\Item;
use App\Business\Services\BooksException;
use App\Business\Services\StockLedger;
use App\Business\Support\BusinessContext;
use Illuminate\Contracts\Console\Kernel;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $start, $shop, $itemId, $mode] = $argv + [null, 0, 0, 0, 'mix'];
while (microtime(true) < (float) $start) {
    usleep(500);
}

BusinessContext::set((int) $shop);
$ledger = app(StockLedger::class);
$item = Item::query()->findOrFail((int) $itemId);
$done = 0;
foreach (range(1, 15) as $i) {
    try {
        match ($mode) {
            // ten in at 2.00 a kg and five out each: four workers leave 20 kg more
            'mix' => $ledger->move($item, $i % 3 === 0 ? -1000 : 1000, $i % 3 === 0 ? 'issue' : 'receipt', today(), $i % 3 === 0 ? null : 20000),
            // all reach for the same last units
            'last' => $ledger->move($item, -1000, 'issue', today()),
            // all send the same ten keys
            'keys' => $i <= 10 ? $ledger->move($item, 1000, 'receipt', today(), 20000, 'race:'.$i) : null,
        };
        $done++;
    } catch (BooksException) {
        // not enough stock: refused, as it should be
    }
}

echo 'done '.$done;
