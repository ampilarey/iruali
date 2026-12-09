<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\WorkerService;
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
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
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
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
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
        // Listed with their balances ("MIB account" is also the form's example, so its list line is looked for)
        $this->actingAs($this->shop)->get(route('seller.business.books'))->assertSee('<span>MIB account</span>', false)->assertSee('Boat insurance')->assertSee('data-money-account', false);

        // Not the owner's alone (part 11 does not list it): a manager and the accountant add them too,
        // and see the form; closing the books stays the owner's and its form is not shown to them
        foreach (['manager' => 'BML savings', 'accountant' => 'Engine repairs'] as $role => $name) {
            $staff = $this->staffMember($this->shop, $role);
            $this->actingAs($staff)->get(route('seller.business.books'))->assertOk()->assertSee('data-add-account', false)->assertDontSee('data-close-books', false);
            $this->actingAs($staff)->post(route('seller.business.books.accounts.store'), ['kind' => $role === 'manager' ? 'money' : 'expense', 'name' => $name])->assertSessionHasNoErrors();
        }
        $this->actingAs($this->shop)->get(route('seller.business.books'))->assertSee('BML savings')->assertSee('Engine repairs')->assertSee('data-close-books', false);
        foreach (['storekeeper', 'buyer', 'sales', 'packer'] as $role) {
            $this->actingAs($this->staffMember($this->shop, $role))->post(route('seller.business.books.accounts.store'), ['kind' => 'money', 'name' => 'Not mine'])->assertForbidden();
        }
        $this->assertFalse(BusinessContext::for($this->shop, fn () => \App\Business\Models\Account::query()->where('name', 'Not mine')->exists()));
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

    public function test_a_buyer_sees_suppliers_and_sales_see_customers_and_neither_sees_workers_pay(): void
    {
        $this->switchOn();
        $this->setUpShop();
        [$ali, $resort, $hassan, $moosa] = BusinessContext::for($this->shop, fn () => [
            Party::query()->create(['name' => 'Ali Boat', 'is_supplier' => true]),
            Party::query()->create(['name' => 'Resort Kitchen', 'is_customer' => true]),
            Party::query()->create(['name' => 'Hassan Worker', 'is_worker' => true]),
            Party::query()->create(['name' => 'Moosa Crew', 'is_worker' => true, 'is_supplier' => true]),
        ]);
        BusinessContext::for($this->shop, function () use ($hassan, $moosa) {
            app(WorkerService::class)->entry($hassan, 'wage', 1234500, today(), 'March wages');
            app(WorkerService::class)->entry($moosa, 'wage', 777700, today(), 'Crew wages');
        });
        $this->actingAs($this->shop)->post(route('seller.business.people.opening', $moosa), ['direction' => 'we_owe', 'amount' => '300', 'date' => '2027-03-01'])->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.people.opening', $resort), ['direction' => 'they_owe', 'amount' => '1500', 'date' => '2027-03-01'])->assertSessionHasNoErrors();

        // A buyer: suppliers only, and only what is owed to them as suppliers
        $buyer = $this->staffMember($this->shop, 'buyer');
        foreach (['', 'worker', 'customer'] as $role) {
            $this->actingAs($buyer)->get(route('seller.business.people.index', ['role' => $role]))->assertOk()
                ->assertSee('Ali Boat')->assertSee('Moosa Crew')->assertSee('You owe MVR 300.00')
                ->assertDontSee('Hassan Worker')->assertDontSee('Resort Kitchen')->assertDontSee('8,077.00')->assertDontSee('7,777.00');
        }
        foreach ([$hassan, $resort] as $person) {
            $this->actingAs($buyer)->get(route('seller.business.people.show', $person))->assertNotFound();
            $this->actingAs($buyer)->get(route('seller.business.people.statement', $person))->assertNotFound();
        }
        $page = $this->actingAs($buyer)->get(route('seller.business.people.show', $moosa))->assertOk()
            ->assertSee('data-person-balance="-30000"', false)->assertSee('Opening balance: Moosa Crew')
            ->assertDontSee('Crew wages')->assertDontSee('7,777.00')->assertDontSee('data-opening-entry', false)
            ->assertDontSee(route('seller.business.people.edit', $moosa))->assertDontSee(route('seller.business.people.opening', $moosa));
        $this->actingAs($buyer)->get(route('seller.business.people.statement', $moosa))->assertOk()->assertSee('Opening balance: Moosa Crew')->assertDontSee('Crew wages');
        // The statement link they can send opens only the same part, and cannot be changed to show more
        preg_match('/data-copy="([^"]+)"/', (string) $page->getContent(), $m);
        $shared = html_entity_decode($m[1] ?? '');
        $this->assertStringContainsString('only=payable', $shared);
        auth()->logout();
        $this->get($shared)->assertOk()->assertSee('Opening balance: Moosa Crew')->assertDontSee('Crew wages');
        $this->get(str_replace('only=payable', 'only=', $shared))->assertForbidden();

        // Sales: customers only
        $sales = $this->staffMember($this->shop, 'sales');
        $this->actingAs($sales)->get(route('seller.business.people.index', ['role' => 'worker']))->assertOk()
            ->assertSee('Resort Kitchen')->assertSee('Owes you MVR 1,500.00')->assertDontSee('Ali Boat')->assertDontSee('Hassan Worker')->assertDontSee('Moosa Crew');
        foreach ([$hassan, $ali, $moosa] as $person) {
            $this->actingAs($sales)->get(route('seller.business.people.show', $person))->assertNotFound();
        }
        $this->actingAs($sales)->get(route('seller.business.people.show', $resort))->assertOk()->assertSee('data-person-balance="150000"', false);

        // Neither adds a worker: a buyer's new person is a supplier, a sales person's a customer
        $this->actingAs($buyer)->get(route('seller.business.people.create'))->assertOk()->assertDontSee('name="is_worker"', false);
        $this->actingAs($buyer)->post(route('seller.business.people.store'), ['name' => 'New Crew', 'is_worker' => 1])->assertRedirect();
        $this->actingAs($sales)->post(route('seller.business.people.store'), ['name' => 'New Buyer', 'is_worker' => 1])->assertRedirect();
        $this->assertSame([[true, false, false], [false, true, false]], BusinessContext::for($this->shop, fn () => Party::query()->whereIn('name', ['New Crew', 'New Buyer'])->orderBy('name', 'desc')->get()
            ->map(fn (Party $p) => [$p->is_supplier, $p->is_customer, $p->is_worker])->all()));

        // The accountant and a manager see everyone, workers' pay included
        foreach (['accountant', 'manager'] as $role) {
            $staff = $this->staffMember($this->shop, $role);
            $this->actingAs($staff)->get(route('seller.business.people.index'))->assertSee('Hassan Worker')->assertSee('Resort Kitchen');
            $this->actingAs($staff)->get(route('seller.business.people.show', $hassan))->assertOk()->assertSee('March wages');
        }
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_opening_balances_are_the_owners_or_a_managers(): void
    {
        $this->switchOn();
        $this->setUpShop();
        [$ali, $ice] = BusinessContext::for($this->shop, fn () => [
            Party::query()->create(['name' => 'Ali Boat', 'is_supplier' => true]),
            Item::query()->create(['name' => 'Ice', 'unit' => 'kg', 'kind' => 'supply', 'tracks_stock' => true]),
        ]);
        $stock = ['quantity' => '1000', 'unit_cost' => '500', 'date' => today()->toDateString()];
        $owed = ['direction' => 'we_owe', 'amount' => '1000', 'date' => today()->toDateString()];
        foreach (['storekeeper', 'accountant', 'buyer', 'sales'] as $role) {
            $staff = $this->staffMember($this->shop, $role);
            $this->actingAs($staff)->post(route('seller.business.items.opening', $ice), $stock)->assertForbidden();
            $this->actingAs($staff)->post(route('seller.business.people.opening', $ali), $owed)->assertForbidden();
        }
        $this->actingAs($this->staffMember($this->shop, 'storekeeper'))->get(route('seller.business.items.show', $ice))->assertOk()->assertDontSee('data-opening-stock', false);
        $this->assertSame(0, BusinessContext::for($this->shop, fn () => app(Books::class)->balance('owner')));

        $manager = $this->staffMember($this->shop, 'manager');
        $this->actingAs($manager)->get(route('seller.business.items.show', $ice))->assertOk()->assertSee('data-opening-stock', false);
        $this->actingAs($manager)->post(route('seller.business.items.opening', $ice), $stock)->assertSessionHasNoErrors();
        $this->actingAs($manager)->post(route('seller.business.people.opening', $ali), $owed)->assertSessionHasNoErrors();
        $this->assertSame(-50000000 + 100000, BusinessContext::for($this->shop, fn () => app(Books::class)->balance('owner')));
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }
}
