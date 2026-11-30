<?php

namespace App\Notifications;

use App\Models\ReturnRequest;
use App\Support\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\SerializesModels;

/**
 * A customer asked to return items (sent to the shop and to iruali's contact email). Queued; the shop
 * can turn it off under Settings → Notifications, iruali's address always gets it.
 */
class ReturnRequested extends Notification implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public ReturnRequest $request)
    {
        // Sent only once the surrounding database transaction has committed
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        $mail = method_exists($notifiable, 'wantsNotification') && ! $notifiable->wantsNotification('return') ? [] : ['mail'];

        // The shop's chats; iruali's own staff get this email too, and are not a shop
        return $this->isShop($notifiable) ? \App\Notifications\Channels\TelegramChannel::with($mail, $notifiable, 'shop') : $mail;
    }

    public function toMail(object $notifiable): MailMessage
    {
        $request = $this->request;
        $order = $request->order;
        $isShop = $notifiable instanceof \App\Models\User && $notifiable->id === $request->sellerOrder?->seller_id;

        $mail = (new MailMessage)->salutation(__('The iruali team'))
            ->subject(__('Return requested on order :number', ['number' => $order->order_number]))
            ->line(__(':customer asked to return items from order :number.', ['customer' => $request->user->name ?? __('A customer'), 'number' => $order->order_number]))
            ->line(__('Reason: :reason', ['reason' => $request->reasonLabel()]));

        foreach ($request->items()->with('orderItem.product')->get() as $line) {
            $mail->line('• '.($line->orderItem?->displayName() ?? __('Product')).' × '.$line->quantity);
        }

        $mail->line(__('Value of the items: :amount', ['amount' => Money::format($request->items_value)]));

        if ($request->details) {
            $mail->line(__('Customer notes: :details', ['details' => $request->details]));
        }

        return $isShop
            ? $mail->line(__('iruali will review the request and let you know. Please keep the items aside if they are sent back to you.'))
                ->action(__('View returns'), route('seller.returns'))
            : $mail->action(__('Review the return'), route('admin.returns.show', $request));
    }

    protected function isShop(object $notifiable): bool
    {
        return $notifiable instanceof \App\Models\User && $notifiable->id === $this->request->sellerOrder?->seller_id;
    }

    public function toTelegram(object $notifiable): ?\App\Services\Telegram\TelegramText
    {
        if (! $this->isShop($notifiable)) {
            return null;
        }
        $units = (int) $this->request->items()->sum('quantity');

        return \App\Services\Telegram\TelegramText::shop('return', 'Return asked for on order '.$this->request->order->order_number.': '.$units.' '.($units === 1 ? 'item' : 'items')
            .' ('.$this->request->reasonLabel().'). iruali will review it; keep the items aside if they come back to you.', route('seller.returns'));
    }
}
