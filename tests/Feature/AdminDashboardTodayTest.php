<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The admin dashboard's "Today" section (orders in, money paid, what waits for a transfer) and the payment
 * state beside each recent order.
 */
class AdminDashboardTodayTest extends TestCase
{
    use RefreshDatabase;

    protected function staff(string $role): User
    {
        $user = User::factory()->create(['two_factor_enabled' => true]);
        $user->roles()->attach(Role::firstOrCreate(['name' => $role], ['display_name' => ucfirst($role)])->id);

        return $user;
    }

    public function test_today_shows_what_was_paid_and_what_waits_and_guest_orders_count(): void
    {
        $buyer = User::factory()->create();
        User::factory()->create(['is_smoke_test' => true]); // with a smoke-test user, guest orders used to drop out of every count
        Order::factory()->create(['user_id' => $buyer->id, 'total_amount' => 100, 'payment_method' => 'bml', 'status' => 'delivered', 'payment_status' => 'paid', 'paid_at' => now()]);
        Order::factory()->create(['user_id' => null, 'guest_email' => 'g@example.mv', 'guest_name' => 'Guest Buyer', 'total_amount' => 40, 'payment_method' => 'bml', 'status' => 'delivered', 'payment_status' => 'paid', 'paid_at' => now()]);
        Order::factory()->create(['user_id' => $buyer->id, 'total_amount' => 50, 'payment_method' => 'bml', 'status' => 'delivered', 'payment_status' => 'paid', 'paid_at' => now()->subDay(), 'created_at' => now()->subDay()]);
        Order::factory()->create(['user_id' => $buyer->id, 'total_amount' => 70, 'payment_method' => 'bml', 'status' => 'delivered', 'payment_status' => 'paid', 'paid_at' => now()->subDays(10), 'created_at' => now()->subDays(10)]);
        Order::factory()->create(['user_id' => $buyer->id, 'total_amount' => 38, 'payment_method' => 'transfer', 'payment_status' => 'pending', 'status' => 'pending', 'payment_slip_uploaded_at' => now(), 'payment_slip_path' => 'payment-slips/x.jpg']);
        Order::factory()->create(['user_id' => $buyer->id, 'total_amount' => 999, 'payment_method' => 'transfer', 'payment_status' => 'pending', 'status' => 'cancelled']);

        $response = $this->actingAs($this->staff('admin'))->withSession(['2fa_passed' => true])->get(route('admin.dashboard'))->assertOk();
        $today = $response->viewData('today');
        $this->assertSame([4, 140.0, 50.0, 190.0, 1, 38.0], [$today['orders'], $today['sales'], $today['yesterday'], $today['week'], $today['waiting_count'], $today['waiting_amount']]);
        $this->assertSame(6, $response->viewData('stats')['total_orders']);
        $response->assertSee('data-today', false)->assertSee('MVR 140.00')->assertSee('+180% on yesterday')->assertSee('1 order by transfer or cash')
            ->assertSee('Slip to check')->assertSee('Paid')->assertSee('Guest Buyer');
    }

    public function test_staff_who_may_not_see_analytics_do_not_see_the_money(): void
    {
        $this->actingAs($this->staff('support'))->withSession(['2fa_passed' => true])->get(route('admin.dashboard'))->assertOk()->assertDontSee('data-today', false);
    }
}
