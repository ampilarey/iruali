<?php

namespace App\Business\Notifications;

use App\Business\Billing\ShopFeatureCharge;
use App\Models\User;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A Business tools fee was charged to the shop (BusinessBilling): it comes off the next payout. */
class BusinessChargeMade extends Notification implements ShouldQueue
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
            ->subject(__('Business tools: :feature, :amount', ['feature' => $feature, 'amount' => Money::format((float) $this->charge->amount)]))
            ->greeting(__('Hello :name,', ['name' => $notifiable instanceof User ? $notifiable->shopName() : '']))
            ->line(__('The fee for :feature (:period) is :amount.', ['feature' => $feature, 'period' => $this->charge->periodLabel(), 'amount' => Money::format((float) $this->charge->amount)]))
            ->line(__('It is taken from your next payout. If there is no payout by :date, pay it by bank transfer and tell iruali, or the feature turns read-only.', ['date' => $this->charge->lastDay()->format('j M Y')]))
            ->action(__('Business tools'), route('seller.business.home'));
    }

    public function toTelegram(object $notifiable): \App\Services\Telegram\TelegramText
    {
        return \App\Services\Telegram\TelegramText::shop('business', 'Business tools: the fee for '.$this->charge->name().' ('.$this->charge->periodLabel().') is '.Money::format((float) $this->charge->amount).'. It comes off your next payout.', route('seller.business.home'));
    }
}
