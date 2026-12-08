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

    /** Business tools buttons, each shown to a shop while its feature can be read (BUSINESS_FEATURE) */
    public const BUSINESS = ['📋 Items' => '/items', '💸 What I owe' => '/owe', '🧾 Who owes me' => '/owed', '📒 Business today' => '/business', '⛵ Trips' => '/trips',
        '➕ Bought' => '/bought', '➕ Sold' => '/sold', '💵 Paid supplier' => '/paid', '💰 Got paid' => '/gotpaid', '🧮 Expense' => '/expense', '✅ Count' => '/count', '👷 Paid a worker' => '/paidworker',
        '⛵ New trip' => '/newtrip', '⛽ Trip expense' => '/tripexpense', '🐟 Catch' => '/catch', '🤝 Settle' => '/settle', '🏭 Processed' => '/processed'];

    /** The Business tools feature each of those buttons needs */
    public const BUSINESS_FEATURE = ['/items' => 'stock', '/owe' => 'buying', '/owed' => 'selling', '/business' => 'money', '/trips' => 'trips',
        '/bought' => 'buying', '/sold' => 'selling', '/paid' => 'buying', '/gotpaid' => 'selling', '/expense' => 'money', '/count' => 'stock', '/paidworker' => 'staff',
        '/newtrip' => 'trips', '/tripexpense' => 'trips', '/catch' => 'trips', '/settle' => 'trips', '/processed' => 'processing'];

    /** What a customer's buttons send */
    public const CUSTOMER = ['🛍 My orders' => '/myorders', '🚚 Track order' => '/track'];

    public const HELP = ['❓ Help' => '/help'];

    /** For a person a shop linked in its Business tools records */
    public const MY_PAY = ['💼 My pay' => '/mypay'];

    public function __construct(protected TelegramActions $actions) {}

    /** The command a button's words stand for; null for anything else typed. */
    public static function command(string $text): ?string
    {
        return (self::TEAM + self::SHOP + self::BUSINESS + self::CUSTOMER + self::MY_PAY + self::HELP)[trim($text)] ?? null;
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
            foreach (self::BUSINESS as $label => $command) {
                if ($links->contains(fn (TelegramLink $l) => in_array($l->scope, TelegramLink::SHOP_SCOPES, true) && \App\Business\Billing\BusinessAccess::readable($l->shop, self::BUSINESS_FEATURE[$command]))) {
                    $labels[$label] = $command;
                }
            }
        }
        if ($links->contains(fn (TelegramLink $l) => $l->scope === TelegramLink::CUSTOMER)) {
            $labels += self::CUSTOMER;
            // Someone a shop linked in its Business tools records: their pay, shares and bills
            $customer = $links->first(fn (TelegramLink $l) => $l->scope === TelegramLink::CUSTOMER);
            if ($customer !== null && $customer->user_id !== null && \App\Support\BusinessAccounts::for((int) $customer->user_id) !== []) {
                $labels += self::MY_PAY;
            }
        }
        if ($labels === []) {
            return [];
        }

        return array_chunk(array_keys($labels + self::HELP), 2);
    }
}
