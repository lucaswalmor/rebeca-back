<?php

namespace Tests\Feature;

use App\Http\Controllers\AssinaturaController;
use App\Models\Assinatura;
use App\Models\ChamadaVideo;
use App\Models\ChatMediaPurchase;
use App\Models\ConteudoExclusivo;
use App\Models\CreditPurchase;
use App\Models\PostCompra;
use App\Models\Presentinho;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

final class SecurityHardeningFollowupTest extends TestCase
{
    use RefreshDatabase;

    public static function purchaseTypes(): array
    {
        return array_map(static fn ($model) => [$model], [
            Assinatura::class, ChamadaVideo::class, ChatMediaPurchase::class, ConteudoExclusivo::class,
            CreditPurchase::class, PostCompra::class, Presentinho::class,
        ]);
    }

    #[DataProvider('purchaseTypes')]
    public function test_payment_guard_accepts_only_the_locked_order_and_confirmed_amount(string $model): void
    {
        /** @var Model $purchase */
        $purchase = (new $model)->forceFill(['valor' => '28.50', 'order_nsu' => 'fixture-order']);
        $guard = new ReflectionMethod(AssinaturaController::class, 'assertConfirmedWebhookMatchesPurchase');
        $controller = new AssinaturaController;
        $event = (object) ['order_nsu' => 'fixture-order'];
        self::assertNull($guard->invoke($controller, $purchase, $event, 'fixture-order', 2850));

        foreach ([
            [$event, 'fixture-order', 2849, 400],
            [$event, 'unrelated-order', 2850, 409],
        ] as [$row, $order, $cents, $status]) {
            try {
                $guard->invoke($controller, $purchase, $row, $order, $cents);
                self::fail('O domínio deve rejeitar a confirmação inconsistente.');
            } catch (HttpResponseException $exception) {
                self::assertSame($status, $exception->getResponse()->getStatusCode());
            }
        }
    }

    private function user(string $nickname, bool $admin = false): User
    {
        $user = User::create([
            'nome' => 'Teste',
            'sobrenome' => 'Apelido',
            'apelido' => $nickname,
            'email' => uniqid('nick').'@example.com',
            'password' => Hash::make('local-only'),
            'telefone' => '11999999999',
            'data_nascimento' => '1990-01-01',
        ]);
        $user->forceFill(['is_admin' => $admin, 'email_verified_at' => now()])->saveQuietly();

        return $user;
    }

    public function test_public_registration_admin_creation_and_user_update_reserve_nicknames(): void
    {
        $this->user('ApelidoExistente');
        $payload = [
            'nome' => 'Nome',
            'sobrenome' => 'Teste',
            'apelido' => 'aPeLiDoExIsTeNtE',
            'email' => 'new@example.com',
            'password' => 'local-only',
            'telefone' => '11999999999',
            'data_nascimento' => '1990-01-01',
        ];
        $this->postJson('/api/register', $payload)->assertUnprocessable()->assertJsonValidationErrors('apelido');

        $admin = $this->user('AdminTeste', true);
        $this->actingAs($admin, 'sanctum')->postJson('/api/users', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('apelido');

        $member = $this->user('OutroApelido');
        $this->actingAs($member, 'sanctum')->patchJson("/api/users/{$member->id}", ['apelido' => 'OUTROAPELIDO'])
            ->assertOk();
        $this->patchJson("/api/users/{$member->id}", ['apelido' => 'apelidoexistente'])
            ->assertUnprocessable()->assertJsonValidationErrors('apelido');
    }

    public function test_existing_duplicates_are_reported_and_lookup_uses_lowest_id(): void
    {
        $first = $this->user('Duplicado');
        $second = $this->user('DUPLICADO');
        $this->getJson('/api/users/apelido/duplicado')->assertOk()->assertJsonPath('data.id', $first->id);

        $this->artisan('users:list-duplicate-nicknames')
            ->expectsOutput(json_encode(['apelido' => 'duplicado', 'user_ids' => [$first->id, $second->id]], JSON_THROW_ON_ERROR))
            ->expectsOutput('Grupos duplicados: 1')
            ->assertSuccessful();
        $this->assertDatabaseCount('users', 2);
    }

    public function test_proxy_allowlist_controls_client_ip_and_https(): void
    {
        config(['network.trusted_proxies' => '172.20.0.0/24, 2001:db8::5']);
        Route::get('/_test/proxy', fn (Request $request) => ['ip' => $request->ip(), 'secure' => $request->isSecure()]);
        $forwarded = ['X-Forwarded-For' => '192.0.2.20', 'X-Forwarded-Proto' => 'https'];

        $this->withServerVariables(['REMOTE_ADDR' => '172.20.0.5'])->getJson('http://localhost/_test/proxy', $forwarded)
            ->assertExactJson(['ip' => '192.0.2.20', 'secure' => true]);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.20'])->getJson('http://localhost/_test/proxy', $forwarded)
            ->assertExactJson(['ip' => '198.51.100.20', 'secure' => false]);

        config(['network.trusted_proxies' => '*']);
        $this->withServerVariables(['REMOTE_ADDR' => '172.20.0.5'])->getJson('http://localhost/_test/proxy', $forwarded)
            ->assertExactJson(['ip' => '192.0.2.20', 'secure' => true]);
    }
}
