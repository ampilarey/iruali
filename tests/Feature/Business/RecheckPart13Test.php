<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Billing\ShopFeatureCharge;
use App\Business\Models\Expense;
use App\Business\Models\Item;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Notifications\ClosedShopRecords;
use App\Business\Services\Balances;
use App\Business\Services\Books;
use App\Business\Services\BooksCheck;
use App\Business\Services\DocService;
use App\Business\Services\Export;
use App\Business\Services\MoneyService;
use App\Business\Services\PaymentService;
use App\Business\Services\StockService;
use App\Business\Services\WorkerService;
use App\Business\Support\BusinessContext;
use App\Models\Role;
use App\Models\User;
use App\Services\ShopApprovalService;
use App\Services\Telegram\TelegramMenu;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;
use ZipArchive;

/**
 * Business tools, part 13 rechecked (docs/BUSINESS_TOOLS_BUILD.md, "Part 13: finishing"; the terms
 * draft, item 7): "Download everything" really is everything; a closed or suspended shop can still
 * see its records read-only and is told where; the Business tools help is right-to-left in Dhivehi,
 * easy to find, and explains every tool with worked figures.
 */
class RecheckPart13Test extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Carbon::setTestNow('2027-03-15 10:00:00');
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['stock', 'buying', 'selling', 'money', 'trips', 'processing', 'staff', 'connections'] as $feature) {
            ShopFeature::create(['shop_id' => $this->shop->id, 'feature' => $feature, 'state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        $this->admin = User::factory()->create();
        $this->admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** The shop's month so far: ice bought on credit, loins sold on credit and part paid, a count, an expense with a receipt. */
    protected function records(): void
    {
        BusinessContext::for($this->shop, function () {
            Setting::query()->create(['kind' => 'fishing']);
            $books = app(Books::class);
            $books->ensureAccounts();
            $ice = Item::query()->create(['name' => 'Block ice', 'unit' => 'kg', 'kind' => 'supply']);
            $plant = Party::query()->create(['name' => 'Ice Plant', 'is_supplier' => true]);
            $resort = Party::query()->create(['name' => 'Resort Kitchen', 'is_customer' => true]);
            // 100 kg of ice at 2.00 owed: stock 200.00, owed to the ice plant 200.00
            app(DocService::class)->purchase($plant, today(), [['item_id' => $ice->getKey(), 'quantity' => 100000, 'unit_price' => 200]], today()->addDays(30));
            // Loins (a plain line) for 500.00 owed, 200.00 of it paid: the resort owes 300.00
            $sale = app(DocService::class)->sale($resort, today(), [['description' => 'Tuna loins', 'quantity' => 1000, 'unit_price' => 50000]], today()->addDays(30));
            app(PaymentService::class)->record($resort, 'in', 20000, today(), $books->account('cash'), 'cash', null, null, [$sale->getKey()]);
            // A count that finds what the books say (nothing changes)
            $count = app(StockService::class)->startCount(today());
            $count->lines()->update(['counted' => '100.000']);
            app(StockService::class)->postCount($count);
            // Fuel 50.00 paid in cash, with a photo of the receipt: cash 200.00 - 50.00
            app(MoneyService::class)->expense($books->account('expense.fuel'), 5000, today(), $books->account('cash'), null, false, 'Diesel', UploadedFile::fake()->image('receipt.jpg', 40, 40));
        });
    }

    /** @return array<string, string> every file in the zip => its content */
    protected function unzip(string $path): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $files[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();

        return $files;
    }

    public function test_download_everything_holds_every_business_table_the_fees_and_the_receipt_photos(): void
    {
        $this->records();
        $charge = $this->businessChargeFor($this->shop);
        // Another shop's fee and records are never in it
        $other = $this->staffedShop('Other Shop');
        $otherCharge = $this->businessChargeFor($other);
        BusinessContext::for($other, function () {
            Setting::query()->create(['kind' => 'farming']);
            Party::query()->create(['name' => 'Secret Supplier', 'is_supplier' => true]);
        });

        $response = $this->actingAs($this->shop)->get(route('seller.business.export'))->assertOk()->assertHeader('Content-Type', 'application/zip');
        $files = $this->unzip($response->baseResponse->getFile()->getPathname());

        // Every model in app/Business/Models has its own file, with its columns even when it has no rows
        foreach (glob(app_path('Business/Models').'/*.php') ?: [] as $file) {
            $class = 'App\\Business\\Models\\'.basename($file, '.php');
            if (! is_subclass_of($class, Model::class) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }
            $name = array_search($class, Export::FILES, true);
            $this->assertIsString($name, "{$class} is in the download");
            $this->assertArrayHasKey($name, $files);
            $this->assertStringContainsString('id', $files[$name], "{$name} has its column names");
        }
        // Which payment settled which invoice
        $this->assertStringContainsString('payment_id,doc_id,amount', $files['payment_allocations.csv']);
        $this->assertStringContainsString('200.00', $files['payment_allocations.csv']);
        $this->assertStringContainsString('fishing', $files['settings.csv']);
        $this->assertStringNotContainsString('farming', $files['settings.csv']);
        $this->assertSame(2, substr_count(trim($files['stock_counts.csv']), "\n") + 1); // header and the count
        $this->assertStringContainsString('100.000', $files['stock_count_lines.csv']);
        $this->assertStringContainsString('100.000', $files['stock_levels.csv']);
        $this->assertStringNotContainsString('Secret Supplier', $files['people.csv']);

        // The receipt photo, named in the expenses file instead of the internal path
        $expense = BusinessContext::for($this->shop, fn () => Expense::query()->firstOrFail());
        $photo = 'receipt_photos/expense-'.$expense->id.'.jpg';
        $this->assertArrayHasKey($photo, $files);
        $this->assertSame(Storage::disk('local')->get((string) $expense->receipt_path), $files[$photo]);
        $this->assertStringContainsString($photo, $files['expenses.csv']);
        $this->assertStringNotContainsString('business/', $files['expenses.csv']);

        // The shop's own fees and their receipts, nobody else's
        $number = (string) ShopFeatureCharge::findOrFail($charge)->receipt_number;
        $this->assertNotSame('', $number);
        $this->assertStringContainsString($number, $files['fees.csv']);
        $this->assertArrayHasKey('fee_receipts/'.$number.'.html', $files);
        $this->assertStringContainsString($number, $files['fee_receipts/'.$number.'.html']);
        $this->assertStringNotContainsString((string) ShopFeatureCharge::findOrFail($otherCharge)->receipt_number ?: 'no number', $files['fees.csv']);
        $this->assertSame(1, substr_count(implode('|', array_keys($files)), 'fee_receipts/'));

        // The README names every file and folder
        foreach (array_keys(array_diff_key($files, ['README.txt' => true])) as $name) {
            $this->assertStringContainsString(str_contains($name, '/') ? explode('/', $name)[0].'/' : $name, $files['README.txt'], "README names {$name}");
        }
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_staff_download_everything_without_the_owners_fees_and_receipts(): void
    {
        $this->records();
        $charge = $this->businessChargeFor($this->shop);

        foreach (['accountant', 'manager'] as $role) {
            $staff = $this->staffMember($this->shop, $role);
            // The fees and receipts are the owner's (config/shop_staff.php owner_only)
            $this->actingAs($staff)->get(route('seller.business.receipt', $charge))->assertForbidden();
            $response = $this->actingAs($staff)->get(route('seller.business.export'))->assertOk();
            $files = $this->unzip($response->baseResponse->getFile()->getPathname());
            $this->assertArrayHasKey('documents.csv', $files, "the {$role} still downloads the books");
            $this->assertArrayNotHasKey('fees.csv', $files, "the {$role} gets no fee list");
            $this->assertSame([], preg_grep('#^fee_receipts/#', array_keys($files)), "the {$role} gets no fee receipt");
            $this->assertStringNotContainsString('fee', strtolower($files['README.txt']), "the {$role}'s README names no fees");
            // A staff download sets nothing off: the receipt is numbered by the owner or an admin only
            $this->assertNull(ShopFeatureCharge::findOrFail($charge)->receipt_number);
        }

        // The owner's download has them
        $response = $this->actingAs($this->shop)->get(route('seller.business.export'))->assertOk();
        $files = $this->unzip($response->baseResponse->getFile()->getPathname());
        $number = (string) ShopFeatureCharge::findOrFail($charge)->receipt_number;
        $this->assertNotSame('', $number);
        $this->assertArrayHasKey('fees.csv', $files);
        $this->assertArrayHasKey('fee_receipts/'.$number.'.html', $files);
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_a_closed_shops_records_keep_what_a_person_owes_apart_from_what_they_are_owed(): void
    {
        Notification::fake();
        BusinessContext::for($this->shop, function () {
            Setting::query()->create(['kind' => 'fishing']);
            $books = app(Books::class);
            $books->ensureAccounts();
            // Hassan buys on account (owes 300.00) and works for the shop (owed 300.00 in wages)
            $hassan = Party::query()->create(['name' => 'Hassan Both', 'is_customer' => true, 'is_worker' => true]);
            app(DocService::class)->sale($hassan, today(), [['description' => 'Tuna loins', 'quantity' => 1000, 'unit_price' => 30000]], today()->addDays(30));
            app(WorkerService::class)->entry($hassan, 'wage', 30000, today());
            // A boat that sells to the shop (owed 120.00) and buys ice from it (owes 45.00)
            $boat = Party::query()->create(['name' => 'Boat Both Ways', 'is_supplier' => true, 'is_customer' => true]);
            app(DocService::class)->purchase($boat, today(), [['description' => 'Skipjack', 'quantity' => 1000, 'unit_price' => 12000]], today()->addDays(30));
            app(DocService::class)->sale($boat, today(), [['description' => 'Ice', 'quantity' => 1000, 'unit_price' => 4500]], today()->addDays(30));
            // As the shop's own pages see them
            $this->assertSame(30000, app(Balances::class)->owedByCustomers()->firstWhere('party.id', $hassan->id)['owed'] ?? null);
            $this->assertSame(30000, app(WorkerService::class)->wagesOwed($hassan));
        });
        app(ShopApprovalService::class)->rejectShop($this->shop, $this->admin);

        $page = $this->actingAs($this->shop->fresh())->get(route('account.business.records'))->assertOk()
            ->assertDontSee('Nobody owes you anything, and you owe nobody.')
            ->assertSee('Hassan Both')->assertSee('Boat Both Ways');
        $html = (string) $page->getContent();
        $person = function (string $name) use ($html): string {
            $this->assertSame(1, preg_match('#<li[^>]*data-records-person="\d+"[^>]*>\s*<span[^>]*>'.preg_quote(e($name), '#').'</span>.*?</li>#s', $html, $match), "{$name} is listed once");

            return $match[0];
        };
        $hassan = $person('Hassan Both');
        $this->assertStringContainsString('data-records-balance="receivable"', $hassan);
        $this->assertStringContainsString(e(__('Owes you :amount', ['amount' => Money::format(300)])), $hassan);
        $this->assertStringContainsString('data-records-balance="wages_owed"', $hassan);
        $this->assertStringContainsString(e(__('You owe :amount', ['amount' => Money::format(300)])), $hassan);
        $boat = $person('Boat Both Ways');
        $this->assertStringContainsString(e(__('Owes you :amount', ['amount' => Money::format(45)])), $boat);
        $this->assertStringContainsString(e(__('You owe :amount', ['amount' => Money::format(120)])), $boat);
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_a_closed_shop_is_told_and_finds_its_records_read_only_in_my_account_for_90_days(): void
    {
        Notification::fake();
        $this->records();
        app(ShopApprovalService::class)->rejectShop($this->shop, $this->admin);
        $shop = $this->shop->fresh();

        Notification::assertSentTo($shop, ClosedShopRecords::class, function (ClosedShopRecords $notice) use ($shop) {
            $mail = $notice->toMail($shop);
            $this->assertSame(route('account.business.records'), $mail->actionUrl);
            $this->assertStringContainsString('13 Jun 2027', implode(' ', $mail->introLines));

            return true;
        });

        // My Account has the entry, and the page shows the records read-only
        $this->actingAs($shop)->get(route('account'))->assertOk()->assertSee(route('account.business.records'), false)->assertSee('Business records');
        $page = $this->actingAs($shop)->get(route('account.business.records'))->assertOk()
            ->assertSee('Resort Kitchen')->assertSee('Ice Plant')
            ->assertSee(__('Owes you :amount', ['amount' => Money::format(300)]))
            ->assertSee(__('You owe :amount', ['amount' => Money::format(200)]))
            ->assertSee('data-stock-value="20000"', false)
            ->assertSee('data-profit="45000"', false) // 500.00 sold less 50.00 fuel
            ->assertSee('data-closed-through=""', false)
            ->assertSee('13 Jun 2027')
            ->assertSee(route('account.business.export'), false);
        preg_match('/<div[^>]*data-business-records.*?<\/main>/s', (string) $page->getContent(), $section);
        $this->assertStringNotContainsString('<form', $section[0] ?? 'missing', 'read-only: no form');
        $this->actingAs($shop)->get(route('account.business'))->assertOk()->assertSee(route('account.business.records'), false);

        // Nobody else sees it
        $customer = User::factory()->create();
        $this->actingAs($customer)->get(route('account'))->assertOk()->assertDontSee('Business records');
        $this->actingAs($customer)->get(route('account.business.records'))->assertNotFound();

        // After 90 days it is gone
        Carbon::setTestNow('2027-06-14 10:00:00');
        $this->actingAs($shop)->get(route('account.business.records'))->assertNotFound();
        $this->actingAs($shop)->get(route('account'))->assertOk()->assertDontSee('Business records');
        $this->assertSame([], BusinessContext::for($this->shop, fn () => app(BooksCheck::class)->problems()));
    }

    public function test_a_closed_shop_without_business_tools_records_gets_no_notice(): void
    {
        Notification::fake();
        app(ShopApprovalService::class)->rejectShop($this->shop, $this->admin);
        Notification::assertNotSentTo($this->shop->fresh(), ClosedShopRecords::class);
        $this->actingAs($this->shop->fresh())->get(route('account'))->assertOk()->assertDontSee('Business records');
    }

    public function test_a_suspended_shop_is_told_its_records_stay_open_while_it_is_suspended(): void
    {
        $this->records();
        // A tool switched off ten days ago: its 90 days do not make the suspended shop "closed"
        ShopFeature::where('shop_id', $this->shop->id)->where('feature', 'processing')->firstOrFail()->forceFill(['state' => 'off'])->save();
        app(ShopApprovalService::class)->suspendShop($this->shop, $this->admin);
        $shop = $this->shop->fresh();

        $this->actingAs($shop)->get(route('account.business'))->assertOk()
            ->assertDontSee('Your shop is closed')->assertSee('Your shop is suspended. You can see and download your Business tools records for as long as it is suspended.');
        $this->actingAs($shop)->get(route('account.business.records'))->assertOk()
            ->assertSee('for as long as it is suspended')->assertSee('Resort Kitchen');
        $this->actingAs($shop)->get(route('account'))->assertOk()->assertSee('Business records');
        // Still there long after
        Carbon::setTestNow('2028-03-15 10:00:00');
        $this->actingAs($shop)->get(route('account.business.records'))->assertOk();
    }

    public function test_the_support_view_opens_a_closed_or_suspended_shop_within_its_90_days(): void
    {
        $this->records();
        $this->actingAs($this->admin)->withSession(['2fa_passed' => true]);

        app(ShopApprovalService::class)->rejectShop($this->shop, $this->admin);
        $this->get(route('admin.business.support', $this->shop))->assertOk()->assertSee('Read-only, opened as support')->assertSee('All proofs pass')
            ->assertSee('This shop is closed. Its records can be opened until 13 Jun 2027.');
        $this->assertDatabaseHas('audit_logs', ['action' => 'business.support.opened', 'user_id' => $this->admin->id]);
        Carbon::setTestNow('2027-06-14 10:00:00');
        $this->get(route('admin.business.support', $this->shop))->assertNotFound();

        // A suspended shop with records: open while it is suspended
        Carbon::setTestNow('2027-03-15 10:00:00');
        $suspended = $this->staffedShop('Reef Farm');
        BusinessContext::for($suspended, fn () => Setting::query()->create(['kind' => 'farming']));
        app(ShopApprovalService::class)->suspendShop($suspended, $this->admin);
        $this->get(route('admin.business.support', $suspended))->assertOk()->assertSee('This shop is suspended.');
        // One that never used Business tools has nothing to open
        $plain = $this->staffedShop('Plain Shop');
        app(ShopApprovalService::class)->suspendShop($plain, $this->admin);
        $this->get(route('admin.business.support', $plain))->assertNotFound();
    }

    public function test_the_business_tools_help_in_dhivehi_is_right_to_left_like_the_other_guides(): void
    {
        $this->actingAs($this->shop)->withSession(['locale' => 'dv'])->get(route('seller.help.business', ['feature' => 'trips']))->assertOk()
            ->assertSee('<html lang="dv" dir="rtl">', false)->assertSee(__('Trips and shares', [], 'dv'));
        $this->actingAs($this->shop)->withSession(['locale' => 'dv'])->get(route('seller.help'))->assertOk()->assertSee('<html lang="dv" dir="rtl">', false);
        // The rest of the Seller Centre stays English, left to right
        $this->actingAs($this->shop)->withSession(['locale' => 'dv'])->get(route('seller.business.home'))->assertOk()->assertSee('<html lang="en" dir="ltr">', false);
        $this->actingAs($this->shop)->withSession(['locale' => 'en'])->get(route('seller.help.business'))->assertOk()->assertSee('<html lang="en" dir="ltr">', false);
    }

    public function test_help_is_linked_from_seller_help_and_business_tools_and_open_to_every_business_role(): void
    {
        BusinessContext::for($this->shop, fn () => Setting::query()->create(['kind' => 'fishing']));
        $help = route('seller.help.business');
        $this->actingAs($this->shop)->get(route('seller.help'))->assertOk()->assertSee($help, false)->assertSee('Business tools help');
        $this->actingAs($this->shop)->get(route('seller.business.home'))->assertOk()->assertSee($help, false);
        foreach (['manager', 'storekeeper', 'buyer', 'sales', 'accountant'] as $role) {
            $staff = $this->staffMember($this->shop, $role);
            $this->actingAs($staff)->get(route('seller.business.home'))->assertOk()->assertSee($help, false);
            $this->actingAs($staff)->get(route('seller.help'))->assertOk()->assertSee($help, false);
            $this->actingAs($staff)->get(route('seller.help.business', ['feature' => 'stock']))->assertOk()->assertSee('data-help-feature="stock"', false);
        }
    }

    public function test_each_tools_help_explains_it_with_worked_figures_and_round_one_changes(): void
    {
        BusinessContext::for($this->shop, fn () => Setting::query()->create(['kind' => 'fishing']));
        $pages = [
            'people' => ['A boat', 'A farm', 'A shop', 'statement'],
            'stock' => ['A boat', 'A farm', 'A shop', 'Undo this count', 'Undo'],
            'buying' => ['A boat', 'A farm', 'A shop', 'Save as a draft'],
            'selling' => ['A boat', 'A farm', 'A shop', 'Save as a draft', 'Online sales', 'iruali (online sales)'],
            'money' => ['A boat', 'A farm', 'A shop', 'receipt'],
            'trips' => ['A boat', 'A farm', 'Remove', 'Undo settlement'],
            'processing' => ['A boat', 'A farm', 'A shop', 'Undo this batch'],
            'staff' => ['A boat', 'A farm', 'A shop', 'Undo', 'advance'],
            'connections' => ['A boat', 'A farm', 'A shop', 'Questioned'],
        ];
        foreach ($pages as $feature => $phrases) {
            $page = $this->actingAs($this->shop)->get(route('seller.help.business', ['feature' => $feature]))->assertOk()
                ->assertSee('data-help-feature="'.$feature.'"', false)->assertSee('data-help-how', false)->assertSee('data-help-example', false);
            foreach ($phrases as $phrase) {
                $page->assertSee($phrase);
            }
            // Worked figures: each example names an amount
            preg_match_all('/data-help-example[^>]*>(.*?)<\/li>/s', (string) $page->getContent(), $examples);
            $this->assertNotEmpty($examples[1], $feature);
            foreach ($examples[1] as $example) {
                $this->assertMatchesRegularExpression('/\d/', $example, "{$feature}: an example with figures");
            }
        }
        // Round 1: three figures on the trips page add up (boat 2, captain 2, two crew 1 each of a 6,000.00 profit)
        $this->actingAs($this->shop)->get(route('seller.help.business', ['feature' => 'trips']))->assertSee('2,000.00')->assertSee('1,000.00');

        // The overview: read-only for an unpaid fee, and every Telegram button
        $overview = $this->actingAs($this->shop)->get(route('seller.help.business'))->assertOk()->assertSee('read-only')->assertSee('Nothing is deleted');
        $buttons = array_keys(TelegramMenu::BUSINESS + TelegramMenu::BUSINESS_STOCK + TelegramMenu::tripButtons('fishing'));
        foreach ($buttons as $label) {
            $overview->assertSee(trim((string) preg_replace('/^\S+\s/u', '', $label)), false);
        }
        foreach (TelegramMenu::tripButtons('farming') as $label => $command) {
            $overview->assertSee(trim((string) preg_replace('/^\S+\s/u', '', $label)), false);
        }
    }
}
