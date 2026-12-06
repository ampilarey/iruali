<?php

namespace App\Notifications\Concerns;

use App\Services\Telegram\TelegramText;
use Illuminate\Notifications\Messages\MailMessage;

/**
 * For a customer's notification sent by email (and maybe text message): the same news on Telegram, for a
 * customer who connected it. The text message's words when the notification has them, else the email's
 * subject; the email's button is the link.
 */
trait RelaysToTelegram
{
    protected function telegramFromMail(MailMessage $mail, ?string $smsText, string $event): ?TelegramText
    {
        $text = trim((string) $smsText);
        if ($text === '') {
            $text = trim((string) $mail->subject);
        }

        return $text === '' ? null : TelegramText::customer($event, $text, $mail->actionUrl);
    }
}
