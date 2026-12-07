<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Once a day (08:00 Maldives time): the shop's products and variants at or below their low-stock
 * threshold. Only sent when there is something to list.
 */
class LowStockDigest extends Notification implements ShouldQueue
{
    use Queueable;

    /** Used when a product has no reorder point of its own. */
    public const DEFAULT_THRESHOLD = 3;

    /**
     * @param  array<int, array{name: string, sku: ?string, stock: int, threshold: int, url: string}>  $lines
     */
    public function __construct(public array $lines) {}

    public function via(object $notifiable): array
    {
        // The email can be switched off; Telegram has its own switches (Seller Centre → Settings → Telegram)
        $mail = method_exists($notifiable, 'wantsNotification') && ! $notifiable->wantsNotification('low_stock') ? [] : ['mail'];

        return \App\Notifications\Channels\TelegramChannel::with($mail, $notifiable, 'shop');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)->salutation(__('The iruali team'))
            ->subject(trans_choice(':count item is running low|:count items are running low', count($this->lines), ['count' => count($this->lines)]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->business_name ?: $notifiable->name]))
            ->line(__('These items are at or below their low-stock level. Restock them or they will show as sold out:'));

        foreach ($this->lines as $line) {
            $mail->line('• '.$line['name'].($line['sku'] ? ' ('.$line['sku'].')' : '').' — '.__(':stock left, low-stock level :threshold', ['stock' => $line['stock'], 'threshold' => $line['threshold']]));
        }

        return $mail->line(__('You can change the low-stock level of each product when you edit it, or turn this email off under Settings → Notifications.'))
            ->action(__('Open your products'), route('seller.products.index'));
    }

    public function toTelegram(object $notifiable): \App\Services\Telegram\TelegramText
    {
        $lines = [count($this->lines).' '.(count($this->lines) === 1 ? 'item is' : 'items are').' running low:'];
        foreach (array_slice($this->lines, 0, 10) as $line) {
            $lines[] = '• '.$line['name'].': '.$line['stock'].' left';
        }
        if (count($this->lines) > 10) {
            $lines[] = '…and '.(count($this->lines) - 10).' more.';
        }

        $lines[] = 'Send /stock to change a number from here.';

        return \App\Services\Telegram\TelegramText::shop('low_stock', implode("\n", $lines), route('seller.stock'));
    }
}
