<?php

namespace Tests\Feature;

use App\Models\OTP;
use App\Models\User;
use App\Notifications\SignInCode;
use App\Services\Sms\SmsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Signing in to the account made for someone who bought a travel eSIM without signing in
 * (App\Services\Esim\EsimAccount): nothing on it is proven, so a code has to reach the email or the mobile.
 */
class EsimAccountSignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sms.driver' => 'http', 'sms.http.url' => 'https://sms.test/send', 'sms.http.body_template' => '{"to":"{to}","text":"{message}"}', 'sms.http.success_regex' => '']);
        app(SmsManager::class)->using(null);
        Http::fake(['sms.test/*' => Http::response('ok', 200)]);
        Notification::fake();
    }

    protected function made(): User
    {
        $user = new User(['name' => 'Hawwa Ali', 'phone' => '+9607771234']);
        $user->forceFill(['email' => 'hawwa@example.mv', 'email_verified_at' => null, 'phone_verified_at' => null, 'password' => Hash::make(Str::random(40)), 'has_password' => false, 'is_active' => true, 'provisional_at' => now()])->save();

        return $user;
    }

    public function test_a_code_to_the_email_signs_in_from_anywhere_and_makes_it_an_ordinary_account(): void
    {
        $user = $this->made();

        $this->post(route('login.code.send'), ['login' => 'hawwa@example.mv'])->assertSessionHas('status');
        Notification::assertSentOnDemand(SignInCode::class, fn ($n, $channels, $to) => $channels === ['mail'] && $to->routes['mail'] === 'hawwa@example.mv');
        $this->post(route('login.code.verify'), ['code' => (string) OTP::lastCodeFor(null, 'login')]);

        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertSame([true, null], [$user->isEmailVerified(), $user->provisional_at]);
    }

    public function test_typing_the_mobile_number_sends_the_code_to_the_email_not_by_sms(): void
    {
        $user = $this->made();

        // The number is not proven, so a text to it proves nothing about this account: the code goes to the email
        $this->post(route('login.phone.start'), ['login' => '7771234'])->assertSessionHas('status', "We have emailed a 6-digit code to ha\u{2022}\u{2022}\u{2022}@example.mv.");
        $this->assertSame(0, \App\Models\SmsMessage::count());
        $this->post(route('login.phone.verify'), ['code' => (string) OTP::lastCodeFor(null, 'login')]);

        $this->assertAuthenticatedAs($user);
        $this->assertNull($user->fresh()->provisional_at);
    }
}
