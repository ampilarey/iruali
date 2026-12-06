<?php

namespace App\Services\Telegram;

/**
 * What a notification says on Telegram (its toTelegram()): the event it belongs to (config/telegram.php),
 * the text, and the page it opens. $audience: "shop" (the notifiable is the shop's owner account; the
 * message goes to the shop's connected chats) or "customer" (the notifiable's own chat).
 */
class TelegramText
{
    public function __construct(
        public string $audience,
        public string $event,
        public string $text,
        public ?string $url = null,
        /** @var list<list<array{text: string, data?: string, url?: string}>> rows of buttons under the message */
        public array $buttons = [],
        /** A card the bot keeps up to date as it moves on ("part:123": TelegramCards) */
        public ?string $card = null,
    ) {}

    /** A button that does something when pressed (TelegramActions); $data is at most 64 bytes. */
    public function button(string $text, string $data): self
    {
        $this->buttons[] = [['text' => $text, 'data' => $data]];

        return $this;
    }

    public static function shop(string $event, string $text, ?string $url = null): self
    {
        return new self('shop', $event, $text, $url);
    }

    public static function customer(string $event, string $text, ?string $url = null): self
    {
        return new self('customer', $event, $text, $url);
    }

    public function body(): string
    {
        return trim($this->text.($this->url ? "\n".$this->url : ''));
    }
}
