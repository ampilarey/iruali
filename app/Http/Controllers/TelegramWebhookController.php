<?php

namespace App\Http\Controllers;

use App\Services\Telegram;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Http\Request;

/**
 * Telegram calls this for every message and button press when "instant" delivery is on
 * (Telegram::useWebhook()). Only a call carrying the secret the site gave Telegram is read; anything
 * else gets 404. Answers quickly with 200 so Telegram does not send the update again,
 * or 500 when it could not be handled, so Telegram sends it again later.
 */
class TelegramWebhookController extends Controller
{
    public function handle(Request $request, TelegramInbox $inbox)
    {
        $secret = Telegram::webhookSecret();
        $given = (string) $request->header('X-Telegram-Bot-Api-Secret-Token');
        abort_unless(Telegram::mode() === 'webhook' && $secret !== null && $given !== '' && hash_equals($secret, $given), 404);

        $update = $request->json()->all();
        // Not handled (an error): Telegram is told, and sends it again a little later
        if (is_array($update) && $update !== [] && ! $inbox->receive($update)) {
            return response()->json(['ok' => false], 500);
        }

        return response()->json(['ok' => true]);
    }
}
