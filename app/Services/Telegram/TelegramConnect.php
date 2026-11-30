<?php

namespace App\Services\Telegram;

use App\Models\ShopStaff;
use App\Models\TelegramConnectCode;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram;
use Illuminate\Support\Str;

/**
 * Connecting a Telegram chat: the site makes a one-time code and a link that opens the iruali bot
 * with it; the person presses Start (or picks a group) and TelegramInbox claims the code.
 */
class TelegramConnect
{
    public function __construct(protected Telegram $telegram) {}

    /**
     * A new code for this person. $shop: the shop's owner account for the shop scopes.
     *
     * @return array{code: TelegramConnectCode, url: ?string}
     */
    public function start(User $user, string $scope, ?User $shop = null): array
    {
        // One open code per person and scope: an older link stops working
        TelegramConnectCode::where('user_id', $user->id)->where('scope', $scope)->whereNull('used_at')->delete();

        $plain = Str::random(40);
        $code = new TelegramConnectCode;
        $code->forceFill([
            'code_hash' => hash('sha256', $plain), 'user_id' => $user->id, 'shop_id' => $shop?->id, 'scope' => $scope,
            'expires_at' => now()->addMinutes((int) config('telegram.code_minutes', 15)),
        ])->save();

        $bot = $this->telegram->botUsername();

        return ['code' => $code, 'url' => $bot ? 'https://t.me/'.$bot.'?'.($scope === TelegramLink::SHOP_GROUP ? 'startgroup' : 'start').'='.$plain : null];
    }

    /**
     * The code a chat sent with /start: connects the chat when the code is good for it.
     * Returns the reply for the chat.
     *
     * @param  array<string, mixed>  $chat  Telegram's chat object
     */
    public function claim(string $plain, array $chat): string
    {
        $code = TelegramConnectCode::where('code_hash', hash('sha256', $plain))->whereNull('used_at')->first();
        if (! $code || $code->expires_at->isPast() || ! $code->user) {
            return 'This link has expired or was already used. Press "Connect Telegram" on iruali again.';
        }

        $group = in_array($chat['type'] ?? '', ['group', 'supergroup'], true);
        if ($code->scope === TelegramLink::SHOP_GROUP && ! $group) {
            return 'This link is for a group. On iruali, press "Add to a group" and choose your shop\'s group.';
        }
        if ($code->scope !== TelegramLink::SHOP_GROUP && ($chat['type'] ?? '') !== 'private') {
            return 'This link is for your own chat with the iruali bot, not a group.';
        }
        // A staff member removed from the shop since the code was made
        if ($code->scope === TelegramLink::SHOP_STAFF && ! ShopStaff::where('shop_id', $code->shop_id)->where('user_id', $code->user_id)->exists()) {
            return 'You are no longer staff of this shop on iruali.';
        }

        if ($code->scope === TelegramLink::TEAM && ! $code->user->isStaff()) {
            return 'You are no longer on the iruali team.';
        }

        // Claimed once, whatever arrives twice
        if (TelegramConnectCode::whereKey($code->id)->whereNull('used_at')->update(['used_at' => now()]) === 0) {
            return 'This link was already used.';
        }

        $chatId = (string) $chat['id'];
        $link = TelegramLink::where('chat_id', $chatId)->where('scope', $code->scope)
            ->where('user_id', $code->user_id)->where('shop_id', $code->shop_id)->first() ?? new TelegramLink;
        $link->forceFill([
            'user_id' => $code->user_id, 'shop_id' => $code->shop_id, 'scope' => $code->scope, 'chat_id' => $chatId,
            'chat_type' => (string) ($chat['type'] ?? 'private'),
            'chat_title' => mb_substr((string) ($chat['title'] ?? trim(($chat['first_name'] ?? '').' '.($chat['last_name'] ?? '')) ?: ($chat['username'] ?? '')), 0, 190) ?: null,
            'active' => true, 'stopped_reason' => null,
        ])->save();

        // One chat of their own per person and scope: connecting a new one replaces the old
        if ($code->scope !== TelegramLink::SHOP_GROUP) {
            TelegramLink::active()->where('user_id', $code->user_id)->where('scope', $code->scope)->where('shop_id', $code->shop_id)
                ->whereKeyNot($link->id)->get()->each->stop('replaced');
        }

        $what = implode(', ', array_map('mb_strtolower', array_values($link->allowedEvents())));

        if ($code->scope === TelegramLink::TEAM) {
            return 'Connected to the iruali team alerts. You will get: '.$what.'. Change this in Admin → My alerts, or send /stop to stop.';
        }

        return $code->scope === TelegramLink::CUSTOMER
            ? 'Connected to your iruali account. You will get your order and delivery updates here. Send /stop to stop.'
            : 'Connected to '.($code->shop?->shopName() ?? 'your shop').' on iruali. You will get: '.$what.'. Change this in the Seller Centre, or send /stop to stop.';
    }
}
