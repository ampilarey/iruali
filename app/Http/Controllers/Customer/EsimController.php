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

    public function index(Request $request)
    {
        abort_unless($this->open($request), 404);
        // Destinations with at least one plan on sale
        $withPlans = EsimPackage::sellable()->where('data_type', 1)->distinct()->pluck('location_code')->all();
        $locations = EsimLocation::where('available', true)->whereIn('code', $withPlans)->orderBy('name')->get();
        $featured = collect(EsimCatalogue::featured())->map(fn (string $code) => $locations->firstWhere('code', $code))->filter()->values();

        return view('esim.index', [
            'featured' => $featured,
            'regions' => $locations->where('type', 2)->values(),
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

        return view('esim.show', [
            'location' => $location,
            'packages' => $packages,
            'pricing' => $pricing,
            'paymentsOpen' => $payments->methods() !== [],
            'preview' => ! EsimOrderService::selling(),
            'networks' => $packages->flatMap(fn (EsimPackage $p) => collect((array) $p->networks)->flatMap(fn ($n) => collect($n['operators'] ?? [])->pluck('name')))->filter()->unique()->values(),
        ]);
    }

    public function buy(Request $request, string $code, EsimOrderService $esims, PaymentService $payments)
    {
        abort_unless($this->open($request), 404);
        $guest = $request->user() === null;
        $data = $request->validate([
            'package' => ['required', 'integer'],
            'name' => [$guest ? 'required' : 'nullable', 'string', 'max:120'],
            'email' => [$guest ? 'required' : 'nullable', 'email:rfc', 'max:255'],
            'phone' => [$guest ? 'required' : 'nullable', 'string', 'max:20', 'regex:/^[0-9+ ]{7,20}$/'],
            'agree' => ['accepted'],
        ], [
            'agree.accepted' => __('Please tick the box to accept the terms and that an installed eSIM cannot be refunded.'),
            'package.required' => __('Choose a plan first.'),
        ]);
        $package = EsimPackage::sellable()->where('location_code', strtoupper($code))->whereKey($data['package'])->first();
        if (! $package) {
            return back()->withErrors(['package' => __('This plan is no longer available. Please choose another one.')])->withInput();
        }
        // An email to send the eSIM to: a signed-in customer without one is asked for it
        if (! $guest && blank($request->user()->email) && blank($data['email'] ?? null)) {
            return back()->withErrors(['email' => __('Enter an email address: your eSIM is sent there.')])->withInput();
        }
        if ($payments->methods() === []) {
            NotificationService::error(__('Card payment is not available right now, so eSIMs can\'t be bought. Please try again later.'));

            return back()->withInput();
        }

        try {
            // A signed-in customer with no email on the account buys as that account, with the email kept on the order
            $esim = $esims->purchase($request->user(), $package, ['name' => $data['name'] ?? null, 'email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null], $request->user()?->isAdmin() ?? false);
        } catch (RuntimeException $e) {
            return back()->withErrors(['package' => $e->getMessage()])->withInput();
        }
        $order = $esim->order;
        if (! $guest && blank($request->user()->email) && filled($data['email'] ?? null)) {
            $order->forceFill(['guest_email' => mb_strtolower(trim((string) $data['email']))])->save();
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
}
