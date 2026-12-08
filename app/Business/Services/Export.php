<?php

namespace App\Business\Services;

use App\Business\Models\Account;
use App\Business\Models\Asset;
use App\Business\Models\Batch;
use App\Business\Models\BatchLine;
use App\Business\Models\Doc;
use App\Business\Models\DocLine;
use App\Business\Models\Entry;
use App\Business\Models\EntryLine;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Models\StockMove;
use App\Business\Models\Transfer;
use App\Business\Models\Trip;
use App\Business\Models\TripMember;
use App\Business\Models\TripOutput;
use App\Business\Support\BusinessContext;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use ZipArchive;

/**
 * Everything a shop keeps in Business tools, as CSV files in one zip (docs/BUSINESS_TOOLS_BUILD.md,
 * part 13): the shop owns its records and can take them at any time, read-only included. Read through
 * the shop's own scope, so nothing of another shop can be in it.
 */
class Export
{
    /** file name => model */
    public const FILES = [
        'people.csv' => Party::class, 'accounts.csv' => Account::class, 'entries.csv' => Entry::class, 'entry_lines.csv' => EntryLine::class,
        'items.csv' => Item::class, 'stock_moves.csv' => StockMove::class, 'documents.csv' => Doc::class, 'document_lines.csv' => DocLine::class,
        'payments.csv' => Payment::class, 'expenses.csv' => Expense::class, 'transfers.csv' => Transfer::class,
        'assets.csv' => Asset::class, 'trips.csv' => Trip::class, 'trip_members.csv' => TripMember::class, 'trip_outputs.csv' => TripOutput::class,
        'batches.csv' => Batch::class, 'batch_lines.csv' => BatchLine::class,
    ];

    /** Columns never exported: internal paths and codes */
    public const HIDDEN = ['shop_id', 'receipt_path', 'code_hash'];

    /** Write the zip to a temporary file and return its path (the caller deletes it). */
    public function zip(): string
    {
        BusinessContext::requireShopId();
        $path = tempnam(sys_get_temp_dir(), 'bizexport');
        if ($path === false) {
            throw new RuntimeException('No temporary file for the export');
        }
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The export could not be written');
        }
        foreach (self::FILES as $file => $model) {
            $zip->addFromString($file, $this->csv($model));
        }
        $zip->addFromString('README.txt', 'Business tools export from iruali, made '.now()->toDateTimeString().".\nAmounts are in MVR; quantities in each item's unit. One CSV file per kind of record.\n");
        $zip->close();

        return $path;
    }

    /** @param class-string<Model> $model */
    protected function csv(string $model): string
    {
        $out = fopen('php://temp', 'w+');
        if ($out === false) {
            return '';
        }
        fwrite($out, "\xEF\xBB\xBF");
        $header = null;
        $model::query()->orderBy('id')->chunk(500, function ($rows) use ($out, &$header) {
            foreach ($rows as $row) {
                $data = array_diff_key($row->getAttributes(), array_flip(self::HIDDEN));
                if ($header === null) {
                    $header = array_keys($data);
                    fputcsv($out, $header, ',', '"', '\\');
                }
                fputcsv($out, array_map(function ($value) {
                    $text = is_array($value) ? (string) json_encode($value) : (string) $value;

                    // A cell starting with = + - @ is written as text, never run as a formula by a spreadsheet
                    return preg_match('/^[=+\-@\t\r]/', $text) && ! is_numeric($text) ? "'".$text : $text;
                }, array_values($data)), ',', '"', '\\');
            }
        });
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
