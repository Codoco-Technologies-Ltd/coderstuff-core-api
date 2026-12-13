<?php

namespace App\Modules\Core\Identity\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class InvitationMail extends Mailable
{
    public function __construct(public readonly string $company, public readonly string $link) {}

    public function envelope(): Envelope
    {
        /** @var string $subject */
        $subject = __('identity.invitation_subject', ['company' => $this->company]);

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(text: 'identity.invitation');
    }
}
