<?php

namespace Tests\Feature;

use App\Models\Assinatura;
use App\Models\Post;
use App\Models\PostCompra;
use App\Models\PostMedia;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PostAccessTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(array $overrides = []): User
    {
        $user = User::create(array_merge([
            'nome' => 'Teste',
            'sobrenome' => 'User',
            'apelido' => 'teste'.uniqid(),
            'email' => uniqid('user_', true).'@example.com',
            'password' => bcrypt('password'),
            'telefone' => '11999999999',
            'data_nascimento' => '1990-01-01',
            'is_admin' => false,
        ], $overrides));
        if (array_key_exists('is_admin', $overrides)) {
            $user->is_admin = (bool) $overrides['is_admin'];
            $user->save();
        }

        $user->email_verified_at = now();
        $user->save();
        return $user;
    }

    private function createPostWithMedia(User $author): Post
    {
        $post = Post::create([
            'user_id' => $author->id,
            'tipo_post' => 2,
            'description' => 'Post de teste',
            'preco' => 19.90,
            'status' => 'ativo',
            'is_fixed' => false,
        ]);

        PostMedia::create([
            'post_id' => $post->id,
            'path' => 'posts/preview.jpg',
            'tipo' => 'image',
            'ordem' => 0,
            'is_preview' => true,
        ]);

        PostMedia::create([
            'post_id' => $post->id,
            'path' => 'posts/exclusivo-1.jpg',
            'tipo' => 'image',
            'ordem' => 1,
            'is_preview' => false,
        ]);

        PostMedia::create([
            'post_id' => $post->id,
            'path' => 'posts/exclusivo-2.jpg',
            'tipo' => 'image',
            'ordem' => 2,
            'is_preview' => false,
        ]);

        return $post;
    }

    public function test_admin_ve_toda_midia_liberada(): void
    {
        $admin = $this->createUser([
            'is_admin' => true,
            'apelido' => 'admin',
            'email' => 'admin@example.com',
        ]);
        $this->createPostWithMedia($admin);

        Sanctum::actingAs($admin);

        $response = $this->getJson('/api/posts');

        $response->assertOk();
        $post = $response->json('data.0');

        $this->assertTrue($post['has_full_access']);
        $this->assertTrue($post['has_preview_access']);
        $this->assertFalse($post['is_locked']);
        $this->assertCount(3, $post['media']);
    }

    public function test_visitante_nao_ve_previa_nem_exclusivo(): void
    {
        $author = $this->createUser(['apelido' => 'author', 'email' => 'author@example.com']);
        $this->createPostWithMedia($author);

        $response = $this->getJson('/api/posts');

        $response->assertOk();
        $post = $response->json('data.0');

        $this->assertFalse($post['has_full_access']);
        $this->assertFalse($post['has_preview_access']);
        $this->assertTrue($post['is_locked']);
        $this->assertCount(0, $post['media']);
        $this->assertNull($post['preview']);
    }

    public function test_assinante_ve_apenas_previa(): void
    {
        $author = $this->createUser(['apelido' => 'author2', 'email' => 'author2@example.com']);
        $subscriber = $this->createUser(['apelido' => 'sub', 'email' => 'sub@example.com']);
        $this->createPostWithMedia($author);

        Assinatura::create([
            'user_id' => $subscriber->id,
            'data_inicio' => now()->subDay(),
            'data_fim' => now()->addMonth(),
            'tipo_assinatura' => 'mensal',
            'status' => 'aprovado',
            'order_nsu' => 'order-sub-1',
            'valor' => 29.90,
            'plano' => '1_mes',
        ]);

        Sanctum::actingAs($subscriber);

        $response = $this->getJson('/api/posts');

        $response->assertOk();
        $post = $response->json('data.0');

        $this->assertTrue($post['has_preview_access']);
        $this->assertFalse($post['has_full_access']);
        $this->assertTrue($post['is_locked']);
        $this->assertCount(1, $post['media']);
        $this->assertTrue($post['media'][0]['is_preview']);
    }

    public function test_assinante_com_compra_ve_previa_e_conteudo_exclusivo(): void
    {
        $author = $this->createUser(['apelido' => 'author3', 'email' => 'author3@example.com']);
        $buyer = $this->createUser(['apelido' => 'buyer', 'email' => 'buyer@example.com']);
        $postModel = $this->createPostWithMedia($author);

        Assinatura::create([
            'user_id' => $buyer->id,
            'data_inicio' => now()->subDay(),
            'data_fim' => now()->addMonth(),
            'tipo_assinatura' => 'mensal',
            'status' => 'aprovado',
            'order_nsu' => 'order-buyer-1',
            'valor' => 29.90,
            'plano' => '1_mes',
        ]);

        PostCompra::create([
            'user_id' => $buyer->id,
            'post_id' => $postModel->id,
            'order_nsu' => 'post-buyer-1',
            'valor' => 19.90,
            'status' => 'aprovado',
            'payment_date' => now(),
        ]);

        Sanctum::actingAs($buyer);

        $response = $this->getJson('/api/posts');

        $response->assertOk();
        $post = $response->json('data.0');

        $this->assertTrue($post['has_preview_access']);
        $this->assertTrue($post['has_full_access']);
        $this->assertFalse($post['is_locked']);
        $this->assertCount(3, $post['media']);
        $this->assertTrue($post['media'][0]['is_preview']);
        $this->assertFalse($post['media'][1]['is_preview']);
    }

    public function test_assinante_ve_post_somente_previa_como_liberado(): void
    {
        $author = $this->createUser(['apelido' => 'author4', 'email' => 'author4@example.com']);
        $subscriber = $this->createUser(['apelido' => 'sub2', 'email' => 'sub2@example.com']);

        $post = Post::create([
            'user_id' => $author->id,
            'tipo_post' => 2,
            'description' => 'Post só prévia',
            'preco' => 0,
            'status' => 'ativo',
            'is_fixed' => false,
        ]);

        PostMedia::create([
            'post_id' => $post->id,
            'path' => 'posts/preview-only.jpg',
            'tipo' => 'image',
            'ordem' => 0,
            'is_preview' => true,
        ]);

        Assinatura::create([
            'user_id' => $subscriber->id,
            'data_inicio' => now()->subDay(),
            'data_fim' => now()->addMonth(),
            'tipo_assinatura' => 'mensal',
            'status' => 'aprovado',
            'order_nsu' => 'order-sub-previa',
            'valor' => 29.90,
            'plano' => '1_mes',
        ]);

        Sanctum::actingAs($subscriber);

        $response = $this->getJson('/api/posts');

        $response->assertOk();
        $data = $response->json('data.0');

        $this->assertTrue($data['has_preview_access']);
        $this->assertTrue($data['has_full_access']);
        $this->assertFalse($data['is_locked']);
        $this->assertCount(1, $data['media']);
        $this->assertTrue($data['media'][0]['is_preview']);
        $this->assertSame(0, $data['media_count']);
    }

    public function test_assinante_ve_todas_as_previas_quando_ha_conteudo_exclusivo(): void
    {
        $author = $this->createUser(['apelido' => 'author5', 'email' => 'author5@example.com']);
        $subscriber = $this->createUser(['apelido' => 'sub3', 'email' => 'sub3@example.com']);

        $post = Post::create([
            'user_id' => $author->id,
            'tipo_post' => 2,
            'description' => 'Post com várias prévias',
            'preco' => 29.90,
            'status' => 'ativo',
            'is_fixed' => false,
        ]);

        PostMedia::create([
            'post_id' => $post->id,
            'path' => 'posts/preview-1.jpg',
            'tipo' => 'image',
            'ordem' => 1,
            'is_preview' => true,
        ]);

        PostMedia::create([
            'post_id' => $post->id,
            'path' => 'posts/preview-2.jpg',
            'tipo' => 'image',
            'ordem' => 2,
            'is_preview' => true,
        ]);

        PostMedia::create([
            'post_id' => $post->id,
            'path' => 'posts/exclusivo.jpg',
            'tipo' => 'image',
            'ordem' => 3,
            'is_preview' => false,
        ]);

        Assinatura::create([
            'user_id' => $subscriber->id,
            'data_inicio' => now()->subDay(),
            'data_fim' => now()->addMonth(),
            'tipo_assinatura' => 'mensal',
            'status' => 'aprovado',
            'order_nsu' => 'order-sub-multi-previa',
            'valor' => 29.90,
            'plano' => '1_mes',
        ]);

        Sanctum::actingAs($subscriber);

        $response = $this->getJson('/api/posts');

        $response->assertOk();
        $data = $response->json('data.0');

        $this->assertTrue($data['has_preview_access']);
        $this->assertFalse($data['has_full_access']);
        $this->assertTrue($data['is_locked']);
        $this->assertCount(2, $data['media']);
        $this->assertTrue($data['media'][0]['is_preview']);
        $this->assertTrue($data['media'][1]['is_preview']);
        $this->assertSame(1, $data['media_count']);
        $this->assertNotNull($data['preview']);
    }

    public function test_feed_response_contains_only_presentation_data_for_authors_and_comments(): void
    {
        $admin = $this->createUser(['is_admin' => true, 'apelido' => 'owner']);
        $reader = $this->createUser(['apelido' => 'reader']);
        $post = Post::withoutEvents(fn () => $this->createPostWithMedia($admin));
        $comment = $post->comments()->create(['user_id' => $reader->id, 'comment' => 'Olá']);
        $comment->reply()->create(['user_id' => $admin->id, 'reply' => 'Oi']);

        $this->getJson('/api/posts')
            ->assertOk()
            ->assertJsonPath('data.0.user_apelido', 'owner')
            ->assertJsonPath('data.0.comments.0.name', 'reader')
            ->assertJsonPath('data.0.comments.0.avatar', null)
            ->assertJsonPath('data.0.comments.0.reply.name', 'owner')
            ->assertJsonMissingPath('data.0.user')
            ->assertJsonMissingPath('data.0.comments.0.user')
            ->assertJsonMissingPath('data.0.comments.0.reply.user')
            ->assertJsonMissing(['email' => $admin->email])
            ->assertJsonMissing(['email' => $reader->email])
            ->assertJsonCount(0, 'data.0.media');

        Sanctum::actingAs($admin);
        $this->getJson('/api/posts/admin/all')
            ->assertOk()
            ->assertJsonPath('data.0.has_full_access', true)
            ->assertJsonCount(3, 'data.0.media')
            ->assertJsonMissingPath('data.0.user')
            ->assertJsonMissingPath('data.0.comments.0.user');

        $this->getJson("/api/posts/{$post->id}/comments")
            ->assertOk()
            ->assertJsonPath('data.0.name', 'reader')
            ->assertJsonPath('data.0.reply.comment', 'Oi')
            ->assertJsonMissingPath('data.0.user')
            ->assertJsonMissingPath('data.0.reply.user');
    }

}
