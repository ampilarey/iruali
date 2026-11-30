<?php

namespace App\Notifications;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * A bank transfer order has been confirmed as paid (ManualPaymentService): the shop can send it now.
 * For a pre-order with a booking fee (BookingFeeService), $part says which payment came: the fee
 * (deposit: order the item now) or the balance (send it now). A pre-order paid once the shop
 * confirmed it (confirmed: PreorderConfirmService) is paid in full: order the item now.
 */
class ShopOrderPaid extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order, public ?string $part = null)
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
        $number = $this->order->order_number;
        $mail = (new MailMessage)->salutation(__('The iruali team'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->business_name ?: $notifiable->name]));

        $mail = match ($this->part) {
            'deposit' => $mail->subject(__('Booking fee paid for order :number: you can order the item', ['number' => $number]))
                ->line(__('The customer has paid the booking fee of :amount for pre-order :number. You can order the item now.', ['amount' => \App\Support\Money::format($this->order->deposit_amount), 'number' => $number]))
                ->line(__('When it arrives, record it in the Seller Centre under Pre-orders. We then ask the customer for the balance; send the order once it shows as paid.')),
            'balance' => $mail->subject(__('Order :number is paid: please send it', ['number' => $number]))
                ->line(__('The customer has paid the balance for pre-order :number. You can pack and send it now.', ['number' => $number])),
            'confirmed' => $mail->subject(__('Pre-order :number is paid: you can order the item', ['number' => $number]))
                ->line(__('The customer has paid :amount in full for pre-order :number. You can order the item now.', ['amount' => \App\Support\Money::format($this->order->total_amount), 'number' => $number]))
                ->line(__('When it arrives, record it in the Seller Centre under Pre-orders, then send the order.')),
            default => $mail->subject(__('Order :number is paid: please send it', ['number' => $number]))
                ->line(__('The customer\'s bank transfer for order :number has been confirmed. You can pack and send your part now.', ['number' => $number])),
        };

        return $mail->action(__('Open in Seller Centre'), route('seller.orders.show', $this->order));
    }

    public function toTelegram(object $notifiable): \App\Services\Telegram\TelegramText
    {
        $number = $this->order->order_number;
        $text = match ($this->part) {
            'deposit' => 'Booking fee paid for pre-order '.$number.': you can order the item now.',
            'balance' => 'Pre-order '.$number.' is paid in full: pack and send it now.',
            'confirmed' => 'Pre-order '.$number.' is paid: you can order the item now.',
            default => 'Order '.$number.' is paid: pack and send your part now.',
        };

        $message = \App\Services\Telegram\TelegramText::shop('new_order', $text, route('seller.orders.show', $this->order));
        $part = $notifiable instanceof \App\Models\User ? app(\App\Services\FulfilmentService::class)->partFor($this->order, $notifiable) : null;
        if ($part && $part->status === 'pending' && in_array($this->part, [null, 'balance'], true) && in_array('processing', app(\App\Services\FulfilmentService::class)->nextStatuses($part), true)) {
            $message->button('Start preparing', 'prep:'.$part->id);
        }

        return $message;
    }
}
