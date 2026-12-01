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
 * A paid top-up was added to the customer's eSIM ($esim is the top-up; its parent the eSIM).
 */
class EsimToppedUp extends Notification implements ShouldQueue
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

    protected function line(): string
    {
        return __('Your top-up (:plan) has been added to your eSIM for :place. Nothing needs to be installed again.', ['plan' => $this->esim->package_name, 'place' => $this->esim->location_name ?: $this->esim->location_code]);
    }

    public function toMail(object $notifiable): MailMessage
    {
        $parentOrder = $this->esim->parent?->order ?? $this->esim->order;

        return (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('Your eSIM top-up is added'))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name ?? $this->esim->order->customerName() ?? '']))
            ->line($this->line())
            ->action(__('Open my eSIM'), $parentOrder->customerUrl())
            ->line(__('Order :number. If the new data does not show within a few minutes, switch the eSIM off and on again in your phone\'s settings.', ['number' => $this->esim->order->order_number]));
    }

    public function toTelegram(object $notifiable): TelegramText
    {
        return TelegramText::customer('order_updates', 'iruali: '.$this->line(), ($this->esim->parent?->order ?? $this->esim->order)->customerUrl());
    }
}
