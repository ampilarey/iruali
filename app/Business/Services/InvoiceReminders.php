<?php

namespace App\Business\Services;

use App\Business\Models\Doc;
use App\Business\Models\Party;
use App\Business\Support\BusinessContext;
use App\Models\User;
use App\Services\Sms\SmsManager;
use App\Support\Money;
use App\Support\SmsTypes;
use Illuminate\Support\Facades\URL;

/**
 * Reminding a customer of overdue invoices (docs/BUSINESS_TOOLS_BUILD.md, part 5): by SMS through
 * iruali's SMS service and its limits, at most once a week per customer, only when the shop presses
 * "Remind" or has switched automatic reminders on. A WhatsApp link the shop sends itself is always
 * offered too, and is not limited.
 */
class InvoiceReminders
{
    public const DAYS_BETWEEN = 7;

    public function __construct(protected SmsManager $sms) {}

    /** The customer's oldest overdue invoice, or null when nothing is overdue. */
    public function oldestOverdue(Party $customer): ?Doc
    {
        return Doc::query()->where('kind', 'sale')->where('party_id', $customer->getKey())->where('status', 'posted')
            ->whereColumn('paid', '<', 'total')->whereNotNull('due_date')->whereDate('due_date', '<', today()->toDateString())
            ->orderBy('due_date')->orderBy('id')->first();
    }

    /** The link the customer opens without an account (60 days). */
    public function link(Doc $doc): string
    {
        return URL::temporarySignedRoute('business.invoice.shared', now()->addDays(60), ['shop' => BusinessContext::requireShopId(), 'doc' => $doc->getKey()]);
    }

    /**
     * Send the SMS. Returns null when sent, or why it was not.
     */
    public function send(Party $customer, User $shop): ?string
    {
        if ($customer->reminded_at !== null && $customer->reminded_at->gt(now()->subDays(self::DAYS_BETWEEN))) {
            return __(':name was reminded on :date: one reminder a week at most.', ['name' => $customer->name, 'date' => $customer->reminded_at->format('j M')]);
        }
        if (trim((string) $customer->phone) === '') {
            return __(':name has no phone number.', ['name' => $customer->name]);
        }
        $doc = $this->oldestOverdue($customer);
        if ($doc === null) {
            return __(':name has no overdue invoice.', ['name' => $customer->name]);
        }
        $text = SmsTypes::render('business_invoice_reminder', [
            'shop' => $shop->shopName(),
            'number' => $doc->number,
            'amount' => Money::format($doc->openLaari() / 100),
            'date' => $doc->due_date?->format('j M'),
            'url' => $this->link($doc),
        ]);
        if ($text->text === '') {
            return __('Payment reminders by SMS are switched off by iruali.');
        }
        // Claimed before it is sent, in one conditional write: of two presses at once (or a press while
        // the daily run sends), only one finds the customer not reminded this week, and only it sends
        $before = $customer->reminded_at;
        $now = now();
        $claimed = Party::query()->whereKey($customer->getKey())
            ->where(fn ($q) => $q->whereNull('reminded_at')->orWhere('reminded_at', '<=', $now->copy()->subDays(self::DAYS_BETWEEN)))
            ->update(['reminded_at' => $now]);
        if ($claimed === 0) {
            $last = Party::query()->whereKey($customer->getKey())->value('reminded_at');

            return __(':name was reminded on :date: one reminder a week at most.', ['name' => $customer->name, 'date' => \Illuminate\Support\Carbon::parse((string) $last)->format('j M')]);
        }
        $result = $this->sms->send($customer->phone, $text);
        if (! $result->success) {
            // Not sent: the claim is given back (unless another reminder has claimed it since)
            Party::query()->whereKey($customer->getKey())->where('reminded_at', $now)->update(['reminded_at' => $before]);

            return __('The SMS could not be sent: :reason', ['reason' => (string) $result->providerResponse]);
        }
        $customer->forceFill(['reminded_at' => $now])->syncOriginalAttribute('reminded_at');

        return null;
    }

    /** A WhatsApp link with the reminder written out, for the shop to send from its own phone. */
    public function whatsApp(Party $customer, Doc $doc, User $shop): string
    {
        $words = __(':shop: invoice :number for :amount was due on :date. See it here: :url', [
            'shop' => $shop->shopName(), 'number' => $doc->number, 'amount' => Money::format($doc->openLaari() / 100), 'date' => $doc->due_date?->format('j M'), 'url' => $this->link($doc),
        ]);
        $digits = preg_replace('/\D+/', '', (string) $customer->phone) ?? '';
        $number = strlen($digits) === 7 ? '960'.$digits : $digits;

        return 'https://wa.me/'.$number.'?text='.rawurlencode($words);
    }
}
