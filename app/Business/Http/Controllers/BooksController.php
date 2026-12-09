<?php

namespace App\Business\Http\Controllers;

use App\Business\Models\Account;
use App\Business\Services\Books;
use App\Business\Services\BooksException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Business tools → Books (docs/BUSINESS_TOOLS_BUILD.md, part 2): the money accounts with their balances
 * (cash, bank, and any the shop adds), the expense categories (the starting ones and the shop's own),
 * and "close the books through" a day.
 */
class BooksController extends BusinessController
{
    public function index(Books $books): View
    {
        $settings = $this->settings();
        $books->ensureAccounts();
        $money = Account::query()->where('is_money', true)->where('archived', false)->orderBy('sort')->orderBy('id')->get();

        return view('seller.business.books', [
            'settings' => $settings,
            'money' => $money,
            'balances' => $money->mapWithKeys(fn (Account $account) => [$account->getKey() => $books->balance($account)]),
            // The expense categories: the starting ones ("expense.fuel") and the shop's own (no key)
            'expenses' => Account::query()->where('type', 'expense')->where(fn ($q) => $q->where('key', 'like', 'expense.%')->orWhereNull('key'))->orderBy('sort')->orderBy('name')->get(),
        ]);
    }

    /** A money account (another bank account, a cash box) or an expense category of the shop's own. */
    public function storeAccount(Request $request, Books $books): RedirectResponse
    {
        $this->settings();
        $books->ensureAccounts();
        $data = $request->validate([
            'kind' => ['required', 'in:money,expense'],
            'name' => ['required', 'string', 'max:100'],
        ]);
        $name = trim($data['name']);
        if (Account::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
            return back()->withInput()->withErrors(['name' => __('There is already an account with this name.')]);
        }
        Account::query()->create([
            'name' => $name,
            'type' => $data['kind'] === 'money' ? 'asset' : 'expense',
            'is_money' => $data['kind'] === 'money',
            'sort' => (int) Account::query()->max('sort') + 10,
        ]);

        return back()->with('success', __(':name was added.', ['name' => $name]));
    }

    /** Close the books through a day: the shop's owner only (owner_only in config/shop_staff.php, part 11). */
    public function close(Request $request, Books $books): RedirectResponse
    {
        $this->settings();
        $data = $request->validate(['closed_through' => ['required', 'date', 'before_or_equal:today']]);
        try {
            $books->closeThrough($data['closed_through']);
        } catch (BooksException $e) {
            return back()->withErrors(['closed_through' => $e->getMessage()]);
        }

        return back()->with('success', __('The books are closed through :date.', ['date' => \Illuminate\Support\Carbon::parse($data['closed_through'])->format('j M Y')]));
    }

    /**
     * Everything, as CSV files in one zip (part 13): open while any feature can be read. The shop's fees
     * and their receipts only for the owner, who alone may open them (owner_only seller.business.receipt).
     */
    public function export(\App\Business\Services\Export $export): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $this->settings();
        $path = $export->zip(withFees: \App\Support\CurrentShop::can('seller.business.receipt'));

        return response()->download($path, 'business-tools-'.now()->format('Y-m-d').'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }
}
