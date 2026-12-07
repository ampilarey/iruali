<?php

namespace App\Services\Telegram;

use App\Models\Order;
use App\Models\OrderFeedback;
use App\Models\TelegramLink;
use App\Models\User;
use App\Support\Money;

/**
 * What a customer can do on Telegram, in the chat they connected (My Account → Notifications): /orders (their
 * latest orders), /track with an order number (where it is, shop by shop), and rating a delivered order with
 * the buttons under its "delivered" message. Only their own orders, always.
 */
class CustomerTools
{
    public static function handles(string $data): bool
    {
        return (bool) preg_match('/^rate:\d+:[1-5]$/', $data);
    }

    /** The customer whose own chat this is. */
    public function customer(string $chatId): ?User
    {
        return TelegramLink::active()->where('chat_id', $chatId)->where('scope', TelegramLink::CUSTOMER)->where('chat_type', 'private')->with('user')->first()?->user;
    }

    public function orders(User $customer): string
    {
        $orders = Order::where('user_id', $customer->id)->whereNotNull('placed_notified_at')->latest('id')->limit(5)->get();
        if ($orders->isEmpty()) {
            return "You have no orders yet.\n".route('home');
        }
        $lines = ['Your latest orders:'];
        foreach ($orders as $order) {
            $lines[] = '• '.$order->order_number.', '.$order->created_at?->timezone('Indian/Maldives')->format('j M').', '.Money::format((float) $order->total_amount).': '.$this->status($order);
        }
        $lines[] = 'For one order: /track '.$orders->first()->order_number;
        $lines[] = route('orders');

        return implode("\n", $lines);
    }

    public function track(User $customer, string $number): string
    {
        $number = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', $number) ?? '');
        $mine = Order::where('user_id', $customer->id)->whereNotNull('placed_notified_at');
        $order = $number === '' ? (clone $mine)->latest('id')->first()
            : ((clone $mine)->where('order_number', $number)->first() ?? (strlen($number) >= 4 ? (clone $mine)->where('order_number', 'like', '%'.$number)->latest('id')->first() : null));
        if (! $order) {
            return $number === '' ? 'You have no orders yet.' : 'You have no order '.$number.'. Send /orders to see yours.';
        }
        $order->load('sellerOrders.seller');
        $lines = ['Order '.$order->order_number.' ('.$order->created_at?->timezone('Indian/Maldives')->format('j M Y').'), '.Money::format((float) $order->total_amount).': '.$this->status($order)];
        foreach ($order->sellerOrders as $part) {
            if ($order->sellerOrders->count() > 1 || $part->tracking_number || $part->vessel_or_flight || $part->expected_delivery_date) {
                $lines[] = '• '.($part->seller?->shopName() ?? 'Shop').': '.str_replace('_', ' ', (string) $part->status)
                    .($part->tracking_number ? ', tracking '.$part->tracking_number : '').($part->vessel_or_flight ? ', on '.$part->vessel_or_flight : '')
                    .($part->expected_delivery_date ? ', expected '.$part->expected_delivery_date->format('j M') : '');
            }
        }
        $lines[] = $order->customerUrl();

        return implode("\n", $lines);
    }

    protected function status(Order $order): string
    {
        return match (true) {
            $order->status === 'cancelled' => 'cancelled',
            $order->status === 'delivered' => 'delivered',
            ! in_array($order->payment_status, ['paid', 'deposit_paid'], true) && ! in_array($order->payment_method, ['cod', 'credit'], true) => 'waiting for payment',
            default => str_replace('_', ' ', (string) $order->status),
        };
    }

    /**
     * The stars under a "delivered" message.
     *
     * @return list<list<array{text: string, data?: string, url?: string}>>
     */
    public static function ratingButtons(Order $order): array
    {
        return [array_map(fn (int $n) => ['text' => $n.' ★', 'data' => 'rate:'.$order->id.':'.$n], [1, 2, 3, 4, 5])];
    }

    /**
     * @return array{0: string, 1: bool}
     */
    public function press(string $data, string $from): array
    {
        [, $orderId, $rating] = explode(':', $data);
        $customer = $this->customer($from);
        $order = Order::find((int) $orderId);
        if (! $customer || ! $order || (int) $order->user_id !== (int) $customer->id) {
            return ['This is not your order.', true];
        }
        if ($order->status !== 'delivered') {
            return ['An order can be rated once it is delivered.', false];
        }
        $feedback = OrderFeedback::rate($order, (int) $rating, null);

        return [$feedback->wasRecentlyCreated
            ? 'Thank you for rating order '.$order->order_number.' '.$feedback->rating.' out of 5.'.($feedback->rating <= OrderFeedback::LOW ? ' We are sorry it was not better: we will look into it. You can tell us more here: '.route('complaints.create') : '')
            : 'You already rated this order '.$feedback->rating.' out of 5. Thank you.', true];
    }
}
