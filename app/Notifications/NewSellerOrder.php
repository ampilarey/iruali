<?php

namespace App\Notifications;

use App\Models\Order;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * A shop has a new order to pack (queued; shops can turn it off under Settings → Notifications).
 */
class NewSellerOrder extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  Collection  $items  the order items that belong to this seller
     */
    public function __construct(public Order $order, public Collection $items)
    {
        // Sent only once the surrounding database transaction has committed
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        // The email can be switched off (Seller Centre → Settings → Notifications); Telegram has its own switches
        $mail = method_exists($notifiable, 'wantsNotification') && ! $notifiable->wantsNotification('new_order') ? [] : ['mail'];

        return \App\Notifications\Channels\TelegramChannel::with($mail, $notifiable, 'shop');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('New order :number', ['number' => $this->order->order_number]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->business_name ?: $notifiable->name]))
            ->line(__('You have a new order. Please pack these items:'));

        foreach ($this->items as $item) {
            $mail->line('• '.$item->displayName().' × '.$item->quantity.' — '.Money::format($item->price * $item->quantity));
        }

        // Picked up from the shop, a Malé time slot, a gift
        foreach (app(\App\Services\DeliveryService::class)->newOrderNotes($this->order, $notifiable->id ?? null) as $note) {
            $mail->line($note);
        }
        foreach (app(\App\Services\PreorderService::class)->shopNotes($this->order, $notifiable->id ?? null) as $note) {
            $mail->line($note); // pre-order items wait for their stock
        }
        // Bank transfer: wait for iruali to confirm it; cash on delivery: collect it
        if ($note = \App\Services\ManualPaymentService::shopNote($this->order)) {
            $mail->line($note);
        }

        return $mail->line(__('Deliver to: :place', ['place' => trim($this->order->shipping_city.', '.$this->order->shipping_state, ', ')]))
            ->action(__('Open in Seller Centre'), route('seller.orders.show', $this->order));
    }

    public function toTelegram(object $notifiable): \App\Services\Telegram\TelegramText
    {
        $order = $this->order;
        $units = (int) $this->items->sum('quantity');
        $place = trim($order->shipping_city.', '.$order->shipping_state, ', ');
        $lines = ['New order '.$order->order_number.': '.$units.' '.($units === 1 ? 'item' : 'items').', '.Money::format($this->items->sum(fn ($i) => $i->price * $i->quantity)).($place !== '' ? ', to '.$place : '').'.'];
        foreach ($this->items->take(8) as $item) {
            $lines[] = '• '.$item->displayName().' × '.$item->quantity;
        }
        if ($note = \App\Services\ManualPaymentService::shopNote($order)) {
            $lines[] = $note;
        }

        $message = \App\Services\Telegram\TelegramText::shop('new_order', implode("\n", $lines), route('seller.orders.show', $order));
        // "Start preparing" under the message, for an order that can be started now
        $part = $notifiable instanceof \App\Models\User ? app(\App\Services\FulfilmentService::class)->partFor($order, $notifiable) : null;
        if ($part && $part->status === 'pending' && in_array('processing', app(\App\Services\FulfilmentService::class)->nextStatuses($part), true)) {
            $message->button('Start preparing', 'prep:'.$part->id);
        }
        // The message follows the order: "Being prepared", "Sent", "Cancelled" (TelegramCards)
        $message->card = $part ? \App\Services\Telegram\TelegramCards::partKey($part) : null;

        return $message;
    }
}
