<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\PayMvQr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The national QR (PayMV QR) on a bank transfer: the account's QR text saved by an admin, shown on the order
 * page with the order's amount filled in. The text here is made up (not a real account).
 */
class PayMvQrTest extends TestCase
{
    use RefreshDatabase;

    public const TEXT = '00020101021126820014mv.favara.mpqr0108MALBMVMV0208MALBMVMV031377300001234560511+96070000001004IPAY5204000053034625403***5802MV5909TEST SHOP62340509ABC123XYZ0817Quickpay Transfer6304743E';

    public const WITH_40 = '00020101021126820014mv.favara.mpqr0108MALBMVMV0208MALBMVMV031377300001234560511+96070000001004IPAY520400005303462540540.005802MV5909TEST SHOP62340509ABC123XYZ0817Quickpay Transfer6304ED32';

    public function test_the_amount_is_filled_in_and_the_check_value_worked_out_again(): void
    {
        $this->assertTrue(PayMvQr::valid(self::TEXT));
        $this->assertFalse(PayMvQr::valid(substr(self::TEXT, 0, -1).'F'), 'a wrong check value');
        $this->assertFalse(PayMvQr::valid('https://example.com/pay'));
        $this->assertFalse(PayMvQr::valid(''));

        $this->assertNull(PayMvQr::forAmount(40), 'nothing saved, no QR');
        Setting::set(['transfer_qr_payload' => self::TEXT]);
        $this->assertSame(self::WITH_40, PayMvQr::forAmount(40));
        $this->assertTrue(PayMvQr::valid((string) PayMvQr::forAmount(1234.5)));
        $this->assertStringContainsString('54071234.50', (string) PayMvQr::forAmount(1234.5));
        $this->assertNull(PayMvQr::forAmount(0));
        // A text with no amount field gets one, before the country
        Setting::set(['transfer_qr_payload' => PayMvQr::forAmount(40)]);
        $this->assertSame(self::WITH_40, PayMvQr::forAmount(40));
        $this->assertStringStartsWith('data:image/png;base64,iVBOR', (string) PayMvQr::image(self::WITH_40));
    }

    public function test_an_admin_can_save_only_a_real_qr_text(): void
    {
        $admin = User::factory()->create(['two_factor_enabled' => true]);
        $admin->roles()->attach(Role::firstOrCreate(['name' => 'admin'], ['display_name' => 'Admin'])->id);
        $this->actingAs($admin)->withSession(['2fa_passed' => true]);

        $base = ['loyalty_spend_per_point' => 10, 'referral_referrer_points' => 100, 'referral_referee_points' => 50];
        $this->put(route('admin.settings.update'), $base + ['transfer_qr_payload' => 'not a qr text'])->assertSessionHasErrors('transfer_qr_payload');
        $this->assertNull(PayMvQr::saved());
        $this->put(route('admin.settings.update'), $base + ['transfer_qr_payload' => self::TEXT])->assertSessionHasNoErrors();
        $this->assertSame(self::TEXT, PayMvQr::saved());
        $this->get(route('admin.settings'))->assertOk()->assertSee('data-qr-saved', false);
        $this->put(route('admin.settings.update'), $base + ['transfer_qr_payload' => ''])->assertSessionHasNoErrors();
        $this->assertNull(PayMvQr::saved());
    }
}
