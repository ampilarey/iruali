<?php

namespace App\Http\Controllers\Customer;

use App\Business\Billing\BusinessAccess;
use App\Business\Models\Party;
use App\Business\Services\AccountLinks;
use App\Business\Services\Balances;
use App\Business\Services\Books;
use App\Business\Services\BooksException;
use App\Business\Services\Reports;
use App\Business\Support\BusinessContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * My Account → Business with shops: a worker's pay and shares, a customer's bills (Business tools); and
 * Business records, for a shop that closed or is suspended.
 */
class BusinessAccountController extends Controller
{
    public function index(Request $request, AccountLinks $links): View
    {
        return view('account.business', ['rows' => $links->overview($request->user())]);
    }

    /** The link a shop sent: opened signed in, then accepted with a button. */
    public function show(Request $request, int $shop, int $party): View
    {
        $owner = User::query()->findOrFail($shop);
        $person = BusinessContext::for($owner, fn () => Party::query()->findOrFail($party));

        // A link sent before the shop last linked or unlinked the person no longer works
        return view('account.business-link', ['shop' => $owner, 'party' => $person, 'stale' => ! AccountLinks::current($person, $request->query('v'))]);
    }

    public function accept(Request $request, int $shop, int $party, AccountLinks $links): RedirectResponse
    {
        $owner = User::query()->findOrFail($shop);
        try {
            BusinessContext::for($owner, fn () => $links->link($request->user(), Party::query()->findOrFail($party), $request->query('v')));
        } catch (BooksException $e) {
            return back()->withErrors(['link' => $e->getMessage()]);
        }

        return redirect()->route('account.business')->with('success', __('Linked: :shop can now show you what is about you.', ['shop' => $owner->shopName()]));
    }

    public function answer(Request $request, int $shop, int $doc, AccountLinks $links): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', 'in:confirmed,questioned'], 'note' => ['nullable', 'required_if:status,questioned', 'string', 'max:500']]);
        try {
            $links->answer($request->user(), $shop, $doc, $data['status'], $data['note'] ?? null);
        } catch (BooksException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $data['status'] === 'confirmed' ? __('Thank you: the shop sees it is confirmed.') : __('The shop sees your question.'));
    }

    /**
     * A shop that closed (for 90 days) or is suspended can still download its own Business tools records
     * from My Account: it cannot open the Seller Centre any more. The one downloading is the owner (the
     * shop's own account), so its fees and their receipts are in it.
     */
    public function export(Request $request, \App\Business\Services\Export $export): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $user = $request->user();
        abort_unless(self::canDownloadOwnRecords($user), 404);
        $path = BusinessContext::for($user, fn () => $export->zip(withFees: true));

        return response()->download($path, 'business-tools-'.now()->format('Y-m-d').'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /**
     * My Account → Business records: what a closed shop (for 90 days) or a suspended one still has in its
     * Business tools, read-only (docs/BUSINESS_TOOLS_TERMS_DRAFT.md, item 7): what each person owes or is
     * owed, the stock's value, this year's profit, the day the books are closed through, and the download.
     */
    public function records(Request $request, Books $books, Reports $reports, Balances $balances): View
    {
        $user = $request->user();
        abort_unless(self::canDownloadOwnRecords($user), 404);

        return view('account.business-records', BusinessContext::for($user, fn () => [
            'shop' => $user,
            'settings' => \App\Business\Models\Setting::current(),
            'people' => $balances->everyone(),
            'stock' => $books->balance('stock'),
            'profit' => $reports->profit(today()->startOfYear(), today())['net'],
            'until' => $user->status === 'suspended' ? null : BusinessAccess::keptUntil($user),
        ]));
    }

    /** A former or suspended shop with Business tools records it may still see and take away. */
    public static function canDownloadOwnRecords(?User $user): bool
    {
        return BusinessAccess::keepsRecords($user);
    }
}
