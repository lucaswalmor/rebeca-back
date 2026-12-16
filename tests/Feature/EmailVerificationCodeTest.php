<?php

namespace Tests\Feature;

use App\Mail\EmailVerificationCodeMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class EmailVerificationCodeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['email-verification.code_enabled' => true]);
        Mail::fake();
    }

    private function payload(string $email): array
    {
        return [
            'nome' => 'Teste',
            'sobrenome' => 'Confirmação',
            'apelido' => uniqid('verifica'),
            'email' => $email,
            'password' => 'fixture-password-123',
            'telefone' => '11999999999',
            'data_nascimento' => '1990-01-01',
        ];
    }

    private function posted(string $uri, array $payload = [], ?string $token = null): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson($uri, $payload, $token === null ? [] : ['Authorization' => 'Bearer '.$token]);
    }

    private function latestMail(string $email): EmailVerificationCodeMail
    {
        $mail = Mail::sent(EmailVerificationCodeMail::class)->last();
        self::assertInstanceOf(EmailVerificationCodeMail::class, $mail);
        self::assertTrue($mail->hasTo($email));
        self::assertMatchesRegularExpression('/^[0-9]{6}$/', $mail->code);

        return $mail;
    }

    public function test_new_registration_only_gets_a_restricted_session_until_the_code_is_confirmed(): void
    {
        $email = 'new@example.com';
        $register = $this->posted('/api/register', $this->payload($email))->assertCreated()
            ->assertJsonPath('email_verification_required', true)
            ->assertJsonMissingPath('token');
        $pending = $register->json('verification_token');
        $mail = $this->latestMail($email);
        $challenge = DB::table('email_verification_codes')->first();
        self::assertNotSame($mail->code, $challenge->code_digest);

        Auth::forgetGuards();
        $this->getJson('/api/user', ['Authorization' => 'Bearer '.$pending])->assertUnauthorized();

        $verify = $this->posted('/api/email/code/verify', ['code' => $mail->code], $pending)->assertOk()
            ->assertJsonPath('user.email', $email)->assertJsonStructure(['token', 'user']);
        self::assertTrue(User::where('email', $email)->firstOrFail()->hasVerifiedEmail());
        self::assertNull(DB::table('email_verification_codes')->first()->code_digest);
        $this->posted('/api/email/code/verify', ['code' => $mail->code], $pending)->assertUnauthorized();

        Auth::forgetGuards();
        $this->getJson('/api/user', ['Authorization' => 'Bearer '.$verify->json('token')])->assertOk();
        Mail::assertSent(EmailVerificationCodeMail::class, 1);
    }

    public function test_existing_unverified_user_gets_code_but_verified_user_logs_in_normally(): void
    {
        $unverified = User::create([...$this->payload('old@example.com'), 'password' => Hash::make('fixture-password-123')]);
        $verified = User::create([...$this->payload('verified@example.com'), 'password' => Hash::make('fixture-password-123')]);
        $verified->markEmailAsVerified();

        $this->posted('/api/login', ['email' => $unverified->email, 'password' => 'fixture-password-123'])
            ->assertOk()->assertJsonPath('email_verification_required', true);
        $this->latestMail($unverified->email);
        $this->posted('/api/login', ['email' => $unverified->email, 'password' => 'fixture-password-123'])
            ->assertOk()->assertJsonPath('email_verification_required', true);

        $this->posted('/api/login', ['email' => $verified->email, 'password' => 'fixture-password-123'])
            ->assertOk()->assertJsonStructure(['token', 'user'])->assertJsonMissingPath('verification_token');
        Mail::assertSent(EmailVerificationCodeMail::class, 1);
    }

    public function test_wrong_codes_are_limited_and_expired_code_requires_a_resend(): void
    {
        $this->freezeTime();
        $pending = $this->posted('/api/register', $this->payload('attempts@example.com'))->assertCreated()
            ->json('verification_token');
        $code = $this->latestMail('attempts@example.com')->code;
        $incorrect = $code === '000000' ? '111111' : '000000';

        $this->posted('/api/email/code/resend', [], $pending)->assertStatus(429);
        for ($i = 0; $i < 5; $i++) {
            $this->posted('/api/email/code/verify', ['code' => $incorrect], $pending)->assertUnprocessable();
        }
        $this->posted('/api/email/code/verify', ['code' => $code], $pending)->assertStatus(429);
        self::assertSame(5, (int) DB::table('email_verification_codes')->first()->attempts);

        $this->travel(11)->minutes();
        $this->posted('/api/email/code/verify', ['code' => $code], $pending)->assertUnprocessable();
        $this->posted('/api/email/code/resend', [], $pending)->assertOk();
        $this->posted('/api/email/code/verify', [
            'code' => $this->latestMail('attempts@example.com')->code,
        ], $pending)->assertOk();
        Mail::assertSent(EmailVerificationCodeMail::class, 2);
    }

    public function test_new_address_is_not_saved_until_it_is_confirmed_and_needs_current_password(): void
    {
        $this->freezeTime();
        $pending = $this->posted('/api/register', $this->payload('before@example.com'))->assertCreated()
            ->json('verification_token');
        $this->travel(61)->seconds();

        $this->posted('/api/email/code/change', [
            'email' => 'after@example.com', 'current_password' => 'incorrect-password',
        ], $pending)->assertUnprocessable();
        Mail::assertSent(EmailVerificationCodeMail::class, 1);
        $this->posted('/api/email/code/change', [
            'email' => 'after@example.com', 'current_password' => 'fixture-password-123',
        ], $pending)->assertOk()->assertJsonPath('verification_email', 'after@example.com');
        $this->assertDatabaseHas('users', ['email' => 'before@example.com', 'email_verified_at' => null]);
        $this->posted('/api/email/code/verify', [
            'code' => $this->latestMail('after@example.com')->code,
        ], $pending)->assertOk()->assertJsonPath('user.email', 'after@example.com');
        $this->assertDatabaseMissing('users', ['email' => 'before@example.com']);
    }
}
