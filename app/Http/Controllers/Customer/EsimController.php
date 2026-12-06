<?php

namespace App\Http\Controllers\Customer;

use App\Http\Controllers\Controller;
use App\Models\EsimLocation;
use App\Models\EsimOrder;
use App\Models\EsimPackage;
use App\Models\Order;
use App\Services\Esim\EsimAccessClient;
use App\Services\Esim\EsimCatalogue;
use App\Services\Esim\EsimOrderService;
use App\Services\Esim\EsimPricing;
use App\Services\Esim\EsimProvisioner;
use App\Services\NotificationService;
use App\Services\PaymentService;
use App\Support\OwnShop;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * /esim: travel eSIMs (docs/ESIM_PLAN.md, step 2). Choose a destination and a plan, pay by card, and
 * the eSIM's QR code appears on the order page. Signed in or as a guest.
 */
class EsimController extends Controller
{
    /**
     * On sale, or being looked at by an admin before it is switched on (a notice says so).
     */
    protected function open(Request $request): bool
    {
        return EsimOrderService::selling() || ($request->user()?->isAdmin() && EsimAccessClient::configured() && OwnShop::get() !== null);
    }

    /** Day-pass plans are offered: on sale, or an admin looking before the switch is on. */
    protected function daily(Request $request): bool
    {
        return EsimOrderService::sellingDaily() || (bool) $request->user()?->isAdmin();
    }

    public function index(Request $request)
    {
        abort_unless($this->open($request), 404);
        // Destinations with at least one plan on sale
        $withPlans = EsimPackage::sellable()->where('data_type', 1)->distinct()->pluck('location_code')->all();
        $locations = EsimLocation::where('available', true)->whereIn('code', $withPlans)->orderBy('name')->get();
        $featured = collect(EsimCatalogue::featured())->map(fn (string $code) => $locations->firstWhere('code', $code))->filter()->values();
        // The country list starts with where Maldivians travel most (those not already shown as cards), then A to Z
        $common = array_flip(array_values(array_diff(EsimCatalogue::common(), $featured->pluck('code')->all())));
        $locations = $locations->sortBy(fn (EsimLocation $l) => [$common[$l->code] ?? PHP_INT_MAX, $l->name])->values();

        return view('esim.index', [
            'featured' => $featured,
            // Global plans first, then the regions covering the most countries
            'regions' => $locations->where('type', 2)->sortBy(fn (EsimLocation $l) => [str_starts_with($l->code, 'GL-') ? 0 : 1, -count((array) $l->countries), $l->name])->values(),
            'countries' => $locations->where('type', 1)->values(),
            'preview' => ! EsimOrderService::selling(),
        ]);
    }

    public function show(Request $request, string $code, EsimPricing $pricing, PaymentService $payments)
    {
        abort_unless($this->open($request), 404);
        $location = EsimLocation::where('code', strtoupper($code))->where('available', true)->firstOrFail();
        $packages = EsimPackage::sellable()->where('location_code', $location->code)->where('data_type', 1)->orderBy('volume')->orderBy('duration')->get();
        abort_if($packages->isEmpty(), 404);
        // Day-pass plans (a fresh amount each day), when they are on sale or an admin is trying one
        $daily = $this->daily($request) ? EsimPackage::sellable()->where('location_code', $location->code)->where('data_type', '!=', 1)->orderBy('volume')->orderBy('price')->get() : collect();

        return view('esim.show', [
            'location' => $location,
            'packages' => $packages,
            'daily' => $daily,
            'dailyPreview' => $daily->isNotEmpty() && ! EsimOrderService::sellingDaily(),
            'pricing' => $pricing,
            'payWith' => EsimOrderService::payWith(),
            'preview' => ! EsimOrderService::selling(),
            'networks' => $packages->flatMap(fn (EsimPackage $p) => collect((array) $p->networks)->flatMap(fn ($n) => collect($n['operators'] ?? [])->pluck('name')))->filter()->unique()->values(),
        ]);
    }

