<?php

namespace App\Http\Controllers\Customer;

use App\Business\Models\Party;
use App\Business\Services\AccountLinks;
use App\Business\Services\BooksException;
use App\Business\Support\BusinessContext;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** My Account → Business with shops: a worker's pay and shares, a customer's bills (Business tools). */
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
     * from My Account: it cannot open the Seller Centre any more.
     */
    public function export(Request $request, \App\Business\Services\Export $export): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $user = $request->user();
        abort_unless(self::canDownloadOwnRecords($user), 404);
        $path = BusinessContext::for($user, fn () => $export->zip());

        return response()->download($path, 'business-tools-'.now()->format('Y-m-d').'.zip', ['Content-Type' => 'application/zip'])->deleteFileAfterSend();
    }

    /** A former or suspended shop with Business tools records it may still take away. */
    public static function canDownloadOwnRecords(?User $user): bool
    {
        if ($user === null || $user->isSeller() || BusinessContext::for($user, fn () => \App\Business\Models\Setting::current()) === null) {
            return false;
        }

        return $user->status === 'suspended' || \App\Business\Billing\BusinessAccess::keptUntil($user) !== null;
    }
}
