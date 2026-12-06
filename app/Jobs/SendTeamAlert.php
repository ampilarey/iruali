<?php

namespace App\Jobs;

use App\Services\Sms\SmsManager;
use App\Services\Sms\SmsText;
use App\Support\TeamAlerts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One team alert (App\Support\TeamAlerts): a text to each staff member who chose the event, and a
 * post to the Telegram group when the event is picked there.
 */
class SendTeamAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    /** @param  list<list<array{text: string, data?: string, url?: string}>>  $buttons */
    public function __construct(public string $event, public string $text, public ?string $url = null, public array $buttons = []) {}

    public function handle(SmsManager $sms): void
    {
        $urgent = in_array($this->event, (array) config('telegram.team_urgent'), true);
        foreach (TeamAlerts::smsRecipients($this->event) as $staff) {
            try {
                $sms->send($staff->phone, new SmsText('team_alert', $this->text, $urgent));
            } catch (Throwable $e) {
                report($e);
            }
        }

        $body = $this->text.($this->url ? "\n".$this->url : '');
        $group = TeamAlerts::telegramChatId();
        if ($group && in_array($this->event, TeamAlerts::telegramEvents(), true)) {
            try {
                app(\App\Services\Telegram\TelegramSender::class)->deliverToTeamGroup($group, $this->event, $body, $this->buttons);
            } catch (Throwable $e) {
                report($e);
            }
        }
        // Each staff member's own chat (Admin → My alerts), by role
        foreach (TeamAlerts::telegramRecipients($this->event) as $link) {
            try {
                app(\App\Services\Telegram\TelegramSender::class)->deliver($link, $this->event, $body, $this->buttons);
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
