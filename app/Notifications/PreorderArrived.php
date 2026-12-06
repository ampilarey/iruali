<?php

namespace App\Notifications;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Notifications\Channels\WebPushChannel;
use App\Services\Sms\SmsText;
use App\Support\SmsTypes;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;

/**
 * The stock for some of the customer's pre-order items has arrived and is theirs (Seller Centre →
 * Pre-orders → Stock arrived): the shop can now send them. Follows the order-updates preference.
 */
class PreorderArrived extends Notification implements ShouldQueue
{
    use \App\Notifications\Concerns\RelaysToTelegram, Queueable, SerializesModels;

    /**
     * @param  list<int>  $itemIds  the order lines whose stock is all there now
     */
    public function __construct(public Order $order, public array $itemIds)
    {
        // Sent only once the surrounding database transaction has committed
        $this->afterCommit();
    }

    protected function baseChannels(object $notifiable): array
    {
        if (! $notifiable instanceof User) {
            return ['mail'];
        }

        $channels = $notifiable->notificationChannels('order_updates');
        if (WebPushChannel::configured()) {
            $channels[] = WebPushChannel::class;
        }

        return $channels;
    }

    /** The same channels, with Telegram added for a customer who connected it (Account → Notifications). */
    public function via(object $notifiable): array
    {
        return \App\Notifications\Channels\TelegramChannel::with($this->baseChannels($notifiable), $notifiable, 'customer');
    }

    /** The text message's words when there is one, else the email's subject; with the email's button as the link. */
    public function toTelegram(object $notifiable): ?\App\Services\Telegram\TelegramText
    {
        return $this->telegramFromMail($this->toMail($notifiable), (string) $this->toSms($notifiable), 'order_updates');
    }

    public function toMail(object $notifiable): MailMessage
    {
        $number = $this->order->order_number;
        $mail = (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('Your pre-order is in stock (order :number)', ['number' => $number]))
            ->greeting(__('Hello :name,', ['name' => $notifiable->name ?? $this->order->customerName()]))
            ->line(__('Good news: the stock for your pre-order has arrived and is set aside for you:'));

        foreach ($this->items() as $item) {
            $mail->line('• '.$item->displayName().' × '.$item->quantity);
        }

        return $mail->line(__('The shop will get your order ready and send it to you soon. We will let you know when it is on its way.'))
            ->action(__('View your order'), $this->order->customerUrl());
    }

    public function toSms(object $notifiable): SmsText
    {
        return SmsTypes::render('preorder_arrived', ['number' => $this->order->order_number]);
    }

    /**
     * Browser notification.
     */
    public function toWebPush(object $notifiable): array
    {
        return [
            'title' => __('Your pre-order is in stock (order :number)', ['number' => $this->order->order_number]),
            'body' => __('Tap to see your order.'),
            'url' => route('orders.show', $this->order),
            'icon' => asset('images/icons/icon-192.png'),
            'tag' => 'order-'.$this->order->id,
        ];
    }

    /**
     * @return Collection<int, OrderItem>
     */
    protected function items(): Collection
    {
        return OrderItem::whereIn('id', $this->itemIds)->with('product')->orderBy('id')->get();
    }
}
