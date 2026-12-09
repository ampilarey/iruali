<?php

namespace App\Business\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * A shop with Business tools records was closed (App\Events\ShopClosed): its records stay its own, to see
 * read-only and download from My Account → Business records until $until (docs/BUSINESS_TOOLS_TERMS_DRAFT.md,
 * item 7). $until is null for a shop that is also suspended: it keeps them for as long as it is.
 */
class ClosedShopRecords extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public ?Carbon $until) {}

    public function via(object $notifiable): array
    {
        return \App\Notifications\Channels\TelegramChannel::with(['mail'], $notifiable, 'shop');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('Your Business tools records'))
            ->greeting(__('Hello :name,', ['name' => $notifiable instanceof User ? $notifiable->shopName() : '']))
            ->line(__('Your shop is closed on iruali. Your Business tools records are still yours.'));

        return ($this->until !== null
            ? $mail->line(__('You can see them and download everything until :date. After that iruali may delete them, except what the law requires iruali to keep.', ['date' => $this->until->format('j M Y')]))
            : $mail->line(__('You can see them and download everything for as long as your shop is suspended.')))
            ->action(__('See your records'), route('account.business.records'));
    }

    public function toTelegram(object $notifiable): \App\Services\Telegram\TelegramText
    {
        return \App\Services\Telegram\TelegramText::shop('business', 'Your shop is closed on iruali. Your Business tools records are still yours: see them and download everything'
            .($this->until !== null ? ' until '.$this->until->format('j M Y') : '').'.', route('account.business.records'));
    }
}
