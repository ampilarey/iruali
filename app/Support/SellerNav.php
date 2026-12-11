<?php

namespace App\Support;

use App\Services\PreorderService;

/**
 * The Seller Centre's menu, grouped (seller/partials/header: two rows of tabs on a computer, folding
 * groups on a phone). The signed-in person sees only the pages their role opens
 * (ShopStaffAccess::visibleTabs(), config/shop_staff.php); a group with nothing left is dropped.
 * Business tools and Settings are one link each: their own pages are listed on them
 * (seller/business/_nav, seller/settings/_nav).
 */
class SellerNav
{
    /**
     * [group label ('' for the dashboard, which has no group) => [route => [label, active pattern, icon]]].
     *
     * @return array<string, array<string, array{0: string, 1: string, 2: string}>>
     */
    public static function groups(): array
    {
        $groups = [
            '' => [
                'seller.dashboard' => [__('Dashboard'), 'seller.dashboard', 'home'],
            ],
            __('Orders') => [
                'seller.orders' => [__('Orders'), 'seller.orders*', 'box'],
                'seller.returns' => [__('Returns'), 'seller.returns', 'return'],
                'seller.messages' => [__('Messages'), 'seller.messages*', 'chat'],
                'seller.questions' => [__('Questions'), 'seller.questions', 'help'],
                'seller.reviews' => [__('Reviews'), 'seller.reviews', 'thumb'],
                'seller.quotes' => [__('Quote requests'), 'seller.quotes*', 'tag'],
            ],
            __('Products') => [
                'seller.products.index' => [__('Products'), 'seller.products.*', 'grid'],
                'seller.stock' => [__('Stock'), 'seller.stock*', 'list'],
                'seller.preorders' => [__('Pre-orders'), 'seller.preorders*', 'clock'],
                'seller.campaigns' => [__('Campaigns'), 'seller.campaigns*', 'squares'],
                'seller.discounts' => [__('Discount codes'), 'seller.discounts*', 'tag'],
            ],
            __('Money') => [
                'seller.earnings' => [__('Earnings'), 'seller.earnings', 'bank'],
                'seller.analytics' => [__('Analytics'), 'seller.analytics', 'columns'],
                'seller.performance' => [__('Performance'), 'seller.performance', 'badge'],
            ],
            __('Business tools') => [
                'seller.business.home' => [__('Business tools'), 'seller.business*', 'columns'],
            ],
            __('Shop') => [
                'seller.profile' => [__('Profile'), 'seller.profile*', 'store'],
                'seller.settings.bank' => [__('Settings'), 'seller.settings.*', 'filter'],
                'seller.staff' => [__('Staff'), 'seller.staff*', 'user'],
                'seller.help' => [__('Help'), 'seller.help*', 'help'],
            ],
        ];
        // Pre-orders: only for a shop an admin allowed them, or one with pre-orders still to finish
        if (! app(PreorderService::class)->shopSees(CurrentShop::get())) {
            unset($groups[__('Products')]['seller.preorders']);
        }

        return $groups;
    }

    /**
     * The groups with only the pages this person may open, each page as
     * ['route', 'label', 'icon', 'url', 'active'], each group with whether it is the current one.
     *
     * @return list<array{label: string, active: bool, url: string, items: list<array{route: string, label: string, icon: string, url: string, active: bool}>}>
     */
    public static function visible(): array
    {
        $out = [];
        foreach (self::groups() as $heading => $pages) {
            $icons = array_column($pages, 2, 0); // by label: for staff a page's route can be another one under it
            $items = [];
            // For staff, a page that is closed points at the first page under it that is open, or goes
            foreach (ShopStaffAccess::visibleTabs(array_map(fn (array $page) => [$page[0], $page[1]], $pages)) as $route => [$label, $pattern]) {
                $items[] = ['route' => $route, 'label' => $label, 'icon' => $icons[$label] ?? 'list', 'url' => route($route), 'active' => request()->routeIs($pattern)];
            }
            if ($items !== []) {
                $out[] = ['label' => (string) $heading, 'active' => collect($items)->contains('active', true), 'url' => $items[0]['url'], 'items' => $items];
            }
        }

        return $out;
    }

    /** The current page's menu label, for the phone's menu button; null on a page outside the menu. */
    public static function currentLabel(): ?string
    {
        foreach (self::visible() as $group) {
            foreach ($group['items'] as $item) {
                if ($item['active']) {
                    return $item['label'];
                }
            }
        }

        return null;
    }
}
