<?php

namespace App\Notifications\Concerns;

use App\Services\Telegram\TelegramText;

/**
 * For a customer's notification that already has a text message (toSms()): the same words on
 * Telegram, with a link to the order. A type switched off in Admin → SMS says nothing here either.
 */
trait TellsCustomerOnTelegram
{
    protected function customerTelegram(object $notifiable, string $event, ?string $url): ?TelegramText
    {
        $text = trim((string) $this->toSms($notifiable));

        return $text === '' ? null : TelegramText::customer($event, $text, $url);
    }
}
