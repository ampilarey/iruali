<?php

namespace App\Business\Http\Controllers;

use App\Business\Models\Account;
use App\Business\Models\Party;
use App\Business\Services\BooksException;
use App\Business\Services\PaymentService;
use App\Business\Services\WorkerService;
use App\Business\Support\Num;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Business tools → Workers and pay (docs/BUSINESS_TOOLS_BUILD.md, part 11). */
class WorkersController extends BusinessController
{
    public function index(WorkerService $workers): View
    {
        $this->settings();
        $rows = $workers->owedToAll();

        return view('seller.business.workers.index', ['rows' => $rows, 'total' => $rows->sum('total'), 'accounts' => $this->moneyAccounts()]);
    }

    public function entry(Request $request, int $party, WorkerService $workers): RedirectResponse
    {
        $this->settings();
        $worker = Party::query()->where('is_worker', true)->findOrFail($party);
        $data = $request->validate([
            'kind' => ['required', 'in:'.implode(',', WorkerService::KINDS)],
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:100'],
        ]);
        try {
            $workers->entry($worker, $data['kind'], Num::toInt((string) $data['amount'], Num::MONEY), $data['date'], $data['note'] ?? null, $request->user());
        } catch (BooksException $e) {
            return back()->withErrors(['worker' => $e->getMessage()]);
        }

        return back()->with('success', __('Saved.'));
    }

    public function pay(Request $request, int $party, PaymentService $payments, WorkerService $workers): RedirectResponse
    {
        $this->settings();
        $worker = Party::query()->where('is_worker', true)->findOrFail($party);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'account_id' => ['required', 'integer'],
        ]);
        $account = Account::query()->where('is_money', true)->findOrFail($data['account_id']);
        $amount = Num::toInt((string) $data['amount'], Num::MONEY);
        $advance = $amount > max(0, $workers->wagesOwed($worker));
        try {
            $payments->record($worker, 'out', $amount, $data['date'], $account, 'cash', null, $advance ? __('Advance') : __('Wages'), [], $request->user(), 'wages_owed');
        } catch (BooksException $e) {
            return back()->withErrors(['worker' => $e->getMessage()]);
        }

        return back()->with('success', $advance ? __('Saved. More than was owed: the rest is an advance :name owes back.', ['name' => $worker->name]) : __('Payment to :name saved.', ['name' => $worker->name]));
    }
}
