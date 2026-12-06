<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Services\Telegram;
use App\Support\TeamAlerts;
use Illuminate\Console\Command;

/**
 * One look at the whole Telegram setup, for when something seems off: the bot, how its messages reach the
 * site (and whether another site has it), the team group, the connected chats and how sending went lately.
 * Reads only; with --send-test, also sends a test message to the team group.
 */
class TelegramCheck extends Command
{
    protected $signature = 'telegram:check {--send-test : Also send a test message to the team group}';

    protected $description = 'Check the Telegram bot, its delivery, the team group and recent sending';

    public function handle(Telegram $telegram): int
    {
        $problems = 0;
        $line = function (bool $ok, string $what, string $detail) use (&$problems) {
            $problems += $ok ? 0 : 1;
            $this->line(($ok ? '<info>OK</info>   ' : '<error>FAIL</error> ').$what.': '.$detail);
        };

        if (! Telegram::configured()) {
            $line(false, 'Bot', 'no token (Admin → Telegram)');

            return self::FAILURE;
        }
        $me = $telegram->call('getMe');
        $line($me['ok'], 'Bot', $me['ok'] ? '@'.($me['result']['username'] ?? '?').(Telegram::savedInAdmin() ? ' (saved in Admin)' : ' (from .env)') : 'Telegram refused the token: '.$me['error']);
        if (! $me['ok']) {
            return self::FAILURE;
        }

        $info = $telegram->call('getWebhookInfo');
        $url = (string) ($info['result']['url'] ?? '');
        $ours = rtrim(route('telegram.webhook'), '/');
        if ($url !== '' && rtrim($url, '/') !== $ours) {
            $line(false, 'Delivery', 'another site has this bot: '.parse_url($url, PHP_URL_HOST).'. Give each site its own bot.');
        } elseif (Telegram::mode() === 'webhook') {
            $pending = (int) ($info['result']['pending_update_count'] ?? 0);
            $error = (string) ($info['result']['last_error_message'] ?? '');
            $line($url !== '', 'Delivery', $url === '' ? 'set to instant, but Telegram has no address for the site' : 'instant'.($pending ? ', '.$pending.' waiting' : '').($error !== '' ? ', last error: '.$error : ''));
        } else {
            $line(true, 'Delivery', 'the site checks every minute'.((string) Setting::get('telegram_webhook_fallback_at') !== '' ? ' (moved there by itself; it tries instant again every 30 minutes)' : ''));
        }

        $group = TeamAlerts::telegramChatId();
        if ($group) {
            $chat = $telegram->call('getChat', ['chat_id' => $group]);
            $line($chat['ok'], 'Team group', $chat['ok'] ? (string) ($chat['result']['title'] ?? $group).', '.count(TeamAlerts::telegramEvents()).' alerts picked' : 'cannot be reached: '.$chat['error']);
            if ($chat['ok'] && $this->option('send-test')) {
                $sent = $telegram->send($group, 'iruali: test from telegram:check. Team alerts reach this group.');
                $line($sent['ok'], 'Test message', $sent['ok'] ? 'sent to the group' : (string) $sent['error']);
            }
        } else {
            $this->line('-    Team group: none (Admin → Team alerts)');
        }
        $problem = (string) Setting::get('telegram_group_problem');
        if ($problem !== '') {
            $line(false, 'Team group', $problem);
        }

        $links = TelegramLink::active()->get()->groupBy('scope');
        $this->line('-    Connected chats: '.collect([TelegramLink::SHOP_OWNER => 'shop owners', TelegramLink::SHOP_GROUP => 'shop groups', TelegramLink::SHOP_STAFF => 'shop staff', TelegramLink::TEAM => 'iruali staff', TelegramLink::CUSTOMER => 'customers'])
            ->map(fn ($label, $scope) => ($links->get($scope)?->count() ?? 0).' '.$label)->implode(', '));

        $day = TelegramMessage::where('created_at', '>=', now()->subDay());
        $sent = (clone $day)->where('status', 'sent')->count();
        $failed = (clone $day)->where('status', 'failed')->count();
        $retrying = (clone $day)->where('status', 'retrying')->count();
        $line($failed === 0 || $failed < $sent, 'Last 24 hours', $sent.' sent, '.$failed.' failed, '.$retrying.' tried again');
        $last = TelegramMessage::where('status', 'failed')->latest('id')->first();
        if ($last) {
            $this->line('     latest failure: '.$last->created_at?->diffForHumans().', '.$last->event.': '.$last->error);
        }

        $this->newLine();
        $this->line($problems === 0 ? '<info>Telegram looks fine.</info>' : '<error>'.$problems.' '.($problems === 1 ? 'problem' : 'problems').' found.</error>');

        return $problems === 0 ? self::SUCCESS : self::FAILURE;
    }
}
