<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Sms\SmsManager;
use App\Services\Sms\SmsText;
use App\Support\TeamAlerts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * One team alert (App\Support\TeamAlerts): a text to each staff member who chose the event, a post to
 * the Telegram group when the event is picked there, and to each staff member's own chat. An urgent alert
 * (config telegram.team_urgent) Telegram could not deliver is texted to whoever it missed instead.
 */
class SendTeamAlert implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;

    /** @param  list<list<array{text: string, data?: string, url?: string}>>  $buttons */
    public function __construct(public string $event, public string $text, public ?string $url = null, public array $buttons = [], public ?string $card = null, public ?string $details = null, public ?string $photo = null) {}

    public function handle(SmsManager $sms): void
    {
        $urgent = in_array($this->event, (array) config('telegram.team_urgent'), true);
        $texted = [];
        foreach (TeamAlerts::smsRecipients($this->event) as $staff) {
            $texted[$staff->id] = true;
            try {
                $sms->send($staff->phone, new SmsText('team_alert', $this->text, $urgent));
            } catch (Throwable $e) {
                report($e);
            }
        }

        $sender = app(\App\Services\Telegram\TelegramSender::class);
        // Telegram has room for the details (a text message keeps the one line)
        $body = $this->text.(filled($this->details) ? "\n\n".$this->details : '').($this->url ? "\n".$this->url : '');
        $missed = []; // urgent alerts Telegram could not deliver: these people get a text instead
        $group = TeamAlerts::telegramChatId();
        if ($group && in_array($this->event, TeamAlerts::telegramEvents(), true)) {
            try {
                if (! $sender->deliverToTeamGroup($group, $this->event, $body, $this->buttons, 1, $this->card, $this->photo) && $urgent) {
                    // The group did not get it: the admins hear by SMS
                    foreach (TeamAlerts::staff()->filter(fn (User $u) => $u->hasRole('admin')) as $admin) {
                        $missed[$admin->id] = $admin;
                    }
                }
            } catch (Throwable $e) {
                report($e);
            }
        }
        // Each staff member's own chat (Admin → My alerts), by role
        foreach (TeamAlerts::telegramRecipients($this->event) as $link) {
            try {
                if (! $sender->deliver($link, $this->event, $body, $this->buttons, 1, $this->card, $this->photo) && $urgent && $link->user) {
                    $missed[$link->user->id] = $link->user;
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        // An urgent alert never waits on Telegram: whoever it missed is texted (once, and not twice)
        foreach ($missed as $id => $staff) {
            if (isset($texted[$id]) || blank($staff->phone)) {
                continue;
            }
            try {
                $sms->send($staff->phone, new SmsText('team_alert', $this->text.' (Telegram did not deliver this)', true));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
