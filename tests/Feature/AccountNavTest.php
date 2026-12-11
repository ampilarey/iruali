<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** My Account's grouped menu (App\Support\AccountNav, account/_nav): the same on every account page. */
class AccountNavTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_account_page_carries_the_same_grouped_menu_with_its_own_page_marked(): void
    {
        $user = User::factory()->create();
        $pages = ['account' => 'account', 'account.wallet' => 'account.wallet', 'account.rewards' => 'account.rewards', 'account.notifications' => 'account.notifications',
            'account.brands' => 'account.brands', 'account.addresses' => 'account.addresses', 'account.edit' => 'account', 'profile.2fa.setup' => 'profile.2fa.setup'];
        foreach ($pages as $route => $current) {
            $html = $this->actingAs($user)->get(route($route))->assertOk()->getContent();
            foreach (['orders', 'messages.index', 'account.rewards', 'account.wallet', 'wishlist', 'account.addresses', 'account', 'account.notifications', 'profile.2fa.setup'] as $link) {
                $this->assertStringContainsString('data-account-link="'.$link.'"', $html, $route.' lacks '.$link);
            }
            foreach (['Orders', 'Money', 'Saved', 'Account'] as $group) {
                $this->assertStringContainsString('>'.$group.'</p>', $html, $route);
            }
            $this->assertMatchesRegularExpression('/data-account-link="'.preg_quote($current, '/').'"\s+aria-current="page"/', $html, $route);
        }
        // The Profile page keeps the menu open; the others open it from one button on a phone
        $this->actingAs($user)->get(route('account'))->assertDontSee('data-account-menu', false);
        $this->actingAs($user)->get(route('account.wallet'))->assertSee('data-account-menu', false)->assertSee('Account menu');
    }

    public function test_pages_that_are_not_for_this_customer_are_left_out(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('account'))->assertOk()
            ->assertDontSee('data-account-link="account.credit"', false)
            ->assertDontSee('data-account-link="account.business"', false)
            ->assertDontSee('data-account-link="account.business.records"', false);
    }
}
