<?php

namespace App\Modules\Core\Billing\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OverdueInvoiceMail extends Mailable
{
    public function __construct(
        public readonly string $company,
        public readonly string $number,
        public readonly string $amount,
        public readonly string $currency,
        public readonly string $due,
    ) {}

    public function envelope(): Envelope
    {
        /** @var string $subject */
        $subject = __('billing.overdue_subject', ['number' => $this->number]);

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(text: 'billing.overdue');
    }
}
