<?php

namespace Tests\Feature;

use App\Models\ErrorEvent;
use App\Models\Order;
use App\Models\PaymentTransaction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Open card payments BML will not let today's API key read (made with the test keys before going live, say):
 * set aside once the key is known to work, instead of an error for each of them every five minutes.
 */
class BmlRefusedKeyTest extends TestCase
{
    use RefreshDatabase;

    /** What BML answers for a transaction that does not exist: 404 when it accepts the key. */
    protected int $unknown = 404;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.bml.api_key' => 'live-key', 'services.bml.environment' => 'production', 'services.bml.base_uri' => 'https://bml.test/public']);
        Http::fake(function ($request) {
            $id = basename((string) parse_url($request->url(), PHP_URL_PATH));

            return match (true) {
                str_starts_with($id, 'old') => Http::response(['message' => 'Unauthorized'], 401),
                str_starts_with($id, 'new') => Http::response(['id' => $id, 'state' => 'INITIATED', 'amount' => 1000, 'currency' => 'MVR']),
                default => Http::response(['message' => 'x'], $this->unknown),
            };
        });
    }

    protected function payment(string $id): PaymentTransaction
    {
        $payment = PaymentTransaction::create(['order_id' => Order::factory()->create(['payment_method' => 'bml'])->id, 'gateway' => 'bml', 'transaction_id' => $id, 'local_id' => 'L'.$id, 'amount' => 1000, 'currency' => 'MVR', 'state' => 'INITIATED']);
        $payment->forceFill(['created_at' => now()->subMinutes(10)])->save();

        return $payment;
    }

    public function test_payments_made_with_other_keys_are_set_aside_when_the_key_reads_another_payment(): void
    {
        [$old1, $old2, $new] = [$this->payment('old1'), $this->payment('old2'), $this->payment('new1')];

        $this->artisan('payments:reconcile-bml')->expectsOutputToContain('2 payment(s) made with other BML keys set aside.')->assertSuccessful();

        $this->assertSame(['UNREADABLE', 'UNREADABLE', 'INITIATED'], [$old1->fresh()->state, $old2->fresh()->state, $new->fresh()->state]);
        $this->assertSame(0, ErrorEvent::count());
        // They are not asked about again
        Http::fake();
        $this->artisan('payments:reconcile-bml')->expectsOutputToContain('Checked 1 open')->assertSuccessful();
    }

    public function test_a_sandbox_payment_live_bml_does_not_know_is_set_aside_quietly(): void
    {
        // Live BML answers 404 for a transaction made with the UAT (sandbox) keys before going live
        [$sandbox, $new] = [$this->payment('sandbox1'), $this->payment('new1')];

        $this->artisan('payments:reconcile-bml')->expectsOutputToContain('1 payment(s) made with other BML keys set aside.')->assertSuccessful();

        $this->assertSame(['UNREADABLE', 'INITIATED'], [$sandbox->fresh()->state, $new->fresh()->state]);
        $this->assertSame(0, ErrorEvent::count());
    }

    public function test_with_no_other_payment_to_read_bml_is_asked_whether_it_accepts_the_key(): void
    {
        $old = $this->payment('old1');

        $this->artisan('payments:reconcile-bml')->assertSuccessful();

        $this->assertSame('UNREADABLE', $old->fresh()->state);
        $this->assertSame(0, ErrorEvent::count());
    }

    public function test_a_key_bml_refuses_altogether_is_reported_once_and_nothing_is_set_aside(): void
    {
        $this->unknown = 401;
        [$a, $b, $c] = [$this->payment('old1'), $this->payment('old2'), $this->payment('old3')];

        $this->artisan('payments:reconcile-bml')->assertSuccessful();

        $this->assertSame(['INITIATED', 'INITIATED', 'INITIATED'], [$a->fresh()->state, $b->fresh()->state, $c->fresh()->state]);
        $this->assertSame(1, ErrorEvent::count());
        $this->assertStringContainsString('BML refused the API key (HTTP 401) for all 3 open card payment(s)', (string) ErrorEvent::sole()->message);

        // Said once a day, not on every run
        $this->artisan('payments:reconcile-bml')->assertSuccessful();
        $this->assertSame(1, (int) ErrorEvent::sole()->count);
        $this->travel(25)->hours();
        $this->payment('old4');
        $this->artisan('payments:reconcile-bml')->assertSuccessful();
        $this->assertSame(2, (int) ErrorEvent::sole()->count);
    }

    public function test_the_hourly_unpaid_order_job_does_not_report_the_refused_key_for_every_order(): void
    {
        $this->unknown = 401;
        $payment = $this->payment('old1');
        $order = $payment->order;
        $order->forceFill(['status' => 'pending', 'payment_status' => 'unpaid', 'created_at' => now()->subHours(30)])->save();

        $this->artisan('orders:cancel-unpaid-card')->assertSuccessful();

        $this->assertSame(0, ErrorEvent::count());
        $this->assertSame('pending', $order->fresh()->status); // not known to be unpaid yet: kept, as before, for up to three days
    }
}
