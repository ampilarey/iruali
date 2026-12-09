<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Doc;
use App\Business\Models\Entry;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Models\Setting;
use App\Business\Models\Transfer;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\PaymentService;
use App\Business\Services\WorkerService;
use App\Business\Support\BusinessContext;
use App\Models\TelegramFlow;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram\TelegramInbox;
use App\Support\ShopStaffAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Business tools → Workers and pay, and the Business tools staff roles (docs/BUSINESS_TOOLS_BUILD.md,
 * part 11): an advance larger than the next wage carries over; each role opens only its pages on the
 * website and in Telegram; set-up, closing the books, settling a trip and the owner's own money are
 * the owner's.
 */
class WorkersAndRolesTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected Party $worker;

    protected int $update = 1;

    protected int $messageId = 100;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        Notification::fake();
        config(['services.telegram.bot_token' => '123:abc']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => $this->messageId++]]));
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (array_keys((array) config('business.features')) as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::for($this->shop, function () {
            Setting::query()->create(['kind' => 'fishing']);
            app(Books::class)->ensureAccounts();
            $this->worker = Party::query()->create(['name' => 'Hassan', 'is_worker' => true]);
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function in(callable $work): mixed
    {
        return BusinessContext::for($this->shop, $work);
    }

    public function test_an_advance_larger_than_the_next_wage_carries_over(): void
    {
        $this->in(function () {
            $workers = app(WorkerService::class);
            $cash = app(Books::class)->account('cash');
            app(PaymentService::class)->record($this->worker, 'out', 300000, today(), $cash, 'cash', null, null, [], null, 'wages_owed'); // a 3,000 advance
            $this->assertSame(-300000, $workers->wagesOwed($this->worker));
            $workers->entry($this->worker, 'wage', 200000, today(), 'March'); // 2,000 due
            $this->assertSame(-100000, $workers->wagesOwed($this->worker)); // 1,000 still owed back
            $workers->entry($this->worker, 'wage', 200000, today()->addMonth(), 'April');
            $this->assertSame(100000, $workers->wagesOwed($this->worker));
            $workers->entry($this->worker, 'bonus', 50000, today());
            $workers->entry($this->worker, 'deduction', 20000, today(), 'Lost net');
            $this->assertSame(130000, $workers->wagesOwed($this->worker));
            $this->assertSame(430000, app(Books::class)->balance('expense.wages'));
            $this->assertSame(130000, $workers->owedToAll()->first()['total']);
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
        $this->actingAs($this->shop)->get(route('seller.business.workers.index'))->assertOk()->assertSee('data-workers-total="130000"', false);
        $cash = $this->in(fn () => app(Books::class)->account('cash')->id);
        $this->actingAs($this->shop)->post(route('seller.business.workers.pay', $this->worker->id), ['amount' => '2000', 'date' => today()->toDateString(), 'account_id' => $cash])
            ->assertSessionHas('success', 'Saved. More than was owed: the rest is an advance Hassan owes back.');
        $this->assertSame(-70000, $this->in(fn () => app(WorkerService::class)->wagesOwed($this->worker)));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    /**
     * Each role: the pages it opens, and the pages and actions it is refused (403). The refused ones are
     * called with the route's own method and the shop's own records.
     *
     * @return array<string, array{0: string, 1: list<string>, 2: list<string>}> role => [role, pages it opens, routes refused]
     */
    public static function roles(): array
    {
        return [
            'packer' => ['packer',
                [],
                ['seller.business.home', 'seller.business.people.index', 'seller.business.items.index', 'seller.business.items.adjust', 'seller.business.purchases.store', 'seller.business.invoices.store', 'seller.business.workers.index', 'seller.business.workers.pay', 'seller.business.money.transfers.store', 'seller.business.books.accounts.store', 'seller.business.setup']],
            'manager' => ['manager',
                ['seller.business.home', 'seller.business.dashboard', 'seller.business.money.accounts', 'seller.business.people.index', 'seller.business.items.index', 'seller.business.purchases.index', 'seller.business.invoices.index', 'seller.business.workers.index', 'seller.business.trips.index', 'seller.business.batches.index', 'seller.business.books'],
                ['seller.business.setup', 'seller.business.setup.store', 'seller.business.books.close', 'seller.business.trips.settle', 'seller.business.ask', 'seller.business.receipt']],
            'storekeeper' => ['storekeeper',
                ['seller.business.home', 'seller.business.items.index', 'seller.business.items.create', 'seller.business.counts.index', 'seller.business.batches.index'],
                ['seller.business.purchases.index', 'seller.business.purchases.store', 'seller.business.invoices.index', 'seller.business.dashboard', 'seller.business.money.accounts', 'seller.business.money.transfers.store', 'seller.business.workers.index', 'seller.business.workers.pay', 'seller.business.people.index', 'seller.business.people.show', 'seller.business.books', 'seller.business.trips.index', 'seller.business.setup']],
            'buyer' => ['buyer',
                ['seller.business.home', 'seller.business.purchases.index', 'seller.business.purchases.create', 'seller.business.owe', 'seller.business.people.index', 'seller.business.people.create'],
                ['seller.business.invoices.index', 'seller.business.invoices.store', 'seller.business.customer-payments.store', 'seller.business.customer-payments.void', 'seller.business.items.index', 'seller.business.dashboard', 'seller.business.books', 'seller.business.workers.index', 'seller.business.workers.show', 'seller.business.workers.entry', 'seller.business.workers.pay', 'seller.business.workers.entries.undo', 'seller.business.workers.payments.void', 'seller.business.people.edit', 'seller.business.people.update', 'seller.business.people.archive', 'seller.business.people.opening', 'seller.business.people.opening.undo', 'seller.business.people.account-link', 'seller.business.money.transfers.store', 'seller.business.money.transfers.void', 'seller.business.trips.pay']],
            'sales' => ['sales',
                ['seller.business.home', 'seller.business.invoices.index', 'seller.business.invoices.create', 'seller.business.owed', 'seller.business.people.index', 'seller.business.people.create'],
                ['seller.business.purchases.index', 'seller.business.purchases.store', 'seller.business.supplier-payments.store', 'seller.business.supplier-payments.void', 'seller.business.expenses.index', 'seller.business.expenses.store', 'seller.business.items.store', 'seller.business.trips.index', 'seller.business.workers.index', 'seller.business.workers.show', 'seller.business.workers.pay', 'seller.business.workers.payments.void', 'seller.business.people.update', 'seller.business.people.opening', 'seller.business.money.transfers.store']],
            'accountant' => ['accountant',
                ['seller.business.home', 'seller.business.dashboard', 'seller.business.money.accounts', 'seller.business.expenses.index', 'seller.business.workers.index', 'seller.business.purchases.index', 'seller.business.invoices.index', 'seller.business.items.index', 'seller.business.people.index', 'seller.business.trips.index', 'seller.business.books'],
                ['seller.business.purchases.create', 'seller.business.purchases.store', 'seller.business.purchases.void', 'seller.business.supplier-payments.store', 'seller.business.supplier-payments.void', 'seller.business.invoices.create', 'seller.business.invoices.store', 'seller.business.customer-payments.store', 'seller.business.items.store', 'seller.business.items.opening', 'seller.business.items.adjust', 'seller.business.counts.store', 'seller.business.people.store', 'seller.business.people.update', 'seller.business.people.opening', 'seller.business.trips.store', 'seller.business.trips.pay', 'seller.business.trips.settle', 'seller.business.batches.store', 'seller.business.setup', 'seller.business.books.close']],
        ];
    }

    /**
     * @dataProvider roles
     *
     * @param  list<string>  $opens
     * @param  list<string>  $refused
     */
    public function test_each_role_opens_only_its_pages_on_the_website(string $role, array $opens, array $refused): void
    {
        $staff = $this->staffMember($this->shop, $role);
        foreach ($opens as $route) {
            $this->assertSame(200, $this->actingAs($staff)->get(route($route))->status(), $route.' should open for a '.$role);
        }
        foreach ($refused as $route) {
            $this->assertSame(403, $this->callSellerRouteAsStaff($route, [], $role, $this->shop, [], $staff)->status(), $route.' should be refused to a '.$role);
        }
    }

    public function test_every_owner_only_action_is_refused_to_a_manager_and_every_staff_role(): void
    {
        $ownerOnly = collect(ShopStaffAccess::sellerRoutes())->map(fn ($route) => (string) $route->getName())
            ->filter(fn ($name) => str_starts_with($name, 'seller.business.') && ShopStaffAccess::ownerOnly($name))->values();
        foreach (['seller.business.setup', 'seller.business.setup.store', 'seller.business.ask', 'seller.business.receipt', 'seller.business.books.close', 'seller.business.trips.settle'] as $name) {
            $this->assertContains($name, $ownerOnly, $name.' should be owner-only');
        }
        foreach ($ownerOnly as $name) {
            foreach (ShopStaffAccess::roles() as $role) {
                $this->assertSame(403, $this->callSellerRouteAsStaff($name, [], $role, $this->shop)->status(), $name.' should be refused to a '.$role);
            }
        }

        // Checked in the controller: the owner's own money in and out, recording it and undoing it
        $cash = $this->in(fn () => app(Books::class)->account('cash')->id);
        $this->actingAs($this->shop)->post(route('seller.business.money.transfers.store'), ['kind' => 'owner_in', 'to_account_id' => $cash, 'amount' => '5000', 'date' => today()->toDateString()])->assertSessionHasNoErrors();
        $transfer = $this->in(fn () => Transfer::query()->sole());
        foreach (ShopStaffAccess::roles() as $role) {
            $staff = $this->staffMember($this->shop, $role);
            foreach (['owner_in' => ['to_account_id' => $cash], 'owner_out' => ['from_account_id' => $cash]] as $kind => $account) {
                $this->actingAs($staff)->post(route('seller.business.money.transfers.store'), ['kind' => $kind, 'amount' => '10', 'date' => today()->toDateString()] + $account)->assertForbidden();
            }
            $this->actingAs($staff)->post(route('seller.business.money.transfers.void', $transfer->id))->assertForbidden();
        }
        $this->assertSame([1, null], $this->in(fn () => [Transfer::query()->count(), Transfer::query()->sole()->voided_at]));

        // The owner closes the books (with the form's own field) and opens the set-up page
        $this->actingAs($this->shop)->post(route('seller.business.books.close'), ['closed_through' => '2027-03-01'])->assertSessionHasNoErrors();
        $this->assertSame('2027-03-01', $this->in(fn () => Setting::current()?->closed_through?->toDateString()));
        $this->actingAs($this->shop)->get(route('seller.business.setup'))->assertOk();
        $this->assertSame([], $this->in(fn () => app(BooksCheck::class)->problems()));
    }

    public function test_each_role_starts_only_its_entries_on_telegram(): void
    {
        $expect = [
            'manager' => ['/bought' => true, '/paidworker' => true, '/settle' => false],
            'storekeeper' => ['/count' => true, '/bought' => false, '/sold' => false, '/expense' => false, '/settle' => false],
            'buyer' => ['/bought' => true, '/paid' => true, '/sold' => false, '/count' => false, '/paidworker' => false],
            'sales' => ['/sold' => true, '/gotpaid' => true, '/bought' => false, '/paidworker' => false],
            'accountant' => ['/expense' => true, '/paidworker' => true, '/bought' => false, '/sold' => false, '/settle' => false],
        ];
        $chat = 700;
        foreach ($expect as $role => $commands) {
            $chat = $this->staffChat($role, $chat + 1);
            foreach ($commands as $command => $allowed) {
                TelegramFlow::query()->delete();
                app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'message' => ['text' => $command, 'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat]]]);
                $this->assertSame($allowed ? 1 : 0, TelegramFlow::query()->count(), $role.' '.$command);
            }
        }
    }

    /** Telegram's read commands answer with the shop's figures only to the roles that open those pages. */
    public function test_each_role_reads_only_its_figures_on_telegram(): void
    {
        $answers = ['/items' => 'No stock items yet.', '/owe' => 'You owe no supplier anything.', '/owed' => 'No customer owes you anything.', '/business' => 'Business today', '/trips' => 'No open trips.'];
        $expect = [
            'manager' => ['/items', '/owe', '/owed', '/business', '/trips'],
            'storekeeper' => ['/items'],
            'buyer' => ['/owe'],
            'sales' => ['/owed'],
            'accountant' => ['/items', '/owe', '/owed', '/business', '/trips'],
        ];
        $chat = 800;
        foreach ($expect as $role => $allowed) {
            $chat = $this->staffChat($role, $chat + 1);
            foreach ($answers as $command => $answer) {
                $before = count(Http::recorded());
                app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'message' => ['text' => $command, 'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat]]]);
                $said = collect(Http::recorded())->slice($before)->contains(fn ($pair) => str_contains((string) ($pair[0]['text'] ?? ''), $answer));
                $this->assertSame(in_array($command, $allowed, true), $said, $role.' '.$command);
            }
        }
    }

    /** A private Telegram chat of a new staff member with this role, connected to the shop. */
    protected function staffChat(string $role, int $chat): int
    {
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $this->staffMember($this->shop, $role)->id, 'shop_id' => $this->shop->id, 'scope' => TelegramLink::SHOP_STAFF, 'chat_id' => (string) $chat, 'chat_type' => 'private', 'active' => true])->save();

        return $chat;
    }

    public function test_the_owners_own_actions_are_refused_to_staff(): void
    {
        $accountant = $this->staffMember($this->shop, 'accountant');
        $cash = $this->in(fn () => app(Books::class)->account('cash')->id);
        $this->actingAs($accountant)->post(route('seller.business.money.transfers.store'), ['kind' => 'owner_out', 'from_account_id' => $cash, 'amount' => '10', 'date' => today()->toDateString()])->assertForbidden();
        $this->actingAs($accountant)->post(route('seller.business.books.close'), ['closed_through' => today()->toDateString()])->assertForbidden();
        $this->actingAs($accountant)->get(route('seller.business.setup'))->assertForbidden();
        $this->assertNull($this->in(fn () => Setting::current()?->closed_through));
        $this->assertSame(0, $this->in(fn () => Transfer::query()->count()));
        // The worker's pay on Telegram, by the owner
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $this->shop->id, 'shop_id' => $this->shop->id, 'scope' => TelegramLink::SHOP_OWNER, 'chat_id' => '500', 'chat_type' => 'private', 'active' => true])->save();
        $this->in(fn () => app(WorkerService::class)->entry($this->worker, 'wage', 150000, today()));
        foreach (['👷 Paid a worker', 'bf:p'.$this->worker->id, 'bf:all', 'bf:a'.$cash, 'bf:ok'] as $step) {
            $update = str_starts_with($step, 'bf:')
                ? ['callback_query' => ['id' => 'cb'.$this->update, 'from' => ['id' => 500], 'data' => $step, 'message' => ['message_id' => 77, 'chat' => ['id' => 500]]]]
                : ['message' => ['text' => $step, 'chat' => ['id' => 500, 'type' => 'private'], 'from' => ['id' => 500]]];
            app(TelegramInbox::class)->receive(['update_id' => $this->update++] + $update);
        }
        $this->assertSame(0, $this->in(fn () => app(WorkerService::class)->wagesOwed($this->worker)));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_only_the_owner_undoes_the_owners_own_money_in_or_out(): void
    {
        [$cash, $bank] = $this->in(fn () => [app(Books::class)->account('cash')->id, app(Books::class)->account('bank')->id]);
        $this->actingAs($this->shop)->post(route('seller.business.money.transfers.store'), ['kind' => 'owner_out', 'from_account_id' => $cash, 'amount' => '5000', 'date' => today()->toDateString()])->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.money.transfers.store'), ['kind' => 'transfer', 'from_account_id' => $bank, 'to_account_id' => $cash, 'amount' => '100', 'date' => today()->toDateString()])->assertSessionHasNoErrors();
        [$owners, $moved] = $this->in(fn () => [Transfer::query()->where('kind', 'owner_out')->sole(), Transfer::query()->where('kind', 'transfer')->sole()]);
        $undo = fn (Transfer $transfer) => 'action="'.route('seller.business.money.transfers.void', $transfer->id).'"';

        foreach (['manager', 'accountant'] as $role) {
            $staff = $this->staffMember($this->shop, $role);
            $this->actingAs($staff)->post(route('seller.business.money.transfers.void', $owners->id))->assertForbidden();
            // The page offers them neither the owner's money in and out nor its Undo
            $this->actingAs($staff)->get(route('seller.business.money.accounts'))->assertOk()
                ->assertDontSee('value="owner_in"', false)->assertDontSee('value="owner_out"', false)
                ->assertDontSee($undo($owners), false)->assertSee($undo($moved), false);
        }
        $this->assertNull($this->in(fn () => $owners->fresh()?->voided_at));
        $this->assertSame(-490000, $this->in(fn () => app(Books::class)->balance('cash')));

        $this->actingAs($this->shop)->get(route('seller.business.money.accounts'))->assertOk()
            ->assertSee('value="owner_in"', false)->assertSee('value="owner_out"', false)->assertSee($undo($owners), false);
        $this->actingAs($this->shop)->post(route('seller.business.money.transfers.void', $owners->id))->assertSessionHas('success');
        $this->assertNotNull($this->in(fn () => $owners->fresh()?->voided_at));
        // Money moved between the shop's own accounts is still undone by staff
        $this->actingAs($this->staffMember($this->shop, 'accountant'))->post(route('seller.business.money.transfers.void', $moved->id))->assertSessionHas('success');
        $this->assertSame(0, $this->in(fn () => app(Books::class)->balance('cash')));
        $this->assertSame([], $this->in(fn () => app(BooksCheck::class)->problems()));
    }

    public function test_wage_and_share_payments_are_not_undone_as_supplier_or_customer_payments(): void
    {
        [$wages, $shares, $repaid] = $this->in(function () {
            $cash = app(Books::class)->account('cash');
            app(WorkerService::class)->entry($this->worker, 'wage', 200000, today());
            app(Books::class)->post(today(), 'Shares of Trip 1', [['account' => 'shares', 'debit' => 50000], ['account' => 'shares_owed', 'party' => $this->worker, 'credit' => 50000]], 'trip', 1);
            $payments = app(PaymentService::class);

            return [
                $payments->record($this->worker, 'out', 300000, today(), $cash, 'cash', null, null, [], null, 'wages_owed'),
                $payments->record($this->worker, 'out', 50000, today(), $cash, 'cash', null, null, [], null, 'shares_owed'),
                $payments->record($this->worker, 'in', 100000, today(), $cash, 'cash', null, null, [], null, 'wages_owed'), // part of an advance handed back
            ];
        });
        $buyer = $this->staffMember($this->shop, 'buyer');
        foreach ([$wages, $shares] as $payment) {
            $this->actingAs($buyer)->post(route('seller.business.supplier-payments.void', $payment->id))->assertNotFound();
            $this->actingAs($this->shop)->post(route('seller.business.supplier-payments.void', $payment->id))->assertNotFound();
        }
        $this->actingAs($this->staffMember($this->shop, 'sales'))->post(route('seller.business.customer-payments.void', $repaid->id))->assertNotFound();
        $this->actingAs($this->shop)->post(route('seller.business.customer-payments.void', $repaid->id))->assertNotFound();
        $this->assertSame(0, $this->in(fn () => Payment::query()->whereNotNull('voided_at')->count()));
        $this->assertSame([0, 0], $this->in(fn () => [app(WorkerService::class)->wagesOwed($this->worker), -app(Books::class)->partyBalanceIn('shares_owed', $this->worker)]));
        $this->assertSame([], $this->in(fn () => app(BooksCheck::class)->problems()));
    }

    public function test_wages_bonuses_deductions_and_payments_are_undone_from_the_workers_page(): void
    {
        $cash = $this->in(fn () => app(Books::class)->account('cash')->id);
        // Wages for last month are dated in last month
        $this->actingAs($this->shop)->post(route('seller.business.workers.entry', $this->worker->id), ['kind' => 'wage', 'amount' => '20000', 'date' => '2027-02-28', 'note' => 'February'])->assertSessionHasNoErrors();
        $entry = $this->in(fn () => Entry::query()->where('source_id', $this->worker->id)->whereIn('source_type', WorkerService::KINDS)->sole());
        $this->assertSame('2027-02-28', $entry->date->toDateString());
        $this->actingAs($this->shop)->post(route('seller.business.workers.pay', $this->worker->id), ['amount' => '500', 'date' => '2027-03-10', 'account_id' => $cash])->assertSessionHasNoErrors();
        $payment = $this->in(fn () => Payment::query()->sole());
        $this->assertSame('2027-03-10', $payment->date->toDateString());
        $entryUndo = route('seller.business.workers.entries.undo', [$this->worker->id, $entry->id]);
        $paymentUndo = route('seller.business.workers.payments.void', [$this->worker->id, $payment->id]);

        // The wages and pay forms let the date be chosen (it was a hidden "today")
        $this->actingAs($this->shop)->get(route('seller.business.workers.index'))->assertOk()->assertSee(route('seller.business.workers.show', $this->worker->id))
            ->assertSee('name="date" type="date"', false)->assertDontSee('type="hidden" name="date"', false);
        $this->actingAs($this->shop)->get(route('seller.business.workers.show', $this->worker->id))->assertOk()
            ->assertSee('Wages: Hassan (February)')->assertSee('action="'.$entryUndo.'"', false)->assertSee('action="'.$paymentUndo.'"', false);

        // Not a buyer's to undo; the accountant's (who pays wages) it is
        $this->actingAs($this->staffMember($this->shop, 'buyer'))->post($entryUndo)->assertForbidden();
        $accountant = $this->staffMember($this->shop, 'accountant');
        $this->actingAs($accountant)->post($entryUndo)->assertSessionHas('success');
        $this->assertSame(-50000, $this->in(fn () => app(WorkerService::class)->wagesOwed($this->worker)));
        $this->actingAs($accountant)->post($entryUndo)->assertSessionHasErrors('worker');
        $this->actingAs($accountant)->post($paymentUndo)->assertSessionHas('success');
        $this->assertSame(0, $this->in(fn () => app(WorkerService::class)->wagesOwed($this->worker)));
        $this->assertNotNull($this->in(fn () => $payment->fresh()?->voided_at));
        $this->actingAs($accountant)->post($paymentUndo)->assertSessionHasErrors('worker');
        $this->actingAs($this->shop)->get(route('seller.business.workers.show', $this->worker->id))->assertOk()
            ->assertDontSee('action="'.$entryUndo.'"', false)->assertDontSee('action="'.$paymentUndo.'"', false);

        // Another worker's entry through this worker's address is not found
        $other = $this->in(fn () => Party::query()->create(['name' => 'Ali', 'is_worker' => true]));
        $bonus = $this->in(fn () => app(WorkerService::class)->entry($other, 'bonus', 10000, '2027-03-01'));
        $this->actingAs($this->shop)->post(route('seller.business.workers.entries.undo', [$this->worker->id, $bonus->id]))->assertNotFound();
        // Closed days are not undone
        $this->actingAs($this->shop)->post(route('seller.business.books.close'), ['closed_through' => '2027-03-05'])->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.workers.entries.undo', [$other->id, $bonus->id]))->assertSessionHasErrors('worker');
        $this->assertSame(10000, $this->in(fn () => app(WorkerService::class)->wagesOwed($other)));
        // Read-only: nothing is undone
        $this->in(fn () => app(WorkerService::class)->entry($other, 'deduction', 2000, today()));
        $deduction = $this->in(fn () => Entry::query()->where('source_type', 'deduction')->sole());
        ShopFeature::query()->where('shop_id', $this->shop->id)->where('feature', 'staff')->update(['state' => 'read_only']);
        $this->actingAs($this->shop)->post(route('seller.business.workers.entries.undo', [$other->id, $deduction->id]))->assertSessionHas('error');
        $this->assertSame(8000, $this->in(fn () => app(WorkerService::class)->wagesOwed($other)));
        $this->assertSame([], $this->in(fn () => app(BooksCheck::class)->problems()));
    }

    public function test_the_workers_statement_shows_wages_shares_advances_paid_and_the_balance(): void
    {
        $this->in(function () {
            $books = app(Books::class);
            $cash = $books->account('cash');
            $payments = app(PaymentService::class);
            $workers = app(WorkerService::class);
            $payments->record($this->worker, 'out', 300000, '2027-03-01', $cash, 'cash', null, null, [], null, 'wages_owed'); // a 3,000 advance
            $workers->entry($this->worker, 'wage', 200000, '2027-03-10', 'March'); // 2,000 due: 1,000 still owed back
            $books->post('2027-03-11', 'Shares of Trip 1', [['account' => 'shares', 'debit' => 150000], ['account' => 'shares_owed', 'party' => $this->worker, 'credit' => 150000, 'memo' => 'Share of Trip 1']], 'trip', 1);
            $payments->record($this->worker, 'out', 50000, '2027-03-12', $cash, 'cash', null, null, [], null, 'shares_owed');
            $workers->entry($this->worker, 'wage', 400000, '2027-03-13', 'Extra'); // 3,000 owed in wages
            $payments->record($this->worker, 'out', 500000, '2027-03-14', $cash, 'cash', null, null, [], null, 'wages_owed'); // 3,000 of wages and a 2,000 advance
        });
        $page = $this->actingAs($this->shop)->get(route('seller.business.workers.show', $this->worker->id))->assertOk()
            ->assertSee('data-worker-wages="600000"', false)->assertSee('data-worker-shares="150000"', false)
            ->assertSee('data-worker-paid="350000"', false)->assertSee('data-worker-advances="500000"', false)
            ->assertSee('data-worker-balance="-100000"', false)
            ->assertSee('Share of Trip 1')->assertSee('Wages: Hassan (March)')->assertSee('Hassan owes back MVR 2,000.00 of an advance.');
        $this->assertSame(2, substr_count((string) $page->getContent(), 'data-worker-advance="'));
        $this->assertSame([-200000, 100000], $this->in(fn () => [app(WorkerService::class)->wagesOwed($this->worker), -app(Books::class)->partyBalanceIn('shares_owed', $this->worker)]));
        $this->assertSame([], $this->in(fn () => app(BooksCheck::class)->problems()));
    }

    public function test_workers_still_owed_stay_in_the_list_when_archived_or_no_longer_ticked(): void
    {
        $id = $this->worker->id;
        $this->in(fn () => app(WorkerService::class)->entry($this->worker, 'wage', 200000, today()));
        $this->actingAs($this->shop)->post(route('seller.business.people.archive', $id))->assertSessionHas('success');
        $this->actingAs($this->shop)->get(route('seller.business.workers.index'))->assertOk()->assertSee('data-workers-total="200000"', false)->assertSee('data-worker="'.$id.'"', false);
        $this->actingAs($this->shop)->put(route('seller.business.people.update', $id), ['name' => 'Hassan'])->assertRedirect();
        $this->assertFalse($this->in(fn () => Party::query()->findOrFail($id)->is_worker));
        $this->actingAs($this->shop)->get(route('seller.business.workers.index'))->assertSee('data-workers-total="200000"', false)->assertSee('data-worker="'.$id.'"', false);
        // What is owed can still be paid; once settled they leave the list
        $cash = $this->in(fn () => app(Books::class)->account('cash')->id);
        $this->actingAs($this->shop)->post(route('seller.business.workers.pay', $id), ['amount' => '2000', 'date' => today()->toDateString(), 'account_id' => $cash])->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->get(route('seller.business.workers.index'))->assertSee('data-workers-total="0"', false)->assertDontSee('data-worker="'.$id.'"', false);
        // Their page still opens (a mistaken payment can be undone); a supplier never paid wages has none
        $this->actingAs($this->shop)->get(route('seller.business.workers.show', $id))->assertOk()->assertSee('data-worker-balance="0"', false);
        $supplier = $this->in(fn () => Party::query()->create(['name' => 'Ali Boat', 'is_supplier' => true]));
        $this->actingAs($this->shop)->get(route('seller.business.workers.show', $supplier->id))->assertNotFound();
        $this->actingAs($this->shop)->post(route('seller.business.workers.entry', $supplier->id), ['kind' => 'wage', 'amount' => '10', 'date' => today()->toDateString()])->assertNotFound();
        $this->assertSame([], $this->in(fn () => app(BooksCheck::class)->problems()));
    }

    public function test_the_owner_or_a_manager_agrees_to_go_over_a_credit_limit(): void
    {
        $customer = $this->in(fn () => Party::query()->create(['name' => 'Resort Kitchen', 'is_customer' => true, 'credit_limit' => '10.00']));
        $sale = fn (array $extra = []) => ['party_id' => $customer->id, 'date' => today()->toDateString(), 'lines' => [['description' => 'Tuna', 'quantity' => '1', 'unit_price' => '500']]] + $extra;
        $form = route('seller.business.invoices.create');

        // Sales staff get no checkbox: the owner or a manager decides
        $sales = $this->staffMember($this->shop, 'sales');
        $this->actingAs($sales)->from($form)->followingRedirects()->post(route('seller.business.invoices.store'), $sale())->assertOk()
            ->assertDontSee('data-over-limit', false)->assertSee('Only the owner or a manager can agree to go over a credit limit.');
        $this->actingAs($sales)->post(route('seller.business.invoices.store'), $sale(['over_limit_ok' => 1]))->assertSessionHasErrors('over_limit');

        $manager = $this->staffMember($this->shop, 'manager');
        $this->actingAs($manager)->from($form)->followingRedirects()->post(route('seller.business.invoices.store'), $sale())->assertOk()->assertSee('data-over-limit', false);
        $this->actingAs($manager)->post(route('seller.business.invoices.store'), $sale(['over_limit_ok' => 1]))->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->post(route('seller.business.invoices.store'), $sale(['over_limit_ok' => 1]))->assertSessionHasNoErrors();
        $this->assertSame(2, $this->in(fn () => Doc::query()->where('kind', 'sale')->count()));
        $this->assertSame([], $this->in(fn () => app(BooksCheck::class)->problems()));
    }

    public function test_the_nav_and_the_money_page_show_only_what_the_role_can_use(): void
    {
        $nav = fn (string $html) => preg_match('/<nav[^>]*data-business-nav.*?<\/nav>/s', $html, $m) ? $m[0] : '';
        $expect = [
            'storekeeper' => [['items.index'], ['people.index', 'books', 'purchases.index', 'invoices.index', 'dashboard', 'workers.index', 'trips.index']],
            'buyer' => [['people.index', 'purchases.index'], ['books', 'items.index', 'invoices.index', 'dashboard', 'workers.index']],
            'sales' => [['people.index', 'invoices.index'], ['books', 'items.index', 'purchases.index', 'dashboard', 'workers.index']],
            'accountant' => [['people.index', 'books', 'items.index', 'purchases.index', 'invoices.index', 'dashboard', 'workers.index', 'trips.index'], []],
        ];
        foreach ($expect as $role => [$shown, $hidden]) {
            $links = $nav((string) $this->actingAs($this->staffMember($this->shop, $role))->get(route('seller.business.home'))->assertOk()->getContent());
            foreach ($shown as $route) {
                $this->assertStringContainsString('href="'.route('seller.business.'.$route).'"', $links, $role.' should see '.$route);
            }
            foreach ($hidden as $route) {
                $this->assertStringNotContainsString('href="'.route('seller.business.'.$route).'"', $links, $role.' should not see '.$route);
            }
        }
    }
}
