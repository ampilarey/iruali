<?php

namespace App\Business\Services;

use App\Business\Billing\BusinessAccess;
use App\Business\Models\Doc;
use App\Business\Models\Party;
use App\Business\Support\BusinessContext;
use App\Models\User;
use App\Support\BusinessAccounts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

/**
 * A person in a shop's books linked to their own iruali account. A worker then sees their wages and
 * shares (My Account and Telegram /mypay); a customer without a shop of their own sees the invoices
 * sent to them and confirms or questions each. They see only what is about them.
 */
class AccountLinks
{
    public function __construct(protected Books $books) {}

    /**
     * The link the shop sends the person (14 days); they open it signed in to their own account. It
     * works once: when someone has accepted it, the person is linked and the link is dead. A person
     * already linked gets no new link until the shop unlinks them. The link carries the person's
     * account_version (counted up each time their account is linked or taken off), so a link sent before
     * an unlink does not work after it.
     */
    public function inviteUrl(Party $party): string
    {
        if ($party->user_id !== null) {
            throw new BooksException(__(':name is already linked to an iruali account. Unlink them first to send a new link.', ['name' => $party->name]));
        }

        return URL::temporarySignedRoute('business.account.link', now()->addDays(14), ['shop' => BusinessContext::requireShopId(), 'party' => $party->getKey(), 'v' => (int) $party->account_version]);
    }

    /** Whether a link made at this account_version (its signed "v"; none on links made before it was kept) is still the person's current one. */
    public static function current(Party $party, mixed $version): bool
    {
        return (int) (is_numeric($version) ? $version : 0) === (int) $party->account_version;
    }

    public function link(User $user, Party $party, mixed $version = 0): void
    {
        $shop = User::query()->findOrFail(BusinessContext::requireShopId());
        if ((int) $user->getKey() === (int) $shop->getKey()) {
            throw new BooksException(__('That is your own shop.'));
        }
        if (! BusinessAccess::on($shop, 'people')) {
            throw new BooksException(__('This shop cannot link accounts just now.'));
        }
        DB::transaction(function () use ($user, $party, $version) {
            $locked = Party::query()->whereKey($party->getKey())->lockForUpdate()->firstOrFail();
            if ($locked->user_id !== null) {
                // Used already: never moved to another account
                if ((int) $locked->user_id !== (int) $user->getKey()) {
                    throw new BooksException(__('This link has been used. Ask the shop for a new one.'));
                }

                return;
            }
            // Made before the person's account was last linked or taken off (the shop unlinked them since)
            if (! self::current($locked, $version)) {
                throw new BooksException(__('This link no longer works. Ask the shop for a new one.'));
            }
            // Another person of the shop's linked to this account is taken off it (one account, one person)
            Party::query()->where('user_id', $user->getKey())->whereKeyNot($locked->getKey())->increment('account_version', 1, ['user_id' => null, 'account_changed_at' => now()]);
            $locked->forceFill(['user_id' => $user->getKey(), 'account_version' => (int) $locked->account_version + 1, 'account_changed_at' => now()])->save();
        });
    }

    /**
     * The shop takes the person's account off them: they no longer see anything here, a new link can be
     * sent, and any link sent before stops working.
     */
    public function unlink(Party $party): void
    {
        DB::transaction(function () use ($party) {
            $locked = Party::query()->whereKey($party->getKey())->lockForUpdate()->firstOrFail();
            $locked->forceFill(['user_id' => null, 'account_version' => (int) $locked->account_version + 1, 'account_changed_at' => now()])->save();
        });
        $party->forceFill(['user_id' => null])->syncOriginalAttribute('user_id');
    }

