<?php

namespace Tests\Feature;

use App\Models\EsimLocation;
use App\Models\EsimOrder;
use App\Models\EsimPackage;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\PaymentService;
use Illuminate\Support\Facades\Http;

/**
 * Day-pass eSIM plans: a fresh amount each day for the days the customer picks. Sold only once the owner
 * switches them on (an admin can buy one before, as a test); iruali offers eSIM Access one day's price
 * times the days, and an order eSIM Access refuses is never bought another way.
 */
class EsimDayPassTest extends EsimPurchaseTest
{
    protected EsimPackage $dayPass;

    protected function setUp(): void
    {
        parent::setUp();
        // USD 1.00 a day → MVR 16 cost, MVR 20 a day at a 25% margin
        $this->dayPass = $this->package('INP', 'IN_1_DayPass', 'India 1GB/Day', 10000, ['data_type' => 2, 'duration' => 1, 'fup_policy' => '384 Kbps']);
    }

    protected function admin(): User
    {
        $admin = User::factory()->create(['email' => 'boss@example.mv']);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);

        return $admin;
    }

    public function test_day_pass_plans_stay_hidden_from_customers_until_switched_on_but_an_admin_can_try_one(): void
    {
        $this->get(route('esim.show', 'in'))->assertOk()->assertDontSee('Or a fresh amount every day');
        $this->post(route('esim.buy', 'in'), ['package' => $this->dayPass->id, 'days' => 5, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1'])
            ->assertSessionHasErrors('package');
        $this->assertSame(0, EsimOrder::count());

        $this->actingAs($this->admin())->get(route('esim.show', 'in'))->assertOk()->assertSee('Or a fresh amount every day')->assertSee('data-esim-daily-preview', false);
        $this->get(route('admin.esim'))->assertOk()->assertSee('data-esim-daily-switch', false);
    }

    public function test_a_day_pass_is_priced_by_the_days_and_ordered_with_the_days_and_their_total(): void
    {
        Setting::set(['esim_daily_enabled' => 1]);

        $this->get(route('esim.show', 'in'))->assertOk()->assertSee('Or a fresh amount every day')->assertDontSee('data-esim-daily-preview', false)
            ->assertSee('&quot;1&quot;:&quot;MVR 20.00&quot;', false)->assertSee('&quot;30&quot;:&quot;MVR 600.00&quot;', false)->assertSee('then 384 Kbps for the rest of the day');

        $this->post(route('esim.buy', 'in'), ['package' => $this->dayPass->id, 'days' => 30, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1'])
            ->assertRedirect('https://pay.bml.test/txn_test');
        $esim = EsimOrder::latest('id')->first();
        $this->assertSame([30, 30, 300000, 600.0, 480.0], [$esim->period_num, $esim->duration, $esim->cost_units, (float) $esim->price, (float) $esim->cost]);
        $this->assertSame(600.0, (float) $esim->order->total_amount);
        $this->assertStringContainsString('30 days', (string) $esim->order->items()->first()->variant_name);
        $this->assertSame('1 GB a day', $esim->dataLabel());

        app(PaymentService::class)->confirm($esim->order);

        // eSIM Access is offered one day's price, the days, and their product as the amount
        Http::assertSent(fn ($request) => str_contains($request->url(), '/esim/order')
            && $request['amount'] === 300000
            && $request['packageInfoList'][0] == ['packageCode' => 'IN_1_DayPass', 'count' => 1, 'price' => 10000, 'periodNum' => 30]);
        $this->assertSame(EsimOrder::READY, $esim->fresh()->status);
    }

    public function test_days_outside_one_to_365_are_refused_and_a_refused_price_buys_nothing(): void
    {
        Setting::set(['esim_daily_enabled' => 1]);
        $buy = fn (int $days) => $this->post(route('esim.buy', 'in'), ['package' => $this->dayPass->id, 'days' => $days, 'name' => 'Hawwa Ali', 'email' => 'hawwa@example.mv', 'phone' => '7771234', 'confirm_contact' => '1', 'agree' => '1']);
        $buy(0)->assertSessionHasErrors('days');
        $buy(366)->assertSessionHasErrors('days');
        $this->assertSame(0, EsimOrder::count());

        // eSIM Access would charge something else for these days: nothing is bought, the order fails and is refunded
        $buy(3)->assertRedirect('https://pay.bml.test/txn_test');
        $esim = EsimOrder::latest('id')->first();
        $this->orderError = \App\Services\Esim\EsimAccessException::PRICE_CHANGED[0];
        app(PaymentService::class)->confirm($esim->order);

        $this->assertSame(EsimOrder::FAILED, $esim->fresh()->status);
        $this->assertStringContainsString('day-pass', (string) $esim->fresh()->failure);
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair) => str_contains($pair[0]->url(), '/esim/order'))->count(), 'not ordered again at another price');
    }

    public function test_the_global_plans_come_first_among_the_regions(): void
    {
        foreach ([['EU-42', 'Europe (42 areas)', 42], ['GL-139', 'Global (139 areas)', 139], ['AS-7', 'Asia (7 areas)', 7]] as [$code, $name, $n]) {
            (new EsimLocation)->forceFill(['code' => $code, 'name' => $name, 'type' => 2, 'countries' => array_fill(0, $n, ['code' => 'XX', 'name' => 'X'])])->save();
            $this->package('P'.$code, $code.'_1_7', $name.' 1GB 7Days', 50000, ['location_code' => $code, 'location' => 'XX,YY']);
        }

        $html = (string) $this->get(route('esim'))->assertOk()->getContent();
        $this->assertTrue(strpos($html, 'Global (139 areas)') < strpos($html, 'Europe (42 areas)'));
        $this->assertTrue(strpos($html, 'Europe (42 areas)') < strpos($html, 'Asia (7 areas)'));
    }
}
