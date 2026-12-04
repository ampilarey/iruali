<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent once a month when the listing helper's estimated spend reaches the monthly limit
 * (Admin → Listing helper → Limits): other shops stop, iruali's own shop keeps working.
 */
class AiBudgetReached extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public float $spent, public float $limit) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[iruali] Listing helper: monthly spending limit reached');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.ops.ai-budget-reached');
    }
}
