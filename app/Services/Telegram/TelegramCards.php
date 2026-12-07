<?php

namespace App\Services\Telegram;

use App\Models\SellerOrder;
use App\Models\TelegramMessage;
use App\Services\FulfilmentService;
use App\Services\Telegram;

/**
 * Telegram messages that follow what they are about. A shop's "New order" message is a card for its part
 * of the order: when the part moves on (being prepared, sent, delivered, cancelled), every copy the bot
 * sent (the owner's chat, the shop's group, its staff) is edited to say so, and its button changes to the
 * next step or goes. Messages older than 14 days are left as they are.
 */
class TelegramCards
{
    public const DAYS = 14;

    public function __construct(protected Telegram $telegram, protected FulfilmentService $fulfilment) {}

    public static function partKey(SellerOrder $part): string
    {
        return 'part:'.$part->id;
    }

    /** What the card says under the order, for the part's status now. */
    public static function statusLine(SellerOrder $part): string
    {
        return match ($part->status) {
            'pending' => 'Now: new, waiting to start.',
            'processing' => 'Now: being prepared.',
            'shipped' => 'Now: sent.',
            'out_for_delivery' => 'Now: out for delivery.',
            'delivered' => 'Now: delivered. ✓',
            'ready_for_pickup' => 'Now: ready for the customer to collect.',
            'completed' => 'Now: collected. ✓',
            'cancelled' => 'Now: CANCELLED. Do not send it.',
            default => 'Now: '.str_replace('_', ' ', (string) $part->status).'.',
        };
    }

    /**
     * The button under the card for the next step a shop can take from Telegram.
     *
     * @return list<list<array{text: string, data?: string, url?: string}>>
     */
    public function buttons(SellerOrder $part): array
    {
        $next = $this->fulfilment->nextStatuses($part);

        return match (true) {
            $part->status === 'pending' && in_array('processing', $next, true) => [[['text' => 'Start preparing', 'data' => 'prep:'.$part->id]]],
            $part->status === 'processing' && in_array('shipped', $next, true) => [[['text' => 'Mark as sent', 'data' => 'ship:'.$part->id]]],
            $part->status === 'processing' && $this->fulfilment->pickupReadiness($part) === 'ok' => [[['text' => 'Ready for pickup', 'data' => 'rdy:'.$part->id]]],
            default => [],
        };
    }

    /** Edit every recent copy of this part's card. Returns how many were edited. */
    public function refresh(SellerOrder $part): int
    {
        if (! Telegram::configured()) {
            return 0;
        }
        $part->loadMissing('order');
        $cards = TelegramMessage::where('card', self::partKey($part))->where('status', 'sent')->whereNotNull('message_id')
            ->where('created_at', '>=', now()->subDays(self::DAYS))
            // Only chats still connected: one that said /stop, or staff who left the shop, hear no more of the order
            ->whereHas('link', fn ($q) => $q->where('active', true))->get();
        if ($cards->isEmpty()) {
            return 0;
        }
        $line = self::statusLine($part);
        $buttons = $this->buttons($part);
        $edited = 0;
        foreach ($cards as $card) {
            // The card's words as first sent, with the status under them (above the link on the last line)
            $lines = explode("\n", rtrim((string) $card->text));
            $link = preg_match('#^https?://\S+$#', (string) end($lines)) ? array_pop($lines) : null;
            $text = implode("\n", $lines)."\n\n".$line.($link ? "\n".$link : '');
            $edited += $this->telegram->edit($card->chat_id, (int) $card->message_id, $text, $buttons) ? 1 : 0;
        }

        return $edited;
    }
}
