<?php

namespace App\Notifications;

use App\Models\EsimOrder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * The eSIM could not be issued after payment: the order is cancelled and the money goes back.
 */
class EsimFailed extends Notification implements ShouldQueue
{
    use \App\Notifications\Concerns\RelaysToTelegram, Queueable, SerializesModels;

    public function __construct(public EsimOrder $esim)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    protected function baseChannels(object $notifiable): array
    {
        return ['mail'];
    }

    /** The same channels, with Telegram added for a customer who connected it (Account → Notifications). */
    public function via(object $notifiable): array
    {
        return \App\Notifications\Channels\TelegramChannel::with($this->baseChannels($notifiable), $notifiable, 'customer');
    }

    /** The text message's words when there is one, else the email's subject; with the email's button as the link. */
    public function toTelegram(object $notifiable): ?\App\Services\Telegram\TelegramText
    {
        return $this->telegramFromMail($this->toMail($notifiable), null, 'order_updates');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->esim->order;

        return (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('We could not issue your eSIM: your money is being refunded'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name ?? $order->customerName() ?? '']))
            ->line(__('Sorry, we could not issue the eSIM you bought (:plan). Order :number has been cancelled and nothing was delivered.', ['plan' => $this->esim->package_name, 'number' => $order->order_number]))
            ->line($order->payment_method === \App\Services\ManualPaymentService::TRANSFER
                ? __('Your payment of :amount is being refunded by bank transfer. Our team sends it within a few business days and may contact you for your account number.', ['amount' => \App\Support\Money::format($this->esim->price)])
                : __('Your payment of :amount is being refunded to the card you paid with. Card refunds are sent by our team and usually arrive within a few business days.', ['amount' => \App\Support\Money::format($this->esim->price)]))
            ->action(__('View your order'), $order->esimLink())
            ->line(__('You can choose another plan at any time. We are sorry for the trouble.'));
    }
}
