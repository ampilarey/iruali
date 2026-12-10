<?php

namespace Tests\Feature\Business;

use App\Business\Billing\BusinessAccess;
use App\Business\Billing\ShopFeature;
use App\Business\Models\Doc;
use App\Business\Models\InboxItem;
use App\Business\Models\Item;
use App\Business\Models\ItemMap;
use App\Business\Models\Link;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\ConnectionService;
use App\Business\Services\DocService;
use App\Business\Services\PaymentService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\ShopTaxProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/**
 * Business tools → Trade connections (docs/BUSINESS_TOOLS_BUILD.md, part 12): two shops trade without
 * typing anything twice; neither reads the other's books beyond what was sent; ending a link keeps
 * each side's records; a public page shows only how many and since when.
 */
class ConnectionsTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $boat;   // Catch N Go: sells fish

    protected User $resort; // a resort kitchen with its own iruali shop: buys fish

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->boat = $this->staffedShop('Catch N Go');
        $this->resort = $this->staffedShop('Lagoon Resort Kitchen');
        foreach ([$this->boat, $this->resort] as $shop) {
            foreach (['stock', 'buying', 'selling', 'connections'] as $feature) {
                ShopFeature::updateOrCreate(['shop_id' => $shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
            }
            BusinessContext::for($shop, function () {
                Setting::query()->create(['kind' => 'shop']);
                app(Books::class)->ensureAccounts();
            });
        }
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The boat invites the resort (kept as a customer); the resort accepts on the invitation page. */
    protected function link(): Party
    {
        $customer = BusinessContext::for($this->boat, fn () => Party::query()->create(['name' => 'Lagoon Resort', 'is_customer' => true]));
        $this->actingAs($this->boat)->post(route('seller.business.connections.invite'), ['party_id' => $customer->id])->assertSessionHas('invite_url');
        $url = session('invite_url');
        $this->actingAs($this->resort)->get($url)->assertOk()->assertSee('Catch N Go wants to link your businesses');
        $code = basename((string) $url);
        $this->actingAs($this->resort)->post(route('seller.business.connections.accept', $code))->assertRedirect(route('seller.business.connections.index'));
        // Used once
        $this->actingAs($this->resort)->get($url)->assertSee('does not work any more');

        return $customer;
    }

    /** The resort's person for the boat, made when it accepted. */
    protected function boatAtResort(): Party
    {
        return BusinessContext::for($this->resort, fn () => Party::query()->where('name', 'Catch N Go')->firstOrFail());
    }

    /** @param list<array<string, mixed>>|null $lines */
    protected function invoice(Party $customer, int $price = 50000, ?array $lines = null): Doc
    {
        return BusinessContext::for($this->boat, fn () => app(DocService::class)->sale($customer, today(), $lines ?? [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => $price]]));
    }

    protected function inboxFor(User $shop, string $kind, int $sourceId): InboxItem
    {
        return BusinessContext::for($shop, fn () => InboxItem::query()->where('kind', $kind)->where('source_id', $sourceId)->sole());
    }

    protected function bank(User $shop): int
    {
        return BusinessContext::for($shop, fn () => app(Books::class)->account('bank')->id);
    }

    protected function assertBooksAgree(): void
    {
        foreach ([$this->boat, $this->resort] as $shop) {
            $this->assertSame([], BusinessContext::for($shop, fn () => app(BooksCheck::class)->problems()));
        }
    }

    public function test_a_voided_invoice_or_payment_is_withdrawn_from_the_other_side(): void
    {
        $customer = $this->link();
        $supplier = $this->boatAtResort();

        // Voided before the resort confirmed it: it can no longer be confirmed or questioned
        $wrong = $this->invoice($customer);
        BusinessContext::for($this->boat, fn () => app(DocService::class)->void($wrong, 'Wrong customer'));
        $bill = $this->inboxFor($this->resort, 'bill', $wrong->id);
        $this->assertSame('withdrawn', $bill->status);
        $this->actingAs($this->resort)->get(route('seller.business.inbox.index'))->assertOk()
            ->assertSee('Cancelled by Catch N Go')->assertDontSee('Confirm: add it as my purchase');
        $this->actingAs($this->resort)->post(route('seller.business.inbox.confirm', $bill->id))->assertSessionHasErrors('inbox');
        $this->actingAs($this->resort)->post(route('seller.business.inbox.question', $bill->id), ['note' => 'Why?'])->assertSessionHasErrors('inbox');
        $this->assertSame(0, BusinessContext::for($this->resort, fn () => Doc::query()->count()));

        // The same for a payment
        $paid = BusinessContext::for($this->resort, function () use ($supplier) {
            $payment = app(PaymentService::class)->record($supplier, 'out', 20000, today(), app(Books::class)->account('bank'));
            app(PaymentService::class)->void($payment);

            return $payment;
        });
        $item = $this->inboxFor($this->boat, 'payment', $paid->id);
        $this->assertSame('withdrawn', $item->status);
        $this->actingAs($this->boat)->post(route('seller.business.inbox.confirm', $item->id), ['account_id' => $this->bank($this->boat)])->assertSessionHasErrors('inbox');
        $this->assertSame(0, BusinessContext::for($this->boat, fn () => Payment::query()->count()));

        // Confirming checks for itself that what was sent is still posted
        $other = $this->invoice($customer, 40000);
        BusinessContext::for($this->boat, fn () => app(DocService::class)->void($other, 'Typo'));
        BusinessContext::for($this->resort, fn () => InboxItem::query()->where('source_id', $other->id)->update(['status' => 'waiting', 'withdrawn_at' => null]));
        $this->assertThrows(fn () => BusinessContext::for($this->resort, fn () => app(ConnectionService::class)->confirmBill($this->inboxFor($this->resort, 'bill', $other->id))), \App\Business\Services\BooksException::class);
        $this->assertSame(0, BusinessContext::for($this->resort, fn () => Doc::query()->count()));

        // Voided after the resort confirmed it: the resort's purchase stays as it is, and the resort is told
        $late = $this->invoice($customer, 30000);
        $purchase = BusinessContext::for($this->resort, fn () => app(ConnectionService::class)->confirmBill($this->inboxFor($this->resort, 'bill', $late->id)));
        BusinessContext::for($this->boat, fn () => app(DocService::class)->void($late, 'Price was wrong'));
        $lateBill = $this->inboxFor($this->resort, 'bill', $late->id);
        $this->assertSame('confirmed', $lateBill->status);
        $this->assertNotNull($lateBill->withdrawn_at);
        $this->assertSame('posted', BusinessContext::for($this->resort, fn () => $purchase->refresh()->status));
        $this->actingAs($this->resort)->get(route('seller.business.inbox.index'))->assertOk()
            ->assertSee('Catch N Go cancelled this after you confirmed it. Void your purchase '.$purchase->number.' too.');
        $this->assertBooksAgree();

        // The resort does as it is told: the note goes, and the cancelled bill is no longer a difference
        BusinessContext::for($this->resort, fn () => app(DocService::class)->void($purchase->refresh(), 'Cancelled by Catch N Go'));
        $this->actingAs($this->resort)->get(route('seller.business.inbox.index'))->assertOk()
            ->assertDontSee('Void your purchase '.$purchase->number.' too.');
        $this->actingAs($this->resort)->get(route('seller.business.connections.index'))->assertOk()
            ->assertDontSee('They cancelled it after you confirmed it');
        $this->actingAs($this->boat)->get(route('seller.business.connections.index'))->assertOk()
            ->assertDontSee('You cancelled it after they confirmed it');
        $this->assertBooksAgree();
    }

    public function test_a_gst_bill_totals_the_same_for_a_registered_or_an_unregistered_buyer(): void
    {
        ShopTaxProfile::create(['user_id' => $this->boat->id, 'gst_registered' => true, 'tin' => '1012345GST501', 'registered_name' => 'Catch N Go']);
        $customer = $this->link();
        $supplier = $this->boatAtResort();
        $tuna = BusinessContext::for($this->resort, fn () => Item::query()->create(['name' => 'Tuna loin', 'unit' => 'kg', 'kind' => 'raw']));
        // 1,000.00 + 80.00 GST; 7 kg x 3.33 = 23.31 + 1.86 GST; 3 kg x 10.00 = 30.00 without GST
        $lines = [
            ['description' => 'Yellowfin', 'quantity' => 1000, 'unit_price' => 100000, 'gst' => true],
            ['description' => 'Bait', 'quantity' => 7000, 'unit_price' => 333, 'gst' => true],
            ['description' => 'Ice', 'quantity' => 3000, 'unit_price' => 1000, 'gst' => false],
        ];
        $first = $this->invoice($customer, 0, $lines);
        $this->assertSame([105331, 8186, 113517], [Num::toInt((string) $first->subtotal, Num::MONEY), Num::toInt((string) $first->gst, Num::MONEY), $first->totalLaari()]);

        // The resort is not GST-registered: the GST is part of what it cost, to the laari
        $this->actingAs($this->resort)->post(route('seller.business.inbox.confirm', $this->inboxFor($this->resort, 'bill', $first->id)->id), ['items' => [0 => $tuna->id]])->assertSessionHasNoErrors();
        BusinessContext::for($this->resort, function () use ($supplier, $tuna) {
            $purchase = Doc::query()->where('kind', 'purchase')->sole();
            $this->assertSame(113517, $purchase->totalLaari());
            $this->assertSame(0, Num::toInt((string) $purchase->gst, Num::MONEY));
            $this->assertSame(-113517, app(Books::class)->partyBalance($supplier));
            // Prices are whole laari: what the last line's 3 kg cannot take goes on a line of its own
            $this->assertSame([108000, 2513, 3003, 1], $purchase->lines()->orderBy('sort')->get()->map(fn ($l) => Num::toInt((string) $l->line_total, Num::MONEY))->all());
            // The fish came in at what it really cost: its price and its GST
            $this->assertSame(108000, Num::toInt((string) $tuna->refresh()->stock_value, Num::MONEY));
        });

        // Now registered as well: the GST is split out as before, and the total is still the same
        ShopTaxProfile::create(['user_id' => $this->resort->id, 'gst_registered' => true, 'tin' => '1023456GST501', 'registered_name' => 'Lagoon Resort Kitchen']);
        $second = $this->invoice($customer, 0, $lines);
        BusinessContext::for($this->resort, fn () => app(ConnectionService::class)->confirmBill($this->inboxFor($this->resort, 'bill', $second->id)));
        BusinessContext::for($this->resort, function () use ($second) {
            $purchase = Doc::query()->where('kind', 'purchase')->where('supplier_ref', $second->number)->sole();
            $this->assertSame([105331, 8186, 113517], [Num::toInt((string) $purchase->subtotal, Num::MONEY), Num::toInt((string) $purchase->gst, Num::MONEY), $purchase->totalLaari()]);
        });
        $boatLink = BusinessContext::for($this->boat, fn () => Link::query()->sole());
        $this->assertSame(0, BusinessContext::for($this->boat, fn () => app(ConnectionService::class)->balances($boatLink))['difference']);
        $this->assertBooksAgree();
    }

    public function test_a_confirmed_item_cannot_be_questioned_or_confirmed_again(): void
    {
        $customer = $this->link();
        $invoice = $this->invoice($customer);
        $bill = $this->inboxFor($this->resort, 'bill', $invoice->id);

        // A question while it waits; the thread may settle it, and it can still be confirmed once
        $this->actingAs($this->resort)->post(route('seller.business.inbox.question', $bill->id), ['note' => 'Was it 10 kg?'])->assertRedirect();
        $this->assertSame('questioned', $bill->refresh()->status);
        $this->actingAs($this->resort)->post(route('seller.business.inbox.question', $bill->id), ['note' => 'Again'])->assertSessionHasErrors('inbox');
        $this->actingAs($this->resort)->post(route('seller.business.inbox.confirm', $bill->id))->assertSessionHasNoErrors();
        $this->actingAs($this->resort)->post(route('seller.business.inbox.question', $bill->id), ['note' => 'oops'])->assertSessionHasErrors('inbox');
        $this->assertSame('confirmed', $bill->refresh()->status);
        $this->actingAs($this->resort)->post(route('seller.business.inbox.confirm', $bill->id))->assertSessionHasErrors('inbox');
        $this->assertSame(1, BusinessContext::for($this->resort, fn () => Doc::query()->where('kind', 'purchase')->count()));
        $this->assertSame(-50000, BusinessContext::for($this->resort, fn () => app(Books::class)->partyBalance($this->boatAtResort())));

        // The same for a payment
        $paid = BusinessContext::for($this->resort, fn () => app(PaymentService::class)->record($this->boatAtResort(), 'out', 20000, today(), app(Books::class)->account('bank')));
        $item = $this->inboxFor($this->boat, 'payment', $paid->id);
        $this->actingAs($this->boat)->post(route('seller.business.inbox.confirm', $item->id), ['account_id' => $this->bank($this->boat)])->assertSessionHasNoErrors();
        $this->actingAs($this->boat)->post(route('seller.business.inbox.question', $item->id), ['note' => 'oops'])->assertSessionHasErrors('inbox');
        $this->actingAs($this->boat)->post(route('seller.business.inbox.confirm', $item->id), ['account_id' => $this->bank($this->boat)])->assertSessionHasErrors('inbox');
        $this->assertSame(1, BusinessContext::for($this->boat, fn () => Payment::query()->count()));

        // Questions have a counter of their own
        $this->assertTrue(collect(app('router')->getRoutes()->getByName('seller.business.inbox.question')->gatherMiddleware())->contains(fn ($m) => is_string($m) && preg_match('/^throttle:\d+,\d+,seller\.business\.inbox\.question$/', $m) === 1));
        $this->assertBooksAgree();
    }

    public function test_an_invited_shop_without_business_tools_can_accept(): void
    {
        // A shop that has never used Business tools: no feature, no set-up
        $cafe = $this->staffedShop('Island Cafe');
        $customer = BusinessContext::for($this->boat, fn () => Party::query()->create(['name' => 'Island Cafe', 'is_customer' => true]));
        $this->actingAs($this->boat)->post(route('seller.business.connections.invite'), ['party_id' => $customer->id]);
        $url = (string) session('invite_url');
        $this->actingAs($cafe)->get($url)->assertOk()->assertSee('Link our businesses')->assertSee('name="kind"', false);
        $this->actingAs($cafe)->post(route('seller.business.connections.accept', basename($url)), ['kind' => 'food'])->assertRedirect(route('seller.business.connections.index'));

        // Trade connections are free: switched on for it, with no price
        $this->assertTrue(BusinessAccess::on($cafe, 'connections'));
        $row = ShopFeature::query()->where('shop_id', $cafe->id)->where('feature', 'connections')->sole();
        $this->assertFalse($row->charged());
        $this->assertSame('food', BusinessContext::for($cafe, fn () => Setting::current()?->kind));
        $this->assertSame('linked', BusinessContext::for($cafe, fn () => Link::query()->sole()->status));
        $this->actingAs($cafe)->get(route('seller.business.connections.index'))->assertOk()->assertSee('Catch N Go');

        // A shop whose trade connections iruali switched off is told so, not shown a 404
        $closed = $this->staffedShop('Closed Kitchen');
        $row = ShopFeature::query()->create(['shop_id' => $closed->id, 'feature' => 'connections', 'state' => 'off']);
        $row->forceFill(['changed_by' => $this->boat->id])->save();
        $other = BusinessContext::for($this->boat, fn () => Party::query()->create(['name' => 'Closed Kitchen', 'is_customer' => true]));
        $this->actingAs($this->boat)->post(route('seller.business.connections.invite'), ['party_id' => $other->id]);
        $this->actingAs($closed)->post(route('seller.business.connections.accept', basename((string) session('invite_url'))), ['kind' => 'food'])->assertSessionHasErrors('link');
        $this->assertFalse(BusinessAccess::readable($closed, 'connections'));
        $this->assertSame(0, BusinessContext::for($closed, fn () => Link::query()->count()));
    }

    public function test_only_one_link_between_the_same_two_shops(): void
    {
        $this->link();
        // The resort invites the boat again, through another person
        $again = BusinessContext::for($this->resort, fn () => Party::query()->create(['name' => 'Catch N Go (boat)', 'is_supplier' => true]));
        $this->actingAs($this->resort)->post(route('seller.business.connections.invite'), ['party_id' => $again->id]);
        $code = basename((string) session('invite_url'));
        $this->actingAs($this->boat)->post(route('seller.business.connections.accept', $code))->assertSessionHasErrors('link');
        foreach ([$this->boat, $this->resort] as $shop) {
            $this->assertSame(1, BusinessContext::for($shop, fn () => Link::query()->where('status', 'linked')->count()));
        }

        // Once the link is ended, a new one can be made
        $boatLink = BusinessContext::for($this->boat, fn () => Link::query()->where('status', 'linked')->sole());
        $this->actingAs($this->boat)->post(route('seller.business.connections.end', $boatLink->id));
        $this->actingAs($this->boat)->post(route('seller.business.connections.accept', $code))->assertSessionHasNoErrors()->assertRedirect(route('seller.business.connections.index'));
        foreach ([$this->boat, $this->resort] as $shop) {
            $this->assertSame(1, BusinessContext::for($shop, fn () => Link::query()->where('status', 'linked')->count()));
        }
        $this->assertSame($again->id, BusinessContext::for($this->resort, fn () => Link::query()->where('status', 'linked')->sole()->party_id));
        $this->assertSame(1, \App\Support\BusinessInvites::badge($this->boat->id)['count']);
    }

    public function test_the_acceptor_picks_its_own_person_for_the_inviter(): void
    {
        // The resort already keeps the boat, as a customer only (it once sold the boat ice)
        $kept = BusinessContext::for($this->resort, fn () => Party::query()->create(['name' => 'Catch N Go', 'is_customer' => true]));
        $customer = BusinessContext::for($this->boat, fn () => Party::query()->create(['name' => 'Lagoon Resort', 'is_customer' => true]));
        $this->actingAs($this->boat)->post(route('seller.business.connections.invite'), ['party_id' => $customer->id]);
        $url = (string) session('invite_url');
        $this->actingAs($this->resort)->get($url)->assertOk()->assertSee('name="party_id"', false)->assertSee('<option value="'.$kept->id.'" selected>', false);
        $this->actingAs($this->resort)->post(route('seller.business.connections.accept', basename($url)), ['party_id' => $kept->id])->assertSessionHasNoErrors();
        BusinessContext::for($this->resort, function () use ($kept) {
            $this->assertSame($kept->id, Link::query()->sole()->party_id);
            $this->assertTrue($kept->refresh()->is_supplier); // the boat sells to it now
            $this->assertTrue($kept->is_customer);
            $this->assertSame(1, Party::query()->count());
        });
        // Bills land on that person
        $invoice = $this->invoice($customer);
        BusinessContext::for($this->resort, fn () => app(ConnectionService::class)->confirmBill($this->inboxFor($this->resort, 'bill', $invoice->id)));
        $this->assertSame(-50000, BusinessContext::for($this->resort, fn () => app(Books::class)->partyBalance($kept)));

        // A person already linked to another business cannot be picked
        $kiosk = $this->staffedShop('Harbour Kiosk');
        ShopFeature::updateOrCreate(['shop_id' => $kiosk->id, 'feature' => 'connections'], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        BusinessContext::for($kiosk, fn () => Setting::query()->create(['kind' => 'shop']));
        $invited = BusinessContext::for($kiosk, fn () => Party::query()->create(['name' => 'Lagoon Resort', 'is_customer' => true]));
        $this->actingAs($kiosk)->post(route('seller.business.connections.invite'), ['party_id' => $invited->id]);
        $this->actingAs($this->resort)->post(route('seller.business.connections.accept', basename((string) session('invite_url'))), ['party_id' => $kept->id])->assertSessionHasErrors('link');
        $this->assertSame(1, BusinessContext::for($this->resort, fn () => Link::query()->count()));
        $this->assertBooksAgree();
    }

    public function test_the_connection_page_lists_what_makes_up_the_difference(): void
    {
        $customer = $this->link();
        $first = $this->invoice($customer, 50000);
        BusinessContext::for($this->resort, fn () => app(ConnectionService::class)->confirmBill($this->inboxFor($this->resort, 'bill', $first->id)));
        $second = $this->invoice($customer, 30000);
        BusinessContext::for($this->resort, fn () => app(ConnectionService::class)->question($this->inboxFor($this->resort, 'bill', $second->id), 'Only 2 boxes came'));
        BusinessContext::for($this->resort, fn () => app(PaymentService::class)->record($this->boatAtResort(), 'out', 20000, today(), app(Books::class)->account('bank')));

        // The resort: -300 by its books, -800 by the boat's; the questioned bill and the payment the boat has not confirmed
        $page = $this->actingAs($this->resort)->get(route('seller.business.connections.index'))->assertOk()->assertSee('data-difference="50000"', false);
        $page->assertSee('Their bill '.$second->number)->assertSee('You questioned it')->assertSee('Your payment of MVR 200.00')->assertSee('Waiting for them to confirm');
        $page->assertSee('data-differs-rest="0"', false);
        // The boat sees the same two from its side, including that the resort questioned its invoice
        $this->actingAs($this->boat)->get(route('seller.business.connections.index'))->assertOk()->assertSee('data-difference="50000"', false)
            ->assertSee('Your invoice '.$second->number)->assertSee('They questioned it')->assertSee('Their payment of MVR 200.00')->assertSee('In your inbox')
            ->assertSee('data-differs-rest="0"', false);
        $this->assertBooksAgree();
    }

    public function test_the_inbox_shows_the_remembered_item_and_words_only_can_still_be_chosen(): void
    {
        $customer = $this->link();
        $tuna = BusinessContext::for($this->resort, fn () => Item::query()->create(['name' => 'Tuna loin', 'unit' => 'kg', 'kind' => 'raw']));
        $first = $this->invoice($customer);
        $this->actingAs($this->resort)->post(route('seller.business.inbox.confirm', $this->inboxFor($this->resort, 'bill', $first->id)->id), ['items' => [0 => $tuna->id]])->assertSessionHasNoErrors();

        // The next bill for the same fish shows the match already picked
        $second = $this->invoice($customer, 20000);
        $this->actingAs($this->resort)->get(route('seller.business.inbox.index'))->assertOk()->assertSee('<option value="'.$tuna->id.'" selected>', false);
        // Picking "words only" this time is kept, and remembered
        $this->actingAs($this->resort)->post(route('seller.business.inbox.confirm', $this->inboxFor($this->resort, 'bill', $second->id)->id), ['items' => [0 => '']])->assertSessionHasNoErrors();
        BusinessContext::for($this->resort, function () use ($second) {
            $purchase = Doc::query()->where('supplier_ref', $second->number)->sole();
            $this->assertNull($purchase->lines()->sole()->item_id);
            $this->assertSame(0, ItemMap::query()->count());
        });
        $this->assertBooksAgree();
    }

    public function test_a_payment_already_typed_in_is_not_recorded_twice_by_mistake(): void
    {
        $customer = $this->link();
        // The boat typed in the resort's transfer itself; then the resort records it too
        $own = BusinessContext::for($this->boat, fn () => app(PaymentService::class)->record($customer, 'in', 20000, today()->subDay(), app(Books::class)->account('bank'), 'transfer', 'BML-1'));
        $theirs = BusinessContext::for($this->resort, fn () => app(PaymentService::class)->record($this->boatAtResort(), 'out', 20000, today(), app(Books::class)->account('bank'), 'transfer', 'BML-1'));
        $item = $this->inboxFor($this->boat, 'payment', $theirs->id);

        $this->actingAs($this->boat)->get(route('seller.business.inbox.index'))->assertOk()->assertSee('You already have a payment of MVR 200.00')->assertSee('name="again"', false);
        // Without the tick: refused
        $this->actingAs($this->boat)->post(route('seller.business.inbox.confirm', $item->id), ['account_id' => $this->bank($this->boat)])->assertSessionHasErrors('inbox');
        $this->assertSame(1, BusinessContext::for($this->boat, fn () => Payment::query()->count()));
        // "It is that one": confirmed, nothing new recorded
        $this->actingAs($this->boat)->post(route('seller.business.inbox.confirm', $item->id), ['existing_id' => $own->id])->assertSessionHasNoErrors();
        $this->assertSame(['confirmed', $own->id], [$item->refresh()->status, (int) $item->result_id]);
        $this->assertSame(1, BusinessContext::for($this->boat, fn () => Payment::query()->count()));

        // With the tick, a second one is recorded on purpose
        $next = BusinessContext::for($this->resort, fn () => app(PaymentService::class)->record($this->boatAtResort(), 'out', 20000, today(), app(Books::class)->account('bank')));
        $this->actingAs($this->boat)->post(route('seller.business.inbox.confirm', $this->inboxFor($this->boat, 'payment', $next->id)->id), ['account_id' => $this->bank($this->boat), 'again' => '1'])->assertSessionHasNoErrors();
        $this->assertSame(2, BusinessContext::for($this->boat, fn () => Payment::query()->whereNull('voided_at')->count()));
        $this->assertBooksAgree();
    }

    public function test_confirming_needs_the_feature_it_writes_to_and_only_the_shops_own_items(): void
    {
        $customer = $this->link();
        // The boat's selling is read-only (an unpaid fee): a payment the resort made cannot be added through the inbox
        ShopFeature::query()->where('shop_id', $this->boat->id)->where('feature', 'selling')->update(['state' => 'read_only']);
        $paid = BusinessContext::for($this->resort, fn () => app(PaymentService::class)->record($this->boatAtResort(), 'out', 20000, today(), app(Books::class)->account('bank')));
        $item = $this->inboxFor($this->boat, 'payment', $paid->id);
        $this->actingAs($this->boat)->post(route('seller.business.inbox.confirm', $item->id), ['account_id' => $this->bank($this->boat)])->assertSessionHasErrors('inbox');
        $this->assertSame('waiting', $item->refresh()->status);
        $this->assertSame(0, BusinessContext::for($this->boat, fn () => Payment::query()->count()));

        // Another shop's item id in the form is refused, not quietly turned into words only
        ShopFeature::query()->where('shop_id', $this->boat->id)->where('feature', 'selling')->update(['state' => 'on']);
        $boatsItem = BusinessContext::for($this->boat, fn () => Item::query()->create(['name' => 'Boat ice', 'unit' => 'kg', 'kind' => 'raw']));
        $invoice = $this->invoice($customer);
        $bill = $this->inboxFor($this->resort, 'bill', $invoice->id);
        $this->actingAs($this->resort)->post(route('seller.business.inbox.confirm', $bill->id), ['items' => [0 => $boatsItem->id]])->assertSessionHasErrors('inbox');
        $this->assertSame('waiting', $bill->refresh()->status);
        $this->assertSame(0, BusinessContext::for($this->resort, fn () => Doc::query()->count()));
        $this->assertBooksAgree();
    }

    public function test_the_accountant_reads_connections_and_the_inbox(): void
    {
        $customer = $this->link();
        $invoice = $this->invoice($customer);
        $bill = $this->inboxFor($this->resort, 'bill', $invoice->id);
        $accountant = $this->staffMember($this->resort, 'accountant');
        $this->actingAs($accountant)->get(route('seller.business.connections.index'))->assertOk();
        $this->actingAs($accountant)->get(route('seller.business.inbox.index'))->assertOk()->assertSee('Bill from Catch N Go');
        $this->actingAs($accountant)->post(route('seller.business.inbox.confirm', $bill->id))->assertForbidden();
        $this->assertSame('waiting', $bill->refresh()->status);
        $this->assertBooksAgree();
    }

    public function test_two_shops_trade_without_typing_anything_twice(): void
    {
        $customer = $this->link();
        $boatsSupplier = BusinessContext::for($this->resort, fn () => Party::query()->where('name', 'Catch N Go')->firstOrFail());
        $this->assertTrue($boatsSupplier->is_supplier);

        // The boat invoices the resort: it arrives as a bill
        $invoice = BusinessContext::for($this->boat, fn () => app(DocService::class)->sale($customer, today(), [['description' => 'Yellowfin loin', 'quantity' => 20000, 'unit_price' => 9500]]));
        $bill = BusinessContext::for($this->resort, fn () => InboxItem::query()->sole());
        $this->assertSame('bill', $bill->kind);
        $this->assertSame($invoice->number, $bill->payload['number']);
        $tuna = BusinessContext::for($this->resort, fn () => Item::query()->create(['name' => 'Tuna loin', 'unit' => 'kg', 'kind' => 'raw']));

        $this->actingAs($this->resort)->get(route('seller.business.inbox.index'))->assertOk()->assertSee('Bill from Catch N Go')->assertSee('MVR 1,900.00');
        $this->actingAs($this->resort)->post(route('seller.business.inbox.confirm', $bill->id), ['items' => [0 => $tuna->id]])->assertSessionHasNoErrors();
        BusinessContext::for($this->resort, function () use ($tuna, $boatsSupplier, $invoice) {
            $purchase = Doc::query()->where('kind', 'purchase')->sole();
            $this->assertSame(190000, $purchase->totalLaari());
            $this->assertSame($invoice->number, $purchase->supplier_ref);
            $this->assertSame(20000, Num::toInt((string) $tuna->refresh()->stock_qty, Num::QUANTITY));
            $this->assertSame(-190000, app(Books::class)->partyBalance($boatsSupplier));
            $this->assertSame(1, ItemMap::query()->count()); // remembered for the next bill
        });

        // The resort pays; the boat is asked to confirm it, and does
        BusinessContext::for($this->resort, fn () => app(PaymentService::class)->record($boatsSupplier, 'out', 100000, today(), app(Books::class)->account('bank'), 'transfer', 'TRF-9'));
        $payment = BusinessContext::for($this->boat, fn () => InboxItem::query()->where('kind', 'payment')->sole());
        $bank = BusinessContext::for($this->boat, fn () => app(Books::class)->account('bank')->id);
        $this->actingAs($this->boat)->post(route('seller.business.inbox.confirm', $payment->id), ['account_id' => $bank])->assertSessionHasNoErrors();
        $this->assertSame(90000, BusinessContext::for($this->boat, fn () => app(Books::class)->partyBalance($customer)));
        // Confirming made no inbox item back the other way
        $this->assertSame(1, BusinessContext::for($this->resort, fn () => InboxItem::query()->count()));

        // Both balances agree, seen from each side
        $boatLink = BusinessContext::for($this->boat, fn () => Link::query()->sole());
        $this->assertSame(['mine' => 90000, 'theirs' => 90000, 'difference' => 0], BusinessContext::for($this->boat, fn () => app(ConnectionService::class)->balances($boatLink)));
        $this->actingAs($this->resort)->get(route('seller.business.connections.index'))->assertOk()->assertSee('data-difference="0"', false);

        // The next bill uses the remembered item without asking
        BusinessContext::for($this->boat, fn () => app(DocService::class)->sale($customer, today(), [['description' => 'Yellowfin loin', 'quantity' => 5000, 'unit_price' => 9500]]));
        BusinessContext::for($this->resort, fn () => app(ConnectionService::class)->confirmBill(InboxItem::query()->where('kind', 'bill')->where('status', 'waiting')->sole()));
        $this->assertSame(25000, BusinessContext::for($this->resort, fn () => Num::toInt((string) $tuna->refresh()->stock_qty, Num::QUANTITY)));
        foreach ([$this->boat, $this->resort] as $shop) {
            $this->assertSame([], BusinessContext::for($shop, fn () => app(BooksCheck::class)->problems()));
        }
    }

    public function test_neither_reads_the_others_books_and_ending_keeps_each_sides_records(): void
    {
        $customer = $this->link();
        $invoice = BusinessContext::for($this->boat, fn () => app(DocService::class)->sale($customer, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 50000]]));
        $this->actingAs($this->resort)->get(route('seller.business.invoices.show', $invoice->id))->assertNotFound();
        $this->actingAs($this->resort)->get(route('seller.business.people.show', $customer->id))->assertNotFound();
        $boatLink = BusinessContext::for($this->boat, fn () => Link::query()->sole());
        $this->actingAs($this->resort)->post(route('seller.business.connections.end', $boatLink->id))->assertNotFound();
        $bill = BusinessContext::for($this->resort, fn () => InboxItem::query()->sole());
        $this->actingAs($this->boat)->post(route('seller.business.inbox.confirm', $bill->id))->assertNotFound();

        $this->actingAs($this->boat)->post(route('seller.business.connections.end', $boatLink->id))->assertSessionHasNoErrors();
        $this->assertSame('ended', BusinessContext::for($this->resort, fn () => Link::query()->sole()->status));
        $this->assertSame(50000, BusinessContext::for($this->boat, fn () => app(Books::class)->partyBalance($customer)));
        // A bill already sent can still be confirmed into the resort's own books
        BusinessContext::for($this->resort, fn () => app(ConnectionService::class)->confirmBill($bill->refresh()));
        // Nothing new is sent once ended
        BusinessContext::for($this->boat, fn () => app(DocService::class)->sale($customer, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 100]]));
        $this->assertSame(1, BusinessContext::for($this->resort, fn () => InboxItem::query()->count()));
        $this->assertBooksAgree();
    }

    public function test_a_question_and_the_public_mark_shows_only_how_many(): void
    {
        $customer = $this->link();
        BusinessContext::for($this->boat, fn () => app(DocService::class)->sale($customer, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 77700]]));
        $bill = BusinessContext::for($this->resort, fn () => InboxItem::query()->sole());
        $this->actingAs($this->resort)->post(route('seller.business.inbox.question', $bill->id), ['note' => 'We got 9 kg, not 10'])->assertRedirect();
        $this->assertSame('questioned', $bill->refresh()->status);
        // A message thread with the shop that sent it, which the boat answers from its messages
        $conversation = \App\Models\Conversation::query()->where('kind', 'trade')->sole();
        $this->assertSame($this->resort->id, $conversation->customer_id);
        $this->assertSame($this->boat->id, $conversation->seller_id);
        $this->actingAs($this->boat)->get(route('seller.messages.show', $conversation))->assertOk()->assertSee('We got 9 kg, not 10');
        $this->actingAs($this->resort)->get(route('messages.show', $conversation))->assertOk();

        $page = $this->get(route('sellers.show', $this->boat))->assertOk()->assertSee('data-trades-badge', false)->assertSee('Trades on iruali with 1 business since Mar 2027');
        $page->assertDontSee('777.00')->assertDontSee('Lagoon Resort Kitchen');
        $this->assertBooksAgree();
    }

    public function test_an_invitation_goes_by_sms(): void
    {
        config(['sms.driver' => 'log']);
        $customer = BusinessContext::for($this->boat, fn () => Party::query()->create(['name' => 'Lagoon Resort', 'is_customer' => true]));
        $this->actingAs($this->boat)->post(route('seller.business.connections.invite'), ['party_id' => $customer->id, 'phone' => '7781234'])->assertSessionHas('success', 'Invitation sent by SMS.');
        $sms = \App\Models\SmsMessage::query()->sole();
        $this->assertStringContainsString('Catch N Go invites you to link your businesses on iruali: http', $sms->message);
        $this->assertStringContainsString((string) session('invite_url'), $sms->message);
    }
}
