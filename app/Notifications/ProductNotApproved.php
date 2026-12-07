<?php

namespace App\Notifications;

use App\Models\Product;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * iruali looked at a shop's new product and did not approve it: the shop is told why, and can change the
 * product and save it to send it again. Always sent: it is about the shop's listings.
 */
class ProductNotApproved extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Product $product) {}

    public function via(object $notifiable): array
    {
        return \App\Notifications\Channels\TelegramChannel::with(['mail'], $notifiable, 'shop');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = (string) $this->product->getTranslation('name', 'en', false);

        return (new MailMessage)->salutation(__('The iruali team'))
            ->greeting(__('Hello :name,', ['name' => $notifiable instanceof User ? $notifiable->shopName() : '']))
            ->subject(__(':product was not approved', ['product' => $name]))
            ->line(__('We have looked at :product and could not approve it yet, so it is not in the shop.', ['product' => $name]))
            ->line(__('Reason: :reason', ['reason' => (string) $this->product->getAttribute('rejection_reason')]))
            ->line(__('Change the product and save it: it is then sent to us again.'))
            ->action(__('Edit the product'), route('seller.products.edit', $this->product));
    }

    public function toTelegram(object $notifiable): \App\Services\Telegram\TelegramText
    {
        return \App\Services\Telegram\TelegramText::shop('product', (string) $this->product->getTranslation('name', 'en', false).' was not approved. Reason: '
            .\Illuminate\Support\Str::limit((string) $this->product->getAttribute('rejection_reason'), 200).' Change it and save it to send it again.', route('seller.products.edit', $this->product));
    }
}
