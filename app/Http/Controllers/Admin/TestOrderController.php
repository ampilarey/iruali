<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\TestOrderRemover;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Admin → Sample data → Test orders: delete orders placed while trying the site out, for good
 * (App\Services\TestOrderRemover). Full admins only (routes/web/demo-data.php). The admin ticks each order,
 * types DELETE, and ticks once more when any of them was paid, has an invoice number or issued an eSIM.
 */
class TestOrderController extends Controller
{
    public function __construct(protected TestOrderRemover $remover) {}

    public function index(): View
    {
        $orders = Order::with(['user', 'esim'])->latest('id')->limit(300)->get();

        return view('admin.demo-data.test-orders', [
            'orders' => $orders,
            'notes' => $orders->mapWithKeys(fn (Order $o) => [$o->id => $this->remover->describe($o)]),
            'total' => Order::count(),
        ]);
    }

    public function remove(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'orders' => ['required', 'array', 'min:1', 'max:300'],
            'orders.*' => ['integer'],
            'confirm' => ['required', 'string', 'in:DELETE'],
            'include_paid' => ['nullable', 'boolean'],
        ], [
            'orders.required' => 'Tick at least one order.',
            'confirm.required' => 'Type DELETE in the box to confirm.',
            'confirm.in' => 'Type DELETE in the box to confirm.',
        ]);

        $orders = Order::whereIn('id', $data['orders'])->get();
        if (! $request->boolean('include_paid') && $orders->contains(fn (Order $o) => $this->remover->sensitive($o))) {
            return back()->withInput()->withErrors(['include_paid' => 'Some of the ticked orders were paid, have an invoice number or issued an eSIM. Tick the box to say you want those deleted too, or untick them.']);
        }

        $removed = 0;
        $kept = [];
        $failed = [];
        foreach ($orders as $order) {
            try {
                $this->remover->remove($order) ? $removed++ : $kept[] = $order->order_number;
            } catch (\Throwable $e) {
                // Something else still points at it: the order is left whole (the delete is one transaction)
                report($e);
                $failed[] = $order->order_number;
            }
        }

        return redirect()->route('admin.test-orders')->with('success', $removed.' '.($removed === 1 ? 'order' : 'orders').' deleted.'
            .($kept !== [] ? ' Not deleted (in a shop payout): '.implode(', ', $kept).'.' : '')
            .($failed !== [] ? ' Could not be deleted and left as they were: '.implode(', ', $failed).'.' : ''));
    }
}
