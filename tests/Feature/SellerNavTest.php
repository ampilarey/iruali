<?php

namespace Tests\Feature;

use App\Support\SellerNav;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/** The Seller Centre's grouped menu (App\Support\SellerNav, seller/partials/header). */
class SellerNavTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    public function test_the_owner_sees_every_group_with_the_current_one_and_its_pages_marked(): void
    {
        $shop = $this->staffedShop('Coral Corner');

        $page = $this->actingAs($shop)->get(route('seller.returns'))->assertOk();
        $html = $page->getContent();
        // The groups, in one row; the Orders group is the current one
        preg_match('/<nav[^>]*data-seller-groups.*?<\/nav>/s', $html, $groups);
        foreach (['Dashboard', 'Orders', 'Products', 'Money', 'Business tools', 'Shop'] as $label) {
            $this->assertStringContainsString($label, $groups[0]);
        }
        $this->assertSame(1, substr_count($groups[0], 'aria-current="true"'));
        // The second row is the current group's pages only
        preg_match('/<nav[^>]*data-seller-pages.*?<\/nav>/s', $html, $pages);
        foreach (['seller.orders', 'seller.returns', 'seller.messages', 'seller.questions', 'seller.reviews', 'seller.quotes'] as $route) {
            $this->assertStringContainsString('data-seller-tab="'.$route.'"', $pages[0]);
        }
        $this->assertStringNotContainsString('data-seller-tab="seller.earnings"', $pages[0]);
        $this->assertMatchesRegularExpression('/data-seller-tab="seller\.returns"\s+aria-current="page"/', $pages[0]);
        // The phone's menu holds every page, folded by group, and the bottom bar opens it
        $page->assertSee('data-seller-menu', false)->assertSee('data-seller-group', false)->assertSee('data-seller-more', false)->assertSee('data-seller-view-shop', false);
        foreach (['seller.products.index', 'seller.stock', 'seller.earnings', 'seller.business.home', 'seller.profile', 'seller.settings.bank', 'seller.staff', 'seller.help'] as $route) {
            $page->assertSee('data-seller-tab="'.$route.'"', false);
        }
    }

    public function test_every_page_in_the_menu_is_a_real_route_and_in_one_group_only(): void
    {
        $this->actingAs($this->staffedShop());
        $routes = collect(SellerNav::groups())->flatMap(fn (array $pages) => array_keys($pages));
        $this->assertSame($routes->count(), $routes->unique()->count());
        $routes->each(fn (string $route) => $this->assertTrue(Route::has($route), $route));
    }

    public function test_staff_see_only_the_groups_and_pages_their_role_opens(): void
    {
        $shop = $this->staffedShop();
        $this->asShopStaff($shop, 'packer');

        $html = $this->get(route('seller.orders'))->assertOk()->getContent();
        preg_match('/<nav[^>]*data-seller-groups.*?<\/nav>/s', $html, $groups);
        $this->assertStringContainsString('Orders', $groups[0]);
        $this->assertStringNotContainsString('Money', $groups[0]);
        $this->assertStringNotContainsString('data-seller-tab="seller.earnings"', $html);
        $this->assertStringNotContainsString('data-seller-tab="seller.staff"', $html);
        $this->assertStringContainsString('data-seller-tab="seller.questions"', $html);
    }
}
