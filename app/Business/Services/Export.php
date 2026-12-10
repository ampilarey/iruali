<?php

namespace App\Business\Services;

use App\Business\Billing\ShopFeatureCharge;
use App\Business\Models\Account;
use App\Business\Models\Asset;
use App\Business\Models\Batch;
use App\Business\Models\BatchLine;
use App\Business\Models\Doc;
use App\Business\Models\DocLine;
use App\Business\Models\Entry;
use App\Business\Models\EntryLine;
use App\Business\Models\Expense;
use App\Business\Models\InboxItem;
use App\Business\Models\Item;
use App\Business\Models\ItemListing;
use App\Business\Models\ItemMap;
use App\Business\Models\Link;
use App\Business\Models\Location;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Models\PaymentDoc;
use App\Business\Models\Setting;
use App\Business\Models\StockCount;
use App\Business\Models\StockCountLine;
use App\Business\Models\StockLevel;
use App\Business\Models\StockMove;
use App\Business\Models\Transfer;
use App\Business\Models\Trip;
use App\Business\Models\TripMember;
use App\Business\Models\TripOutput;
use App\Business\Support\BusinessContext;
use App\Models\AiListing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Everything a shop keeps in Business tools, as CSV files in one zip (docs/BUSINESS_TOOLS_BUILD.md,
 * part 13): every table of its books, the photos of its receipts and, for the owner only, its own
 * iruali fees with their receipts (fees and receipts are the owner's, config/shop_staff.php owner_only:
 * a manager's or an accountant's download leaves them out). The shop owns its records and can take
 * them at any time, read-only included. Read through
 * the shop's own scope (its fees by its shop id), so nothing of another shop can be in it; written a
 * few hundred rows at a time to files on disk, so a big shop's download never has to fit in memory.
 */
class Export
{
    /** file name => model: every model in app/Business/Models (RecheckPart13Test checks none is missing) */
    public const FILES = [
        'settings.csv' => Setting::class,
        'people.csv' => Party::class,
        'accounts.csv' => Account::class,
        'entries.csv' => Entry::class,
        'entry_lines.csv' => EntryLine::class,
        'items.csv' => Item::class,
        'locations.csv' => Location::class,
        'stock_levels.csv' => StockLevel::class,
        'stock_moves.csv' => StockMove::class,
        'stock_counts.csv' => StockCount::class,
        'stock_count_lines.csv' => StockCountLine::class,
        'item_listings.csv' => ItemListing::class,
        'documents.csv' => Doc::class,
        'document_lines.csv' => DocLine::class,
        'payments.csv' => Payment::class,
        'payment_allocations.csv' => PaymentDoc::class,
        'expenses.csv' => Expense::class,
        'transfers.csv' => Transfer::class,
        'assets.csv' => Asset::class,
        'trips.csv' => Trip::class,
        'trip_members.csv' => TripMember::class,
        'trip_outputs.csv' => TripOutput::class,
        'batches.csv' => Batch::class,
        'batch_lines.csv' => BatchLine::class,
        'connections.csv' => Link::class,
        'inbox.csv' => InboxItem::class,
        'item_matches.csv' => ItemMap::class,
    ];

