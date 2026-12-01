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
 * A customer's eSIM is nearly out of data ($what "data") or has a day left ($what "days"), with a
 * link to add more when the plan takes top-ups. Sent once for each (EsimCare::remind()).
 */
class EsimRunningLow extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public EsimOrder $esim, public string $what)
    {
        $this->afterCommit();
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return TelegramChannel::with(['mail'], $notifiable, 'customer');
    }

    protected function line(): string
    {
        $place = $this->esim->location_name ?: $this->esim->location_code;

        return $this->what === 'data'
            ? __('Your eSIM for :place has :left of data left.', ['place' => $place, 'left' => EsimOrder::bytesLabel($this->esim->remainingBytes())])
            : __('Your eSIM for :place ends within a day.', ['place' => $place]);
    }

    protected function url(): string
    {
        $order = $this->esim->order;

        return $this->esim->canBeToppedUp()
            ? ($order->isGuest() && $order->guest_token ? route('esim.topup', ['order' => $order->id, 'token' => $order->guest_token]) : route('esim.topup', $order))
            : $order->customerUrl();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->salutation(__('The iruali team'))
            ->subject($this->what === 'data' ? __('Your travel eSIM is nearly out of data') : __('Your travel eSIM ends tomorrow'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name ?? $this->esim->order->customerName() ?? '']))
            ->line($this->line());

        return $this->esim->canBeToppedUp()
            ? $mail->line(__('You can add more data and days to the same eSIM. Nothing has to be installed again.'))->action(__('Top up my eSIM'), $this->url())
            : $mail->line(__('This plan cannot be topped up. If you need more data, buy a new eSIM.'))->action(__('See eSIM plans'), route('esim'));
    }

    public function toTelegram(object $notifiable): TelegramText
    {
        return TelegramText::customer('order_updates', 'iruali: '.$this->line().($this->esim->canBeToppedUp() ? ' '.__('Top up here:') : ''), $this->url());
    }
}
