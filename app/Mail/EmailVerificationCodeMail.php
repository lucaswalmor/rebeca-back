<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;

final class EmailVerificationCodeMail extends Mailable
{
    public function __construct(#[\SensitiveParameter] public readonly string $code) {}

    public function build(): self
    {
        return $this->subject('Confirme seu e-mail na Rebêca')
            ->text('emails.email-verification-code');
    }
}
