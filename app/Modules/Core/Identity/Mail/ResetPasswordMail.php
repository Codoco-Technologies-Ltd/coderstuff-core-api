<?php

namespace App\Modules\Core\Identity\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class ResetPasswordMail extends Mailable
{
    public function __construct(public readonly string $link) {}

    public function envelope(): Envelope
    {
        /** @var string $subject */
        $subject = __('identity.reset_subject');

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(text: 'identity.reset');
    }
}
