<?php

namespace Tests\Feature;

use App\Models\Assinatura;
use App\Models\Post;
use App\Models\User;
use App\Services\WelcomeMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $attributes = []): User
    {
        $user = new User([
            'nome' => 'Teste',
            'sobrenome' => 'Segurança',
            'apelido' => 'teste-'.uniqid(),
            'email' => uniqid('security_', true).'@example.com',
            'password' => bcrypt('password'),
            'telefone' => '11999999999',
            'data_nascimento' => '1990-01-01',
        ]);
        $user->forceFill(array_merge(['email_verified_at' => now()], $attributes));
        $user->save();

        return $user;
    }

    public function test_user_cannot_promote_self_or_create_admin_through_user_endpoints(): void
    {
        Notification::fake();
        $actor = $this->makeUser();

        $this->actingAs($actor, 'sanctum')
            ->patchJson('/api/users/'.$actor->id, ['is_admin' => true])
            ->assertOk();

        $this->assertFalse($actor->fresh()->is_admin);

        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/users/'.$actor->id, ['is_admin' => true, 'is_blocked' => true])
            ->assertOk();
        $this->assertFalse((bool) $actor->fresh()->is_admin);
        $this->assertFalse((bool) $actor->fresh()->is_blocked);

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/users', [
                'nome' => 'Novo',
                'sobrenome' => 'Usuário',
                'apelido' => 'novo-'.uniqid(),
                'email' => uniqid('new_', true).'@example.com',
                'password' => 'password123',
                'telefone' => '11999999999',
                'data_nascimento' => '1990-01-01',
                'is_admin' => true,
                'is_blocked' => true,
            ])
            ->assertCreated();

        $created = User::query()->latest('id')->first();
        $this->assertFalse((bool) $created->is_admin);
        $this->assertFalse((bool) $created->is_blocked);

        $registrationEmail = uniqid('register_', true).'@example.com';
        $this->postJson('/api/register', [
            'nome' => 'Cadastro',
            'sobrenome' => 'Teste',
            'apelido' => 'cadastro-'.uniqid(),
            'email' => $registrationEmail,
            'password' => 'password123',
            'telefone' => '11999999999',
            'data_nascimento' => '1990-01-01',
            'is_admin' => true,
        ])->assertCreated();

        $registered = User::where('email', $registrationEmail)->firstOrFail();
        $this->assertFalse((bool) $registered->is_admin);
    }

    public function test_user_cannot_update_delete_or_upload_banner_for_another_user(): void
    {
        Storage::fake('s3');
        $actor = $this->makeUser();
        $target = $this->makeUser();

        $this->actingAs($actor, 'sanctum')
            ->putJson('/api/users/'.$target->id, ['nome' => 'Invadido'])
            ->assertForbidden();

        $this->actingAs($actor, 'sanctum')
            ->deleteJson('/api/users/'.$target->id)
            ->assertForbidden();

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/users/'.$target->id.'/upload-banner', [
                'banner' => UploadedFile::fake()->image('banner.jpg'),
            ])
            ->assertForbidden();

        $this->actingAs($actor, 'sanctum')
            ->postJson('/api/users/'.$target->id.'/upload-avatar', [
                'avatar' => UploadedFile::fake()->image('avatar.jpg'),
            ])
            ->assertForbidden();
    }

    public function test_user_without_admin_role_cannot_access_admin_routes_or_publish_posts(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/users')
            ->assertForbidden();

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/admin/users/'.$user->id.'/role', ['is_admin' => true])
            ->assertForbidden();

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/admin/users/'.$user->id.'/pricing', ['valor_assinatura_mensal' => 1])
            ->assertForbidden();

        $this->actingAs($user, 'sanctum')->getJson('/api/admin/assinantes')->assertForbidden();
        $this->actingAs($user, 'sanctum')->getJson('/api/admin/ai-chat')->assertForbidden();
        $this->actingAs($user, 'sanctum')->getJson('/api/admin/whatsapp')->assertForbidden();
        $this->actingAs($user, 'sanctum')->getJson('/api/admin/lives/current')->assertForbidden();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/posts', ['description' => 'Post não autorizado'])
            ->assertForbidden();
    }


    public function test_blocked_admin_is_not_authorized_as_admin(): void
    {
        $blockedAdmin = $this->makeUser(['is_admin' => true, 'is_blocked' => true]);

        $this->assertFalse($blockedAdmin->isAdmin());

        $this->actingAs($blockedAdmin, 'sanctum')
            ->getJson('/api/admin/assinantes')
            ->assertForbidden();
    }

    public function test_blocked_user_cannot_login_or_use_existing_token(): void
    {
        $user = $this->makeUser();
        $user->is_blocked = true;
        $user->save();
        $token = $user->createToken('old-device')->plainTextToken;

        $this->postJson('/api/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertUnprocessable();

        $this->withToken($token)->getJson('/api/user')->assertForbidden();
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $user->id]);
    }

    public function test_forged_infinitepay_webhook_does_not_approve_subscription(): void
    {
        $user = $this->makeUser();
        $subscription = Assinatura::create([
            'user_id' => $user->id,
            'data_inicio' => now(),
            'data_fim' => now()->addMonth(),
            'tipo_assinatura' => 'mensal',
            'status' => 'pendente',
            'order_nsu' => 'order-forged-'.uniqid(),
            'valor' => 10,
            'plano' => '1_mes',
        ]);

        Http::fake([
            '*payment_check' => Http::response([
                'success' => true,
                'paid' => false,
                'amount' => 1000,
                'paid_amount' => 1000,
                'installments' => 1,
                'capture_method' => 'pix',
            ], 200),
        ]);

        $this->postJson('/api/webhooks/infinitepay', [
            'invoice_slug' => 'forged-slug',
            'amount' => 1000,
            'paid_amount' => 1000,
            'installments' => 1,
            'capture_method' => 'pix',
            'transaction_nsu' => 'forged-transaction-'.uniqid(),
            'order_nsu' => $subscription->order_nsu,
        ])->assertBadRequest();

        $this->assertDatabaseHas('assinaturas', [
            'id' => $subscription->id,
            'status' => 'pendente',
        ]);
    }

    public function test_verified_infinitepay_webhook_is_idempotent(): void
    {
        $user = $this->makeUser();
        $subscription = Assinatura::create([
            'user_id' => $user->id,
            'data_inicio' => now(),
            'data_fim' => now()->addMonth(),
            'tipo_assinatura' => 'mensal',
            'status' => 'pendente',
            'order_nsu' => 'order-valid-'.uniqid(),
            'valor' => 10,
            'plano' => '1_mes',
        ]);

        Http::fake([
            '*payment_check' => Http::response([
                'success' => true,
                'paid' => true,
                'amount' => 1000,
                'paid_amount' => 1000,
                'installments' => 1,
                'capture_method' => 'pix',
            ], 200),
        ]);

        $welcome = \Mockery::mock(WelcomeMessageService::class);
        $welcome->shouldReceive('sendOnFirstSubscription')->once();
        $this->app->instance(WelcomeMessageService::class, $welcome);

        $payload = [
            'invoice_slug' => 'valid-slug',
            'amount' => 1000,
            'paid_amount' => 1000,
            'installments' => 1,
            'capture_method' => 'pix',
            'transaction_nsu' => 'transaction-'.uniqid(),
            'order_nsu' => $subscription->order_nsu,
        ];

        $this->postJson('/api/webhooks/infinitepay', $payload)->assertOk();
        $this->postJson('/api/webhooks/infinitepay', $payload)->assertOk();

        $this->assertDatabaseHas('assinaturas', [
            'id' => $subscription->id,
            'status' => 'aprovado',
        ]);
        $this->assertDatabaseCount('infinitepay_webhook_events', 1);
    }

    public function test_post_upload_rejects_oversized_and_invalid_mime_files(): void
    {
        Storage::fake('s3');
        $user = $this->makeUser();
        $post = Post::create([
            'user_id' => $user->id,
            'tipo_post' => 2,
            'description' => 'Post de teste',
            'preco' => 0,
            'status' => 'ativo',
            'is_fixed' => false,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/posts/'.$post->id.'/media', [
                'media' => [UploadedFile::fake()->image('large.jpg')->size(20481)],
            ])
            ->assertUnprocessable();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/posts/'.$post->id.'/media', [
                'media' => [UploadedFile::fake()->create('payload.txt', 10, 'text/plain')],
            ])
            ->assertUnprocessable();
    }
}
