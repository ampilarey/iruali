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
    public function show(int $shop, int $party): View
    {
        $owner = User::query()->findOrFail($shop);
        $person = BusinessContext::for($owner, fn () => Party::query()->findOrFail($party));

        return view('account.business-link', ['shop' => $owner, 'party' => $person]);
    }

    public function accept(Request $request, int $shop, int $party, AccountLinks $links): RedirectResponse
    {
        $owner = User::query()->findOrFail($shop);
        try {
            BusinessContext::for($owner, fn () => $links->link($request->user(), Party::query()->findOrFail($party)));
        } catch (BooksException $e) {
            return back()->withErrors(['link' => $e->getMessage()]);
        }

        return redirect()->route('account.business')->with('success', __('Linked: :shop can now show you what is about you.', ['shop' => $owner->shopName()]));
    }

    public function answer(Request $request, int $shop, int $doc, AccountLinks $links): RedirectResponse
    {
        $data = $request->validate(['status' => ['required', 'in:confirmed,questioned'], 'note' => ['nullable', 'required_if:status,questioned', 'string', 'max:500']]);
        $links->answer($request->user(), $shop, $doc, $data['status'], $data['note'] ?? null);

        return back()->with('success', $data['status'] === 'confirmed' ? __('Thank you: the shop sees it is confirmed.') : __('The shop sees your question.'));
    }
}
