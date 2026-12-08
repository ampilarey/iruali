<?php

namespace App\Services\Telegram;

use App\Business\Billing\BusinessAccess;
use App\Business\Models\Setting;
use App\Business\Support\BusinessContext;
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

    /**
     * With Business tools stock (part 3), the Stock button shows it (/items), and the stock of listings that are
     * not linked keeps its own button (/stock).
     */
    public const BUSINESS_STOCK = ['📋 Stock' => '/items', '🏷 Listing stock' => '/stock'];

    /** Business tools buttons, each shown to a person whose shop has its feature and whose role may use it */
    public const BUSINESS = ['💸 What I owe' => '/owe', '🧾 Who owes me' => '/owed', '📒 Business today' => '/business',
        '➕ Bought' => '/bought', '➕ Sold' => '/sold', '💵 Paid supplier' => '/paid', '💰 Got paid' => '/gotpaid', '🧮 Expense' => '/expense', '✅ Count' => '/count', '👷 Paid a worker' => '/paidworker',
        '🏭 Processed' => '/processed'];

    /** Words of buttons shown before, still understood when an older panel sends them */
    public const OLDER = ['📋 Items' => '/items'];

    /** The Business tools feature each of those buttons needs */
    public const BUSINESS_FEATURE = ['/items' => 'stock', '/owe' => 'buying', '/owed' => 'selling', '/business' => 'money', '/trips' => 'trips',
        '/bought' => 'buying', '/sold' => 'selling', '/paid' => 'buying', '/gotpaid' => 'selling', '/expense' => 'money', '/count' => 'stock', '/paidworker' => 'staff',
        '/newtrip' => 'trips', '/tripexpense' => 'trips', '/catch' => 'trips', '/settle' => 'trips', '/processed' => 'processing'];

    /** Buttons that only show something: shown while the feature is read-only too. The others add records. */
    public const BUSINESS_VIEWS = ['/items' => 'seller.business.items.index', '/owe' => 'seller.business.owe', '/owed' => 'seller.business.owed',
        '/business' => 'seller.business.dashboard', '/trips' => 'seller.business.trips.index'];

    /** What a customer's buttons send */
    public const CUSTOMER = ['🛍 My orders' => '/myorders', '🚚 Track order' => '/track'];

    public const HELP = ['❓ Help' => '/help'];

    /** For a person a shop linked in its Business tools records */
    public const MY_PAY = ['💼 My pay' => '/mypay'];

    public function __construct(protected TelegramActions $actions) {}

    /** The command a button's words stand for; null for anything else typed. */
    public static function command(string $text): ?string
    {
        $trips = [];
        foreach (array_keys((array) config('business.kinds')) as $kind) {
            $trips += self::tripButtons((string) $kind);
        }

        return (self::TEAM + self::SHOP + self::BUSINESS_STOCK + self::BUSINESS + $trips + self::OLDER + self::CUSTOMER + self::MY_PAY + self::HELP)[trim($text)] ?? null;
    }

    /**
     * The trip buttons in a kind of business's own words (config/business.php): "⛵ New trip" and "🐟 Catch" for
     * fishing, "🌾 New harvest" and "🧺 Crop" for farming.
     *
     * @return array<string, string>
     */
    public static function tripButtons(string $kind): array
    {
        $word = fn (string $key): string => (string) (config('business.kinds.'.$kind.'.words.'.$key) ?? config('business.kinds.other.words.'.$key) ?? $key);
        $icon = match ($kind) {
            'fishing' => '⛵',
            'farming' => '🌾',
            default => '📁',
        };

        return [
            $icon.' '.$word('trips') => '/trips',
            $icon.' New '.mb_strtolower($word('trip')) => '/newtrip',
            '⛽ '.$word('trip').' expense' => '/tripexpense',
            ($kind === 'fishing' ? '🐟 ' : '🧺 ').$word('output') => '/catch',
            '🤝 Settle' => '/settle',
        ];
    }

    /** The Seller Centre route a Business tools button stands for (the person's role is checked against it). */
    public static function route(string $command): string
    {
        return self::BUSINESS_VIEWS[$command] ?? (BusinessFlows::FLOWS[ltrim($command, '/')][1] ?? '');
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
        $shopLinks = $links->filter(fn (TelegramLink $l) => in_array($l->scope, TelegramLink::SHOP_SCOPES, true));
        if ($shopLinks->isNotEmpty()) {
            // A Business tools button: its feature is on (or read-only, for one that only shows something),
            // and the person's role in that shop may use it, as the command itself checks
            $may = fn (string $command): bool => $shopLinks->contains(fn (TelegramLink $l) => $l->shop !== null
                && (isset(self::BUSINESS_VIEWS[$command]) ? BusinessAccess::readable($l->shop, self::BUSINESS_FEATURE[$command]) : BusinessAccess::on($l->shop, self::BUSINESS_FEATURE[$command]))
                && $this->actions->shopActor($chatId, (int) $l->shop_id, self::route($command)) !== null);
            foreach (self::SHOP as $label => $command) {
                if ($command === '/stock' && $may('/items')) {
                    $labels['📋 Stock'] = '/items';
                    if ($shopLinks->contains(fn (TelegramLink $l) => $this->actions->shopActor($chatId, (int) $l->shop_id, 'seller.stock.update') !== null)) {
                        $labels['🏷 Listing stock'] = '/stock';
                    }

                    continue;
                }
                $labels[$label] = $command;
            }
            foreach (self::BUSINESS + $this->tripButtonsFor($shopLinks) as $label => $command) {
                if ($may($command)) {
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

    /**
     * The trip buttons in the words of the (first) shop here with trips.
     *
     * @param  Collection<int, TelegramLink>  $shopLinks
     * @return array<string, string>
     */
    protected function tripButtonsFor(Collection $shopLinks): array
    {
        $link = $shopLinks->first(fn (TelegramLink $l) => $l->shop !== null && BusinessAccess::readable($l->shop, 'trips'));
        if ($link === null || $link->shop === null) {
            return [];
        }
        $kind = BusinessContext::for($link->shop, fn () => Setting::current()?->kind);

        return self::tripButtons((string) ($kind ?? 'other'));
    }
}
