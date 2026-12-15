<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    public function test_webhook_rejects_missing_payment_fields(): void
    {
        $this->postJson('/api/webhooks/infinitepay', [
            'invoice_slug' => '',
            'amount' => 'invalid',
        ])->assertBadRequest()
          ->assertJsonPath('message', 'Dados inválidos.');
    }
}
