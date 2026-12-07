<?php

namespace App\Services\Telegram;

use App\Models\Conversation;
use App\Models\ProductQuestion;
use App\Models\TelegramLink;
use App\Models\TelegramMessage;
use App\Services\MessagingService;
use App\Support\Audit;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Answering from Telegram: someone replies (Telegram's own "Reply") to a message the bot sent about a
 * conversation or a product question, and the words are sent as their answer.
 *  - iruali's team, under a "new message" alert: sent as iruali support, by a staff member who connected their
 *    own Telegram and may reply on the website.
 *  - A shop, under "New message from…" or a product question: sent as the shop, by its owner or staff whose
 *    role has Messages or Questions (phone numbers and links are hidden, as on the website).
 * Only a reply to a message kept in the log with its conversation (the "card") counts; anything else typed in
 * a chat is not read. Text only: a photo is sent from the website.
 */
class TelegramReplies
{
    public function __construct(protected MessagingService $messaging, protected TelegramActions $shops) {}

    /**
     * Null: this is not a reply to something that can be answered (the bot's usual answer applies).
     */
    public function handle(string $chatId, string $fromId, int $repliedToMessageId, string $text): ?string
    {
        $log = TelegramMessage::where('chat_id', $chatId)->where('message_id', $repliedToMessageId)->whereNotNull('card')->with('link')->latest('id')->first();
        if (! $log || ! preg_match('/^(conv|q|stock|track):(\d+)$/', (string) $log->card, $m)) {
            return null;
        }
        // A shop's own tools: the new stock number, or the tracking details after "Mark as sent" (ShopTools)
        if (in_array($m[1], ['stock', 'track'], true)) {
            if (! $log->link) {
                return null;
            }

            return $m[1] === 'stock'
                ? app(ShopTools::class)->stockReply((int) $m[2], $log->link, $fromId, $text)
                : app(ShopTools::class)->trackingReply((int) $m[2], $log->link, $fromId, $text);
        }
        $text = trim($text);
        if ($text === '' || mb_strlen($text) > 2000) {
            return $text === '' ? 'Write your answer as text.' : 'That is too long: 2,000 characters at most.';
        }
        $asShop = $log->link !== null && in_array($log->link->scope, TelegramLink::SHOP_SCOPES, true);

        try {
            return $m[1] === 'q'
                ? $this->answerQuestion((int) $m[2], $log->link, $fromId, $text)
                : ($asShop ? $this->asShop((int) $m[2], $log->link, $fromId, $text) : $this->asTeam((int) $m[2], $fromId, $text));
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    }

    protected function asTeam(int $conversationId, string $fromId, string $text): string
    {
        $staff = app(TeamActions::class)->actor($fromId, 'admin.messages.reply');
        if (! $staff) {
            return 'Only iruali staff who may reply on the website can answer here, after connecting their own Telegram in Admin → My alerts.';
        }
        $conversation = Conversation::find($conversationId);
        if (! $conversation) {
            return 'This conversation is no longer there.';
        }
        $this->messaging->send($conversation, $staff, 'admin', $text);
        Audit::record('message.replied', $conversation, ['source' => 'telegram'])?->forceFill(['user_id' => $staff->id, 'ip' => null, 'user_agent' => 'Telegram'])->save();

        return 'Sent as iruali support (by '.$staff->name.') to '.$conversation->customerName().'.';
    }

    protected function asShop(int $conversationId, TelegramLink $link, string $fromId, string $text): string
    {
        $conversation = Conversation::find($conversationId);
        if (! $conversation || (int) $conversation->seller_id !== (int) $link->shop_id) {
            return 'This conversation is no longer there.';
        }
        $actor = $this->shops->shopActor($fromId, (int) $link->shop_id, 'seller.messages.reply');
        if (! $actor) {
            return 'Connect your own Telegram in the Seller Centre (Settings → Telegram) to answer from here. Only the owner and staff who handle messages can.';
        }
        if (! $conversation->isOpen()) {
            return 'This conversation is closed.';
        }
        $message = $this->messaging->send($conversation, $actor, 'seller', $text);

        return 'Sent (by '.$actor->name.').'.($message->original_body !== null ? ' Phone numbers, emails and links were hidden: customers are served on iruali only.' : '');
    }

    protected function answerQuestion(int $questionId, ?TelegramLink $link, string $fromId, string $text): string
    {
        $question = ProductQuestion::with('product')->find($questionId);
        $shopId = (int) $question?->product?->seller_id;
        if (! $question || $shopId === 0 || ! $link || (int) $link->shop_id !== $shopId) {
            return 'This question is no longer there.';
        }
        $actor = $this->shops->shopActor($fromId, $shopId, 'seller.questions');
        if (! $actor) {
            return 'Connect your own Telegram in the Seller Centre (Settings → Telegram) to answer from here.';
        }
        if (filled($question->answer)) {
            return 'This question was already answered: "'.Str::limit((string) $question->answer, 100).'". Change it in the Seller Centre.';
        }
        if (mb_strlen($text) < 2) {
            return 'Write a longer answer.';
        }
        // Public on the product's page: no phone numbers, emails or links (as on the website)
        $question->forceFill(['answer' => MessagingService::mask($text), 'answered_by' => $actor->id, 'answered_at' => now(), 'answered_as_shop' => true])->save();

        return 'Answer published on the product\'s page (by '.$actor->name.').';
    }
}
