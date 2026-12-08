<?php

namespace App\Services\Telegram;

use App\Models\TelegramLink;
use Illuminate\Support\Collection;

/**
 * The buttons that stay at the bottom of a person's own chat with the bot (Telegram's reply keyboard), so
 * nobody has to remember the commands. A button sends its words as a message; command() turns those
 * words back into the command they stand for. Each chat gets the buttons for what it is connected as:
 * iruali's team, a shop, a customer, or several of these. Groups get none: the panel would cover the
 * chat for everyone in it.
 */
class TelegramMenu
{
    /** What the team's buttons send */
    public const TEAM = [
        '📊 Today' => '/today', '✅ Waiting' => '/waiting',
        '📈 Week' => '/week', '🗓 Month' => '/month',
        '⏰ Late orders' => '/late', '📉 Low stock' => '/lowstock',
        '🧾 Order' => '/order', '🔎 Customer' => '/customer',
        '🏪 Shop' => '/shop', '📣 Tell shops' => '/tell',
    ];

    /** What a shop's buttons send */
    public const SHOP = [
        '📦 Orders' => '/orders', '📊 Today' => '/today',
        '🔢 Stock' => '/stock', '⏳ Pre-orders' => '/preorders',
        '🏖 Holiday' => '/holiday',
    ];

    /** Shown to a shop whose Business tools stock can be read (part 3) */
    public const BUSINESS = ['📋 Items' => '/items'];

    /** What a customer's buttons send */
    public const CUSTOMER = ['🛍 My orders' => '/myorders', '🚚 Track order' => '/track'];

    public const HELP = ['❓ Help' => '/help'];

    public function __construct(protected TelegramActions $actions) {}

    /** The command a button's words stand for; null for anything else typed. */
    public static function command(string $text): ?string
    {
        return (self::TEAM + self::SHOP + self::BUSINESS + self::CUSTOMER + self::HELP)[trim($text)] ?? null;
    }

    /**
     * The rows of buttons for this chat, two to a row. Null in a group (nothing is changed there); an empty
     * list for a private chat that is not connected (the panel is taken away).
     *
     * @param  Collection<int, TelegramLink>  $links  the chat's active connections
     * @return list<list<string>>|null
     */
    public function rows(string $chatId, string $chatType, Collection $links): ?array
    {
        if ($chatType !== 'private') {
            return null;
        }
        $labels = [];
        if ($this->actions->teamMember($chatId, $chatType) !== null) {
            $labels += self::TEAM;
        }
        if ($links->contains(fn (TelegramLink $l) => in_array($l->scope, TelegramLink::SHOP_SCOPES, true))) {
            $labels += self::SHOP;
            if ($links->contains(fn (TelegramLink $l) => in_array($l->scope, TelegramLink::SHOP_SCOPES, true) && \App\Business\Billing\BusinessAccess::readable($l->shop, 'stock'))) {
                $labels += self::BUSINESS;
            }
        }
        if ($links->contains(fn (TelegramLink $l) => $l->scope === TelegramLink::CUSTOMER)) {
            $labels += self::CUSTOMER;
        }
        if ($labels === []) {
            return [];
        }

        return array_chunk(array_keys($labels + self::HELP), 2);
    }
}
