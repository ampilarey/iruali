<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Support\BusinessContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\URL;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Business tools → set-up, People and Books pages (docs/BUSINESS_TOOLS_BUILD.md, part 2): open when
 * any feature is on, read-only when the best of them is, a 404 otherwise; a person's statement prints
 * and is shared by a signed link.
 */
class PeoplePagesTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function switchOn(string $state = 'on', ?User $shop = null): void
    {
        ShopFeature::updateOrCreate(['shop_id' => ($shop ?? $this->shop)->id, 'feature' => 'stock'], ['state' => $state, 'billing_from' => now()->toDateString()]);
    }

    protected function setUpShop(): void
    {
        $this->actingAs($this->shop)->post(route('seller.business.setup.store'), ['kind' => 'fishing'])->assertRedirect(route('seller.business.people.index'));
    }

    public function test_nothing_is_open_until_a_feature_is_switched_on_then_set_up_comes_first(): void
    {
        $this->actingAs($this->shop)->get(route('seller.business.people.index'))->assertNotFound();
        $this->actingAs($this->shop)->get(route('seller.business.books'))->assertNotFound();
        $this->actingAs($this->shop)->get(route('seller.business.home'))->assertDontSee('data-business-nav', false);

        $this->switchOn();
        $this->actingAs($this->shop)->get(route('seller.business.home'))->assertSee('data-business-setup-prompt', false)->assertSee('data-business-nav', false);
        $this->actingAs($this->shop)->get(route('seller.business.people.index'))->assertRedirect(route('seller.business.setup'));
        $this->actingAs($this->shop)->get(route('seller.business.setup'))->assertOk()->assertSee('Fishing')->assertSee('Farming')
            ->assertSee('Your shop is not GST-registered');
        $this->actingAs($this->shop)->post(route('seller.business.setup.store'), ['kind' => 'nonsense'])->assertSessionHasErrors('kind');
        $this->setUpShop();
        $this->assertSame('fishing', BusinessContext::for($this->shop, fn () => Setting::current()?->kind));
        $this->actingAs($this->shop)->get(route('seller.business.books'))->assertOk()->assertSee('Cash and bank')->assertSee('Ice')->assertSee('Bait');
    }

    public function test_people_are_added_found_edited_and_archived(): void
    {
        $this->switchOn();
        $this->setUpShop();
        $this->actingAs($this->shop)->post(route('seller.business.people.store'), ['name' => ''])->assertSessionHasErrors('name');
        $this->actingAs($this->shop)->post(route('seller.business.people.store'), [
            'name' => 'Ali Boat', 'phone' => '7771234', 'is_supplier' => 1, 'terms_days' => 14, 'notes' => 'Skipjack mostly',
        ])->assertRedirect();
        $this->actingAs($this->shop)->post(route('seller.business.people.store'), ['name' => 'Resort Kitchen', 'is_customer' => 1, 'credit_limit' => '5000']);
        $ali = BusinessContext::for($this->shop, fn () => Party::query()->where('name', 'Ali Boat')->sole());
        $this->assertTrue($ali->is_supplier);
        $this->assertFalse($ali->is_customer);

        $this->actingAs($this->shop)->get(route('seller.business.people.index'))->assertOk()->assertSee('Ali Boat')->assertSee('Resort Kitchen')->assertSee('Settled');
        $this->actingAs($this->shop)->get(route('seller.business.people.index', ['q' => '777']))->assertSee('Ali Boat')->assertDontSee('Resort Kitchen');
        $this->actingAs($this->shop)->get(route('seller.business.people.index', ['role' => 'customer']))->assertSee('Resort Kitchen')->assertDontSee('Ali Boat');

        $this->actingAs($this->shop)->put(route('seller.business.people.update', $ali), ['name' => 'Ali Boat (Hithadhoo)', 'is_supplier' => 1, 'is_worker' => 1])->assertRedirect();
        $this->assertSame(['Ali Boat (Hithadhoo)', true], [$ali->fresh()->name, $ali->fresh()->is_worker]);

        $this->actingAs($this->shop)->post(route('seller.business.people.archive', $ali))->assertSessionHas('success');
        $this->actingAs($this->shop)->get(route('seller.business.people.index'))->assertDontSee('data-person="'.$ali->id.'"', false);
        $this->actingAs($this->shop)->get(route('seller.business.people.index', ['archived' => 1]))->assertSee('data-person="'.$ali->id.'"', false);
    }

    public function test_an_opening_balance_shows_on_the_person_and_can_be_undone(): void
    {
        $this->switchOn();
        $this->setUpShop();
        $this->actingAs($this->shop)->post(route('seller.business.people.store'), ['name' => 'Ali Boat', 'is_supplier' => 1]);
        $ali = BusinessContext::for($this->shop, fn () => Party::query()->sole());

        $this->actingAs($this->shop)->post(route('seller.business.people.opening', $ali), ['direction' => 'we_owe', 'amount' => '8400.50', 'date' => '2027-03-01'])->assertSessionHasNoErrors();
        $page = $this->actingAs($this->shop)->get(route('seller.business.people.show', $ali))->assertOk()
            ->assertSee('You owe')->assertSee('MVR 8,400.50')->assertSee('Opening balance: Ali Boat')->assertSee('data-opening-entry', false);
        $this->assertStringContainsString('data-person-balance="-840050"', $page->getContent());
        $this->actingAs($this->shop)->post(route('seller.business.people.opening', $ali), ['direction' => 'we_owe', 'amount' => '10', 'date' => '2027-04-01'])->assertSessionHasErrors('date');

        $entry = BusinessContext::for($this->shop, fn () => \App\Business\Models\Entry::query()->where('source_type', 'opening')->sole());
        $this->actingAs($this->shop)->post(route('seller.business.people.opening.undo', [$ali, $entry->id]))->assertSessionHas('success');
        $this->assertSame(0, BusinessContext::for($this->shop, fn () => app(Books::class)->partyBalance($ali)));
        $this->actingAs($this->shop)->get(route('seller.business.people.show', $ali))->assertSee('Settled')->assertSee('undone');

        // Closed books refuse a new opening balance on a closed day
        $this->actingAs($this->shop)->post(route('seller.business.books.close'), ['closed_through' => '2027-02-28'])->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.people.opening', $ali), ['direction' => 'they_owe', 'amount' => '10', 'date' => '2027-02-20'])->assertSessionHasErrors('amount');
    }

    public function test_a_statement_prints_and_its_signed_link_opens_without_signing_in(): void
    {
        $this->switchOn();
        $this->setUpShop();
        $this->actingAs($this->shop)->post(route('seller.business.people.store'), ['name' => 'Resort Kitchen', 'is_customer' => 1]);
        $resort = BusinessContext::for($this->shop, fn () => Party::query()->sole());
        $this->actingAs($this->shop)->post(route('seller.business.people.opening', $resort), ['direction' => 'they_owe', 'amount' => '1500', 'date' => '2027-03-02']);

        $this->actingAs($this->shop)->get(route('seller.business.people.statement', $resort))->assertOk()->assertSee('data-statement-document', false)->assertSee('Resort Kitchen')->assertSee('MVR 1,500.00');

        $link = URL::temporarySignedRoute('business.statement.shared', now()->addDays(30), ['shop' => $this->shop->id, 'party' => $resort->id, 'from' => '2027-01-01', 'to' => '2027-03-15']);
        auth()->logout();
        $this->get($link)->assertOk()->assertSee('Resort Kitchen')->assertSee('Catch N Go')->assertSee('MVR 1,500.00');
        $this->assertNull(BusinessContext::shopId(), 'the link\'s shop is not left set');
        // A changed link, or another shop's person through it, is refused
        $this->get(str_replace('/'.$resort->id.'?', '/'.($resort->id + 1).'?', $link))->assertForbidden();
        $this->get(route('business.statement.shared', ['shop' => $this->shop->id, 'party' => $resort->id]))->assertForbidden();
        $other = $this->staffedShop('Reef Traders');
        $this->get(URL::temporarySignedRoute('business.statement.shared', now()->addDay(), ['shop' => $other->id, 'party' => $resort->id]))->assertNotFound();
        // Expired
        Carbon::setTestNow('2027-04-20 10:00:00');
        $this->get($link)->assertForbidden();
    }

    public function test_another_shops_person_is_a_404_and_read_only_refuses_changes(): void
    {
        $this->switchOn();
        $this->setUpShop();
        $this->actingAs($this->shop)->post(route('seller.business.people.store'), ['name' => 'Ali Boat', 'is_supplier' => 1]);
        $ali = BusinessContext::for($this->shop, fn () => Party::query()->sole());

        $other = $this->staffedShop('Reef Traders');
        $this->switchOn('on', $other);
        $this->actingAs($other)->post(route('seller.business.setup.store'), ['kind' => 'shop']);
        foreach ([route('seller.business.people.show', $ali), route('seller.business.people.edit', $ali), route('seller.business.people.statement', $ali)] as $url) {
            $this->actingAs($other)->get($url)->assertNotFound();
        }
        $this->actingAs($other)->put(route('seller.business.people.update', $ali), ['name' => 'Taken'])->assertNotFound();
        $this->actingAs($other)->post(route('seller.business.people.opening', $ali), ['direction' => 'they_owe', 'amount' => '1', 'date' => '2027-03-01'])->assertNotFound();
        $this->assertSame('Ali Boat', $ali->fresh()->name);

        // Read-only: pages open, nothing is saved
        $this->switchOn('read_only');
        $this->actingAs($this->shop)->get(route('seller.business.people.show', $ali))->assertOk();
        $this->actingAs($this->shop)->post(route('seller.business.people.store'), ['name' => 'New'])->assertSessionHas('error');
        $this->assertSame(1, BusinessContext::for($this->shop, fn () => Party::query()->count()));

        // A manager works in Business tools; a packer does not
        $this->switchOn();
        $this->asShopStaff($this->shop, 'manager')->get(route('seller.business.people.index'))->assertOk();
        $this->asShopStaff($this->shop, 'packer')->get(route('seller.business.people.index'))->assertForbidden();
    }

    public function test_money_accounts_and_expense_categories_can_be_added(): void
    {
        $this->switchOn();
        $this->setUpShop();
        $this->actingAs($this->shop)->post(route('seller.business.books.accounts.store'), ['kind' => 'money', 'name' => 'MIB account'])->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.books.accounts.store'), ['kind' => 'expense', 'name' => 'Boat insurance'])->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.books.accounts.store'), ['kind' => 'expense', 'name' => 'boat INSURANCE'])->assertSessionHasErrors('name');
        $this->actingAs($this->shop)->get(route('seller.business.books'))->assertSee('MIB account')->assertSee('Boat insurance');
    }

    public function test_the_pages_open_for_a_dhivehi_reader_and_the_shared_statement_is_in_dhivehi(): void
    {
        $this->switchOn();
        $this->setUpShop();
        $this->actingAs($this->shop)->post(route('seller.business.people.store'), ['name' => 'Ali Boat', 'is_supplier' => 1]);
        $ali = BusinessContext::for($this->shop, fn () => Party::query()->sole());
        // The Seller Centre is in English whatever language the shop reads iruali in (SetLocale): the pages open as usual
        foreach ([route('seller.business.people.index'), route('seller.business.people.show', $ali), route('seller.business.people.create'), route('seller.business.books'), route('seller.business.setup')] as $url) {
            $this->actingAs($this->shop)->withSession(['locale' => 'dv'])->get($url)->assertOk();
        }
        // The shared statement follows its reader's language
        $link = URL::temporarySignedRoute('business.statement.shared', now()->addDay(), ['shop' => $this->shop->id, 'party' => $ali->id]);
        auth()->logout();
        $this->withSession(['locale' => 'dv'])->get($link)->assertOk()->assertSee('dir="rtl"', false)->assertSee('ސްޓޭޓްމަންޓް');
    }
}
