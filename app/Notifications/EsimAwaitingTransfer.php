<?php

namespace App\Notifications;

use App\Models\Order;
use App\Services\ManualPaymentService;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * A travel eSIM (or a top-up) ordered while the card gateway is off: how to pay by bank transfer, and the
 * link to the order page where the slip is uploaded. The eSIM is issued when an admin confirms the transfer.
 */
class EsimAwaitingTransfer extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public Order $order)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->order;
        $bank = ManualPaymentService::transferDetails();

        return (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('Your eSIM order :number: pay by bank transfer', ['number' => $order->order_number]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name ?? $order->customerName() ?? '']))
            ->line(__('We have your order :number. Transfer :amount to the account below, with the order number as the reference, then upload a photo or PDF of the transfer slip on your order page.', ['number' => $order->order_number, 'amount' => Money::format($order->cardAmount())]))
            ->line(__(':bank, :name, account :number', ['bank' => $bank['bank'], 'name' => $bank['name'], 'number' => $bank['number']]))
            ->action(__('Upload the transfer slip'), $order->customerUrl())
            ->line(__('We check the transfer and then send your eSIM by email, usually within a few hours during the day. With no slip within :hours hours the order is cancelled.', ['hours' => ManualPaymentService::payWithinHours()]));
    }
}
