<?php

namespace App\Business\Notifications;

use App\Business\Models\Item;
use App\Business\Support\Num;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** A Business tools item reached its reorder level (StockLedger): once, until it is back above it. */
class BusinessLowStock extends Notification implements ShouldQueue
{
    use Queueable;

    public string $name;

    public string $left;

    public function __construct(Item $item)
    {
        // Kept as text: the queued notification must not need the shop's scope to find the item again
        $this->name = (string) $item->name;
        $this->left = Num::plain(Num::toInt((string) $item->stock_qty, Num::QUANTITY), Num::QUANTITY).' '.$item->unit;
    }

    public function via(object $notifiable): array
    {
        return \App\Notifications\Channels\TelegramChannel::with(['mail'], $notifiable, 'shop');
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('Low stock: :item', ['item' => $this->name]))
            ->greeting(__('Hello :name,', ['name' => $notifiable instanceof User ? $notifiable->shopName() : '']))
            ->line(__(':item is running low: :left left.', ['item' => $this->name, 'left' => $this->left]))
            ->action(__('Stock'), route('seller.business.items.index'));
    }

    public function toTelegram(object $notifiable): \App\Services\Telegram\TelegramText
    {
        return \App\Services\Telegram\TelegramText::shop('low_stock', 'Low stock: '.$this->name.', '.$this->left.' left.', route('seller.business.items.index'));
    }
}
