<?php

namespace App\Business\Notifications;

use App\Business\Billing\ShopFeatureCharge;
use App\Models\User;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A Business tools fee stayed unpaid, so its feature is read-only now (BusinessBilling). */
class BusinessFeaturePaused extends Notification implements ShouldQueue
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
            ->subject(__('Business tools: :feature is read-only', ['feature' => $feature]))
            ->greeting(__('Hello :name,', ['name' => $notifiable instanceof User ? $notifiable->shopName() : '']))
            ->line(__('The fee for :feature (:period, :amount) was not paid, so :feature is read-only now: you can see and download everything, but not add or change anything.', ['feature' => $feature, 'period' => $this->charge->periodLabel(), 'amount' => Money::format((float) $this->charge->amount)]))
            ->line(__('Pay it by bank transfer and tell iruali, and it is back on as soon as the payment is recorded. Nothing has been deleted.'))
            ->action(__('Business tools'), route('seller.business.home'));
    }

    public function toTelegram(object $notifiable): \App\Services\Telegram\TelegramText
    {
        return \App\Services\Telegram\TelegramText::shop('business', 'Business tools: '.$this->charge->name().' is read-only until its fee ('.Money::format((float) $this->charge->amount).') is paid. Nothing has been deleted.', route('seller.business.home'));
    }
}
