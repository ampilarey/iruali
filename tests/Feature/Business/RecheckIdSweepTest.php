<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Billing\ShopFeatureCharge;
use App\Business\Models\Asset;
use App\Business\Models\InboxItem;
use App\Business\Models\Item;
use App\Business\Models\ItemListing;
use App\Business\Models\Link;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Models\StockMove;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\ConnectionService;
use App\Business\Services\DocService;
use App\Business\Services\MoneyService;
use App\Business\Services\PaymentService;
use App\Business\Services\ProcessingService;
use App\Business\Services\StockService;
use App\Business\Services\TripService;
use App\Business\Services\WorkerService;
use App\Business\Support\BusinessContext;
use App\Http\Controllers\Customer\BusinessAccountController;
use App\Models\AiListing;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * One shop never reaches another's records by changing an id (docs/BUSINESS_TOOLS_BUILD.md, "For the
 * reviewer"; part 12 "the isolation test, extended"). Every route of Business tools that takes a
 * record's id is read from the router, so a new route is swept by itself: give its parameter a record
 * in fixture() (and its form a body in body()) and it is covered.
 *
 * As shop B, with shop A's ids (and every mix of A's and B's where a route takes two), every request
 * answers 404 or 403 and nothing of any other shop changes. The same requests as shop A itself find
 * each record and work, so the sweep proves the records are real. A signed link with another shop's
 * id, or with its id changed, fails. Ids sent in a form's body are refused or ignored, never used.
 */
class RecheckIdSweepTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    /** Route parameters that are not a record's id (a feature's key, a report's name, an invitation code). */
    private const NOT_IDS = ['feature', 'report', 'code'];

    /** Parameters that are a shop's own id: the shop whose records the rest of the link names. */
    private const SHOP_PARAMS = ['shop', 'seller'];

    /**
     * Form fields whose ids only order the shop's own records (the documents a payment pays first): an
     * id that is not the shop's is no record of theirs and simply changes nothing in the order.
     */
    private const ORDER_ONLY = [
        'seller.business.supplier-payments.store' => ['docs.0'],
        'seller.business.customer-payments.store' => ['docs.0'],
    ];

    /** Columns that point at another Business tools row, and the table they point into. */
    private const REFERENCES = [
        'location_id' => 'biz_locations', 'default_location_id' => 'biz_locations', 'item_id' => 'biz_items',
        'batch_id' => 'biz_batches', 'stock_move_id' => 'biz_stock_moves', 'party_id' => 'biz_parties',
        'entry_id' => 'biz_entries', 'reversed_by_id' => 'biz_entries', 'reverses_id' => 'biz_entries',
        'doc_id' => 'biz_docs', 'account_id' => 'biz_accounts', 'paid_from_id' => 'biz_accounts',
        'from_account_id' => 'biz_accounts', 'to_account_id' => 'biz_accounts', 'trip_id' => 'biz_trips',
        'carried_from_id' => 'biz_trips', 'payment_id' => 'biz_payments', 'stock_count_id' => 'biz_stock_counts',
        'asset_id' => 'biz_assets',
    ];

    protected User $a;

    protected User $b;

    /** A third shop, linked to A and to B by trade connections (it sends them bills). */
    protected User $c;

    protected User $admin;

    /** @var array<string, int> */
    protected array $ra = [];

    /** @var array<string, int> */
    protected array $rb = [];

    /** @var array<string, list<string>> */
    protected array $columns = [];

    /** @var list<string>|null */
    protected ?array $tables = null;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        Notification::fake();
        Storage::fake(AiListing::DISK);
        config(['sms.driver' => 'log']);
        $this->a = $this->staffedShop('Catch N Go');
        $this->b = $this->staffedShop('Reef Traders');
        $this->c = $this->staffedShop('Lagoon Resort Kitchen');
        BusinessContext::for($this->c, function () {
            Setting::query()->create(['kind' => 'shop']);
            app(Books::class)->ensureAccounts();
        });
        $this->ra = $this->records($this->a);
        $this->rb = $this->records($this->b);
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_sweep_reads_every_id_route_from_the_router(): void
    {
        $names = array_map(fn (Route $route) => (string) $route->getName(), $this->idRoutes());
        // A few of each kind, so a change to how routes are found cannot empty the sweep unnoticed
        foreach (['seller.business.people.opening.undo', 'seller.business.items.undo', 'seller.business.counts.undo', 'seller.business.purchases.void',
            'seller.business.invoices.drafts.destroy', 'seller.business.trips.pay', 'seller.business.trips.outputs.void', 'seller.business.batches.void',
            'seller.business.workers.payments.void', 'seller.business.inbox.question', 'seller.business.receipt', 'seller.business.expenses.receipt',
            'admin.business.charges.void', 'business.trip.shared', 'business.invoice.shared', 'business.statement.shared',
            'business.account.link.accept', 'account.business.answer'] as $name) {
            $this->assertContains($name, $names);
        }
        $this->assertGreaterThan(70, count($names));
        $this->assertSame([], $this->referencesToOtherShops(), 'the fixtures start clean');
        $this->assertBooksAddUp();
    }

    public function test_another_shop_gets_404_or_403_on_every_id_route_and_changes_nothing(): void
    {
        $before = $this->othersSnapshot();
        $tried = 0;
        foreach ($this->idRoutes() as $route) {
            $name = (string) $route->getName();
            foreach ($this->mixes($route) as $mix) {
                $parameters = $this->parameters($route, $mix);
                $url = $this->urlFor($route, $parameters);
                $response = $this->inSavepoint(fn () => $this->actingAs($this->b)->call($this->method($route), $url, $this->body($name, $this->rb)), function (TestResponse $response) use ($name, $mix, $before) {
                    $this->assertSame($before, $this->othersSnapshot(), "{$name} as shop B (".json_encode($mix).') changed another shop\'s records.');
                    $this->assertSame([], $this->referencesToOtherShops(), "{$name} as shop B left a record pointing at another shop's.");
                });
                $this->assertContains($response->getStatusCode(), [403, 404], "{$name} as shop B with ".json_encode($mix).' answered '.$response->getStatusCode().'.');
                $tried++;
            }
        }
        $this->assertGreaterThan(80, $tried);
        $this->assertSame($before, $this->othersSnapshot());
        $this->assertBooksAddUp();
    }

    public function test_the_same_requests_as_the_shop_itself_find_each_record(): void
    {
        foreach ($this->idRoutes() as $route) {
            $name = (string) $route->getName();
            $mix = array_fill_keys($this->idParameters($route), 'a');
            $url = $this->urlFor($route, $this->parameters($route, $mix));
            $response = $this->inSavepoint(fn () => $this->actingAs($this->ownerOf($name))->withSession(['2fa_passed' => true])->call($this->method($route), $url, $this->body($name, $this->ra)), function (TestResponse $response) use ($name) {
                $status = $response->getStatusCode();
                $this->assertContains($status, [200, 302], "{$name} as the shop itself answered {$status}: give it a record it applies to in fixture() and a form in body().");
                if ($status === 302) {
                    $errors = $response->baseResponse->getSession()?->get('errors');
                    $this->assertNull($errors, "{$name} as the shop itself was refused: ".json_encode($errors?->all()));
                    $this->assertNull($response->baseResponse->getSession()?->get('error'), "{$name} as the shop itself was refused: ".$response->baseResponse->getSession()?->get('error'));
                }
            });
        }
        $this->assertBooksAddUp();
    }

    public function test_a_signed_link_with_its_id_changed_fails(): void
    {
        $signed = array_filter($this->idRoutes(), fn (Route $route) => in_array('signed', $route->gatherMiddleware(), true));
        $this->assertNotEmpty($signed);
        foreach ($signed as $route) {
            $name = (string) $route->getName();
            $ids = $this->idParameters($route);
            $mine = $this->parameters($route, array_fill_keys($ids, 'a'));
            $good = URL::signedRoute($name, $mine);
            $query = (string) parse_url($good, PHP_URL_QUERY);
            foreach (array_diff(array_keys($mine), self::SHOP_PARAMS) as $param) {
                foreach (['another shop\'s record' => $this->parameters($route, [$param => 'b'] + array_fill_keys($ids, 'a'))[$param], 'a made-up id' => $mine[$param] + 1000] as $what => $id) {
                    $tampered = route($name, array_merge($mine, [$param => $id]), true).'?'.$query;
                    $response = $this->inSavepoint(fn () => $this->actingAs($this->b)->call($this->method($route), $tampered, $this->body($name, $this->rb)));
                    $this->assertSame(403, $response->getStatusCode(), "{$name} signed for shop A, with {$param} changed to {$what}, answered {$response->getStatusCode()}.");
                }
            }
            // The shop in the link changed: the signature no longer matches
            $tampered = route($name, array_merge($mine, ['shop' => $this->b->id]), true).'?'.$query;
            $this->assertSame(403, $this->inSavepoint(fn () => $this->call($this->method($route), $tampered, $this->body($name, $this->rb)))->getStatusCode(), "{$name} with the shop changed");
        }
        $this->assertBooksAddUp();
    }

    public function test_ids_of_another_shop_in_a_form_are_refused_or_ignored_never_used(): void
    {
        $before = $this->othersSnapshot();
        $tried = 0;
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();
            if (! $this->isBusinessRoute($route) || $this->method($route) === 'GET' || str_starts_with($name, 'admin.')) {
                continue;
            }
            // B's own records in the link and the form, but for one of shop A's ids at a time
            $url = $this->urlFor($route, $this->parameters($route, array_fill_keys($this->idParameters($route), 'b')));
            foreach ($this->idSwaps($this->body($name, $this->rb), $this->body($name, $this->ra)) as $field => $body) {
                $mine = $this->snapshot($this->b->id);
                $response = $this->inSavepoint(fn () => $this->actingAs($this->b)->call($this->method($route), $url, $body), function (TestResponse $response) use ($name, $field, $before, $mine) {
                    $this->assertSame($before, $this->othersSnapshot(), "{$name} with shop A's {$field} changed another shop's records.");
                    $this->assertSame([], $this->referencesToOtherShops(), "{$name} with shop A's {$field} saved a record pointing at shop A's.");
                    if (! in_array($field, self::ORDER_ONLY[$name] ?? [], true)) {
                        $this->assertSame($mine, $this->snapshot($this->b->id), "{$name} with shop A's {$field} was saved without it: another shop's id is refused, never quietly dropped.");
                    }
                });
                $this->assertLessThan(500, $response->getStatusCode(), "{$name} with shop A's {$field} failed.");
                $tried++;
            }
        }
        $this->assertGreaterThan(30, $tried);
        $this->assertSame($before, $this->othersSnapshot());
        $this->assertBooksAddUp();
    }

    /**
     * The form with one of the other shop's ids in place of the shop's own, one field at a time (an id
     * used as a key, like a worker in a trip's crew, swaps its whole field).
     *
     * @param  array<string, mixed>  $mine
     * @param  array<string, mixed>  $theirs
     * @return array<string, array<string, mixed>> field => form
     */
    protected function idSwaps(array $mine, array $theirs): array
    {
        $swaps = [];
        $dotMine = Arr::dot($mine);
        foreach (Arr::dot($theirs) as $key => $value) {
            if (array_key_exists($key, $dotMine) && $dotMine[$key] !== $value) {
                $swaps[$key] = Arr::undot(array_merge($dotMine, [$key => $value]));
            }
        }
        foreach ($theirs as $field => $value) {
            if (is_array($value) && array_keys(Arr::dot($value)) !== array_keys(Arr::dot((array) ($mine[$field] ?? [])))) {
                $swaps[$field] = array_merge($mine, [$field => $value]);
            }
        }

        return $swaps;
    }

    /** The books check, in each shop's own context. */
    protected function assertBooksAddUp(): void
    {
        foreach ([$this->a, $this->b, $this->c] as $shop) {
            $this->assertSame([], BusinessContext::for($shop, fn () => app(BooksCheck::class)->problems()), $shop->shopName());
        }
    }

    // ── The routes ──────────────────────────────────────────────────────────────────────────────────

    /** @return list<Route> every Business tools route taking a record's id */
    protected function idRoutes(): array
    {
        return array_values(array_filter(app('router')->getRoutes()->getRoutes(), fn (Route $route) => $this->isBusinessRoute($route) && $this->idParameters($route) !== []));
    }

    protected function isBusinessRoute(Route $route): bool
    {
        $controller = (string) ($route->getAction('controller') ?? '');

        return str_starts_with($controller, 'App\\Business\\Http\\Controllers\\') || str_starts_with($controller, BusinessAccountController::class.'@');
    }

    /** @return list<string> */
    protected function idParameters(Route $route): array
    {
        return array_values(array_diff($route->parameterNames(), self::NOT_IDS));
    }

    protected function method(Route $route): string
    {
        return (string) collect($route->methods())->first(fn (string $method) => $method !== 'HEAD');
    }

    /**
     * Which shop's record goes in each id parameter: every mix of A's and B's but B's own (B opening its
     * own records), and, for a signed link that names its shop, not A's own link either (that one is A's
     * to share). A route that names a shop but is not signed (a customer answering an invoice) keeps the
     * all-A mix: shop B sending shop A's own shop and record must be refused too.
     *
     * @return list<array<string, string>>
     */
    protected function mixes(Route $route): array
    {
        $mixes = [[]];
        foreach ($this->idParameters($route) as $param) {
            $next = [];
            foreach ($mixes as $mix) {
                $next[] = $mix + [$param => 'a'];
                $next[] = $mix + [$param => 'b'];
            }
            $mixes = $next;
        }
        $signedForShop = array_intersect($this->idParameters($route), ['shop']) !== [] && in_array('signed', $route->gatherMiddleware(), true);

        return array_values(array_filter($mixes, fn (array $mix) => in_array('a', $mix, true) && (! $signedForShop || in_array('b', $mix, true))));
    }

    /**
     * @param  array<string, string>  $mix  parameter => 'a' or 'b'
     * @return array<string, int|string>
     */
    protected function parameters(Route $route, array $mix): array
    {
        $name = (string) $route->getName();
        $values = [];
        foreach ($route->parameterNames() as $param) {
            if (in_array($param, self::NOT_IDS, true)) {
                $values[$param] = match ($param) {
                    'feature' => 'stock',
                    'report' => 'profit',
                    default => str_repeat('a', 32),
                };

                continue;
            }
            $side = $mix[$param] ?? 'a';
            $values[$param] = in_array($param, self::SHOP_PARAMS, true)
                ? ($side === 'a' ? $this->a->id : $this->b->id)
                : $this->fixture($name, $param, $side === 'a' ? $this->ra : $this->rb);
        }

        return $values;
    }

    /** @param  array<string, int|string>  $parameters */
    protected function urlFor(Route $route, array $parameters): string
    {
        return in_array('signed', $route->gatherMiddleware(), true)
            ? URL::signedRoute((string) $route->getName(), $parameters)
            : route((string) $route->getName(), $parameters);
    }

    /** Who uses the route for real: the admin, the person a shop linked, someone given a link, or the shop's owner. */
    protected function ownerOf(string $name): User
    {
        return match (true) {
            str_starts_with($name, 'admin.') => $this->admin,
            $name === 'account.business.answer' => User::query()->findOrFail($this->ra['linked_user']),
            str_starts_with($name, 'business.account.link') => User::factory()->create(),
            default => $this->a,
        };
    }

    /**
     * The record of the shop ($r) a route's parameter takes: a record the action applies to.
     *
     * @param  array<string, int>  $r
     */
    protected function fixture(string $name, string $param, array $r): int
    {
        $byRoute = [
            'seller.business.people.opening.undo' => ['party' => 'opening_party', 'entry' => 'opening_entry'],
            'seller.business.people.opening' => ['party' => 'plain'],
            'seller.business.people.archive' => ['party' => 'plain'],
            'seller.business.people.account-link' => ['party' => 'plain'],
            'seller.business.people.account-unlink' => ['party' => 'linked'],
            'seller.business.workers.*' => ['party' => 'worker', 'entry' => 'wage_entry', 'payment' => 'wage_payment'],
            'seller.business.items.opening' => ['item' => 'ice'],
            'seller.business.items.archive' => ['item' => 'ice'],
            'seller.business.items.listings.*' => ['item' => 'cakes'],
            'seller.business.counts.undo' => ['count' => 'posted_count'],
            'seller.business.purchases.drafts.destroy' => ['doc' => 'draft_purchase'],
            'seller.business.purchases.*' => ['doc' => 'purchase'],
            'seller.business.invoices.drafts.destroy' => ['doc' => 'draft_sale'],
            'seller.business.supplier-payments.void' => ['payment' => 'supplier_payment'],
            'seller.business.customer-payments.void' => ['payment' => 'customer_payment'],
            'seller.business.trips.void' => ['trip' => 'trip_empty'],
            'seller.business.trips.unsettle' => ['trip' => 'trip_settled'],
            'seller.business.trips.pay' => ['trip' => 'trip_settled'],
            'seller.business.trips.expenses.void' => ['expense' => 'trip_expense'],
            'business.trip.shared' => ['trip' => 'trip_settled'],
            'business.account.link*' => ['party' => 'plain'],
            'account.business.answer' => ['doc' => 'linked_sale'],
            'admin.business.charges.receipt' => ['charge' => 'charge'],
            'admin.business.charges.*' => ['charge' => 'due_charge'],
        ];
        $defaults = [
            'party' => 'customer', 'item' => 'tuna', 'move' => 'bait_opening', 'count' => 'open_count', 'doc' => 'sale',
            'transfer' => 'transfer', 'expense' => 'expense', 'trip' => 'trip_open', 'output' => 'trip_output',
            'batch' => 'batch', 'link' => 'link', 'inbox' => 'inbox', 'charge' => 'charge', 'listing' => 'listing',
        ];
        foreach ($byRoute as $pattern => $keys) {
            if (Str::is($pattern, $name) && isset($keys[$param])) {
                return $r[$keys[$param]];
            }
        }
        if (! isset($defaults[$param])) {
            $this->fail("No record for {{$param}} on {$name}: add one to RecheckIdSweepTest::fixture().");
        }

        return $r[$defaults[$param]];
    }

    /**
     * A form the action takes, with the ids of the shop given ($r): B's own while sweeping B with A's
     * ids in the link, so only the link's id can refuse the request.
     *
     * @param  array<string, int>  $r
     * @return array<string, mixed>
     */
    protected function body(string $name, array $r): array
    {
        $day = today()->toDateString();

        return match ($name) {
            'seller.business.people.update' => ['name' => 'Resort Kitchen'],
            'seller.business.people.opening' => ['direction' => 'they_owe', 'amount' => '10', 'date' => $day],
            'seller.business.items.update' => ['name' => 'Skipjack', 'unit' => 'kg', 'kind' => 'goods'],
            'seller.business.items.opening' => ['quantity' => '5', 'unit_cost' => '2', 'date' => $day],
            'seller.business.items.adjust' => ['direction' => 'add', 'quantity' => '1', 'unit_cost' => '20', 'reason' => 'Found', 'date' => $day],
            'seller.business.items.listings.store' => ['listing' => 'p:'.$r['free_product'], 'units' => '1'],
            'seller.business.counts.update' => ['counted' => [$r['open_line'] => '5']],
            'seller.business.purchases.void', 'seller.business.invoices.void' => ['reason' => 'Entered twice'],
            'seller.business.purchases.store' => ['party_id' => $r['supplier'], 'date' => $day, 'lines' => [['item_id' => $r['tuna'], 'quantity' => '2', 'unit_price' => '20']], 'paid' => '40', 'account_id' => $r['cash'], 'method' => 'cash'],
            'seller.business.supplier-payments.store' => ['party_id' => $r['supplier'], 'amount' => '5', 'date' => $day, 'account_id' => $r['cash'], 'method' => 'cash', 'docs' => [$r['purchase']]],
            'seller.business.invoices.store' => ['party_id' => $r['customer'], 'date' => $day, 'lines' => [['item_id' => $r['tuna'], 'quantity' => '1', 'unit_price' => '30']], 'paid' => '30', 'account_id' => $r['cash'], 'method' => 'cash'],
            'seller.business.customer-payments.store' => ['party_id' => $r['customer'], 'amount' => '5', 'date' => $day, 'account_id' => $r['cash'], 'method' => 'cash', 'docs' => [$r['sale']]],
            'seller.business.money.transfers.store' => ['kind' => 'transfer', 'from_account_id' => $r['cash'], 'to_account_id' => $r['bank'], 'amount' => '5', 'date' => $day],
            'seller.business.expenses.store' => ['account_id' => $r['fuel'], 'amount' => '5', 'date' => $day, 'paid_from_id' => $r['cash'], 'party_id' => $r['supplier']],
            'seller.business.trips.store' => ['asset_id' => $r['boat'], 'name' => 'Trip 9', 'started_on' => $day, 'loss_rule' => 'owner', 'workers' => [$r['crew'] => 'crew']],
            'seller.business.trips.members' => ['party_id' => $r['worker'], 'role' => 'crew'],
            'seller.business.trips.expenses' => ['account_id' => $r['fuel'], 'amount' => '50', 'date' => $day, 'paid_from_id' => $r['cash'], 'party_id' => $r['supplier']],
            'seller.business.trips.outputs' => ['destination' => 'stock', 'item_id' => $r['tuna'], 'quantity' => '5', 'price' => '100'],
            'seller.business.trips.terms' => ['loss_rule' => 'carry'],
            'seller.business.trips.pay' => ['party_id' => $r['crew'], 'amount' => '10', 'account_id' => $r['cash'], 'date' => $day],
            'seller.business.batches.store' => ['date' => $day, 'method' => 'weight', 'in' => [['item_id' => $r['tuna'], 'quantity' => '10']], 'out' => [['item_id' => $r['loin'], 'quantity' => '6']]],
            'seller.business.workers.entry' => ['kind' => 'wage', 'amount' => '100', 'date' => $day],
            'seller.business.workers.pay' => ['amount' => '100', 'date' => $day, 'account_id' => $r['cash']],
            'seller.business.connections.invite' => ['party_id' => $r['plain']],
            'seller.business.inbox.confirm' => ['items' => [$r['tuna']]],
            'seller.business.inbox.question' => ['note' => 'We got 9 kg, not 10'],
            'account.business.answer' => ['status' => 'confirmed'],
            'admin.business.save' => ['features' => ['stock' => ['state' => 'on', 'billing' => 'monthly', 'price' => '100']]],
            default => [],
        };
    }

    // ── What is checked after each request ──────────────────────────────────────────────────────────

    /**
     * Run a request inside a savepoint, check what it left, then roll it back so the next request
     * finds the same records.
     *
     * @param  \Closure(): TestResponse  $request
     * @param  (\Closure(TestResponse): void)|null  $check
     */
    protected function inSavepoint(\Closure $request, ?\Closure $check = null): TestResponse
    {
        DB::beginTransaction();
        try {
            $response = $request();
            if ($check !== null) {
                $check($response);
            }
        } finally {
            DB::rollBack();
            BusinessContext::clear();
        }

        return $response;
    }

    /** @return list<string> */
    protected function businessTables(): array
    {
        return $this->tables ??= collect(Schema::getTables())->where('schema', DB::connection()->getDatabaseName())->pluck('name')
            ->filter(fn (string $table) => str_starts_with($table, 'biz_') || in_array($table, ['shop_features', 'shop_feature_charges'], true))
            ->sort()->values()->all();
    }

    /**
     * Every Business tools row of every shop but B (and A's and C's listings), one fingerprint per table.
     *
     * @return array<string, string>
     */
    protected function othersSnapshot(): array
    {
        $out = $this->snapshot($this->b->id, '<>');
        $out['products'] = md5((string) json_encode(DB::table('products')->whereIn('seller_id', [$this->a->id, $this->c->id])->orderBy('id')->get(['id', 'stock_quantity', 'is_active'])));

        return $out;
    }

    /** @return array<string, string> one fingerprint per table of the rows of the shop (or, with '<>', of every other shop) */
    protected function snapshot(int $shopId, string $operator = '='): array
    {
        $out = [];
        foreach ($this->businessTables() as $table) {
            $out[$table] = md5((string) json_encode(DB::table($table)->where('shop_id', $operator, $shopId)->orderBy('id')->get()));
        }

        return $out;
    }

    /** @return list<string> B's columns that point at another shop's row ("table.column") */
    protected function referencesToOtherShops(): array
    {
        $found = [];
        foreach ($this->businessTables() as $table) {
            $this->columns[$table] ??= Schema::getColumnListing($table);
            foreach ($this->columns[$table] as $column) {
                $target = self::REFERENCES[$column] ?? null;
                $query = DB::table($table)->where('shop_id', $this->b->id);
                if ($target !== null) {
                    $query->whereIn($column, DB::table($target)->where('shop_id', '<>', $this->b->id)->select('id'));
                } elseif ($column === 'product_id') {
                    $query->whereIn($column, DB::table('products')->where('seller_id', '<>', $this->b->id)->select('id'));
                } else {
                    continue;
                }
                if ($query->exists()) {
                    $found[] = $table.'.'.$column;
                }
            }
        }

        return $found;
    }

    // ── Each shop's records ─────────────────────────────────────────────────────────────────────────

    /**
     * A shop with a record of every kind a route takes, each in a state its actions apply to.
     *
     * @return array<string, int>
     */
    protected function records(User $shop): array
    {
        foreach (array_keys(array_diff_key((array) config('business.features'), ['people' => true])) as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        $r = ['charge' => $this->businessChargeFor($shop)];
        $feature = ShopFeature::query()->where('shop_id', $shop->id)->where('feature', 'stock')->firstOrFail();
        $r['due_charge'] = ShopFeatureCharge::create(['shop_id' => $shop->id, 'shop_feature_id' => $feature->id, 'feature' => 'stock', 'period_from' => now()->subMonth()->toDateString(), 'period_to' => now()->toDateString(), 'amount' => 100, 'status' => 'due', 'due_on' => now()->toDateString()])->id;
        $linkedUser = User::factory()->create();
        $r['linked_user'] = $linkedUser->id;
        $r['free_product'] = Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true, 'stock_quantity' => 3, 'price' => 100])->id;
        $listed = Product::factory()->create(['seller_id' => $shop->id, 'is_active' => true, 'stock_quantity' => 0, 'price' => 100]);

        $r += BusinessContext::for($shop, function () use ($linkedUser, $listed) {
            Setting::query()->create(['kind' => 'fishing']);
            $books = app(Books::class);
            $books->ensureAccounts();
            $stock = app(StockService::class);
            $docs = app(DocService::class);
            $payments = app(PaymentService::class);
            $trips = app(TripService::class);
            $day = today();
            $cash = $books->account('cash');
            $fuel = $books->account('expense.fuel');

            $supplier = Party::query()->create(['name' => 'Ali Ice Plant', 'is_supplier' => true]);
            $customer = Party::query()->create(['name' => 'Resort Kitchen', 'is_customer' => true, 'phone' => '7771234']);
            $worker = Party::query()->create(['name' => 'Hassan', 'is_worker' => true]);
            $crew = Party::query()->create(['name' => 'Ali', 'is_worker' => true]);
            $plain = Party::query()->create(['name' => 'Moosa', 'is_customer' => true]);
            $openingParty = Party::query()->create(['name' => 'Ibrahim', 'is_customer' => true]);
            $linked = Party::query()->create(['name' => 'Aminath', 'is_customer' => true]);
            $linked->forceFill(['user_id' => $linkedUser->id])->save();

            $tuna = Item::query()->create(['name' => 'Skipjack', 'unit' => 'kg', 'kind' => 'goods', 'sale_price' => '30.00']);
            $loin = Item::query()->create(['name' => 'Tuna loin', 'unit' => 'kg', 'kind' => 'goods']);
            $ice = Item::query()->create(['name' => 'Block ice', 'unit' => 'kg', 'kind' => 'supply']);
            $bait = Item::query()->create(['name' => 'Bait', 'unit' => 'kg', 'kind' => 'supply']);
            $cakes = Item::query()->create(['name' => 'Fish cakes', 'unit' => 'pack', 'kind' => 'goods']);
            $stock->opening($tuna, 100000, 200000, $day);   // 100 kg at 20.00
            $stock->opening($bait, 10000, 50000, $day);     // 10 kg at 5.00
            $listing = ItemListing::query()->create(['item_id' => $cakes->getKey(), 'product_id' => $listed->id, 'units' => '1.000']);

            $posted = $stock->startCount($day);
            $tunaLine = $posted->lines()->where('item_id', $tuna->getKey())->firstOrFail();
            $tunaLine->forceFill(['counted' => '99.000'])->save();
            $stock->postCount($posted);

            $purchase = $docs->purchase($supplier, $day, [['item_id' => $tuna->getKey(), 'quantity' => 10000, 'unit_price' => 2000, 'gst' => false]]);
            $draftPurchase = $docs->saveDraft('purchase', $supplier, $day, [['description' => 'Nets', 'quantity' => 1000, 'unit_price' => 5000]]);
            $supplierPayment = $payments->record($supplier, 'out', 5000, $day, $cash, 'cash', null, null, [$purchase->getKey()]);
            $sale = $docs->sale($customer, '2027-02-01', [['item_id' => $tuna->getKey(), 'quantity' => 2000, 'unit_price' => 3000]], Carbon::parse('2027-02-15'));
            $draftSale = $docs->saveDraft('sale', $customer, $day, [['description' => 'Delivery', 'quantity' => 1000, 'unit_price' => 1000]]);
            $customerPayment = $payments->record($customer, 'in', 1000, $day, $cash, 'cash', null, null, [$sale->getKey()]);
            $linkedSale = $docs->sale($linked, $day, [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 2500]]);
            $opening = $books->post($day, 'Opening balance: Ibrahim', [['account' => 'receivable', 'party' => $openingParty, 'debit' => 1000], ['account' => 'owner', 'credit' => 1000]], 'opening', $openingParty->getKey());

            $money = app(MoneyService::class);
            $money->transfer('owner_in', null, $cash, 100000, $day);
            $transfer = $money->transfer('transfer', $cash, $books->account('bank'), 1000, $day);
            $expense = $money->expense($fuel, 2000, $day, $cash, null, false, 'Diesel', UploadedFile::fake()->image('receipt.jpg', 20, 20));

            $boat = Asset::query()->create(['name' => 'Dhoni Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 2, 'captain' => 2, 'crew' => 1]]);
            $tripOpen = $trips->start($boat, 'Trip 1', $day, [$crew->getKey() => 'crew']);
            $tripOutput = $trips->output($tripOpen, $tuna, '', 5000, 50000, 'stock');
            $tripExpense = $trips->expense($tripOpen, $fuel, 10000, $day, $cash);
            $tripEmpty = $trips->start($boat, 'Trip 2', $day, [$crew->getKey() => 'crew']);
            $tripSettled = $trips->start($boat, 'Trip 3', $day, [$crew->getKey() => 'crew']);
            $trips->output($tripSettled, $tuna, '', 2000, 40000, 'stock');
            $trips->settle($tripSettled);

            $batch = app(ProcessingService::class)->post($day, [['item' => $tuna, 'quantity' => 10000]], [['item' => $loin, 'quantity' => 6000, 'share' => null]], [], 'weight');
            $wage = app(WorkerService::class)->entry($worker, 'wage', 150000, $day);
            $wagePayment = $payments->record($worker, 'out', 50000, $day, $cash, 'cash', null, 'Wages', [], null, 'wages_owed');

            $open = $stock->startCount($day);

            return [
                'cash' => $cash->getKey(), 'bank' => $books->account('bank')->getKey(), 'fuel' => $fuel->getKey(),
                'supplier' => $supplier->getKey(), 'customer' => $customer->getKey(), 'worker' => $worker->getKey(), 'crew' => $crew->getKey(),
                'plain' => $plain->getKey(), 'opening_party' => $openingParty->getKey(), 'linked' => $linked->getKey(),
                'tuna' => $tuna->getKey(), 'loin' => $loin->getKey(), 'ice' => $ice->getKey(), 'cakes' => $cakes->getKey(),
                'bait_opening' => StockMove::query()->where('item_id', $bait->getKey())->where('kind', 'opening')->value('id'),
                'listing' => $listing->getKey(), 'posted_count' => $posted->getKey(), 'open_count' => $open->getKey(),
                'open_line' => $open->lines()->where('item_id', $tuna->getKey())->value('id'),
                'purchase' => $purchase->getKey(), 'draft_purchase' => $draftPurchase->getKey(), 'supplier_payment' => $supplierPayment->getKey(),
                'sale' => $sale->getKey(), 'draft_sale' => $draftSale->getKey(), 'customer_payment' => $customerPayment->getKey(), 'linked_sale' => $linkedSale->getKey(),
                'opening_entry' => $opening->getKey(), 'transfer' => $transfer->getKey(), 'expense' => $expense->getKey(),
                'boat' => $boat->getKey(), 'trip_open' => $tripOpen->getKey(), 'trip_output' => $tripOutput->getKey(), 'trip_expense' => $tripExpense->getKey(),
                'trip_empty' => $tripEmpty->getKey(), 'trip_settled' => $tripSettled->getKey(), 'batch' => $batch->getKey(),
                'wage_entry' => $wage->getKey(), 'wage_payment' => $wagePayment->getKey(),
            ];
        });

        // A trade connection with the third shop, which sends this shop a bill
        $code = BusinessContext::for($this->c, fn () => app(ConnectionService::class)->invite(Party::query()->create(['name' => $shop->shopName(), 'is_customer' => true])));
        app(ConnectionService::class)->accept($shop, $code);
        BusinessContext::for($this->c, fn () => app(DocService::class)->sale(Party::query()->where('name', $shop->shopName())->firstOrFail(), today(), [['description' => 'Yellowfin', 'quantity' => 1000, 'unit_price' => 7000]]));
        $r += BusinessContext::for($shop, fn () => [
            'link' => (int) Link::query()->where('other_shop_id', $this->c->id)->value('id'),
            'inbox' => (int) InboxItem::query()->where('kind', 'bill')->value('id'),
        ]);

        return $r;
    }
}
