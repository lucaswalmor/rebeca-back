<?php

namespace Tests\\Feature;

use App\\Services\\WhatsAppInstanceService;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

class EvolutionWebhookSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_evolution_webhook_rejects_missing_or_invalid_shared_secret(): void
    {
        config(['evolution.webhook_secret' => 'expected-secret']);

        $payload = ['event' => 'connection.update', 'instance' => 'test-instance'];

        $this->postJson('/api/webhooks/evolution', $payload)->assertUnauthorized();

        $this->withHeader('X-Evolution-Webhook-Secret', 'wrong-secret')
            ->postJson('/api/webhooks/evolution', $payload)
            ->assertUnauthorized();
    }

    public function test_evolution_webhook_fails_closed_when_secret_is_not_configured(): void
    {
        config(['evolution.webhook_secret' => '']);

        $this->postJson('/api/webhooks/evolution', ['event' => 'connection.update'])
            ->assertStatus(503);
    }

    public function test_evolution_webhook_accepts_valid_shared_secret(): void
    {
        config(['evolution.webhook_secret' => 'expected-secret']);

        $service = $this->mock(WhatsAppInstanceService::class);
        $service->shouldReceive('handleWebhook')
            ->once()
            ->with(['event' => 'connection.update', 'instance' => 'test-instance']);

        $this->withHeader('X-Evolution-Webhook-Secret', 'expected-secret')
            ->postJson('/api/webhooks/evolution', [
                'event' => 'connection.update',
                'instance' => 'test-instance',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);
    }
}
