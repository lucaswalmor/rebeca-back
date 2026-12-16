<?php

namespace App\Mail;

use App\Services\SecurityAudit;
use Illuminate\Mail\Mailable;

final class SecurityAuditAlert extends Mailable
{
    public function __construct(
        public readonly string $event,
        public readonly ?int $targetUserId,
    ) {}

    public function build(): self
    {
        $title = match ($this->event) {
            SecurityAudit::ADMIN_CHANGED => 'Permissão de administração concedida',
            SecurityAudit::MANUAL_CREDIT => 'Crédito manual registrado',
            SecurityAudit::LOGIN_SUCCEEDED => 'Login administrativo de um IP novo',
        };

        return $this->subject('Alerta de segurança: '.$title)
            ->text('emails.security-audit-alert', ['title' => $title]);
    }
}