    /** "Apply" beside the promo code: what it takes off the chosen plan. Nothing is used up until the order is made. */
    public function promo(Request $request, string $code, EsimOrderService $esims, EsimPricing $pricing)
    {
        abort_unless($this->open($request), 404);
        $data = $request->validate(['package' => ['required', 'integer'], 'promo' => ['required', 'string', 'max:50'], 'days' => ['nullable', 'integer', 'min:1', 'max:'.EsimOrderService::MAX_DAYS]]);
        $package = EsimPackage::sellable()->where('location_code', strtoupper($code))->whereKey($data['package'])->firstOrFail();
        abort_if($package->isDaily() && ! $this->daily($request), 404);
        $price = $pricing->price($package, $package->isDaily() ? (int) ($data['days'] ?? 1) : 1);
        try {
            $promo = $esims->promo($data['promo'], $price, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json(['ok' => true, 'package' => $package->id, 'discount' => \App\Support\Money::format($promo['amount']), 'total' => \App\Support\Money::format($price - $promo['amount']),
            'message' => __(':code applied: :amount off.', ['code' => $promo['voucher']->code, 'amount' => \App\Support\Money::format($promo['amount'])])]);
    }

    protected function isPromoProblem(RuntimeException $e): bool
    {
        return in_array($e->getMessage(), [__('This promo code is not valid for travel eSIMs.'), __('Voucher not yet valid.'), __('Voucher expired.'), __('Voucher usage limit reached.'), __('Order does not meet minimum amount for this voucher.')], true);
    }

    public function buy(Request $request, string $code, EsimOrderService $esims, PaymentService $payments)
    {
        abort_unless($this->open($request), 404);
        $guest = $request->user() === null;
        $data = $request->validate([
            'package' => ['required', 'integer'],
            'name' => [$guest ? 'required' : 'nullable', 'string', 'max:120'],
            'email' => [$guest ? 'required' : 'nullable', 'email:rfc', 'max:255'],
            // A Maldivian number (the link is texted to it), unless the buyer ticks that they have none: then the email is enough
            'no_mv_number' => ['nullable', 'boolean'],
            'phone' => [$guest && ! $request->boolean('no_mv_number') ? 'required' : 'nullable', 'string', 'max:20', 'regex:/^[0-9+ ]{7,20}$/'],
            'promo' => ['nullable', 'string', 'max:50'],
            'days' => ['nullable', 'integer', 'min:1', 'max:'.EsimOrderService::MAX_DAYS], // of a day-pass plan
            'confirm_contact' => $guest ? ['accepted'] : ['nullable'],
            'agree' => ['accepted'],
        ], [
            'confirm_contact.accepted' => __('Please check your email and mobile number, then tick the box to confirm they are correct.'),
            'phone.regex' => __('Enter a Maldivian mobile number (7 digits starting with 7 or 9), or tick "I don\'t have a Maldivian number".'),
            'phone.required' => __('Enter a Maldivian mobile number (7 digits starting with 7 or 9), or tick "I don\'t have a Maldivian number".'),
            'agree.accepted' => __('Please tick the box to accept the terms and that an installed eSIM cannot be refunded.'),
            'package.required' => __('Choose a plan first.'),
        ]);
        if ($guest) {
            if ($request->boolean('no_mv_number')) {
                $data['phone'] = null; // email only
            } elseif (! \App\Services\Sms\PhoneNumber::normalize($data['phone'] ?? null)) {
                return back()->withErrors(['phone' => __('Enter a Maldivian mobile number (7 digits starting with 7 or 9), or tick "I don\'t have a Maldivian number".')])->withInput();
            }
        }
        $package = EsimPackage::sellable()->where('location_code', strtoupper($code))->whereKey($data['package'])->first();
        if (! $package) {
            return back()->withErrors(['package' => __('This plan is no longer available. Please choose another one.')])->withInput();
        }
        // An email to send the eSIM to: a signed-in customer without one is asked for it
        if (! $guest && blank($request->user()->email) && blank($data['email'] ?? null)) {
            return back()->withErrors(['email' => __('Enter an email address: your eSIM is sent there.')])->withInput();
        }
        if (EsimOrderService::payWith() === null) {
            NotificationService::error(__('Payment is not available right now, so eSIMs can\'t be bought. Please try again later.'));

            return back()->withInput();
        }

        try {
            // A signed-in customer with no email on the account buys as that account, with the email kept on the order
            $esim = $esims->purchase($request->user(), $package, ['name' => $data['name'] ?? null, 'email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null], $request->user()?->isAdmin() ?? false, $data['promo'] ?? null, (int) ($data['days'] ?? 1));
        } catch (RuntimeException $e) {
            return back()->withErrors([filled($data['promo'] ?? null) && $this->isPromoProblem($e) ? 'promo' : 'package' => $e->getMessage()])->withInput();
        }
        $order = $esim->order;
        if (! $guest && blank($request->user()->email) && filled($data['email'] ?? null)) {
            $order->forceFill(['guest_email' => mb_strtolower(trim((string) $data['email']))])->save();
        }
        // An account opened with just an SMS code: the name and email typed here are kept on it
        $request->user()?->fillMissingContact($data['name'] ?? null, $data['email'] ?? null);

        if ($transfer = $this->byTransfer($order)) {
            return $transfer;
        }

        try {
            return redirect()->away($payments->startBmlPayment($order));
        } catch (Throwable $e) {
            report($e);
            NotificationService::error(__('Your order is saved, but we could not reach the payment page. Please use "Pay now" to try again.'));

            return redirect()->to($order->customerUrl());
        }
    }

    /**
     * An order to pay by bank transfer (the card gateway is off): the buyer is emailed the link to the order
     * page, the team is told, and the buyer is sent to that page, which shows the account and takes the slip.
     * The eSIM is issued when an admin confirms the transfer. Null for a card order.
     */
    protected function byTransfer(Order $order): ?\Illuminate\Http\RedirectResponse
    {
        if ($order->payment_method !== \App\Services\ManualPaymentService::TRANSFER) {
            return null;
        }
        // Announced now (a card order is announced when paid): the team's alert, and the buyer's own message
        // in place of "the shop will prepare it"
        app(\App\Services\OrderNotifier::class)->placedOnce($order, customer: false, shops: false);
        app(EsimProvisioner::class)->tell($order, new \App\Notifications\EsimAwaitingTransfer($order));
        NotificationService::success(__('Your order is saved. Transfer the amount and upload the slip below: your eSIM is sent as soon as we confirm the payment.'));

        return redirect()->to($order->customerUrl());
    }

    /**
     * Asked by the order page while the eSIM is being prepared: does the next step now (so the buyer
     * is not kept waiting for the background job) and says whether it is ready.
     */
    public function status(Request $request, Order $order, EsimProvisioner $provisioner, ?string $token = null)
    {
        $mine = $request->user() && (int) $order->user_id === (int) $request->user()->id;
        $guest = $order->guest_token && $token !== null && hash_equals((string) $order->guest_token, $token);
        abort_unless($mine || $guest, 404);
        $esim = $order->esim;
        abort_unless($esim !== null, 404);
        if ($esim->status === EsimOrder::ORDERING) {
            $esim = $provisioner->advance($esim);
        }

        return response()->json(['status' => $esim->status, 'done' => ! in_array($esim->status, [EsimOrder::ORDERING, EsimOrder::AWAITING_PAYMENT], true)]);
    }

    /** My Account → My eSIMs: each eSIM with how it is doing (asked from eSIM Access when the figures are old). */
    public function mine(Request $request, \App\Services\Esim\EsimCare $care)
    {
        $request->user()->attachGuestOrders(); // bought as a guest before signing in: they show here too
        $esims = EsimOrder::where('user_id', $request->user()->id)->where('kind', 'new')
            ->whereIn('status', [EsimOrder::ORDERING, EsimOrder::READY, EsimOrder::CANCELLED, EsimOrder::FAILED])
            ->with('order')->latest('id')->limit(30)->get();
        // Only the ones still alive are asked about, a few at a time (the page must stay quick)
        $esims->filter(fn (EsimOrder $e) => $e->status === EsimOrder::READY && ! $e->isOver())->take(5)->each(fn (EsimOrder $e) => $care->refresh($e));

        return view('esim.mine', ['esims' => $esims, 'selling' => EsimOrderService::selling()]);
    }

    /** The eSIM of an order, for its buyer (signed in) or the holder of the guest link's token. */
    protected function esimOf(Request $request, Order $order, ?string $token): EsimOrder
    {
        $mine = $request->user() && $order->user_id !== null && (int) $order->user_id === (int) $request->user()->id;
        // The private link keeps working after the order joins an account
        $guest = $order->guest_token && $token !== null && hash_equals((string) $order->guest_token, $token);
        abort_unless($mine || $guest, 404);
        $esim = $order->esim;
        abort_unless($esim !== null && ! $esim->isTopUp(), 404);

        return $esim;
    }

    /** The top-up plans this eSIM can take, read from eSIM Access now. */
    public function topUp(Request $request, Order $order, EsimAccessClient $client, EsimPricing $pricing, PaymentService $payments, \App\Services\Esim\EsimCare $care, ?string $token = null)
    {
        $esim = $care->refresh($this->esimOf($request, $order, $token));
        $plans = collect();
        $error = null;
        if ($esim->canBeToppedUp()) {
            try {
                $plans = collect($client->topUpPackages((string) $esim->iccid))->filter(fn (array $p) => (int) ($p['price'] ?? 0) > 0 && (int) ($p['dataType'] ?? 1) === 1)
                    ->map(fn (array $p) => $p + ['sell' => $pricing->priceOf((int) $p['price'], $esim->location_code)])->sortBy('sell')->values();
            } catch (\App\Services\Esim\EsimAccessException $e) {
                $error = __('The top-up plans could not be loaded right now. Please try again in a few minutes.');
            }
        }

        return view('esim.topup', ['esim' => $esim, 'order' => $order, 'token' => $token, 'plans' => $plans, 'error' => $error, 'payWith' => EsimOrderService::payWith()]);
    }

    public function buyTopUp(Request $request, Order $order, EsimOrderService $esims, EsimAccessClient $client, PaymentService $payments, ?string $token = null)
    {
        $esim = $this->esimOf($request, $order, $token);
        $data = $request->validate(['plan' => ['required', 'string', 'max:60'], 'agree' => ['accepted']], [
            'agree.accepted' => __('Please tick the box to accept the terms and that a top-up cannot be refunded.'),
            'plan.required' => __('Choose a plan first.'),
        ]);
        if (EsimOrderService::payWith() === null) {
            NotificationService::error(__('Payment is not available right now, so eSIMs can\'t be bought. Please try again later.'));

            return back();
        }

        try {
            // The plan and its price are read again from eSIM Access: nothing is taken from the form but the choice
            $plan = collect($client->topUpPackages((string) $esim->iccid))->first(fn (array $p) => (string) ($p['packageCode'] ?? '') === $data['plan'] && (int) ($p['dataType'] ?? 1) === 1);
            if (! $plan) {
                return back()->withErrors(['plan' => __('This plan is no longer available. Please choose another one.')]);
            }
            $topUp = $esims->purchaseTopUp($esim, $plan);
        } catch (\App\Services\Esim\EsimAccessException $e) {
            return back()->withErrors(['plan' => __('The top-up plans could not be loaded right now. Please try again in a few minutes.')]);
        } catch (RuntimeException $e) {
            return back()->withErrors(['plan' => $e->getMessage()]);
        }

        if ($transfer = $this->byTransfer($topUp->order)) {
            return $transfer;
        }

        try {
            return redirect()->away($payments->startBmlPayment($topUp->order));
        } catch (Throwable $e) {
            report($e);
            NotificationService::error(__('Your order is saved, but we could not reach the payment page. Please use "Pay now" to try again.'));

            return redirect()->to($topUp->order->customerUrl());
        }
    }

    /** The buyer cancels an eSIM they never installed: refunded. */
    public function cancel(Request $request, Order $order, \App\Services\Esim\EsimCare $care, ?string $token = null)
    {
        $esim = $this->esimOf($request, $order, $token);
        $request->validate(['confirm' => ['accepted']], ['confirm.accepted' => __('Tick the box to confirm you have not installed this eSIM.')]);
        $problem = $care->cancelUnused($esim, $request->user());
        if ($problem !== null) {
            NotificationService::error($problem);
        } else {
            NotificationService::success(__('Your eSIM is cancelled. The payment is being refunded to your card, usually within a few business days.'));
        }

        return redirect()->to($order->fresh()->customerUrl());
    }
}
