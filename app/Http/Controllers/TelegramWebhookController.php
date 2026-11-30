<?php

namespace App\Http\Controllers;

use App\Services\Telegram;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Http\Request;

/**
 * Telegram calls this for every message and button press when "instant" delivery is on
 * (Telegram::useWebhook()). Only a call carrying the secret the site gave Telegram is read; anything
 * else gets 404. Always answers quickly with 200 so Telegram does not send the update again.
 */
class TelegramWebhookController extends Controller
{
    public function handle(Request $request, TelegramInbox $inbox)
    {
        $secret = Telegram::webhookSecret();
        $given = (string) $request->header('X-Telegram-Bot-Api-Secret-Token');
        abort_unless(Telegram::mode() === 'webhook' && $secret !== null && $given !== '' && hash_equals($secret, $given), 404);

        $update = $request->json()->all();
        if (is_array($update) && $update !== []) {
            $inbox->receive($update);
        }

        return response()->json(['ok' => true]);
    }
}
