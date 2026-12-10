<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Doc;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\DocService;
use App\Business\Services\PaymentService;
use App\Business\Services\WorkerService;
use App\Business\Support\BusinessContext;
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
 * A person in a shop's books linked to their own iruali account: a worker sees their wages and shares
 * (My Account, Telegram /mypay), a customer without a shop sees the bills sent to them and confirms or
 * questions each; nobody sees anything that is not about them.
 */
class AccountLinksTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected User $person;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        Notification::fake();
        $this->shop = $this->staffedShop('Catch N Go');
        $this->person = User::factory()->create(['name' => 'Hassan Ali']);
        foreach (['selling', 'staff'] as $feature) {
            ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => $feature, 'state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::for($this->shop, function () {
            Setting::query()->create(['kind' => 'fishing']);
            app(Books::class)->ensureAccounts();
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function linkFor(Party $party): void
    {
        $this->actingAs($this->shop)->post(route('seller.business.people.account-link', $party->id))->assertSessionHas('account_link');
        $url = (string) session('account_link');
        $this->actingAs($this->person)->get($url)->assertOk()->assertSee('Catch N Go keeps you in its records as '.$party->name);
        $this->actingAs($this->person)->post($url)->assertRedirect(route('account.business'));
    }

    public function test_a_worker_sees_their_pay_on_the_website_and_telegram(): void
    {
        $worker = BusinessContext::for($this->shop, fn () => Party::query()->create(['name' => 'Hassan', 'is_worker' => true]));
        BusinessContext::for($this->shop, fn () => app(WorkerService::class)->entry($worker, 'wage', 250000, today()));
        $this->linkFor($worker);
        $this->actingAs($this->person)->get(route('account.business'))->assertOk()->assertSee('Catch N Go')->assertSee('Wages owed to you: MVR 2,500.00');

        config(['services.telegram.bot_token' => '123:abc']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 1]]));
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $this->person->id, 'scope' => TelegramLink::CUSTOMER, 'chat_id' => '900', 'chat_type' => 'private', 'active' => true])->save();
        app(TelegramInbox::class)->receive(['update_id' => 1, 'message' => ['text' => '💼 My pay', 'chat' => ['id' => 900, 'type' => 'private'], 'from' => ['id' => 900]]]);
        $this->assertTrue(Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && str_contains((string) $r['text'], '• Catch N Go: wages owed MVR 2,500.00, shares owed MVR 0.00'))->isNotEmpty());
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(\App\Business\Services\BooksCheck::class)->problems()));
    }

    public function test_a_customer_without_a_shop_confirms_or_questions_their_bills(): void
    {
        $customer = BusinessContext::for($this->shop, fn () => Party::query()->create(['name' => 'Hassan Ali', 'is_customer' => true]));
        $other = BusinessContext::for($this->shop, fn () => Party::query()->create(['name' => 'Someone Else', 'is_customer' => true]));
        [$mine, $theirs] = BusinessContext::for($this->shop, fn () => [
            app(DocService::class)->sale($customer, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 30000]]),
            app(DocService::class)->sale($other, today(), [['description' => 'Secret fish', 'quantity' => 1000, 'unit_price' => 99900]]),
        ]);
        $this->linkFor($customer);
        $this->actingAs($this->person)->get(route('account.business'))->assertOk()->assertSee($mine->number)->assertSee('You owe MVR 300.00')->assertDontSee('999.00');
        $this->actingAs($this->person)->post(route('account.business.answer', [$this->shop->id, $mine->id]), ['status' => 'questioned', 'note' => 'It was 9 kg'])->assertSessionHas('success');
        $this->assertSame('questioned', BusinessContext::for($this->shop, fn () => Doc::query()->find($mine->id)->customer_status));
        $thread = \App\Models\Conversation::query()->where('kind', 'trade')->sole();
        $this->assertSame([$this->person->id, $this->shop->id, $mine->number], [$thread->customer_id, $thread->seller_id, $thread->subject]);
        $this->actingAs($this->shop)->get(route('seller.messages.show', $thread))->assertOk()->assertSee('It was 9 kg');
        // Not about them: refused
        $this->actingAs($this->person)->post(route('account.business.answer', [$this->shop->id, $theirs->id]), ['status' => 'confirmed'])->assertNotFound();
        // A tampered link does nothing
        $this->actingAs($this->person)->get(route('business.account.link', ['shop' => $this->shop->id, 'party' => $other->id]))->assertForbidden();
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(\App\Business\Services\BooksCheck::class)->problems()));
    }

    public function test_an_account_link_works_once_and_never_moves_the_person(): void
    {
        $worker = BusinessContext::for($this->shop, fn () => Party::query()->create(['name' => 'Hassan', 'is_worker' => true]));
        BusinessContext::for($this->shop, fn () => app(WorkerService::class)->entry($worker, 'wage', 250000, today()));
        $this->actingAs($this->shop)->post(route('seller.business.people.account-link', $worker->id));
        $url = (string) session('account_link');
        $this->actingAs($this->person)->post($url)->assertRedirect(route('account.business'));

        // The same link, forwarded to someone else: it does not work any more, and Hassan stays linked
        $stranger = User::factory()->create(['name' => 'Someone Else']);
        $this->actingAs($stranger)->get($url)->assertOk()->assertSee('This link no longer works')->assertDontSee('Link my account');
        $this->actingAs($stranger)->post($url)->assertSessionHasErrors('link');
        $this->assertSame($this->person->id, BusinessContext::for($this->shop, fn () => (int) $worker->refresh()->user_id));
        $this->actingAs($stranger)->get(route('account.business'))->assertOk()->assertDontSee('Wages owed to you');
        // Hassan opening it again changes nothing
        $this->actingAs($this->person)->post($url)->assertRedirect(route('account.business'));
        $this->assertSame($this->person->id, BusinessContext::for($this->shop, fn () => (int) $worker->refresh()->user_id));

        // A new link for a person already linked is refused until the shop unlinks them
        $this->actingAs($this->shop)->post(route('seller.business.people.account-link', $worker->id))->assertSessionHasErrors('account_link');
        $this->actingAs($this->shop)->post(route('seller.business.people.account-unlink', $worker->id))->assertSessionHasNoErrors();
        $this->assertNull(BusinessContext::for($this->shop, fn () => $worker->refresh()->user_id));
        $this->actingAs($this->shop)->post(route('seller.business.people.account-link', $worker->id))->assertSessionHas('account_link');
        $this->actingAs($stranger)->post((string) session('account_link'))->assertRedirect(route('account.business'));
        $this->assertSame($stranger->id, BusinessContext::for($this->shop, fn () => (int) $worker->refresh()->user_id));
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(\App\Business\Services\BooksCheck::class)->problems()));
    }

    public function test_a_read_only_shop_takes_no_answers_or_links(): void
    {
        $customer = BusinessContext::for($this->shop, fn () => Party::query()->create(['name' => 'Hassan Ali', 'is_customer' => true]));
        $invoice = BusinessContext::for($this->shop, fn () => app(DocService::class)->sale($customer, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 30000]]));
        $this->linkFor($customer);
        $worker = BusinessContext::for($this->shop, fn () => Party::query()->create(['name' => 'Hassan', 'is_worker' => true]));
        $this->actingAs($this->shop)->post(route('seller.business.people.account-link', $worker->id));
        $url = (string) session('account_link');

        // Selling is read-only (an unpaid fee): an answer on an invoice is not written into the shop's records
        ShopFeature::query()->where('shop_id', $this->shop->id)->where('feature', 'selling')->update(['state' => 'read_only']);
        $this->actingAs($this->person)->post(route('account.business.answer', [$this->shop->id, $invoice->id]), ['status' => 'confirmed'])->assertSessionHas('error');
        $this->assertNull(BusinessContext::for($this->shop, fn () => Doc::query()->find($invoice->id)->customer_status));

        // Every feature read-only: no new account is linked either
        ShopFeature::query()->where('shop_id', $this->shop->id)->update(['state' => 'read_only']);
        $other = User::factory()->create();
        $this->actingAs($other)->post($url)->assertSessionHasErrors('link');
        $this->assertNull(BusinessContext::for($this->shop, fn () => $worker->refresh()->user_id));
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(\App\Business\Services\BooksCheck::class)->problems()));
    }

    public function test_only_a_posted_invoice_can_be_answered(): void
    {
        $customer = BusinessContext::for($this->shop, fn () => Party::query()->create(['name' => 'Hassan Ali', 'is_customer' => true]));
        $invoice = BusinessContext::for($this->shop, fn () => app(DocService::class)->sale($customer, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 30000]]));
        $this->linkFor($customer);
        BusinessContext::for($this->shop, fn () => app(DocService::class)->void($invoice, 'Wrong price'));
        $this->actingAs($this->person)->post(route('account.business.answer', [$this->shop->id, $invoice->id]), ['status' => 'confirmed'])->assertNotFound();
        $this->assertNull(BusinessContext::for($this->shop, fn () => Doc::query()->find($invoice->id)->customer_status));
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(\App\Business\Services\BooksCheck::class)->problems()));
    }

    public function test_my_pay_shows_an_advance_owed_back_and_stays_when_the_worker_is_archived(): void
    {
        $worker = BusinessContext::for($this->shop, fn () => Party::query()->create(['name' => 'Hassan', 'is_worker' => true]));
        BusinessContext::for($this->shop, fn () => app(PaymentService::class)->record($worker, 'out', 300000, today(), app(Books::class)->account('cash'), 'cash', null, null, [], null, 'wages_owed'));
        $this->linkFor($worker);
        $this->actingAs($this->person)->get(route('account.business'))->assertOk()
            ->assertSee('Advance you owe back: MVR 3,000.00')->assertDontSee('-3,000.00');

        config(['services.telegram.bot_token' => '123:abc']);
        Http::fake(fn () => Http::response(['ok' => true, 'result' => ['message_id' => 1]]));
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $this->person->id, 'scope' => TelegramLink::CUSTOMER, 'chat_id' => '901', 'chat_type' => 'private', 'active' => true])->save();
        app(TelegramInbox::class)->receive(['update_id' => 2, 'message' => ['text' => '💼 My pay', 'chat' => ['id' => 901, 'type' => 'private'], 'from' => ['id' => 901]]]);
        $this->assertTrue(Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && str_contains((string) $r['text'], '• Catch N Go: advance you owe back MVR 3,000.00, shares owed MVR 0.00'))->isNotEmpty());

        // Archived and no longer ticked as a worker, but still owing it back: still shown
        BusinessContext::for($this->shop, fn () => $worker->forceFill(['archived' => true, 'is_worker' => false])->save());
        $this->actingAs($this->person)->get(route('account.business'))->assertOk()->assertSee('Advance you owe back: MVR 3,000.00');
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(\App\Business\Services\BooksCheck::class)->problems()));
    }
}