    /**
     * Everything about this account in every shop that linked it. Their pay (wages below zero: an
     * advance they owe back) shows while they are a worker, and after that while anything is owed
     * either way, archived or not ("pay").
     *
     * @return list<array{shop: User, party: Party, balance: int, wages: int, shares: int, pay: bool, docs: \Illuminate\Support\Collection<int, Doc>, statement: string}>
     */
    public function overview(User $user): array
    {
        $out = [];
        foreach (BusinessAccounts::for((int) $user->getKey()) as $row) {
            $shop = User::query()->find($row['shop_id']);
            // A shop whose records it can no longer read itself (closed, suspended, or past its 90 days) is not shown
            if ($shop === null || ! \App\Business\Billing\BusinessAccess::readable($shop, 'people')) {
                continue;
            }
            $out[] = BusinessContext::for($shop, function () use ($shop, $row) {
                $party = Party::query()->findOrFail($row['party_id']);
                $wages = -$this->books->partyBalanceIn('wages_owed', $party);
                $shares = -$this->books->partyBalanceIn('shares_owed', $party);

                return [
                    'shop' => $shop,
                    'party' => $party,
                    'balance' => $this->books->partyBalance($party),
                    'wages' => $wages,
                    'shares' => $shares,
                    'pay' => $party->is_worker || $wages !== 0 || $shares !== 0,
                    'docs' => Doc::query()->where('kind', 'sale')->where('party_id', $party->getKey())->where('status', 'posted')->latest('date')->limit(20)->get(),
                    'statement' => URL::temporarySignedRoute('business.statement.shared', now()->addDays(2), ['shop' => $shop->getKey(), 'party' => $party->getKey(), 'from' => now()->startOfYear()->toDateString(), 'to' => now()->toDateString()]),
                ];
            });
        }

        return $out;
    }

    /** The customer's own answer on an invoice sent to them. */
    public function answer(User $user, int $shopId, int $docId, string $status, ?string $note = null): void
    {
        $shop = User::query()->findOrFail($shopId);
        $number = BusinessContext::for($shop, function () use ($user, $docId, $status, $note, $shop) {
            $doc = Doc::query()->where('kind', 'sale')->where('status', 'posted')->findOrFail($docId);
            $party = Party::query()->where('user_id', $user->getKey())->find($doc->party_id);
            abort_if($party === null, 404);
            if (! BusinessAccess::on($shop, 'selling')) {
                throw new BooksException(__('This shop cannot take answers on its invoices just now.'));
            }
            $doc->forceFill(['customer_status' => $status === 'confirmed' ? 'confirmed' : 'questioned', 'customer_note' => $note !== null ? mb_substr(trim($note), 0, 500) : null])->save();

            return $doc->number;
        });
        // A question opens a message thread with the shop about the invoice
        if ($status !== 'confirmed' && $note !== null && trim($note) !== '') {
            $messages = app(\App\Services\MessagingService::class);
            $messages->send($messages->tradeConversation($user, $shop, (string) $number), $user, 'customer', $note);
        }
    }

    /** Telegram /mypay: a short line per shop. */
    public function summary(User $user): string
    {
        $rows = $this->overview($user);
        if ($rows === []) {
            return 'No shop has linked you in its records yet. A shop can send you a link from its Business tools.';
        }
        $lines = ['Your pay and bills:'];
        foreach ($rows as $row) {
            $parts = [];
            if ($row['pay']) {
                $parts[] = $row['wages'] < 0 ? 'advance you owe back '.\App\Support\Money::format(-$row['wages'] / 100) : 'wages owed '.\App\Support\Money::format($row['wages'] / 100);
                $parts[] = 'shares owed '.\App\Support\Money::format($row['shares'] / 100);
            }
            if ($row['party']->is_customer && $row['balance'] > 0) {
                $parts[] = 'you owe '.\App\Support\Money::format($row['balance'] / 100);
            }
            $lines[] = '• '.$row['shop']->shopName().': '.($parts === [] ? 'nothing owed' : implode(', ', $parts));
        }
        $lines[] = 'Details: '.route('account.business');

        return implode("\n", $lines);
    }
}
