<?php

namespace Tests\Feature\Business;

use App\Business\Billing\ShopFeature;
use App\Business\Models\Account;
use App\Business\Models\Doc;
use App\Business\Models\Party;
use App\Business\Models\Setting;
use App\Business\Services\Books;
use App\Business\Services\DocService;
use App\Business\Services\PaymentService;
use App\Business\Support\BusinessContext;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\ActsAsShopStaff;
use Tests\TestCase;

/** The reviewer's own checks of Business tools → Buying and Selling. */
class ReviewDocsTest extends TestCase
{
    use ActsAsShopStaff, RefreshDatabase;

    protected User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->staffedShop('Catch N Go');
        foreach (['stock', 'buying', 'selling'] as $feature) {
            ShopFeature::updateOrCreate(['shop_id' => $this->shop->id, 'feature' => $feature], ['state' => 'on', 'billing_from' => now()->toDateString()]);
        }
        BusinessContext::set($this->shop);
        Setting::query()->create(['kind' => 'fishing']);
        app(Books::class)->ensureAccounts();
    }

    protected function tearDown(): void
    {
        BusinessContext::clear();
        parent::tearDown();
    }

    /** A post that dies of something other than a refusal gives the draft back: it can be posted or deleted again. */
    public function test_a_draft_is_given_back_when_posting_it_fails_unexpectedly(): void
    {
        $lines = [['description' => 'Rope', 'quantity' => 1000, 'unit_price' => 5000]];
        $form = ['date' => now()->toDateString(), 'lines' => [['description' => 'Rope', 'quantity' => '1', 'unit_price' => '50']], 'paid' => '50', 'account_id' => Account::query()->where('key', 'cash')->value('id'), 'method' => 'cash'];
        $supplier = Party::query()->create(['name' => 'Ali', 'is_supplier' => true]);
        $customer = Party::query()->create(['name' => 'Mariyam', 'is_customer' => true]);
        $purchase = app(DocService::class)->saveDraft('purchase', $supplier, now(), $lines);
        $sale = app(DocService::class)->saveDraft('sale', $customer, now(), $lines);

        $this->mock(PaymentService::class, fn ($mock) => $mock->shouldReceive('record')->andThrow(new \RuntimeException('The database went away')));

        $this->actingAs($this->shop)->post(route('seller.business.purchases.store'), $form + ['party_id' => $supplier->id, 'draft_id' => $purchase->id])->assertStatus(500);
        $this->actingAs($this->shop)->post(route('seller.business.invoices.store'), $form + ['party_id' => $customer->id, 'draft_id' => $sale->id])->assertStatus(500);
        BusinessContext::set($this->shop);

        $this->assertSame('draft', Doc::query()->findOrFail($purchase->id)->status);
        $this->assertSame('draft', Doc::query()->findOrFail($sale->id)->status);
        $this->assertSame(0, Doc::query()->where('status', 'posted')->count());
    }
}
