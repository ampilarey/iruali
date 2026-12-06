<?php

namespace App\Notifications;

use App\Models\AiListing;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The listing helper has read a shop's photos (docs/AI_LISTING_BUILD.md, Part 2): the draft is ready to
 * check, or the photos could not be read and why. Sent to whoever uploaded them.
 */
class ListingDraftReady extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public AiListing $listing) {}

    public function via(object $notifiable): array
    {
        // On Telegram too, to whoever started it, in their own chat (they asked for it, so no switch)
        return \App\Notifications\Channels\PersonalTelegramChannel::with(['mail'], $notifiable);
    }

    public function toPersonalTelegram(object $notifiable): \App\Services\Telegram\TelegramText
    {
        if ($this->listing->isReady()) {
            return \App\Services\Telegram\TelegramText::customer('listing_draft', 'Your product draft is ready: '.$this->listing->title().'. Check every field, add the price and stock, and save.', route('seller.products.from-photos.show', $this->listing));
        }

        return \App\Services\Telegram\TelegramText::customer('listing_draft', ($this->listing->source_url ? 'The product page could not be read' : 'Your photos could not be read').': '.\Illuminate\Support\Str::limit((string) $this->listing->failure, 300), route($this->listing->source_url ? 'seller.products.from-page' : 'seller.products.from-photos'));
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->salutation(__('The iruali team'))
            ->greeting(__('Hello :name,', ['name' => $notifiable instanceof User ? $notifiable->name : '']));
        $link = route('seller.products.from-photos.show', $this->listing);

        if ($this->listing->isReady()) {
            return $mail->subject(__('Your product draft is ready: :product', ['product' => $this->listing->title()]))
                ->line($this->listing->source_url
                    ? __('The listing helper has read the page you gave. Check every field against the product, add the price and stock, and save. An admin approves the product before shoppers see it.')
                    : __('The listing helper has read your photos. Check every field, add the price and stock, and save. An admin approves the product before shoppers see it.'))
                ->action(__('Check the draft'), $link);
        }

        return $mail->subject($this->listing->source_url ? __('The product page could not be read') : __('Your photos could not be read'))
            ->line((string) $this->listing->failure)
            ->action(__('Try again'), route($this->listing->source_url ? 'seller.products.from-page' : 'seller.products.from-photos'));
    }
}
