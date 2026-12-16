<?php

namespace App\Observers;

use App\Http\Controllers\PasswordResetController;
use App\Models\User;
use App\Services\SecurityAudit;

final class UserSecurityObserver
{
    public function created(User $user): void
    {
        if ($user->is_admin) {
            app(SecurityAudit::class)->record(SecurityAudit::ADMIN_CHANGED, $user->id, context: ['old' => false, 'new' => true]);
        }
    }

    public function updated(User $user): void
    {
        $audit = app(SecurityAudit::class);
        foreach ([
            'is_admin' => SecurityAudit::ADMIN_CHANGED,
            'is_blocked' => SecurityAudit::BLOCK_CHANGED,
            'chat_blocked' => SecurityAudit::CHAT_BLOCK_CHANGED,
        ] as $attribute => $event) {
            $old = (bool) $user->getOriginal($attribute);
            $new = (bool) $user->{$attribute};
            if ($user->wasChanged($attribute) && $old !== $new) {
                $audit->record($event, $user->id, context: ['old' => $old, 'new' => $new]);
                if ($attribute === 'is_blocked' && $new) {
                    $user->revokeAccessTokens();
                }
            }
        }

        if ($user->wasChanged('email')) {
            $audit->record(SecurityAudit::EMAIL_CHANGED, $user->id);
        }

        if ($user->wasChanged('password')) {
            $isReset = request()->route()?->getActionName() === PasswordResetController::class.'@reset';
            $audit->record($isReset ? SecurityAudit::PASSWORD_RESET : SecurityAudit::PASSWORD_CHANGED, $user->id);
        }
    }

    public function deleting(User $user): void
    {
        if ($user->isForceDeleting()) {
            throw new \LogicException('Use a exclusão lógica para contas de usuário.');
        }

        app(SecurityAudit::class)->record(SecurityAudit::ACCOUNT_DELETED, $user->id, context: ['soft' => true]);
        $user->revokeAccessTokens();
    }
}
