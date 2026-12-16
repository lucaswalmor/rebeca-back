<?php

namespace Tests\Feature;

use App\Mail\SecurityAuditAlert;
use App\Models\User;
use App\Services\SecurityAudit as Audit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class SecurityAuditTest extends TestCase
{
    use RefreshDatabase;

    private function user(bool $admin = false): User
    {
        $user = User::create([
            'nome' => 'Auditoria',
            'sobrenome' => 'Teste',
            'apelido' => uniqid('audit'),
            'email' => uniqid('audit').'@example.com',
            'password' => Hash::make('SenhaAuditoria-123'),
            'telefone' => '11999999999',
            'data_nascimento' => '1990-01-01',
        ]);

        // Fixture setup only: install the known admin without producing a domain event.
        $user->forceFill(['is_admin' => $admin, 'email_verified_at' => now()])->saveQuietly();

        return $user;
    }

    private function events(string $event): array
    {
        return DB::table('security_audit_logs')->where('event', $event)->orderBy('id')->get()->all();
    }

    private function single(string $event): object
    {
        $rows = $this->events($event);
        self::assertCount(1, $rows, $event);

        return $rows[0];
    }

    private function withoutSecrets(string ...$secrets): void
    {
        $json = json_encode(DB::table('security_audit_logs')->get(), JSON_THROW_ON_ERROR);
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
    }

    private function login(User $user, string $ip = '192.0.2.1', string $agent = 'Chrome/123 secret-in-header'): TestResponse
    {
        Auth::forgetGuards();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'SenhaAuditoria-123',
        ], ['User-Agent' => $agent]);
    }

    public function test_audits_login_success_failure_token_creation_and_revocation_without_secrets(): void
    {
        $user = $this->user();

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'senha-incorreta-auditoria',
        ])->assertUnprocessable();
        self::assertSame(['status' => 422], json_decode($this->single(Audit::LOGIN_FAILED)->context, true));

        $token = $this->login($user)->assertOk()->json('token');
        $login = $this->single(Audit::LOGIN_SUCCEEDED);
        self::assertSame($user->id, $login->actor_user_id);
        self::assertSame($user->id, $login->target_user_id);
        self::assertSame('192.0.2.1', $login->ip);
        self::assertSame('Chrome', $login->user_agent);
        $this->single(Audit::TOKEN_CREATED);

        $this->postJson('/api/logout', [], ['Authorization' => 'Bearer '.$token])->assertOk();
        $revocation = $this->single(Audit::TOKEN_REVOKED);
        self::assertSame($user->id, $revocation->target_user_id);
        self::assertSame(['count' => 1], json_decode($revocation->context, true));
        $this->withoutSecrets('SenhaAuditoria-123', 'senha-incorreta-auditoria', $token, $user->email, 'secret-in-header', $user->password);
    }

    public function test_admin_is_alerted_only_once_per_new_ip(): void
    {
        Mail::fake();
        $admin = $this->user(true);
        $this->login($admin)->assertOk();
        $this->login($admin)->assertOk();
        $this->login($admin, '192.0.2.2')->assertOk();

        $rows = $this->events(Audit::LOGIN_SUCCEEDED);
        self::assertCount(3, $rows);
        self::assertSame([true, false, true], array_map(
            fn ($row) => json_decode($row->context, true)['admin_new_ip'],
            $rows,
        ));
        Mail::assertSent(SecurityAuditAlert::class, 2);
        Mail::assertSent(SecurityAuditAlert::class, fn ($mail) => $mail->hasTo($admin->email));
    }

    public function test_email_password_and_reset_are_separate_events(): void
    {
        Notification::fake();
        Mail::fake();
        $user = $this->user();
        $oldEmail = $user->email;
        $token = $user->createToken('audit-test')->plainTextToken;

        $this->patchJson("/api/users/{$user->id}", [
            'email' => 'audit-altered@example.com',
            'password' => 'SenhaAlterada-123',
        ], ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->single(Audit::EMAIL_CHANGED);
        $this->single(Audit::PASSWORD_CHANGED);

        Auth::forgetGuards();
        $reset = Password::createToken($user->fresh());
        $this->postJson('/api/reset-password', [
            'email' => 'audit-altered@example.com',
            'password' => 'SenhaResetada-123',
            'password_confirmation' => 'SenhaResetada-123',
            'token' => $reset,
        ])->assertOk();

        $this->single(Audit::PASSWORD_RESET);
        $this->single(Audit::PASSWORD_CHANGED);
        $this->single(Audit::TOKEN_REVOKED);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->withoutSecrets($oldEmail, 'audit-altered@example.com', 'SenhaAlterada-123', 'SenhaResetada-123', $token, $reset);
    }

    public function test_changes_to_admin_account_block_chat_block_and_credits_are_logged_once(): void
    {
        Mail::fake();
        config(['security-audit.alert_email' => 'ops@example.com']);
        $admin = $this->user(true);
        $promoted = $this->user();
        $target = $this->user();
        $this->actingAs($admin, 'sanctum');

        $this->patchJson("/api/admin/users/{$promoted->id}/role", ['is_admin' => true])->assertOk();
        $this->patchJson("/api/admin/users/{$promoted->id}/role", ['is_admin' => true])->assertOk();
        $grant = $this->single(Audit::ADMIN_CHANGED);
        self::assertSame($admin->id, $grant->actor_user_id);
        self::assertSame($promoted->id, $grant->target_user_id);
        self::assertSame(['old' => false, 'new' => true], json_decode($grant->context, true));

        $this->postJson("/api/admin/assinantes/{$target->id}/bloquear")->assertOk();
        $this->postJson("/api/admin/assinantes/{$target->id}/bloquear")->assertOk();
        $this->single(Audit::BLOCK_CHANGED);
        $this->postJson("/api/admin/assinantes/{$target->id}/bloquear-chat")->assertOk();
        $this->postJson("/api/admin/assinantes/{$target->id}/bloquear-chat")->assertOk();
        $this->single(Audit::CHAT_BLOCK_CHANGED);
        $this->postJson("/api/admin/assinantes/{$target->id}/creditar", ['quantidade' => 10])->assertSuccessful();
        $credit = $this->single(Audit::MANUAL_CREDIT);
        self::assertSame($target->id, $credit->target_user_id);
        self::assertSame(10, json_decode($credit->context, true)['quantity']);

        Mail::assertSent(SecurityAuditAlert::class, 2);
        foreach ([Audit::ADMIN_CHANGED, Audit::MANUAL_CREDIT] as $event) {
            Mail::assertSent(SecurityAuditAlert::class, fn ($mail) => $mail->event === $event && $mail->hasTo('ops@example.com'));
        }
    }

    public function test_user_and_admin_account_deletion_keep_the_row_and_remove_access(): void
    {
        $user = $this->user();
        $token = $user->createToken('test-delete')->plainTextToken;
        $this->deleteJson("/api/users/{$user->id}", [], ['Authorization' => 'Bearer '.$token])->assertOk();
        $this->single(Audit::ACCOUNT_DELETED);
        $this->single(Audit::TOKEN_REVOKED);
        $this->assertSoftDeleted($user);
        $this->assertDatabaseCount('personal_access_tokens', 0);

        Auth::forgetGuards();
        $admin = $this->user(true);
        $subscriber = $this->user();
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/admin/assinantes/{$subscriber->id}")->assertOk();
        $this->assertSoftDeleted($subscriber);
        $events = $this->events(Audit::ACCOUNT_DELETED);
        self::assertCount(2, $events);
        self::assertSame($admin->id, $events[1]->actor_user_id);
        self::assertSame($subscriber->id, $events[1]->target_user_id);
        $this->withoutSecrets($token);
    }

    public function test_forbidden_admin_request_and_webhook_rejections_record_only_status(): void
    {
        Http::fake();
        $user = $this->user();
        $this->actingAs($user, 'sanctum')->getJson('/api/admin/assinantes')->assertForbidden();
        self::assertSame($user->id, $this->single(Audit::ADMIN_FORBIDDEN)->actor_user_id);

        $this->postJson('/api/webhooks/infinitepay', [
            'password' => 'webhook-senha-secreta',
            'token' => 'webhook-token-secreto',
            'card_number' => '4000000000000002',
            'payment_body' => ['x' => 'nao-registrar'],
        ], ['User-Agent' => 'webhook-token-secreto'])->assertStatus(400);
        $event = $this->single(Audit::WEBHOOK_REJECTED);
        self::assertSame(['status' => 400], json_decode($event->context, true));

        $this->withoutSecrets('webhook-senha-secreta', 'webhook-token-secreto', '4000000000000002', 'nao-registrar');
    }

    public function test_context_rejects_arbitrary_string_values_and_unknown_keys(): void
    {
        app(Audit::class)->record(Audit::MANUAL_CREDIT, context: [
            'quantity' => '123-token-secreto',
            'password' => 'senha-privada',
            'transaction_id' => 37,
        ]);
        self::assertSame(['transaction_id' => 37], json_decode($this->single(Audit::MANUAL_CREDIT)->context, true));
        $this->withoutSecrets('123-token-secreto', 'senha-privada');
    }

    public function test_pruning_only_removes_records_older_than_retention(): void
    {
        $this->freezeTime();
        config(['security-audit.retention_days' => 30]);

        app(Audit::class)->record(Audit::LOGIN_FAILED, context: ['status' => 422]);
        $this->travel(-30)->days();
        app(Audit::class)->record(Audit::LOGIN_FAILED, context: ['status' => 422]);
        $this->travel(-1)->days();
        app(Audit::class)->record(Audit::LOGIN_FAILED, context: ['status' => 422]);
        $this->travelBack();

        $this->artisan('security-audit:prune --dry-run')->expectsOutput('Registros elegíveis: 1')->assertSuccessful();
        $this->assertDatabaseCount('security_audit_logs', 3);
        $this->artisan('security-audit:prune')->expectsOutput('Registros apagados: 1')->assertSuccessful();
        $this->assertDatabaseCount('security_audit_logs', 2);
    }
}
