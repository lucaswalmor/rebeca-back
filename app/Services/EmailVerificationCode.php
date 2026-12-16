<?php

namespace App\Services;

use App\Mail\EmailVerificationCodeMail;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\PersonalAccessToken;

final class EmailVerificationCode
{
    public const ABILITY = 'email:verify-code';
    private const TABLE = 'email_verification_codes';
    private const TTL_MINUTES = 10;
    private const RESEND_SECONDS = 60;
    private const MAX_SENDS_PER_HOUR = 5;
    private const MAX_ATTEMPTS = 5;

    public static function isPendingToken(?object $token): bool
    {
        return $token instanceof PersonalAccessToken && in_array(self::ABILITY, $token->abilities ?? [], true);
    }

    /** Create a verification-only session for a user who proved their credentials. */
    public function start(User $user): array
    {
        return DB::transaction(function () use ($user): array {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($locked->is_blocked, 403);
            $token = $locked->createToken('email-verification', [self::ABILITY], now()->addMinutes(30))->plainTextToken;
            [$state] = $this->prepare($locked, onlyIfMissing: true);

            return [
                'email_verification_required' => true,
                'verification_token' => $token,
                ...$state,
            ];
        });
    }

    public function send(User $user, ?string $email = null, #[\SensitiveParameter] ?string $currentPassword = null): array
    {
        return DB::transaction(function () use ($user, $email, $currentPassword): array {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);
            abort_if($locked->is_blocked, 403);
            if ($email !== null) {
                if (! Hash::check($currentPassword ?? '', $locked->password)) {
                    return [['message' => 'A senha atual está incorreta.'], 422];
                }
                if (User::withTrashed()->where('email', $email)->whereKeyNot($locked->id)->exists()) {
                    return [['message' => 'Não foi possível usar esse e-mail.'], 422];
                }
            }

            return $this->prepare($locked, $email);
        });
    }

    private function prepare(User $user, ?string $email = null, bool $onlyIfMissing = false): array
    {
        $row = DB::table(self::TABLE)->where('user_id', $user->id)->first();
        $now = now();
        $last = $row?->last_sent_at ? Carbon::parse($row->last_sent_at) : null;
        $initialEmail = $row?->original_email === $user->email ? $row->email : $user->email;
        $target = $email ?? $initialEmail;
        $expires = $row?->expires_at ? Carbon::parse($row->expires_at) : null;
        $cooldown = $last === null ? 0 : max(0, (int) ceil($now->diffInSeconds($last->copy()->addSeconds(self::RESEND_SECONDS), false)));
        $window = $row ? Carbon::parse($row->send_window_at) : $now;
        $sends = $row && $window->copy()->addHour()->isAfter($now) ? (int) $row->sends : 0;
        $limit = $sends >= self::MAX_SENDS_PER_HOUR
            ? max(0, (int) ceil($now->diffInSeconds($window->copy()->addHour(), false))) : 0;
        $wait = max($cooldown, $limit);
        if ($wait > 0 || ($onlyIfMissing && $row?->original_email === $user->email && $expires?->isAfter($now))) {
            return [
                ['verification_email' => $initialEmail, 'retry_after' => $wait, 'message' => 'Aguarde antes de solicitar outro código.'],
                $onlyIfMissing ? 200 : 429,
            ];
        }

        $code = sprintf('%06d', random_int(0, 999999));
        $nonce = bin2hex(random_bytes(32));
        DB::table(self::TABLE)->updateOrInsert(['user_id' => $user->id], [
            'original_email' => $user->email,
            'email' => $target,
            'nonce' => $nonce,
            'code_digest' => $this->digest($user->id, $nonce, $code),
            'expires_at' => $now->copy()->addMinutes(self::TTL_MINUTES),
            'last_sent_at' => $now,
            'send_window_at' => $sends === 0 ? $now : $window,
            'sends' => $sends + 1,
            'attempts' => 0,
        ]);

        DB::afterCommit(static function () use ($target, $code): void {
            try {
                Mail::mailer('resend')->to($target)->send(new EmailVerificationCodeMail($code));
            } catch (\Throwable) {
                Log::warning('email_verification_code_delivery_failed');
            }
        });

        return [['verification_email' => $target, 'retry_after' => self::RESEND_SECONDS], 200];
    }

    /** Five guesses per code. Return errors after committing the failure counter. */
    public function verify(User $user, #[\SensitiveParameter] string $code): array
    {
        try {
            return DB::transaction(function () use ($user, $code): array {
                $locked = User::query()->lockForUpdate()->findOrFail($user->id);
                abort_if($locked->is_blocked, 403);
                $row = DB::table(self::TABLE)->where('user_id', $locked->id)->first();
                if (! $row || ! $row->code_digest || ! $row->expires_at || Carbon::parse($row->expires_at)->lessThanOrEqualTo(now())
                    || $row->original_email !== $locked->email) {
                    return [['message' => 'O código expirou. Solicite um novo.'], 422];
                }
                if ((int) $row->attempts >= self::MAX_ATTEMPTS) {
                    return [['message' => 'Limite de tentativas atingido. Solicite um novo código.'], 429];
                }
                if (! hash_equals($row->code_digest, $this->digest($locked->id, $row->nonce, $code))) {
                    DB::table(self::TABLE)->where('user_id', $locked->id)->increment('attempts');

                    return [['message' => 'Código incorreto. Confira e tente novamente.'], 422];
                }
                $locked->forceFill(['email' => $row->email, 'email_verified_at' => now()])->save();
                // Keep only the rate-limit metadata; a consumed code can never be reused.
                DB::table(self::TABLE)->where('user_id', $locked->id)->update([
                    'original_email' => $locked->email,
                    'email' => $locked->email,
                    'nonce' => null,
                    'code_digest' => null,
                    'expires_at' => null,
                    'attempts' => 0,
                ]);
                $count = $locked->tokens()->whereJsonContains('abilities', self::ABILITY)->delete();
                if ($count > 0) {
                    app(SecurityAudit::class)->record(SecurityAudit::TOKEN_REVOKED, $locked->id, context: ['count' => $count]);
                }
                $token = $locked->createToken('auth-token')->plainTextToken;
                app(SecurityAudit::class)->recordLogin($locked, request());

                return [['token' => $token, 'user' => $locked], 200];
            });
        } catch (UniqueConstraintViolationException) {
            return [['message' => 'Não foi possível usar esse e-mail. Solicite um código para outro endereço.'], 409];
        }
    }

    private function digest(int $userId, string $nonce, #[\SensitiveParameter] string $code): string
    {
        $key = (string) config('app.key');
        if ($key === '') {
            throw new \LogicException('APP_KEY must be configured for email verification.');
        }

        return hash_hmac('sha256', "email-code:{$userId}:{$nonce}:{$code}", $key);
    }
}
