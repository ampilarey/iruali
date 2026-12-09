<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Account;
use App\Business\Models\Asset;
use App\Business\Models\Doc;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\ItemListing;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\BooksException;
use App\Business\Services\ConnectionService;
use App\Business\Services\DocService;
use App\Business\Services\MoneyService;
use App\Business\Services\PaymentService;
use App\Business\Services\ProcessingService;
use App\Business\Services\StockService;
use App\Business\Services\TripService;
use App\Business\Services\WorkerService;
use App\Business\Support\BusinessContext;
use App\Models\AiListing;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\OrderService;
use App\Support\ShopStaffAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * The final review's role fixes: an owed trip expense is a purchase, so it needs Buying (as an owed
 * expense on the Money page does); Money's Undo of a trip's expense follows the trip's own rules (the
 * Trips feature writable, a role that may change trips); and the accountant's read-only pages show no
 * form or link that its role is refused.
 */
class FinalRolesTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        Notification::fake();
        Storage::fake(AiListing::DISK);
        config(['sms.driver' => 'log']);
        $this->shop = $this->staffedShop('Catch N Go');
        $this->in(function () {
            Setting::query()->create(['kind' => 'fishing']);
            app(Books::class)->ensureAccounts();
        });
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    protected function in(\Closure $work): mixed
    {
        return BusinessContext::for($this->shop, $work);
    }

    protected function account(string $key): Account
    {
        return $this->in(fn () => app(Books::class)->account($key));
    }

    /** @param  array<string, string>  $states  feature => on, read_only or off */
    protected function features(array $states): void
    {
        foreach ($states as $feature => $state) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => $state, 'billing_from' => now()->toDateString()]);
        }
    }

    protected function assertBooksRight(): void
    {
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    /** An open trip with one crew member, and something brought back. */
    protected function openTrip(): \App\Business\Models\Trip
    {
        return $this->in(function () {
            $boat = Asset::query()->create(['name' => 'Dhoni Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 1, 'captain' => 1, 'crew' => 1]]);
            $crew = Party::query()->create(['name' => 'Hassan', 'is_worker' => true]);
            $tuna = Item::query()->create(['name' => 'Skipjack', 'unit' => 'kg', 'kind' => 'goods']);
            $trip = app(TripService::class)->start($boat, 'Trip 1', today(), [$crew->id => 'crew']);
            app(TripService::class)->output($trip, $tuna, '', 1000, 50000, 'stock');

            return $trip;
        });
    }

    // final-6: an owed trip expense becomes a purchase, paid only under Buying: refused while Buying is not on
    public function test_an_owed_trip_expense_is_refused_while_buying_is_not_on(): void
    {
        $this->features(['trips' => 'on', 'stock' => 'on']);
        $trip = $this->openTrip();
        $supplier = $this->in(fn () => Party::query()->create(['name' => 'Ali Fuel', 'is_supplier' => true]));
        $owed = ['account_id' => $this->account('expense.fuel')->id, 'amount' => '100', 'date' => today()->toDateString(), 'party_id' => $supplier->id];

        foreach ([null, ShopFeature::READ_ONLY] as $buying) {
            if ($buying !== null) {
                $this->features(['buying' => $buying]);
            }
            // The trip page (a request made by hand: its form always sends the account)
            $this->actingAs($this->shop)->from(route('seller.business.trips.show', $trip))->post(route('seller.business.trips.expenses', $trip), $owed)
                ->assertRedirect(route('seller.business.trips.show', $trip))
                ->assertSessionHasErrors(['trip' => 'Pick the cash or bank account it was paid from.']);
            // The service the Telegram trip expense saves through
            try {
                $this->in(fn () => app(TripService::class)->expense($trip, $this->account('expense.fuel'), 10000, today(), null, $supplier));
                $this->fail('An owed trip expense was taken while Buying is not on.');
            } catch (BooksException $e) {
                $this->assertSame('Pick the cash or bank account it was paid from.', $e->getMessage());
            }
            $this->assertSame(0, $this->in(fn () => Doc::query()->where('kind', 'purchase')->count()));
            $this->assertSame(0, $this->in(fn () => Expense::query()->count()));
        }

        // Paid from an account it is taken as before; owed, once Buying is on, it is a purchase from them
        $this->actingAs($this->shop)->post(route('seller.business.trips.expenses', $trip), $owed + ['paid_from_id' => $this->account('cash')->id])->assertSessionHasNoErrors();
        $this->features(['buying' => 'on']);
        $this->actingAs($this->shop)->post(route('seller.business.trips.expenses', $trip), $owed)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->in(fn () => Doc::query()->where('kind', 'purchase')->where('status', 'posted')->count()));
        $this->assertSame(2, $this->in(fn () => Expense::query()->where('trip_id', $trip->id)->count()));
        $this->assertBooksRight();
    }

    // final-7: Money's Undo of an open trip's expense: not for a role refused trip changes, nor while Trips is not on
    public function test_money_undo_of_a_trip_expense_follows_the_trips_rules(): void
    {
        $this->features(['trips' => 'on', 'stock' => 'on', 'money' => 'on']);
        $trip = $this->openTrip();
        $expense = fn () => $this->in(fn () => app(TripService::class)->expense($trip, $this->account('expense.fuel'), 50000, today(), $this->account('cash')));
        $plain = $this->in(fn () => app(MoneyService::class)->expense($this->account('expense.fuel'), 2000, today(), $this->account('cash')));
        $first = $expense();
        $page = route('seller.business.expenses.index');
        $undo = fn (Expense $row) => route('seller.business.expenses.void', $row->id);
        $accountant = $this->staffMember($this->shop, 'accountant');
        $manager = $this->staffMember($this->shop, 'manager');

        // The accountant opens trips read-only: no Undo on a trip's expense here either, and a hand-made one is refused
        $this->actingAs($accountant)->get($page)->assertOk()->assertDontSee($undo($first))->assertSee($undo($plain));
        $this->actingAs($accountant)->from($page)->post($undo($first))->assertRedirect($page)->assertSessionHasErrors(['expense' => 'Your role cannot change trips, so this trip expense cannot be undone.']);
        $this->assertNull($this->in(fn () => Expense::query()->findOrFail($first->id)->voided_at));
        // ...and its own expenses are still its to undo
        $this->actingAs($accountant)->from($page)->post($undo($plain))->assertSessionHasNoErrors();
        $this->assertNotNull($this->in(fn () => Expense::query()->findOrFail($plain->id)->voided_at));

        // Trips read-only (an unpaid fee) or off: nobody undoes a trip's expense from Money
        foreach ([ShopFeature::READ_ONLY, ShopFeature::OFF] as $state) {
            $this->features(['trips' => $state]);
            foreach ([$this->shop, $manager] as $user) {
                $this->actingAs($user)->get($page)->assertOk()->assertDontSee($undo($first));
                $this->actingAs($user)->from($page)->post($undo($first))->assertRedirect($page)->assertSessionHasErrors(['expense' => 'Trips are not on for your shop now, so this trip expense cannot be undone.']);
            }
            $this->assertNull($this->in(fn () => Expense::query()->findOrFail($first->id)->voided_at));
        }

        // Trips on: the owner and a manager undo it from Money as before, and the trip page's own Undo works
        $this->features(['trips' => 'on']);
        $second = $expense();
        $this->actingAs($manager)->get($page)->assertOk()->assertSee($undo($first))->assertSee($undo($second));
        $this->actingAs($manager)->from($page)->post($undo($first))->assertSessionHasNoErrors();
        $this->actingAs($this->shop)->from(route('seller.business.trips.show', $trip))->post(route('seller.business.trips.expenses.void', [$trip, $second]))->assertSessionHasNoErrors();
        $this->assertNotNull($this->in(fn () => Expense::query()->findOrFail($first->id)->voided_at));
        $this->assertNotNull($this->in(fn () => Expense::query()->findOrFail($second->id)->voided_at));
        $this->assertSame(0, $this->in(fn () => app(TripService::class)->figures($trip->refresh())['expenses']));
        $this->assertBooksRight();
    }

    // final-9: every page the accountant opens shows no form or link that its role is refused (a 403)
    public function test_the_accountants_pages_show_no_form_or_link_its_role_is_refused(): void
    {
        $r = $this->records();
        $accountant = $this->staffMember($this->shop, 'accountant');
        $variants = [
            'item' => [$r['tuna'], $r['cakes'], $r['ice']],
            'count' => [$r['posted_count'], $r['open_count']],
            'doc' => [$r['purchase'], $r['draft_purchase'], $r['sale'], $r['draft_sale'], $r['trip_sale'], $r['online_sale']],
            'party' => [$r['supplier'], $r['customer'], $r['worker'], $r['crew'], $r['opening_party']],
            'trip' => [$r['trip_open'], $r['trip_empty'], $r['trip_settled']],
            'batch' => [$r['batch']],
            'report' => ['profit', 'position', 'money', 'everything'],
        ];
        // Not pages: a file to download, a receipt photo
        $skip = ['seller.business.export', 'seller.business.expenses.receipt'];
        $seller = [];
        foreach (ShopStaffAccess::sellerRoutes() as $route) {
            $seller[(string) $route->getName()] = $route;
        }

        $refused = [];
        $opened = [];
        $followed = [];
        foreach ($seller as $name => $route) {
            if (! in_array('GET', $route->methods(), true) || ! ShopStaffAccess::allows('accountant', $name) || in_array($name, $skip, true)) {
                continue;
            }
            $sets = [[]];
            foreach ($route->parameterNames() as $param) {
                $values = $variants[$param] ?? null;
                if ($values === null) {
                    $fixture = $this->sellerRouteFixtures($this->shop, [$param])[$param];
                    $values = [$fixture instanceof \Illuminate\Database\Eloquent\Model ? $fixture->getKey() : $fixture];
                }
                $next = [];
                foreach ($sets as $set) {
                    foreach ($values as $value) {
                        $next[] = $set + [$param => $value];
                    }
                }
                $sets = $next;
            }
            foreach ($sets as $parameters) {
                $url = route($name, $parameters);
                $response = $this->actingAs($accountant)->get($url);
                if ($response->getStatusCode() !== 200 || ! str_contains((string) $response->headers->get('Content-Type'), 'html')) {
                    continue; // a draft opened on its form, a document of the other kind (404)...
                }
                $opened[] = $name;
                // A Seller Centre help guide's own text may name a page of another role (Settings → Notifications): its links are left
                $links = ! str_starts_with($name, 'seller.help.');
                foreach ($this->targets((string) $response->getContent(), $links) as [$method, $target]) {
                    $hit = $this->routeFor($target, $method);
                    // The dashboard is everyone's front door: staff are taken to their first page, never refused
                    if ($hit !== null && $hit !== 'seller.dashboard' && isset($seller[$hit]) && ! ShopStaffAccess::allows('accountant', $hit)) {
                        $refused[] = parse_url($url, PHP_URL_PATH).' → '.$method.' '.$hit;
                    } elseif ($hit !== null && $method === 'GET' && str_starts_with($hit, 'seller.business.') && ! in_array($hit, $skip, true)) {
                        $followed[$target] = parse_url($url, PHP_URL_PATH);
                    }
                }
            }
        }
        // A link the role may open does not end on a refused page either (a draft opens in a form the accountant cannot use)
        foreach ($followed as $target => $from) {
            if ($this->actingAs($accountant)->followingRedirects()->get($target)->getStatusCode() === 403) {
                $refused[] = $from.' → '.$target.' (403 after its redirect)';
            }
        }

        // The sweep reached the pages the finding named
        foreach (['seller.business.items.show', 'seller.business.counts.index', 'seller.business.counts.show', 'seller.business.purchases.show', 'seller.business.invoices.show',
            'seller.business.trips.index', 'seller.business.trips.show', 'seller.business.batches.index', 'seller.business.batches.show', 'seller.business.connections.index',
            'seller.business.inbox.index', 'seller.business.owed', 'seller.business.owe', 'seller.business.items.index', 'seller.business.money.accounts', 'seller.business.expenses.index'] as $name) {
            $this->assertContains($name, $opened, "The sweep did not open {$name}.");
        }
        $this->assertSame([], array_values(array_unique($refused)), 'The accountant is shown forms or links its role is refused.');
        $this->assertBooksRight();
    }

    // An online sale's invoice page links its order only for a role that may open orders (the sales role and the accountant may not)
    public function test_an_online_sales_order_link_shows_only_for_a_role_that_may_open_orders(): void
    {
        $this->features(['stock' => 'on', 'selling' => 'on']);
        $product = Product::factory()->create(['seller_id' => $this->shop->id, 'is_active' => true, 'stock_quantity' => 0, 'price' => 100]);
        $this->in(function () use ($product) {
            $fish = Item::query()->create(['name' => 'Reef fish', 'unit' => 'kg', 'kind' => 'goods']);
            ItemListing::query()->create(['item_id' => $fish->getKey(), 'product_id' => $product->id, 'units' => '1.000']);
            app(StockService::class)->opening($fish, 10000, 400000, today());
        });
        $order = $this->paidOrder($product->fresh(), 2);
        $doc = $this->in(fn () => Doc::query()->where('source_type', 'seller_order')->where('status', 'posted')->sole());
        $page = route('seller.business.invoices.show', $doc->id);
        $link = 'href="'.route('seller.orders.show', $order).'"';

        foreach (['owner' => $this->shop, 'manager' => $this->staffMember($this->shop, 'manager')] as $who => $user) {
            $this->actingAs($user)->get($page)->assertOk()->assertSee($link, false);
            $this->actingAs($user)->get(route('seller.orders.show', $order))->assertOk();
        }
        foreach (['sales', 'accountant'] as $role) {
            $staff = $this->staffMember($this->shop, $role);
            $response = $this->actingAs($staff)->get($page)->assertOk()->assertDontSee($link, false)->assertSee('Order '.$order->order_number);
            $this->assertSame([], $this->refusedTargets((string) $response->getContent(), $role), "The {$role} is shown a link its role is refused.");
            $this->actingAs($staff)->get(route('seller.orders.show', $order))->assertForbidden();
        }
        $this->assertBooksRight();
    }

    // Before the owner sets Business tools up, staff are told the owner must, not sent to the owner's set-up page (a 403)
    public function test_before_set_up_the_home_page_sends_only_the_owner_to_set_up(): void
    {
        $this->features(['stock' => 'on']);
        $this->in(fn () => Setting::query()->delete());
        $home = route('seller.business.home');

        $this->actingAs($this->shop)->get($home)->assertOk()->assertSee('data-business-setup-prompt', false)->assertSee(route('seller.business.setup'));
        $this->actingAs($this->shop)->get(route('seller.business.setup'))->assertOk();
        foreach (['manager', 'storekeeper', 'buyer', 'sales', 'accountant'] as $role) {
            $staff = $this->staffMember($this->shop, $role);
            $this->assertTrue(ShopStaffAccess::allows($role, 'seller.business.home'));
            $response = $this->actingAs($staff)->get($home)->assertOk()
                ->assertDontSee('data-business-setup-prompt', false)
                ->assertSee("Your shop's owner needs to set up Business tools first.");
            $this->assertSame([], $this->refusedTargets((string) $response->getContent(), $role), "The {$role} is shown a link its role is refused.");
            $this->actingAs($staff)->get(route('seller.business.setup'))->assertForbidden();
        }
    }

    /**
     * Every form (its method, with Laravel's _method) and link on a page.
     *
     * @return list<array{0: string, 1: string}>
     */
    protected function targets(string $html, bool $links = true): array
    {
        $dom = new \DOMDocument;
        libxml_use_internal_errors(true);
        $dom->loadHTML($html);
        libxml_clear_errors();
        $found = [];
        foreach ($dom->getElementsByTagName('form') as $form) {
            $method = strtoupper($form->getAttribute('method') ?: 'GET');
            foreach ($form->getElementsByTagName('input') as $input) {
                if ($input->getAttribute('name') === '_method') {
                    $method = strtoupper($input->getAttribute('value'));
                }
            }
            $found[] = [$method, $form->getAttribute('action')];
        }
        foreach ($links ? $dom->getElementsByTagName('a') : [] as $link) {
            $found[] = ['GET', $link->getAttribute('href')];
        }

        return $found;
    }

    /** The name of the app's route a URL and method lead to, if any. */
    protected function routeFor(string $url, string $method): ?string
    {
        if ($url === '' || str_starts_with($url, '#') || preg_match('/^(mailto|tel|javascript|data):/i', $url)) {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if ($host !== null && $host !== parse_url((string) config('app.url'), PHP_URL_HOST)) {
            return null;
        }
        try {
            return app('router')->getRoutes()->match(Request::create($url, $method))->getName();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * A shop with every feature on and a record of each kind: items with stock and a linked listing,
     * a posted and an open count, purchases and invoices (drafts too) with payments, an overdue
     * invoice, transfers, expenses, trips open and settled with shares owed, a batch, wages, and a
     * trade connection that sends a bill.
     *
     * @return array<string, int>
     */
    protected function records(): array
    {
        foreach (array_keys(array_diff_key((array) config('business.features'), ['people' => true])) as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        $listed = Product::factory()->create(['seller_id' => $this->shop->id, 'is_active' => true, 'stock_quantity' => 0, 'price' => 100]);
        Product::factory()->create(['seller_id' => $this->shop->id, 'is_active' => true, 'stock_quantity' => 3, 'price' => 100]);

        $r = $this->in(function () use ($listed) {
            $books = app(Books::class);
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
            $openingParty = Party::query()->create(['name' => 'Ibrahim', 'is_customer' => true]);

            $tuna = Item::query()->create(['name' => 'Skipjack', 'unit' => 'kg', 'kind' => 'goods', 'sale_price' => '30.00']);
            $loin = Item::query()->create(['name' => 'Tuna loin', 'unit' => 'kg', 'kind' => 'goods']);
            $ice = Item::query()->create(['name' => 'Block ice', 'unit' => 'kg', 'kind' => 'supply']);
            $cakes = Item::query()->create(['name' => 'Fish cakes', 'unit' => 'pack', 'kind' => 'goods']);
            $stock->opening($tuna, 100000, 200000, $day);
            ItemListing::query()->create(['item_id' => $cakes->getKey(), 'product_id' => $listed->id, 'units' => '1.000']);
            $stock->opening($cakes, 10000, 50000, $day); // 10 packs: the linked listing shows 10
            $stock->adjust($tuna, -1000, 'Dropped', $day);

            $posted = $stock->startCount($day);
            $posted->lines()->where('item_id', $tuna->getKey())->firstOrFail()->forceFill(['counted' => '98.000'])->save();
            $stock->postCount($posted);

            $purchase = $docs->purchase($supplier, $day, [['item_id' => $tuna->getKey(), 'quantity' => 10000, 'unit_price' => 2000, 'gst' => false]]);
            $draftPurchase = $docs->saveDraft('purchase', $supplier, $day, [['description' => 'Nets', 'quantity' => 1000, 'unit_price' => 5000]]);
            $payments->record($supplier, 'out', 5000, $day, $cash, 'cash', null, null, [$purchase->getKey()]);
            $sale = $docs->sale($customer, '2027-02-01', [['item_id' => $tuna->getKey(), 'quantity' => 2000, 'unit_price' => 3000]], Carbon::parse('2027-02-15'));
            $draftSale = $docs->saveDraft('sale', $customer, $day, [['description' => 'Delivery', 'quantity' => 1000, 'unit_price' => 1000]]);
            $payments->record($customer, 'in', 1000, $day, $cash, 'cash', null, null, [$sale->getKey()]);
            $books->post($day, 'Opening balance: Ibrahim', [['account' => 'receivable', 'party' => $openingParty, 'debit' => 1000], ['account' => 'owner', 'credit' => 1000]], 'opening', $openingParty->getKey());

            $money = app(MoneyService::class);
            $money->transfer('owner_in', null, $cash, 100000, $day);
            $money->transfer('transfer', $cash, $books->account('bank'), 1000, $day);
            $money->expense($fuel, 2000, $day, $cash, null, false, 'Diesel');

            $boat = Asset::query()->create(['name' => 'Dhoni Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 2, 'captain' => 2, 'crew' => 1]]);
            $tripOpen = $trips->start($boat, 'Trip 1', $day, [$crew->getKey() => 'crew']);
            $trips->output($tripOpen, $tuna, '', 5000, 50000, 'stock');
            $tripSale = $trips->output($tripOpen, null, 'Yellowfin', 1000, 60000, 'sold', $customer);
            $trips->expense($tripOpen, $fuel, 10000, $day, $cash);
            $tripEmpty = $trips->start($boat, 'Trip 2', $day, [$crew->getKey() => 'crew']);
            $tripSettled = $trips->start($boat, 'Trip 3', $day, [$crew->getKey() => 'crew']);
            $trips->output($tripSettled, $tuna, '', 2000, 40000, 'stock');
            $trips->settle($tripSettled);

            $batch = app(ProcessingService::class)->post($day, [['item' => $tuna, 'quantity' => 10000]], [['item' => $loin, 'quantity' => 6000, 'share' => null]], [], 'weight');
            app(WorkerService::class)->entry($worker, 'wage', 150000, $day);
            $payments->record($worker, 'out', 50000, $day, $cash, 'cash', null, 'Wages', [], null, 'wages_owed');

            $open = $stock->startCount($day);

            return [
                'supplier' => $supplier->getKey(), 'customer' => $customer->getKey(), 'worker' => $worker->getKey(), 'crew' => $crew->getKey(), 'opening_party' => $openingParty->getKey(),
                'tuna' => $tuna->getKey(), 'ice' => $ice->getKey(), 'cakes' => $cakes->getKey(),
                'posted_count' => $posted->getKey(), 'open_count' => $open->getKey(),
                'purchase' => $purchase->getKey(), 'draft_purchase' => $draftPurchase->getKey(), 'sale' => $sale->getKey(), 'draft_sale' => $draftSale->getKey(), 'trip_sale' => (int) $tripSale->doc_id,
                'trip_open' => $tripOpen->getKey(), 'trip_empty' => $tripEmpty->getKey(), 'trip_settled' => $tripSettled->getKey(), 'batch' => $batch->getKey(),
            ];
        });

        // A trade connection with another shop, which sends this shop a bill to confirm
        $other = $this->staffedShop('Lagoon Resort Kitchen');
        $code = BusinessContext::for($other, function () {
            Setting::query()->create(['kind' => 'shop']);
            app(Books::class)->ensureAccounts();

            return app(ConnectionService::class)->invite(Party::query()->create(['name' => $this->shop->shopName(), 'is_customer' => true]));
        });
        app(ConnectionService::class)->accept($this->shop, $code);
        BusinessContext::for($other, fn () => app(DocService::class)->sale(Party::query()->where('name', $this->shop->shopName())->firstOrFail(), today(), [['description' => 'Yellowfin', 'quantity' => 1000, 'unit_price' => 7000]]));

        // An online sale: a paid marketplace order for the linked listing
        $this->paidOrder($listed, 2);
        $r['online_sale'] = $this->in(fn () => (int) Doc::query()->where('source_type', 'seller_order')->where('status', 'posted')->sole()->getKey());

        return $r;
    }

    /** A customer's marketplace order for a listing, paid (its online sale is booked under Selling). */
    protected function paidOrder(Product $product, int $quantity): Order
    {
        $customer = User::factory()->create();
        $cart = Cart::factory()->create(['user_id' => $customer->id, 'status' => 'active']);
        CartItem::factory()->create(['cart_id' => $cart->id, 'product_id' => $product->id, 'quantity' => $quantity, 'price' => $product->price]);
        $order = app(OrderService::class)->createOrderFromCart($customer, [
            'shipping_address' => 'M. Blue House', 'shipping_city' => 'Hithadhoo', 'shipping_state' => 'Addu',
            'shipping_zip' => '19020', 'shipping_country' => 'Maldives', 'shipping_phone' => '7771234', 'payment_method' => 'bml',
        ], $cart)['order'];
        app(\App\Services\PaymentService::class)->confirm($order->fresh());

        return $order->fresh();
    }

    /**
     * The forms and links on a page that go to a Seller Centre page this role is refused.
     *
     * @return list<string>
     */
    protected function refusedTargets(string $html, string $role): array
    {
        $routes = [];
        foreach (ShopStaffAccess::sellerRoutes() as $route) {
            $routes[(string) $route->getName()] = true;
        }
        $refused = [];
        foreach ($this->targets($html) as [$method, $target]) {
            $hit = $this->routeFor($target, $method);
            if ($hit !== null && $hit !== 'seller.dashboard' && isset($routes[$hit]) && ! ShopStaffAccess::allows($role, $hit)) {
                $refused[] = $method.' '.$hit;
            }
        }

        return array_values(array_unique($refused));
    }
}