    /** What each file holds, for the README (in English, as the column names are) */
    public const ABOUT = [
        'settings.csv' => 'Your kind of business, the day the books are closed through, and stock options.',
        'people.csv' => 'Suppliers, customers and workers.',
        'accounts.csv' => 'The accounts of your books: cash, bank, stock, sales, each kind of expense...',
        'entries.csv' => 'Every entry in your books (one per purchase, sale, payment, expense...).',
        'entry_lines.csv' => 'The lines of each entry: account, person, debit and credit (each entry balances).',
        'items.csv' => 'Your stock items, with their unit, average cost and stock.',
        'locations.csv' => 'Where stock is kept.',
        'stock_levels.csv' => 'How much of each item is at each location.',
        'stock_moves.csv' => 'Every movement of stock in or out, with its cost.',
        'stock_counts.csv' => 'Stock counts.',
        'stock_count_lines.csv' => 'What each count expected and what was counted, by item.',
        'item_listings.csv' => 'Items linked to your listings on iruali.',
        'documents.csv' => 'Purchases and invoices (online sales too), with their totals and what is paid.',
        'document_lines.csv' => 'The lines of each purchase and invoice.',
        'payments.csv' => 'Money paid to suppliers and workers, and received from customers.',
        'payment_allocations.csv' => 'Which payment settled which purchase or invoice, and how much of it.',
        'expenses.csv' => 'Expenses; receipt_photo names the photo in the receipt_photos folder.',
        'transfers.csv' => 'Money moved between cash and bank, and the owner\'s money in and out.',
        'assets.csv' => 'Boats, fields and other assets that go on trips or harvests.',
        'trips.csv' => 'Trips, harvests or jobs, and how each was settled.',
        'trip_members.csv' => 'Who went on each trip, their share units and their share.',
        'trip_outputs.csv' => 'What each trip brought back (a removed line has voided_at).',
        'batches.csv' => 'Processing batches.',
        'batch_lines.csv' => 'What went into each batch, what came out, and the waste.',
        'connections.csv' => 'Trade connections with other businesses on iruali.',
        'inbox.csv' => 'Bills and payments other businesses sent you to confirm.',
        'item_matches.csv' => 'Which of your items each connected business\'s item is.',
    ];

    /** Columns never exported: internal paths and codes */
    public const HIDDEN = ['shop_id', 'receipt_path', 'code_hash'];

    /** iruali's own working columns of a fee, left out of fees.csv */
    public const FEE_HIDDEN = ['shop_id', 'seller_adjustment_id', 'receipt_sequence', 'warned_at', 'recorded_by'];

    /** Rows read at a time */
    protected const CHUNK = 500;

    /** @var list<string> temporary files to delete once the zip is written */
    protected array $temporary = [];

    /**
     * Write the zip to a temporary file and return its path (the caller deletes it). $withFees: the shop's
     * iruali fees and their receipts too, for the owner alone (never for staff).
     */
    public function zip(bool $withFees = false): string
    {
        $shopId = BusinessContext::requireShopId();
        $path = $this->temporaryFile(keep: true);
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            @unlink($path);

            throw new RuntimeException('The export could not be written');
        }
        try {
            $listed = [];
            foreach (self::FILES as $file => $model) {
                $zip->addFile($this->csv($model::query(), $model === Expense::class ? ['receipt_photo' => fn (Model $row) => $this->photoName($row)] : []), $file);
                $listed[$file] = self::ABOUT[$file];
            }
            if ($withFees) {
                $receipts = $this->receipts($zip, $shopId); // first: a paid fee gets its receipt number as it is shown
                $zip->addFile($this->csv(ShopFeatureCharge::query()->where('shop_id', $shopId), [], self::FEE_HIDDEN), 'fees.csv');
                $listed['fees.csv'] = 'Your Business tools fees to iruali: each charge, whether it is paid, and its receipt number.';
                if ($receipts > 0) {
                    $listed['fee_receipts/'] = 'iruali\'s receipt for each fee you paid, to open in a browser and print.';
                }
            }
            if ($this->photos($zip) > 0) {
                $listed['receipt_photos/'] = 'The photos of your expense receipts, named by expense (expenses.csv, receipt_photo).';
            }
            $zip->addFromString('README.txt', $this->readme($listed));
            if (! $zip->close()) {
                throw new RuntimeException('The export could not be written');
            }
        } catch (\Throwable $e) {
            @unlink($path);

            throw $e;
        } finally {
            foreach ($this->temporary as $file) {
                @unlink($file);
            }
            $this->temporary = [];
        }

