<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OTP;
use App\Models\Product;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Notifications\SignInCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The look every customer email shares (resources/views/vendor/mail/html, vendor/notifications/email), after
 * Bake & Grill's emails: the white logo on a navy band, the inbox preview line, the help strip with the contact
 * details from Admin → Settings, the company in the footer; and the code box and order table (App\Support\EmailParts).
 */
class CustomerEmailLookTest extends TestCase
{
    use RefreshDatabase;

    private function order(User $customer): Order
    {
        $product = Product::factory()->create(['price' => 380, 'name' => ['en' => 'Coconut oil 500 ml']]);
        $order = Order::factory()->create(['user_id' => $customer->id, 'order_number' => 'ORD-7K2M9QX', 'total_amount' => 425, 'shipping_amount' => 45, 'voucher_discount' => 0, 'points_redeemed_discount' => 0]);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'price' => 380]);

        return $order;
    }

    public function test_an_order_email_has_the_band_the_preview_line_the_table_and_the_help_strip(): void
    {
        Setting::set(['whatsapp_number' => '+960 777 0000', 'contact_phone' => '+960 300 0000', 'company_address' => 'H. Example Building, Malé']);
        $customer = User::factory()->create(['name' => 'Aishath Ali']);
        $html = (string) (new OrderPlaced($this->order($customer)))->toMail($customer)->render();

        // The band with the white logo, at the top of the card
        $this->assertStringContainsString('images/brand/iruali-logo-email-reversed.png', $html);
        // The inbox preview line: the email's first line, hidden in the message
        $this->assertMatchesRegularExpression('/<div style="[^"]*display: none;[^"]*">We have your order ORD-7K2M9QX\./', $html);
        // The items and the total as a table, not bullet lines
        $this->assertMatchesRegularExpression('/<strong[^>]*>1 ×<\/strong> Coconut oil 500 ml/u', html_entity_decode($html));
        $this->assertStringContainsString('MVR 425.00', $html);
        $this->assertStringNotContainsString('• Coconut oil', $html);
        // The help strip with the contact details from Admin → Settings, and the company in the footer
        $this->assertStringContainsString("Questions? We're happy to help.", $html);
        $this->assertStringContainsString('https://wa.me/9607770000', $html);
        $this->assertStringContainsString('tel:+9603000000', $html);
        $this->assertStringContainsString(route('complaints.create'), $html);
        $this->assertStringContainsString('H. Example Building, Malé', $html);
    }

    public function test_without_contact_details_the_strip_offers_only_what_exists(): void
    {
        $customer = User::factory()->create();
        $html = (string) (new OrderPlaced($this->order($customer)))->toMail($customer)->render();

        $this->assertStringContainsString(route('messages.support'), $html);
        $this->assertStringNotContainsString('wa.me', $html);
        $this->assertStringNotContainsString('tel:', $html);
    }

    public function test_a_sign_in_code_is_in_a_box_previewed_with_its_warning_and_has_no_help_strip(): void
    {
        $customer = User::factory()->create();
        $otp = new OTP;
        $html = (string) (new SignInCode($otp, '482913'))->toMail($customer)->render();

        $this->assertStringContainsString('dir="ltr">482913</p>', $html); // one string, so it copies without spaces
        $this->assertStringContainsString('border: 2px dashed #0B7A70', $html);
        $this->assertMatchesRegularExpression('/<div style="[^"]*display: none;[^"]*">Your sign-in code is 482913\. It expires in 10 minutes\. Never share it\./', $html);
        $this->assertStringNotContainsString("Questions? We're happy to help.", $html);
    }
}
