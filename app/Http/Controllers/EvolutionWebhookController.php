<?php

namespace App\Http\Controllers;

use App\Services\WhatsAppInstanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class EvolutionWebhookController extends Controller
{
    public function __invoke(Request $request, WhatsAppInstanceService $whatsApp): JsonResponse
    {
        $expectedSecret = (string) config('evolution.webhook_secret');
        $providedSecret = (string) $request->header('X-Evolution-Webhook-Secret', '');

        if ($expectedSecret === '') {
            return response()->json(['message' => 'Webhook Evolution não configurado.'], 503);
        }

        if ($providedSecret === '' || ! hash_equals($expectedSecret, $providedSecret)) {
            return response()->json(['message' => 'Não autorizado.'], 401);
        }

        $whatsApp->handleWebhook($request->all());

        return response()->json([
            'ok' => true,
        ]);
    }
}