        return $path;
    }

    /**
     * One table as a CSV file on disk: its columns as they are in the database (also with no rows), then
     * the rows, read CHUNK at a time.
     *
     * @param  Builder<covariant Model>  $query
     * @param  array<string, \Closure(Model): string>  $extra  columns worked out from each row
     * @param  list<string>  $hidden
     */
    protected function csv(Builder $query, array $extra = [], array $hidden = self::HIDDEN): string
    {
        $file = $this->temporaryFile();
        $out = fopen($file, 'w');
        if ($out === false) {
            throw new RuntimeException('The export could not be written');
        }
        fwrite($out, "\xEF\xBB\xBF");
        $columns = array_values(array_diff(Schema::getColumnListing($query->getModel()->getTable()), $hidden));
        fputcsv($out, array_merge($columns, array_keys($extra)), ',', '"', '\\');
        $query->chunkById(self::CHUNK, function ($rows) use ($out, $columns, $extra) {
            foreach ($rows as $row) {
                $values = $row->getAttributes();
                $cells = array_map(fn (string $column) => $values[$column] ?? null, $columns);
                foreach ($extra as $value) {
                    $cells[] = $value($row);
                }
                fputcsv($out, array_map(fn ($value) => $this->cell($value), $cells), ',', '"', '\\');
            }
        });
        fclose($out);

        return $file;
    }

    protected function cell(mixed $value): string
    {
        $text = is_array($value) ? (string) json_encode($value) : (string) $value;

        // A cell starting with = + - @ is written as text, never run as a formula by a spreadsheet
        return preg_match('/^[=+\-@\t\r]/', $text) && ! is_numeric($text) ? "'".$text : $text;
    }

    /** An expense's photo as it is named in the zip; empty without one */
    protected function photoName(Model $row): string
    {
        return $row->getAttribute('receipt_path') ? 'receipt_photos/expense-'.$row->getKey().'.jpg' : '';
    }

    /** The receipt photos that are still on the disk, added straight from it (never read into memory) */
    protected function photos(ZipArchive $zip): int
    {
        $disk = Storage::disk(AiListing::DISK);
        $added = 0;
        Expense::query()->whereNotNull('receipt_path')->chunkById(self::CHUNK, function ($rows) use ($zip, $disk, &$added) {
            foreach ($rows as $row) {
                $path = (string) $row->receipt_path;
                if ($path !== '' && $disk->exists($path)) {
                    $zip->addFile($disk->path($path), $this->photoName($row));
                    $added++;
                }
            }
        });

        return $added;
    }

    /** iruali's receipt for each fee the shop paid, as the page it opens in Seller Centre → Business tools */
    protected function receipts(ZipArchive $zip, int $shopId): int
    {
        $added = 0;
        ShopFeatureCharge::query()->where('shop_id', $shopId)->where('status', ShopFeatureCharge::PAID)->chunkById(self::CHUNK, function ($charges) use ($zip, &$added) {
            foreach ($charges as $charge) {
                app(\App\Services\GstService::class)->numberBusinessReceipt($charge); // as opening the receipt does
                if (! $charge->receipt_number) {
                    continue;
                }
                $file = $this->temporaryFile();
                file_put_contents($file, view('business.receipt', ['charge' => $charge, 'back' => null])->render());
                $zip->addFile($file, 'fee_receipts/'.preg_replace('/[^A-Za-z0-9._-]/', '-', (string) $charge->receipt_number).'.html');
                $added++;
            }
        });

        return $added;
    }

    /** @param  array<string, string>  $listed  file or folder => what it holds */
    protected function readme(array $listed): string
    {
        $lines = [
            'Business tools export from iruali, made '.now()->toDateTimeString().'.',
            'Amounts are in MVR; quantities in each item\'s unit. One CSV file per kind of record; ids link the files',
            '(for example entry_lines.entry_id is entries.id, payment_allocations.payment_id is payments.id).',
            '',
            'Files:',
        ];
        foreach ($listed as $file => $about) {
            $lines[] = '- '.$file.': '.$about;
        }

        return implode("\n", $lines)."\n";
    }

    /** A new temporary file; deleted once the zip is written unless it is the zip itself ($keep) */
    protected function temporaryFile(bool $keep = false): string
    {
        $file = tempnam(sys_get_temp_dir(), 'bizexport');
        if ($file === false) {
            throw new RuntimeException('No temporary file for the export');
        }
        if (! $keep) {
            $this->temporary[] = $file;
        }

        return $file;
    }
}
