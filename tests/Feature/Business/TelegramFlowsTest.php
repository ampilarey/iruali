<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Doc;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Payment;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\DocService;
use App\Business\Services\StockService;
use App\Business\Support\BusinessContext;
use App\Business\Support\Num;
use App\Models\ShopStaff;
use App\Models\TelegramFlow;
use App\Models\TelegramLink;
use App\Models\User;
use App\Services\Telegram\TelegramInbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Business tools on Telegram, guided (docs/BUSINESS_TOOLS_BUILD.md, part 7): each flow from its first
 * button to the posted record; "Cancel" leaves nothing; a packer cannot post a purchase; two chats in
 * flows at once do not mix; a wrong answer is asked again once, then the flow stops.
 */
class TelegramFlowsTest extends TestCase
{
    use RefreshDatabase;

    protected int $update = 1;

    protected int $messageId = 100;

    protected User $shop;

    protected User $packer;

    /** Whether Telegram hands over a photo sent to the bot (getFile) */
    protected bool $fileOk = true;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-15 10:00:00');
        Notification::fake();
        config(['sms.driver' => 'log', 'services.telegram.bot_token' => '123:abc']);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/getFile')) {
                return Http::response($this->fileOk ? ['ok' => true, 'result' => ['file_path' => 'photos/receipt.jpg', 'file_size' => 100]] : ['ok' => false, 'description' => 'Bad Request: file is too big']);
            }
            if (str_contains($request->url(), '/file/bot')) {
                $photo = \Illuminate\Http\UploadedFile::fake()->image('receipt.jpg', 20, 20); // kept while it is read: its file goes with it

                return Http::response((string) file_get_contents($photo->getRealPath()));
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => $this->messageId++]]);
        });
        $this->shop = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Catch N Go', 'name' => 'Owner Person']);
        $this->link($this->shop, TelegramLink::SHOP_OWNER, '500');
        $this->packer = User::factory()->create(['name' => 'Packer Person']);
        (new ShopStaff)->forceFill(['shop_id' => $this->shop->id, 'user_id' => $this->packer->id, 'role' => 'packer', 'invited_by' => $this->shop->id])->save();
        $this->link($this->packer, TelegramLink::SHOP_STAFF, '601');
        foreach (['stock', 'buying', 'selling', 'money'] as $feature) {
            ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => $feature, 'state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::for($this->shop, function () {
            Setting::query()->create(['kind' => 'fishing']);
            app(Books::class)->ensureAccounts();
            Party::query()->create(['name' => 'Ali Ice Plant', 'is_supplier' => true]);
            Party::query()->create(['name' => 'Resort Kitchen', 'is_customer' => true]);
            $ice = Item::query()->create(['name' => 'Block ice', 'unit' => 'kg', 'kind' => 'supply', 'sale_price' => '3.00']);
            app(StockService::class)->opening($ice, 100000, 15000, today());
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function link(User $user, string $scope, string $chat): void
    {
        $link = new TelegramLink;
        $link->forceFill(['user_id' => $user->id, 'shop_id' => $this->shop->id, 'scope' => $scope, 'chat_id' => $chat, 'chat_type' => 'private', 'active' => true])->save();
    }

    protected function says(string $text, string $chat): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'message' => ['text' => $text, 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'from' => ['id' => (int) $chat]]]);
    }

    protected function press(string $data, string $chat): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'callback_query' => ['id' => 'cb'.$this->update, 'from' => ['id' => (int) $chat], 'data' => $data, 'message' => ['message_id' => 77, 'chat' => ['id' => (int) $chat]]]]);
    }

    protected function sendsPhoto(string $chat): void
    {
        app(TelegramInbox::class)->receive(['update_id' => $this->update++, 'message' => ['photo' => [['file_id' => 'small', 'width' => 90], ['file_id' => 'big', 'width' => 800]], 'chat' => ['id' => (int) $chat, 'type' => 'private'], 'from' => ['id' => (int) $chat]]]);
    }

    /** @return list<string> every text sent to the chat, in order */
    protected function texts(string $chat): array
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chat)->map(fn ($pair) => (string) $pair[0]['text'])->values()->all();
    }

    /** The last two texts sent to the chat (a reason, then the question asked again) */
    protected function recent(string $chat): string
    {
        return implode("\n", array_slice($this->texts($chat), -2));
    }

    /** Bought from Ali Ice Plant: 1 kg of Block ice at the given price, owed, up to the summary. */
    protected function boughtUpToConfirm(string $price = '1.40', string $supplier = 'Ali Ice Plant'): void
    {
        $this->says('➕ Bought', '500');
        $this->says($supplier, '500');
        $this->press('bf:i'.$this->id(Item::class, 'Block ice'), '500');
        $this->says('1', '500');
        $this->says($price, '500');
        $this->press('bf:owe', '500');
    }

    protected function lastText(string $chat): string
    {
        $sent = Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chat);

        return (string) ($sent->last()[0]['text'] ?? '');
    }

    protected function id(string $model, string $name): int
    {
        return (int) BusinessContext::for($this->shop, fn () => $model::query()->where('name', $name)->value('id'));
    }

    protected function in(callable $work): mixed
    {
        return BusinessContext::for($this->shop, $work);
    }

    public function test_bought_from_the_first_button_to_a_posted_purchase(): void
    {
        $this->says('➕ Bought', '500');
        $this->assertStringContainsString('Which supplier?', $this->lastText('500'));
        $this->says('Hassan Bait', '500'); // a new supplier, typed
        $this->assertStringContainsString('What?', $this->lastText('500'));
        $this->press('bf:i'.$this->id(Item::class, 'Block ice'), '500');
        $this->says('200', '500');
        $this->says('1.40', '500');
        $this->assertStringContainsString('Paid now, or owed?', $this->lastText('500'));
        $this->press('bf:owe', '500');
        $this->assertStringContainsString('From: Hassan Bait (new)', $this->lastText('500'));
        $this->assertStringContainsString('Block ice: 200 kg × MVR 1.40 = MVR 280.00', $this->lastText('500'));
        $this->assertSame(0, $this->in(fn () => Doc::query()->count()));
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: purchase P-000001, MVR 280.00 (owed)', $this->lastText('500'));
        $this->in(function () {
            $this->assertSame(300000, Num::toInt((string) Item::query()->firstOrFail()->stock_qty, Num::QUANTITY));
            $this->assertSame(-28000, app(Books::class)->partyBalance(Party::query()->where('name', 'Hassan Bait')->firstOrFail()));
            $this->assertSame($this->shop->id, Doc::query()->firstOrFail()->created_by);
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
        $this->assertSame(0, TelegramFlow::query()->count());
    }

    public function test_sold_as_a_cash_sale_at_the_sale_price(): void
    {
        $this->says('/sold', '500');
        $this->press('bf:cash', '500');
        $this->says('ice', '500'); // one match, typed
        $this->says('10', '500');
        $this->press('bf:sp', '500');
        $this->assertStringNotContainsString('pay later', json_encode(Http::recorded()->last()[0]['reply_markup'] ?? []));
        $this->press('bf:a'.$this->in(fn () => app(Books::class)->account('cash')->id), '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: invoice S-000001, MVR 30.00 (paid)', $this->lastText('500'));
        $this->in(fn () => $this->assertSame(3000, app(Books::class)->balance('cash')));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_paid_and_got_paid_take_all_that_is_owed(): void
    {
        $this->in(function () {
            app(DocService::class)->purchase(Party::query()->where('name', 'Ali Ice Plant')->firstOrFail(), today(), [['description' => 'Ice', 'quantity' => 1000, 'unit_price' => 50000]]);
            app(DocService::class)->sale(Party::query()->where('name', 'Resort Kitchen')->firstOrFail(), today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 80000]]);
        });
        $bank = $this->in(fn () => app(Books::class)->account('bank')->id);
        $this->says('💵 Paid supplier', '500');
        $this->press('bf:p'.$this->id(Party::class, 'Ali Ice Plant'), '500');
        $this->press('bf:all', '500');
        $this->press('bf:a'.$bank, '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: MVR 500.00 paid to Ali Ice Plant. Still owed: MVR 0.00.', $this->lastText('500'));

        $this->says('💰 Got paid', '500');
        $this->press('bf:p'.$this->id(Party::class, 'Resort Kitchen'), '500');
        $this->says('300', '500');
        $this->press('bf:a'.$bank, '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Still owed: MVR 500.00.', $this->lastText('500'));
        $this->in(function () {
            $this->assertSame(2, Payment::query()->count());
            $this->assertSame(-20000, app(Books::class)->balance('bank'));
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
    }

    public function test_expense_and_count(): void
    {
        $this->says('🧮 Expense', '500');
        $this->press('bf:k'.$this->in(fn () => app(Books::class)->account('expense.fuel')->id), '500');
        $this->says('450', '500');
        $this->press('bf:a'.$this->in(fn () => app(Books::class)->account('cash')->id), '500');
        $this->press('bf:skip', '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: Fuel, MVR 450.00.', $this->lastText('500'));
        $this->in(fn () => $this->assertSame(1, Expense::query()->count()));

        $this->says('✅ Count', '500');
        $this->press('bf:i'.$this->id(Item::class, 'Block ice'), '500');
        $this->assertStringContainsString('The books say 100 kg', $this->lastText('500'));
        $this->says('97.5', '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: Block ice is now 97.5 kg (-2.5).', $this->lastText('500'));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_cancel_leaves_nothing_and_a_wrong_answer_is_asked_again_once(): void
    {
        $this->says('➕ Bought', '500');
        $this->press('bf:p'.$this->id(Party::class, 'Ali Ice Plant'), '500');
        $this->press('bf:c', '500');
        $this->assertSame('Cancelled. Nothing was saved.', $this->lastText('500'));
        $this->assertSame(0, TelegramFlow::query()->count());

        $this->says('/count', '500');
        $this->says('Block ice', '500');
        $this->says('lots', '500');
        $this->assertStringContainsString('Example: 12.5', Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage'))->reverse()->values()[1][0]['text']);
        $this->says('heaps', '500');
        $this->assertStringContainsString('the entry is stopped. Nothing was saved.', $this->lastText('500'));
        $this->assertSame(0, TelegramFlow::query()->count());

        // Forgotten after 30 minutes
        $this->says('/count', '500');
        Carbon::setTestNow(now()->addMinutes(31));
        $this->press('bf:i1', '500');
        $this->assertStringContainsString('That entry has ended', $this->lastText('500'));
        $this->in(fn () => $this->assertSame(0, Doc::query()->count() + Expense::query()->count()));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_a_packer_cannot_post_a_purchase_and_read_only_says_so(): void
    {
        $this->says('/bought', '601');
        $this->assertStringContainsString('Your role in the shop cannot do this', $this->lastText('601'));
        $this->assertSame(0, TelegramFlow::query()->count());

        ShopFeature::where('shop_id', $this->shop->id)->where('feature', 'buying')->update(['state' => 'read_only']);
        $this->says('/bought', '500');
        $this->assertStringContainsString('read-only for your shop now', $this->lastText('500'));

        // Switched to read-only between the start and "Confirm": nothing is saved
        ShopFeature::where('shop_id', $this->shop->id)->where('feature', 'buying')->update(['state' => 'on']);
        $this->says('/bought', '500');
        $this->press('bf:p'.$this->id(Party::class, 'Ali Ice Plant'), '500');
        $this->press('bf:i'.$this->id(Item::class, 'Block ice'), '500');
        $this->says('1', '500');
        $this->says('1', '500');
        $this->press('bf:owe', '500');
        ShopFeature::where('shop_id', $this->shop->id)->where('feature', 'buying')->update(['state' => 'read_only']);
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('read-only for your shop now. Nothing was saved.', $this->lastText('500'));
        $this->in(fn () => $this->assertSame(0, Doc::query()->count()));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_two_chats_in_flows_at_once_do_not_mix(): void
    {
        // The owner connected in a second chat (staff roles reach Business tools in part 11)
        $this->link($this->shop, TelegramLink::SHOP_OWNER, '502');
        $this->says('/expense', '500');
        $this->says('/count', '502');
        $this->assertSame(2, TelegramFlow::query()->count());
        $this->press('bf:k'.$this->in(fn () => app(Books::class)->account('expense.fuel')->id), '500');
        $this->says('Block ice', '502');
        $this->assertSame('amount', TelegramFlow::query()->where('chat_id', '500')->value('step'));
        $this->assertSame('counted', TelegramFlow::query()->where('chat_id', '502')->value('step'));
        $this->assertArrayNotHasKey('item', (array) TelegramFlow::query()->where('chat_id', '500')->first()->data);
        $this->assertArrayNotHasKey('category', (array) TelegramFlow::query()->where('chat_id', '502')->first()->data);
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_a_trip_from_new_trip_to_settle_on_telegram(): void
    {
        ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'trips', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        [$boat, $hassan, $ali] = $this->in(fn () => [
            \App\Business\Models\Asset::query()->create(['name' => 'Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 2, 'captain' => 2, 'crew' => 1]]),
            Party::query()->create(['name' => 'Hassan', 'is_worker' => true]),
            Party::query()->create(['name' => 'Ali', 'is_worker' => true]),
        ]);
        $this->says('⛵ New trip', '500');
        $this->press('bf:as'.$boat->id, '500');
        $this->press('bf:w'.$hassan->id, '500');
        $this->press('bf:w'.$ali->id, '500');
        $this->press('bf:w'.$ali->id, '500'); // pressed again: not going
        $this->press('bf:w'.$ali->id, '500');
        $this->assertStringContainsString('Crew: Ali, Hassan', $this->lastText('500'));
        $this->press('bf:done', '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: trip 15 Mar with Hiyala', $this->lastText('500'));
        $trip = $this->in(fn () => \App\Business\Models\Trip::query()->with('members')->sole());
        $this->assertCount(3, $trip->members);

        $cash = $this->in(fn () => app(Books::class)->account('cash')->id);
        $this->says('⛽ Trip expense', '500');
        $this->press('bf:t'.$trip->id, '500');
        $this->press('bf:k'.$this->in(fn () => app(Books::class)->account('expense.fuel')->id), '500');
        $this->says('400', '500');
        $this->press('bf:a'.$cash, '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: Fuel MVR 400.00 for 15 Mar.', $this->lastText('500'));

        $this->says('🐟 Catch', '500');
        $this->press('bf:t'.$trip->id, '500');
        $this->press('bf:i'.$this->id(Item::class, 'Block ice'), '500');
        $this->says('100', '500');
        $this->says('20', '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: 100 kg of Block ice from 15 Mar.', $this->lastText('500'));

        $this->says('🤝 Settle', '500');
        $this->press('bf:t'.$trip->id, '500');
        $this->assertStringContainsString('profit MVR 1,600.00', $this->lastText('500'));
        $this->assertStringContainsString('• Hassan (1): MVR 400.00', $this->lastText('500'));
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Settled: 15 Mar, profit MVR 1,600.00', $this->lastText('500'));
        $this->assertSame('settled', $trip->refresh()->status);
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_settle_on_telegram_refuses_when_the_figures_changed_after_they_were_shown(): void
    {
        ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'trips', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        $trip = $this->in(function () {
            $boat = \App\Business\Models\Asset::query()->create(['name' => 'Hiyala', 'kind' => 'boat', 'share_plan' => ['asset' => 1]]);
            $trip = app(\App\Business\Services\TripService::class)->start($boat, '15 Mar', today());
            app(\App\Business\Services\TripService::class)->output($trip, Item::query()->where('name', 'Block ice')->firstOrFail(), '', 10000, 1000, 'stock');

            return $trip;
        });
        $this->says('🤝 Settle', '500');
        $this->press('bf:t'.$trip->id, '500');
        $this->assertStringContainsString('profit MVR 100.00', $this->lastText('500'));
        // Someone adds an expense on the website before Confirm is pressed
        $this->in(fn () => app(\App\Business\Services\TripService::class)->expense($trip, app(Books::class)->account('expense.fuel'), 4000, today(), app(Books::class)->account('cash')));

        $this->press('bf:ok', '500');
        $this->assertStringContainsString('figures changed', $this->lastText('500'));
        $this->assertSame('open', $trip->refresh()->status, 'Not settled on figures nobody saw');
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_settle_is_the_owners_and_processed_on_telegram(): void
    {
        ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'trips', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'processing', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        $accountant = User::factory()->create();
        (new ShopStaff)->forceFill(['shop_id' => $this->shop->id, 'user_id' => $accountant->id, 'role' => 'accountant', 'invited_by' => $this->shop->id])->save();
        $this->link($accountant, TelegramLink::SHOP_STAFF, '603');
        $this->says('/settle', '603');
        $this->assertStringContainsString('Your role in the shop cannot do this', $this->lastText('603'));

        $loin = $this->in(fn () => Item::query()->create(['name' => 'Ice chips', 'unit' => 'kg', 'kind' => 'goods']));
        $this->says('🏭 Processed', '500');
        $this->press('bf:i'.$this->id(Item::class, 'Block ice'), '500');
        $this->says('10', '500');
        $this->press('bf:o'.$loin->id, '500');
        $this->says('8', '500');
        $this->assertStringContainsString("In: Block ice 10 kg\nOut: Ice chips 8 kg", $this->lastText('500'));
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('80% yield', $this->lastText('500'));
        $this->in(function () use ($loin) {
            $this->assertSame(8000, Num::toInt((string) $loin->refresh()->stock_qty, Num::QUANTITY));
            $this->assertSame(1500, Num::toInt((string) $loin->stock_value, Num::MONEY)); // 10 kg of 1.50
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
    }

    public function test_two_confirms_handled_at_once_post_once(): void
    {
        $this->boughtUpToConfirm();
        // Both requests read the entry before either saved it (a double tap, delivered in parallel)
        $a = TelegramFlow::query()->sole();
        $b = TelegramFlow::query()->sole();
        $flows = app(\App\Services\Telegram\BusinessFlows::class);
        $first = (fn () => $this->confirm($a))->call($flows);
        $second = (fn () => $this->confirm($b))->call($flows);
        $this->assertStringContainsString('Saved: purchase P-000001', $first[0]['text']);
        $this->assertStringNotContainsString('Saved', $second[0]['text']);
        $this->in(function () {
            $this->assertSame(1, Doc::query()->count());
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
    }

    public function test_a_refused_confirm_leaves_no_new_person_behind(): void
    {
        $people = $this->in(fn () => Party::query()->count());
        $this->boughtUpToConfirm('0', 'Brand New Supplier');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Not saved: The total must be above zero.', $this->lastText('500'));

        $this->in(fn () => app(Books::class)->closeThrough(today()));
        $this->says('➕ Sold', '500');
        $this->says('Brand New Customer', '500');
        $this->press('bf:i'.$this->id(Item::class, 'Block ice'), '500');
        $this->says('1', '500');
        $this->says('5', '500');
        $this->press('bf:owe', '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Not saved: ', $this->lastText('500'));
        $this->in(function () use ($people) {
            $this->assertSame($people, Party::query()->count());
            $this->assertSame(0, Doc::query()->count());
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
    }

    public function test_a_total_too_big_to_keep_is_asked_again(): void
    {
        // A total too big to keep is asked again at the price, not lost at "Confirm"
        $this->says('➕ Bought', '500');
        $this->press('bf:p'.$this->id(Party::class, 'Ali Ice Plant'), '500');
        $this->press('bf:i'.$this->id(Item::class, 'Block ice'), '500');
        $this->says('1000000', '500');
        $this->says('9999999', '500');
        $this->assertStringContainsString('too big', $this->recent('500'));
        $this->assertSame('price', TelegramFlow::query()->value('step'));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_any_error_at_confirm_is_told(): void
    {
        // Something unexpected while saving: the person is told, and the entry is not posted
        $this->mock(StockService::class, fn ($mock) => $mock->shouldReceive('adjust')->andThrow(new \RuntimeException('Lost the database')));
        $this->says('✅ Count', '500');
        $this->press('bf:i'.$this->id(Item::class, 'Block ice'), '500');
        $this->says('90', '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Not saved: something went wrong', $this->lastText('500'));
        $this->assertSame(0, TelegramFlow::query()->count());
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_an_expense_keeps_its_receipt_or_says_it_could_not_get_it(): void
    {
        \Illuminate\Support\Facades\Storage::fake(\App\Models\AiListing::DISK);
        $fuel = $this->in(fn () => app(Books::class)->account('expense.fuel')->id);
        $cash = $this->in(fn () => app(Books::class)->account('cash')->id);
        $this->says('🧮 Expense', '500');
        $this->press('bf:k'.$fuel, '500');
        $this->says('450', '500');
        $this->press('bf:a'.$cash, '500');
        $this->sendsPhoto('500');
        $this->assertStringContainsString('with the receipt', $this->lastText('500'));

        // Telegram does not hand the photo over: nothing is saved, and the receipt is asked for again
        $this->fileOk = false;
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('could not get the receipt photo', $this->recent('500'));
        $this->in(fn () => $this->assertSame(0, Expense::query()->count()));
        $this->assertSame('photo', TelegramFlow::query()->value('step'));

        $this->fileOk = true;
        $this->sendsPhoto('500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: Fuel, MVR 450.00, with the receipt.', $this->lastText('500'));
        $this->in(function () {
            $path = (string) Expense::query()->sole()->receipt_path;
            $this->assertStringStartsWith('business/'.$this->shop->id.'/receipts/', $path);
            \Illuminate\Support\Facades\Storage::disk(\App\Models\AiListing::DISK)->assertExists($path);
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
    }

    public function test_typing_at_the_confirm_step_never_throws_the_entry_away(): void
    {
        $this->says('🧮 Expense', '500');
        $this->press('bf:k'.$this->in(fn () => app(Books::class)->account('expense.fuel')->id), '500');
        $this->says('450', '500');
        $this->says('the card', '500'); // a step with buttons only: asked again with an example
        $this->assertStringContainsString('Pick one of the buttons. Example: Cash', $this->recent('500'));
        $this->press('bf:a'.$this->in(fn () => app(Books::class)->account('cash')->id), '500');
        $this->press('bf:skip', '500');
        $this->says('yes', '500');
        $this->says('ok', '500');
        $this->assertStringContainsString('Press ✅ Confirm to save it', $this->lastText('500'));
        $this->assertStringContainsString('Fuel: MVR 450.00', $this->lastText('500'));
        $this->assertSame('confirm', TelegramFlow::query()->value('step'));
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: Fuel, MVR 450.00.', $this->lastText('500'));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    /** @return list<string> the words on the buttons of the last message sent to the chat */
    protected function buttons(string $chat): array
    {
        $sent = Http::recorded(fn ($r) => str_contains($r->url(), '/sendMessage') && (string) $r['chat_id'] === $chat)->last();

        return collect($sent[0]['reply_markup']['inline_keyboard'] ?? [])->flatten(1)->pluck('text')->values()->all();
    }

    public function test_paid_a_worker_offers_and_takes_workers_only(): void
    {
        ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'staff', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        $hassan = $this->in(fn () => Party::query()->create(['name' => 'Hassan Crew', 'is_worker' => true]));
        $ali = $this->id(Party::class, 'Ali Ice Plant');

        $this->says('👷 Paid a worker', '500');
        $this->assertSame(['Hassan Crew', '✖ Cancel'], $this->buttons('500'));
        $this->says('Ali Ice', '500'); // a supplier, not a worker
        $this->assertStringContainsString('No worker by that name', $this->recent('500'));
        $this->press('bf:c', '500');

        $this->says('👷 Paid a worker', '500');
        $this->press('bf:p'.$ali, '500'); // an old or made-up button
        $this->assertStringContainsString('Ali Ice Plant is not one of your workers', $this->recent('500'));
        $this->assertSame('party', TelegramFlow::query()->value('step'));
        $this->says('Hassan', '500');
        $this->says('100', '500');
        $this->press('bf:a'.$this->in(fn () => app(Books::class)->account('cash')->id), '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: MVR 100.00 paid to Hassan Crew', $this->lastText('500'));
        $this->in(function () use ($hassan) {
            $this->assertSame([$hassan->id], Payment::query()->pluck('party_id')->map(fn ($id) => (int) $id)->all());
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
    }

    public function test_paid_and_got_paid_prefer_their_people_and_count_only_what_is_owed_to_them(): void
    {
        ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'staff', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        $this->in(function () {
            $ali = Party::query()->where('name', 'Ali Ice Plant')->firstOrFail();
            $ali->forceFill(['is_worker' => true])->save(); // a supplier who also works for the shop
            Party::query()->create(['name' => 'Ali Ice Cafe', 'is_customer' => true]);
            $kitchen = Party::query()->where('name', 'Resort Kitchen')->firstOrFail();
            app(DocService::class)->purchase($ali, today(), [['description' => 'Ice', 'quantity' => 1000, 'unit_price' => 50000]]);
            app(\App\Business\Services\WorkerService::class)->entry($ali, 'wage', 30000, today());
            app(DocService::class)->sale($kitchen, today(), [['description' => 'Fish', 'quantity' => 1000, 'unit_price' => 80000]]);
            app(DocService::class)->purchase($kitchen, today(), [['description' => 'Scraps', 'quantity' => 1000, 'unit_price' => 20000]]);
        });
        $cash = $this->in(fn () => app(Books::class)->account('cash')->id);

        $this->says('💵 Paid supplier', '500');
        $this->says('Ali Ice', '500'); // the supplier, not the customer with a like name
        $this->assertContains('All of it: MVR 500.00', $this->buttons('500')); // the wages owed are not a supplier's bill
        $this->press('bf:all', '500');
        $this->press('bf:a'.$cash, '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: MVR 500.00 paid to Ali Ice Plant. Still owed: MVR 0.00.', $this->lastText('500'));

        $this->says('💰 Got paid', '500');
        $this->says('Resort', '500');
        $this->assertContains('All of it: MVR 800.00', $this->buttons('500'));
        $this->says('300', '500');
        $this->press('bf:a'.$cash, '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: MVR 300.00 from Resort Kitchen. Still owed: MVR 500.00.', $this->lastText('500'));
        $this->in(function () {
            $this->assertSame(30000, app(\App\Business\Services\WorkerService::class)->wagesOwed(Party::query()->where('name', 'Ali Ice Plant')->firstOrFail()));
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
    }

    public function test_recent_people_and_items_come_first_and_every_money_account_is_offered(): void
    {
        $this->in(function () {
            foreach (range(1, 7) as $n) {
                $party = Party::query()->create(['name' => 'Supplier '.$n, 'is_supplier' => true]);
                $party->forceFill(['updated_at' => now()->subDays(20 - $n)])->saveQuietly();
            }
            foreach (['Anchovy', 'Bait', 'Crab', 'Dried fish', 'Eel', 'Flour', 'Garlic', 'Honey', 'Zebra fish'] as $name) {
                Item::query()->create(['name' => $name, 'unit' => 'kg', 'kind' => 'goods']);
            }
            // Bought from the supplier changed longest ago, of the item last in the alphabet
            app(DocService::class)->purchase(Party::query()->where('name', 'Supplier 1')->firstOrFail(), today(), [['item_id' => Item::query()->where('name', 'Zebra fish')->value('id'), 'quantity' => 1000, 'unit_price' => 1000]]);
            foreach (['Cash box', 'BML second', 'Card machine'] as $i => $name) {
                \App\Business\Models\Account::query()->create(['name' => $name, 'type' => 'asset', 'is_money' => true, 'sort' => 900 + $i]);
            }
        });
        $this->says('➕ Bought', '500');
        $this->assertSame('Supplier 1', $this->buttons('500')[0]);
        $this->press('bf:p'.$this->id(Party::class, 'Supplier 1'), '500');
        $this->assertSame('Zebra fish', $this->buttons('500')[0]);
        $this->press('bf:i'.$this->id(Item::class, 'Zebra fish'), '500');
        $this->says('2', '500');
        $this->says('10', '500');
        foreach (['Cash', 'Bank', 'Cash box', 'BML second', 'Card machine'] as $account) {
            $this->assertContains('Paid now: '.$account, $this->buttons('500'));
        }
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_gst_follows_each_item_and_the_summary_shows_the_total_with_gst(): void
    {
        \App\Models\ShopTaxProfile::create(['user_id' => $this->shop->id, 'gst_registered' => true, 'tin' => '1012345GST501', 'registered_name' => 'Catch N Go', 'business_address' => 'Malé']);
        if ($this->in(fn () => DocService::gstBasis()) !== 800) {
            $this->markTestSkipped('The test TIN is not a valid one, or the GST rate is not 8%.');
        }
        $this->in(fn () => Item::query()->create(['name' => 'Fresh tuna', 'unit' => 'kg', 'kind' => 'goods', 'tracks_stock' => false, 'gst_applies' => false]));
        $cash = $this->in(fn () => app(Books::class)->account('cash')->id);

        $this->says('➕ Bought', '500');
        $this->press('bf:p'.$this->id(Party::class, 'Ali Ice Plant'), '500');
        $this->press('bf:i'.$this->id(Item::class, 'Block ice'), '500');
        $this->says('10', '500');
        $this->says('10', '500');
        $this->press('bf:a'.$cash, '500');
        $this->assertStringContainsString("Block ice: 10 kg × MVR 10.00 = MVR 100.00\nGST: MVR 8.00\nTotal with GST: MVR 108.00\nPaid now from Cash: MVR 108.00", $this->lastText('500'));
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: purchase P-000001, MVR 108.00 (paid)', $this->lastText('500'));

        // An item without GST has none, on Telegram as in the books
        $this->says('➕ Sold', '500');
        $this->press('bf:p'.$this->id(Party::class, 'Resort Kitchen'), '500');
        $this->press('bf:i'.$this->id(Item::class, 'Fresh tuna'), '500');
        $this->says('2', '500');
        $this->says('50', '500');
        $this->press('bf:owe', '500');
        $this->assertStringNotContainsString('GST', $this->lastText('500'));
        $this->press('bf:ok', '500');
        $this->in(function () {
            $sale = Doc::query()->where('kind', 'sale')->sole();
            $this->assertSame(10000, $sale->totalLaari());
            $this->assertSame(0, Num::toInt((string) $sale->gst, Num::MONEY));
            $this->assertSame(800, Num::toInt((string) Doc::query()->where('kind', 'purchase')->sole()->gst, Num::MONEY));
            $this->assertSame(0, Doc::query()->where('kind', 'purchase')->sole()->openLaari());
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
    }

    public function test_bought_takes_several_lines_and_says_when_a_name_is_not_an_item(): void
    {
        $this->says('➕ Bought', '500');
        $this->press('bf:p'.$this->id(Party::class, 'Ali Ice Plant'), '500');
        $this->says('Blok ice', '500'); // a typing slip: not one of the shop's items
        $this->assertStringContainsString('not one of your items', $this->lastText('500'));
        $this->says('5', '500');
        $this->says('2', '500');
        $this->press('bf:owe', '500');
        $this->assertStringContainsString('"Blok ice" is not one of your items: it is booked as an expense, not stock.', $this->lastText('500'));
        $this->assertContains('➕ Add a line', $this->buttons('500'));

        $this->press('bf:more', '500');
        $this->press('bf:i'.$this->id(Item::class, 'Block ice'), '500');
        $this->says('10', '500');
        $this->says('1.40', '500');
        // Paid now or owed was answered already: straight to the whole entry
        $this->assertStringContainsString("Blok ice: 5 × MVR 2.00 = MVR 10.00\nBlock ice: 10 kg × MVR 1.40 = MVR 14.00\nTotal: MVR 24.00\nPaid: later", $this->lastText('500'));
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: purchase P-000001, MVR 24.00 (owed)', $this->lastText('500'));
        $this->in(function () {
            $this->assertSame(2, Doc::query()->sole()->lines()->count());
            $this->assertSame(110000, Num::toInt((string) Item::query()->where('name', 'Block ice')->value('stock_qty'), Num::QUANTITY));
            $this->assertSame([], app(BooksCheck::class)->problems());
        });
    }

    /** @return list<string> the panel's buttons in a chat, in order */
    protected function panel(string $chat): array
    {
        $rows = app(\App\Services\Telegram\TelegramMenu::class)->rows($chat, 'private', TelegramLink::active()->where('chat_id', $chat)->with(['user', 'shop'])->get());

        return array_merge(...($rows ?? []));
    }

    protected function staffMember(string $role, string $chat): User
    {
        $user = User::factory()->create(['name' => ucfirst($role).' Person']);
        (new ShopStaff)->forceFill(['shop_id' => $this->shop->id, 'user_id' => $user->id, 'role' => $role, 'invited_by' => $this->shop->id])->save();
        $this->link($user, TelegramLink::SHOP_STAFF, $chat);

        return $user;
    }

    public function test_the_panel_shows_what_the_feature_and_the_persons_role_allow(): void
    {
        foreach (['staff', 'trips'] as $feature) {
            ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => $feature, 'state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        $owner = $this->panel('500');
        foreach (['📋 Stock', '🏷 Listing stock', '💸 What I owe', '➕ Bought', '➕ Sold', '💵 Paid supplier', '💰 Got paid', '🧮 Expense', '✅ Count', '👷 Paid a worker', '⛵ New trip', '🤝 Settle'] as $button) {
            $this->assertContains($button, $owner);
        }
        $this->assertNotContains('🔢 Stock', $owner, 'with Business tools stock, the Stock button shows it');

        // A packer: the shop's own buttons, no Business tools
        $this->assertSame(['📦 Orders', '📊 Today', '🔢 Stock', '⏳ Pre-orders', '🏖 Holiday', '❓ Help'], $this->panel('601'));

        // An accountant: money and wages, the lists read-only, never an entry of another role nor the owner's Settle
        $this->staffMember('accountant', '603');
        $accountant = $this->panel('603');
        foreach (['📋 Stock', '💸 What I owe', '📒 Business today', '🧮 Expense', '👷 Paid a worker', '⛵ Trips'] as $button) {
            $this->assertContains($button, $accountant);
        }
        foreach (['➕ Bought', '➕ Sold', '✅ Count', '🤝 Settle', '⛵ New trip', '🏷 Listing stock'] as $button) {
            $this->assertNotContains($button, $accountant);
        }

        // A buyer: buying only
        $this->staffMember('buyer', '604');
        $buyer = $this->panel('604');
        $this->assertContains('➕ Bought', $buyer);
        $this->assertContains('💵 Paid supplier', $buyer);
        foreach (['➕ Sold', '🧮 Expense', '🤝 Settle', '💰 Got paid'] as $button) {
            $this->assertNotContains($button, $buyer);
        }

        // Buying read-only: what I owe can still be seen, nothing can be added
        ShopFeature::where('shop_id', $this->shop->id)->where('feature', 'buying')->update(['state' => 'read_only']);
        $owner = $this->panel('500');
        $this->assertContains('💸 What I owe', $owner);
        $this->assertNotContains('➕ Bought', $owner);
        $this->assertNotContains('💵 Paid supplier', $owner);

        // The help says which stock is which
        $this->says('/help', '500');
        $this->assertStringContainsString('A listing linked to a Business tools item follows that item\'s stock', $this->lastText('500'));
        $this->says('📋 Stock', '500');
        $this->assertStringContainsString('Block ice: 100 kg', $this->lastText('500'));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_trip_flows_and_buttons_use_the_shops_own_words(): void
    {
        ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => 'trips', 'state' => 'on', 'billing_from' => now()->toDateString()]);
        $field = $this->in(function () {
            Setting::current()->forceFill(['kind' => 'farming'])->save();
            Party::query()->create(['name' => 'Aminath', 'is_worker' => true]);

            return \App\Business\Models\Asset::query()->create(['name' => 'North field', 'kind' => 'field', 'share_plan' => ['asset' => 1, 'crew' => 1]]);
        });
        $panel = $this->panel('500');
        foreach (['🌾 Harvests', '🌾 New harvest', '⛽ Harvest expense', '🧺 Crop', '🤝 Settle'] as $button) {
            $this->assertContains($button, $panel);
        }
        $this->assertNotContains('⛵ New trip', $panel);

        $this->says('🌾 New harvest', '500');
        $this->assertStringContainsString('Which field?', $this->lastText('500'));
        $this->assertSame('New harvest: press Cancel at any time.', $this->texts('500')[count($this->texts('500')) - 2]);
        $this->press('bf:as'.$field->id, '500');
        $this->press('bf:w'.$this->id(Party::class, 'Aminath'), '500');
        $this->assertStringContainsString('Who took part in this harvest? Press each name, then Done. Workers: Aminath.', $this->lastText('500'));
        $this->press('bf:done', '500');
        $this->press('bf:ok', '500');
        $this->assertStringContainsString('Saved: harvest 15 Mar with North field. Add expenses and the crop as you go.', $this->lastText('500'));
        $this->says('🧺 Crop', '500');
        $this->assertStringContainsString('Which harvest?', $this->lastText('500'));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_a_chat_linked_to_two_shops_enters_for_the_shop_it_can(): void
    {
        // Someone who owns another shop (its buying read-only) and is the buyer of this one
        $other = User::factory()->create(['is_seller' => true, 'seller_approved' => true, 'business_name' => 'Other Shop', 'name' => 'Other Owner']);
        ShopFeature::create(['shop_id' => $other->id, 'feature' => 'buying', 'state' => 'read_only', 'billing_from' => now()->toDateString()]);
        (new TelegramLink)->forceFill(['user_id' => $other->id, 'shop_id' => $other->id, 'scope' => TelegramLink::SHOP_OWNER, 'chat_id' => '700', 'chat_type' => 'private', 'active' => true])->save();
        (new ShopStaff)->forceFill(['shop_id' => $this->shop->id, 'user_id' => $other->id, 'role' => 'buyer', 'invited_by' => $this->shop->id])->save();
        $this->link($other, TelegramLink::SHOP_STAFF, '700');

        $this->says('/bought', '700');
        $this->assertSame('Bought for Catch N Go: press Cancel at any time.', $this->texts('700')[count($this->texts('700')) - 2]);
        $this->assertSame($this->shop->id, (int) TelegramFlow::query()->value('shop_id'));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_a_photo_sent_too_early_in_an_entry_is_answered_by_the_entry(): void
    {
        $this->says('🧮 Expense', '500');
        $this->press('bf:k'.$this->in(fn () => app(Books::class)->account('expense.fuel')->id), '500');
        $this->sendsPhoto('500'); // the receipt, sent before the amount
        $this->assertStringContainsString('Keep the receipt photo for a moment', $this->recent('500'));
        $this->assertStringContainsString('How much, in MVR?', $this->lastText('500'));
        $this->assertSame('amount', TelegramFlow::query()->value('step'));
        $this->assertSame(0, \App\Models\AiListing::query()->count());

        $this->says('✅ Count', '500');
        $this->sendsPhoto('500');
        $this->assertStringContainsString('A photo is not part of this entry', $this->recent('500'));
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_typed_answers_in_an_entry_are_rate_limited_like_any_message(): void
    {
        $this->says('🧮 Expense', '500');
        $this->press('bf:k'.$this->in(fn () => app(Books::class)->account('expense.fuel')->id), '500');
        $this->says('450', '500');
        $this->press('bf:a'.$this->in(fn () => app(Books::class)->account('cash')->id), '500');
        $this->press('bf:skip', '500');
        $before = count($this->texts('500'));
        for ($i = 0; $i < 25; $i++) {
            $this->says('hello', '500');
        }
        // Twenty messages a minute per chat, the two typed above included
        $this->assertSame(18, count($this->texts('500')) - $before);
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }

    public function test_forgotten_entries_are_pruned_and_the_anonymiser_clears_them(): void
    {
        $this->says('➕ Sold', '500');
        $this->says('Some Name Typed', '500');
        $this->says('/count', '601'); // refused (a packer): starts nothing
        $this->assertSame(1, TelegramFlow::query()->count());

        // Still in progress: kept
        $this->artisan('telegram:poll --prune')->assertSuccessful();
        $this->assertSame(1, TelegramFlow::query()->count());

        // Past its 30 minutes, with what was typed in it: gone at the nightly prune
        Carbon::setTestNow(now()->addDays(10));
        $this->artisan('telegram:poll --prune')->assertSuccessful();
        $this->assertSame(0, TelegramFlow::query()->count());

        // A staging copy keeps no entry in progress either
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->says('➕ Sold', '500');
        $this->assertSame(1, TelegramFlow::query()->count());
        $this->artisan('iruali:anonymise --force')->assertSuccessful();
        $this->assertSame(0, TelegramFlow::query()->count());
        $this->in(fn () => $this->assertSame([], app(BooksCheck::class)->problems()));
    }
}
