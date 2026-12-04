<?php

namespace Tests\Feature;

use App\Mail\ComplaintsDigest;
use App\Mail\ErrorDigest;
use App\Mail\PaymentErrorAlert;
use App\Mail\ReadyCheckTestMail;
use App\Mail\RefundsSummary;
use App\Mail\RestoreDrillReport;
use App\Mail\SmsLimitReached;
use App\Mail\StaffAccountLocked;
use App\Models\ErrorEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The team emails (resources/views/mail/ops) look like the customer emails: the white logo on a navy band at
 * the top of a white card, and a footer (mail.ops._layout), and none of them scrolls a phone sideways because of a
 * long file path or address.
 */
class TeamEmailsLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_team_email_uses_the_shared_look(): void
    {
        $event = ErrorEvent::create(['fingerprint' => sha1('x'), 'exception_class' => 'RuntimeException', 'message' => 'BML refused the API key', 'file' => base_path('app/Console/Commands/ReconcileBmlPayments.php'), 'line' => 68, 'count' => 2, 'first_seen_at' => now()->subDay(), 'last_seen_at' => now()]);
        $mails = [
            new ErrorDigest(collect([$event]), collect([$event]), 1),
            new PaymentErrorAlert($event),
            new ComplaintsDigest('weekly', ['new' => 3, 'resolved' => 2, 'open' => 1, 'ratings' => 14, 'average' => 4.6, 'low' => 1, 'categories' => ['Delivery' => 2]]),
            new ComplaintsDigest('overdue', ['complaints' => [['url' => 'https://iruali.mv/admin/complaints/1', 'reference' => 'CMP-1', 'category' => 'Delivery', 'name' => 'Aishath', 'sent' => '1 Dec']]]),
            new RefundsSummary(['date' => '3 Dec 2026', 'refunded' => [], 'due_count' => 1, 'due_total' => 425.0, 'waiting_approval' => 0]),
            new RestoreDrillReport(['ok' => false, 'backup' => null, 'disk' => 'local', 'drill_database' => null, 'tables' => 0, 'error' => 'No backup found', 'counts' => [], 'steps' => ['Looked for a backup']]),
            new SmsLimitReached(500, 500),
            new StaffAccountLocked('Mariyam', 'mariyam@iruali.mv', '103.110.109.4', now()->addMinutes(15)),
            new ReadyCheckTestMail,
        ];

        foreach ($mails as $mail) {
            $html = $mail->render();
            $name = class_basename($mail);
            $this->assertStringContainsString('images/brand/iruali-logo-email-reversed.png', $html, $name.' has the logo');
            $this->assertStringContainsString('background-color:#0F2A3A', $html, $name.' has the navy band');
            $this->assertStringContainsString('team email, sent to', $html, $name.' has the footer');
            $this->assertSame(1, substr_count($html, '<html'), $name.' is one page, not a page inside a page');
        }

        // Long file paths and addresses break inside their cell instead of widening the email
        $this->assertStringContainsString('word-break:break-all;">app/Console/Commands/ReconcileBmlPayments.php:68', (new PaymentErrorAlert($event))->render());
        // A failed restore drill still says so in red, a passed one in green
        $this->assertStringContainsString('color:#b91c1c;">Backup restore drill FAILED', $mails[5]->render());
    }
}
