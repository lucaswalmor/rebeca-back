<?php

namespace App\Observers;

use App\Models\User;
use App\Services\SecurityAudit;
use Laravel\Sanctum\PersonalAccessToken;

final class AccessTokenSecurityObserver
{
    public function created(PersonalAccessToken $token): void
    {
        if ($token->tokenable_type === (new User)->getMorphClass()) {
            app(SecurityAudit::class)->record(SecurityAudit::TOKEN_CREATED, (int) $token->tokenable_id);
        }
    }

    public function deleted(PersonalAccessToken $token): void
    {
        if ($token->tokenable_type === (new User)->getMorphClass()) {
            app(SecurityAudit::class)->record(SecurityAudit::TOKEN_REVOKED, (int) $token->tokenable_id, context: ['count' => 1]);
        }
    }
}
