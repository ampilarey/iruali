<?php

namespace App\Support;

use App\Business\Billing\BusinessAccess;
use App\Models\EsimOrder;
use App\Models\User;
use App\Services\CreditService;
use App\Services\Esim\EsimOrderService;
use Illuminate\Support\Facades\Route;

/**
 * My Account's menu, grouped (account/_nav): the same on every account page, with the current page
 * marked. A page shows only when it is there for this customer (eSIMs sold or bought, a pay-later
 * account, a shop that linked them in its Business tools, a closed shop's records).
 */
class AccountNav
{
    /**
     * [group label => list of [route, label, icon, active patterns]].
     *
     * @return array<string, list<array{0: string, 1: string, 2: string, 3: list<string>}>>
     */
    public static function groups(User $user): array
    {
        $groups = [
            __('Orders') => [
                ['orders', __('My Orders'), 'box', ['orders', 'orders.*']],
                ['messages.index', __('My messages'), 'chat', ['messages.*']],
                ['quotes.index', __('Quote requests'), 'tag', ['quotes.*']],
                ['item-requests.index', __('Item requests'), 'search', ['item-requests.*']],
                EsimOrderService::selling() || EsimOrder::where('user_id', $user->getKey())->exists() ? ['account.esims', __('My eSIMs'), 'globe', ['account.esims*']] : null,
            ],
            __('Money') => [
                ['account.rewards', __('Rewards'), 'gift', ['account.rewards*']],
                ['account.wallet', __('Wallet'), 'bank', ['account.wallet*']],
                app(CreditService::class)->account($user) ? ['account.credit', __('Pay later'), 'clock', ['account.credit*']] : null,
            ],
            __('Saved') => [
                ['wishlist', __('Wishlist'), 'heart', ['wishlist*']],
                ['account.brands', __('Brands you follow'), 'badge', ['account.brands*']],
                ['account.addresses', __('My addresses'), 'map-pin', ['account.addresses*']],
            ],
            __('Account') => [
                ['account', __('Profile'), 'user', ['account', 'account.edit', 'account.password*']],
                ['account.notifications', __('Notifications'), 'bell', ['account.notifications*']],
                ['profile.2fa.setup', __('Security'), 'shield', ['profile.2fa.*']],
                // What shops' Business tools say about this account (a worker's pay, a customer's bills)
                BusinessAccounts::for((int) $user->getKey()) !== [] ? ['account.business', __('Business with shops'), 'store', ['account.business']] : null,
                // A shop that closed (for 90 days) or is suspended still sees its Business tools records
                BusinessAccess::keepsRecords($user) ? ['account.business.records', __('Business records'), 'store', ['account.business.records', 'account.business.export']] : null,
            ],
        ];

        return array_map(fn (array $items) => array_values(array_filter($items, fn (?array $item) => $item !== null && Route::has($item[0]))), $groups);
    }

    /**
     * The groups, each page as ['route', 'label', 'icon', 'url', 'active'].
     *
     * @return array<string, list<array{route: string, label: string, icon: string, url: string, active: bool}>>
     */
    public static function visible(User $user): array
    {
        $out = [];
        foreach (self::groups($user) as $heading => $items) {
            foreach ($items as [$route, $label, $icon, $patterns]) {
                $out[$heading][] = ['route' => $route, 'label' => $label, 'icon' => $icon, 'url' => route($route), 'active' => request()->routeIs(...$patterns)];
            }
        }

        return $out;
    }
}
