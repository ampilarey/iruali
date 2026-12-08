<?php

namespace App\Console\Commands;

use App\Models\TelegramConnectCode;
use App\Models\TelegramFlow;
use App\Models\TelegramMessage;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Console\Command;

/**
 * Reads what people sent the iruali Telegram bot (TelegramInbox). With --prune, drops the old log,
 * the spent connect codes and the forgotten Business tools entries instead.
 */
class TelegramPoll extends Command
{
    protected $signature = 'telegram:poll {--prune : Delete the old log, used or expired connect codes and forgotten entries}';

    protected $description = 'Read new messages to the iruali Telegram bot (connect codes, /stop), or prune its log';

    public function handle(TelegramInbox $inbox): int
    {
        if ($this->option('prune')) {
            $messages = TelegramMessage::where('created_at', '<', now()->subDays((int) config('telegram.log_days', 90)))->delete();
            $codes = TelegramConnectCode::where('expires_at', '<', now()->subDay())->delete();
            // Business tools entries left unfinished past their 30 minutes, with what was typed in them
            $flows = TelegramFlow::where('expires_at', '<', now())->delete();
            $this->info("Pruned {$messages} log lines, {$codes} connect codes and {$flows} unfinished entries.");
            // The bot's menu follows the code (new commands show without saving the token again)
            if (\App\Services\Telegram::configured()) {
                app(\App\Services\Telegram::class)->setCommands();
            }

            return self::SUCCESS;
        }

        $this->info($inbox->poll().' updates read.');

        return self::SUCCESS;
    }
}
