<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Doc;
use App\Business\Models\InboxItem;
use App\Business\Models\Item;
use App\Business\Models\ItemMap;
use App\Business\Models\Link;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\ConnectionService;
use App\Business\Services\DocService;
use App\Business\Services\PaymentService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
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
