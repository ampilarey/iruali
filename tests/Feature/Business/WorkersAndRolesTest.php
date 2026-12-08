<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\PaymentService;
use App\Business\Services\WorkerService;
use App\Business\Support\BusinessContext;
use App\Models\TelegramFlow;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram\TelegramInbox;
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
    }

    /** @return array<string, array{0: string, 1: list<string>, 2: list<string>}> role => [role, pages it opens, pages it does not] */
    public static function roles(): array
    {
        return [
            'storekeeper' => ['storekeeper', ['seller.business.items.index', 'seller.business.counts.index', 'seller.business.batches.index'], ['seller.business.purchases.index', 'seller.business.invoices.index', 'seller.business.dashboard', 'seller.business.workers.index', 'seller.business.people.index']],
            'buyer' => ['buyer', ['seller.business.purchases.index', 'seller.business.owe', 'seller.business.people.index'], ['seller.business.invoices.index', 'seller.business.items.index', 'seller.business.dashboard', 'seller.business.books']],
            'sales' => ['sales', ['seller.business.invoices.index', 'seller.business.owed', 'seller.business.people.index'], ['seller.business.purchases.index', 'seller.business.expenses.index', 'seller.business.trips.index']],
            'accountant' => ['accountant', ['seller.business.dashboard', 'seller.business.expenses.index', 'seller.business.workers.index', 'seller.business.purchases.index', 'seller.business.invoices.index', 'seller.business.items.index', 'seller.business.books'], ['seller.business.purchases.create', 'seller.business.invoices.create', 'seller.business.setup']],
        ];
    }

    /**
     * @dataProvider roles
     *
     * @param  list<string>  $opens
     * @param  list<string>  $closed
     */
    public function test_each_role_opens_only_its_pages_on_the_website(string $role, array $opens, array $closed): void
    {
        $staff = $this->staffMember($this->shop, $role);
        foreach ($opens as $route) {
            $this->actingAs($staff)->get(route($route))->assertOk();
        }
        foreach ($closed as $route) {
            $this->assertContains($this->actingAs($staff)->get(route($route))->status(), [302, 403, 404], $route.' opened for '.$role);
        }
    }

    public function test_each_role_starts_only_its_entries_on_telegram(): void
    {
        $expect = [
            'storekeeper' => ['/count' => true, '/bought' => false, '/sold' => false, '/expense' => false],
            'buyer' => ['/bought' => true, '/paid' => true, '/sold' => false, '/count' => false],
            'sales' => ['/sold' => true, '/gotpaid' => true, '/bought' => false, '/paidworker' => false],
            'accountant' => ['/expense' => true, '/paidworker' => true, '/bought' => false, '/sold' => false],
        ];
        $chat = 700;
        foreach ($expect as $role => $commands) {
            $staff = $this->staffMember($this->shop, $role);
            $chat++;
            $link = new TelegramLink;
            $link->forceFill(['user_id' => $staff->id, 'shop_id' => $this->shop->id, 'scope' => TelegramLink::SHOP_STAFF, 'chat_id' => (string) $chat, 'chat_type' => 'private', 'active' => true])->save();
            foreach ($commands as $command => $allowed) {
                TelegramFlow::query()->delete();
                app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'message' => ['text' => $command, 'chat' => ['id' => $chat, 'type' => 'private'], 'from' => ['id' => $chat]]]);
                $this->assertSame($allowed ? 1 : 0, TelegramFlow::query()->count(), $role.' '.$command);
            }
        }
    }

    public function test_the_owners_own_actions_are_refused_to_staff(): void
    {
        $accountant = $this->staffMember($this->shop, 'accountant');
        $cash = $this->in(fn () => app(Books::class)->account('cash')->id);
        $this->actingAs($accountant)->post(route('seller.business.money.transfers.store'), ['kind' => 'owner_out', 'from_account_id' => $cash, 'amount' => '10', 'date' => today()->toDateString()])->assertForbidden();
        $this->assertNotSame(200, $this->actingAs($accountant)->post(route('seller.business.books.close'), ['date' => today()->toDateString()])->status());
        $this->assertNotSame(200, $this->actingAs($accountant)->get(route('seller.business.setup'))->status());
        $this->assertSame(0, $this->in(fn () => \App\Business\Models\Transfer::query()->count()));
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
    }
}
