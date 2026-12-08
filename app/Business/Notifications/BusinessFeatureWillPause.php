<?php

namespace App\Business\Notifications;

use App\Business\Billing\ShopFeatureCharge;
use App\Models\User;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A Business tools fee is still unpaid: in three days its feature turns read-only (BusinessBilling). */
class BusinessFeatureWillPause extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public ShopFeatureCharge $charge) {}

    public function via(object $notifiable): array
    {
        return \App\Notifications\Channels\TelegramChannel::with(['mail'], $notifiable, 'shop');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $feature = __($this->charge->name());

        return (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('Business tools: :feature turns read-only on :date', ['feature' => $feature, 'date' => $this->charge->lastDay()->copy()->addDay()->format('j M')]))
            ->greeting(__('Hello :name,', ['name' => $notifiable instanceof User ? $notifiable->shopName() : '']))
            ->line(__('The fee for :feature (:period, :amount) is not paid yet.', ['feature' => $feature, 'period' => $this->charge->periodLabel(), 'amount' => Money::format((float) $this->charge->amount)]))
            ->line(__('If it is still unpaid after :date, you can still see everything in :feature, but not add or change anything until it is paid. Nothing is deleted.', ['date' => $this->charge->lastDay()->format('j M Y'), 'feature' => $feature]))
            ->action(__('Business tools'), route('seller.business.home'));
    }

    public function toTelegram(object $notifiable): \App\Services\Telegram\TelegramText
    {
        return \App\Services\Telegram\TelegramText::shop('business', 'Business tools: the fee for '.$this->charge->name().' ('.Money::format((float) $this->charge->amount).') is unpaid. After '.$this->charge->lastDay()->format('j M').' it turns read-only until paid.', route('seller.business.home'));
    }
}
