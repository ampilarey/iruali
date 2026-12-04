<?php

namespace App\Notifications;

use App\Models\EsimOrder;
use App\Notifications\Channels\TelegramChannel;
use App\Services\Telegram\TelegramText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * The customer's travel eSIM is ready: a link to the order page, where the QR code and the install
 * steps are. The codes themselves are not put in the email or on Telegram (whoever has them can
 * install the eSIM); the link opens the order for its buyer, or is the guest's own signed link.
 */
class EsimReady extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public EsimOrder $esim)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return TelegramChannel::with(['mail'], $notifiable, 'customer');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $esim = $this->esim;
        $order = $esim->order;

        return (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('Your travel eSIM is ready: :plan', ['plan' => $esim->package_name]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name ?? $order->customerName() ?? '']))
            ->line(__('Your eSIM for :place is ready (:data, :days days). Open your order to see the QR code and how to install it.', ['place' => $esim->location_name ?: $esim->location_code, 'data' => $esim->dataLabel(), 'days' => $esim->duration]))
            ->line(\App\Support\EmailParts::rows([
                [__('Destination'), $esim->flag().' '.($esim->location_name ?: $esim->location_code)],
                [__('Data'), $esim->dataLabel()],
                [__('How long'), trans_choice(':count day|:count days', $esim->duration, ['count' => $esim->duration])],
                [__('Order'), $order->order_number],
            ]))
            ->action(__('Open my eSIM'), $order->esimLink())
            ->line($esim->active_type === 1
                ? __('Install it only after you arrive: this plan\'s days start counting as soon as it is installed.')
                : __('You can install it on Wi-Fi before you travel: the days start counting when it first connects to a network at your destination.'))
            ->line(__('Your phone must support eSIM and must not be locked to one operator. An eSIM that has been installed cannot be refunded.'))
            ->line(__('Order :number. Keep this email: the link is how you get back to your eSIM.', ['number' => $order->order_number]))
            ->lineIf($notifiable instanceof \App\Models\User && $notifiable->provisional_at !== null,
                __('We made you an iruali account with this email and your mobile number. To sign in at iruali.mv, enter either one and we send you a code: by email it works abroad too.'));
    }

    public function toTelegram(object $notifiable): TelegramText
    {
        return TelegramText::customer('order_updates', __('iruali: your travel eSIM for :place is ready. Open your order for the QR code and install steps.', ['place' => $this->esim->location_name ?: $this->esim->location_code]), $this->esim->order->esimLink());
    }
}
