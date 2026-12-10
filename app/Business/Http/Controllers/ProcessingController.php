<?php

namespace App\Business\Http\Controllers;

use App\Business\Models\Batch;
use App\Business\Models\Item;
use App\Business\Services\BooksException;
use App\Business\Services\ProcessingService;
use App\Business\Support\Num;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Business tools → Processing (docs/BUSINESS_TOOLS_BUILD.md, part 9). */
class ProcessingController extends BusinessController
{
    public const ROWS = 3;

    public function index(): View
    {
        $this->settings();

        return view('seller.business.processing.index', [
            'batches' => Batch::query()->with('lines.item')->latest('date')->latest('id')->paginate(20),
            'items' => Item::query()->active()->where('tracks_stock', true)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, ProcessingService $processing): RedirectResponse
    {
        $this->settings();
        // A row is empty, or has both its item and its quantity: half a row is a mistake to fix, never dropped
        $half = __('Give each item a quantity, or leave the whole row empty.');
        $data = $request->validate([
            'date' => ['required', 'date', 'before_or_equal:today'],
            'method' => ['required', 'in:weight,share'],
            'note' => ['nullable', 'string', 'max:300'],
            'in' => ['array'], 'in.*.item_id' => ['nullable', 'integer', 'required_with:in.*.quantity'], 'in.*.quantity' => ['nullable', 'required_with:in.*.item_id', 'numeric', 'gt:0', 'max:99999999'],
            'out' => ['array'], 'out.*.item_id' => ['nullable', 'integer', 'required_with:out.*.quantity'], 'out.*.quantity' => ['nullable', 'required_with:out.*.item_id', 'numeric', 'gt:0', 'max:99999999'], 'out.*.share' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'waste_quantity' => ['nullable', 'numeric', 'gt:0', 'max:99999999'], 'waste_description' => ['nullable', 'string', 'max:200'],
        ], [
            'in.*.item_id.required_with' => $half, 'in.*.quantity.required_with' => $half,
            'out.*.item_id.required_with' => $half, 'out.*.quantity.required_with' => $half,
        ]);
        $rows = function (array $lines, bool $share): array {
            $out = [];
            foreach ($lines as $line) {
                if (empty($line['item_id']) && empty($line['quantity'])) {
                    continue; // an empty row
                }
                $out[] = ['item' => Item::query()->findOrFail($line['item_id']), 'quantity' => Num::toInt((string) $line['quantity'], Num::QUANTITY)] + ($share ? ['share' => isset($line['share']) ? (string) $line['share'] : null] : []);
            }

            return $out;
        };
        $waste = ! empty($data['waste_quantity']) ? [['description' => $data['waste_description'] ?? __('Waste'), 'quantity' => Num::toInt((string) $data['waste_quantity'], Num::QUANTITY)]] : [];
        try {
            $batch = $processing->post($data['date'], $rows((array) ($data['in'] ?? []), false), $rows((array) ($data['out'] ?? []), true), $waste, $data['method'], $data['note'] ?? null, $request->user());
        } catch (BooksException $e) {
            return back()->withInput()->withErrors(['batch' => $e->getMessage()]);
        }

        return redirect()->route('seller.business.batches.show', $batch)->with('success', __('Batch saved.'));
    }

    public function show(int $batch): View
    {
        $this->settings();
        $row = Batch::query()->with('lines.item')->findOrFail($batch);

        return view('seller.business.processing.show', ['batch' => $row, 'yield' => ProcessingService::yield($row)]);
    }

    public function void(Request $request, int $batch, ProcessingService $processing): RedirectResponse
    {
        $this->settings();
        try {
            $processing->void(Batch::query()->findOrFail($batch), $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['batch' => $e->getMessage()]);
        }

        return back()->with('success', __('Undone.'));
    }
}
