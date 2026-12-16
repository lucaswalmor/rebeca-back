<?php

namespace App\Services;

use App\Mail\SecurityAuditAlert;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

final class SecurityAudit
{
    public const LOGIN_SUCCEEDED = 'login.succeeded';
    public const LOGIN_FAILED = 'login.failed';
    public const TOKEN_CREATED = 'token.created';
    public const TOKEN_REVOKED = 'token.revoked';
    public const PASSWORD_CHANGED = 'account.password_changed';
    public const PASSWORD_RESET = 'account.password_reset';
    public const EMAIL_CHANGED = 'account.email_changed';
    public const ADMIN_CHANGED = 'account.is_admin_changed';
    public const BLOCK_CHANGED = 'account.is_blocked_changed';
    public const CHAT_BLOCK_CHANGED = 'account.chat_blocked_changed';
    public const MANUAL_CREDIT = 'admin.manual_credit';
    public const ACCOUNT_DELETED = 'account.deleted';
    public const ADMIN_FORBIDDEN = 'admin.forbidden';
    public const WEBHOOK_REJECTED = 'infinitepay.webhook_rejected';

    /** Numeric and boolean values only. Never forward request or model data. */
    private const CONTEXT = [
        self::LOGIN_SUCCEEDED => ['admin_new_ip' => 'bool'],
        self::LOGIN_FAILED => ['status' => 'int'],
        self::TOKEN_CREATED => [],
        self::TOKEN_REVOKED => ['count' => 'int'],
        self::PASSWORD_CHANGED => [],
        self::PASSWORD_RESET => [],
        self::EMAIL_CHANGED => [],
        self::ADMIN_CHANGED => ['old' => 'bool', 'new' => 'bool'],
        self::BLOCK_CHANGED => ['old' => 'bool', 'new' => 'bool'],
        self::CHAT_BLOCK_CHANGED => ['old' => 'bool', 'new' => 'bool'],
        self::MANUAL_CREDIT => ['quantity' => 'int', 'transaction_id' => 'int'],
        self::ACCOUNT_DELETED => ['soft' => 'bool'],
        self::ADMIN_FORBIDDEN => ['status' => 'int'],
        self::WEBHOOK_REJECTED => ['status' => 'int'],
    ];

    public function record(
        string $event,
        ?int $targetUserId = null,
        ?int $actorUserId = null,
        array $context = [],
        ?Request $request = null,
    ): void {
        $fields = self::CONTEXT[$event] ?? throw new \InvalidArgumentException('Unknown audit event.');
        $request ??= app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
        $safe = [];
        foreach ($fields as $key => $type) {
            $value = $context[$key] ?? null;
            if (($type === 'bool' && is_bool($value)) || ($type === 'int' && is_int($value))) {
                $safe[$key] = $value;
            }
        }

        DB::table('security_audit_logs')->insert([
            'event' => $event,
            'actor_user_id' => $actorUserId ?? $request?->user()?->getKey(),
            'target_user_id' => $targetUserId,
            'ip' => $this->validIp($request),
            'user_agent' => $this->clientFamily($request?->userAgent()),
            'context' => json_encode((object) $safe, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);

        if (($event === self::ADMIN_CHANGED && ($safe['new'] ?? false))
            || $event === self::MANUAL_CREDIT
            || ($event === self::LOGIN_SUCCEEDED && ($safe['admin_new_ip'] ?? false))) {
            $this->alertAfterCommit($event, $targetUserId);
        }
    }

    public function recordLogin(User $user, Request $request): void
    {
        $newIp = false;
        if ($user->isAdmin() && ($ip = $this->validIp($request)) !== null) {
            // Track seen IPs beyond log retention without persisting the IP in this table.
            $newIp = DB::table('security_admin_login_ips')->insertOrIgnore([
                'user_id' => $user->getKey(),
                'ip_hash' => hash_hmac('sha256', (string) inet_pton($ip), (string) config('app.key')),
            ]) === 1;
        }

        $this->record(self::LOGIN_SUCCEEDED, $user->id, $user->id, ['admin_new_ip' => $newIp], $request);
    }

    private function validIp(?Request $request): ?string
    {
        $ip = $request?->ip();

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    private function clientFamily(?string $agent): ?string
    {
        if ($agent === null || $agent === '') {
            return null;
        }

        // The raw user-agent is attacker-controlled and could itself carry a credential.
        foreach (['Edg/' => 'Edge', 'OPR/' => 'Opera', 'Firefox/' => 'Firefox', 'FxiOS/' => 'Firefox',
            'Chrome/' => 'Chrome', 'CriOS/' => 'Chrome', 'Safari/' => 'Safari', 'curl/' => 'curl'] as $marker => $family) {
            if (stripos($agent, $marker) !== false) {
                return $family;
            }
        }

        return 'Other';
    }

    private function alertAfterCommit(string $event, ?int $targetUserId): void
    {
        $send = static function () use ($event, $targetUserId): void {
            try {
                $address = config('security-audit.alert_email');
                $recipients = filter_var($address, FILTER_VALIDATE_EMAIL) !== false
                    ? [$address]
                    : User::query()->where('is_admin', true)->where('is_blocked', false)
                        ->whereNotNull('email_verified_at')
                        ->when($event === self::ADMIN_CHANGED, fn ($query) => $query->whereKeyNot($targetUserId))
                        ->pluck('email')->all();
                if ($recipients === []) {
                    Log::warning('security_audit_alert_no_recipient', ['event' => $event]);

                    return;
                }

                foreach ($recipients as $recipient) {
                    try {
                        Mail::to($recipient)->send(new SecurityAuditAlert($event, $targetUserId));
                    } catch (\Throwable) {
                        // Provider exceptions may include transport details. Do not log them here.
                        Log::warning('security_audit_alert_delivery_failed', ['event' => $event]);
                    }
                }
            } catch (\Throwable) {
                Log::warning('security_audit_alert_delivery_failed', ['event' => $event]);
            }
        };

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($send);
        } else {
            $send();
        }
    }
}
