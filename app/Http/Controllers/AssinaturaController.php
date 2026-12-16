<?php

namespace App\Http\Controllers;

use App\Models\Assinatura;
use App\Models\ChamadaVideo;
use App\Models\ChatMediaPurchase;
use App\Models\ConteudoExclusivo;
use App\Models\CreditPurchase;
use App\Models\PostCompra;
use App\Models\Presentinho;
use App\Models\User;
use App\Services\CreditService;
use App\Services\WelcomeMessageService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class AssinaturaController extends Controller
{
    public function gerarLinkPagamento(Request $request)
    {
        $request->validate([
            'plano' => 'required|string|in:1_mes,3_meses,6_meses',
        ]);

        Log::info('infinitepay_checkout_link_requested', [
            'plano' => $request->plano,
            'user_id' => Auth::id(),
        ]);

        $priceOwner = User::query()
            ->where('is_admin', true)
            ->where('is_blocked', false)
            ->orderBy('id')
            ->first();

        $priceField = match ($request->plano) {
            '1_mes' => 'valor_assinatura_mensal',
            '3_meses' => 'valor_assinatura_trimestral',
            '6_meses' => 'valor_assinatura_semestral',
        };
        $valor = $priceOwner?->{$priceField};

        if ($valor === null || ! is_numeric($valor) || (float) $valor <= 0) {
            return response()->json(['message' => 'Preço do plano não configurado.'], 422);
        }
        $valor = round((float) $valor, 2);

        try {
            // Verificar se já existe uma assinatura pendente para este usuário e plano
            $assinaturaExistente = Assinatura::where('user_id', Auth::id())
                ->where('status', 'pendente')
                ->where('plano', $request->plano)
                ->first();

            if ($assinaturaExistente && $assinaturaExistente->link_pagamento) {
                // Já existe uma assinatura pendente com link, reutilizar
                Log::info('Reutilizando assinatura pendente existente:', [
                    'assinatura_id' => $assinaturaExistente->id,
                    'plano' => $request->plano,
                    'link_pagamento' => $assinaturaExistente->link_pagamento,
                ]);

                return response()->json([
                    'success' => true,
                    'link' => $assinaturaExistente->link_pagamento,
                    'assinatura_id' => $assinaturaExistente->id,
                    'order_nsu' => $assinaturaExistente->order_nsu,
                    'reutilizado' => true,
                ]);
            }

            // Definir datas baseado no plano
            $dataInicio = now();
            $tipoAssinatura = 'mensal'; // padrão

            switch ($request->plano) {
                case '1_mes':
                    $dataFim = $dataInicio->copy()->addMonth();
                    $tipoAssinatura = 'mensal';
                    break;
                case '3_meses':
                    $dataFim = $dataInicio->copy()->addMonths(3);
                    $tipoAssinatura = 'trimestral';
                    break;
                case '6_meses':
                    $dataFim = $dataInicio->copy()->addMonths(6);
                    $tipoAssinatura = 'semestral';
                    break;
            }

            // Criar registro na tabela de assinaturas
            $assinatura = Assinatura::create([
                'user_id' => Auth::id(),
                'data_inicio' => $dataInicio,
                'data_fim' => $dataFim,
                'tipo_assinatura' => $tipoAssinatura,
                'status' => 'pendente',
                'valor' => $valor,
                'plano' => $request->plano,
            ]);

            // Gerar order_nsu único
            $orderNsu = 'order-'.$assinatura->id.'-'.time();
            $assinatura->update(['order_nsu' => $orderNsu]);

            // Mapear plano para descrição
            $planos = [
                '1_mes' => 'Assinatura - 1 Mês',
                '3_meses' => 'Assinatura - 3 Meses',
                '6_meses' => 'Assinatura - 6 Meses',
            ];

            $descricao = $planos[$request->plano] ?? 'Assinatura';

            // Preparar payload para a API da InfinitePay
            $payload = [
                'handle' => config('services.infinitepay.handle'),
                'redirect_url' => rtrim(config('services.infinitepay.frontend_url'), '/').'/checkout/success',
                'webhook_url' => config('services.infinitepay.webhook_url'),
                'order_nsu' => $orderNsu,
                'items' => [
                    [
                        'quantity' => 1,
                        'price' => (int) round($valor * 100), // Converter para centavos
                        'description' => $descricao,
                    ],
                ],
            ];

            Log::info('infinitepay_checkout_link_request_sent', [
                'assinatura_id' => $assinatura->id,
                'order_nsu' => $orderNsu,
            ]);

            // Fazer requisição para a API da InfinitePay
            $response = Http::post(config('services.infinitepay.links_url'), $payload);

            if ($response->successful()) {
                $data = $response->json();

                Log::info('infinitepay_checkout_link_response', [
                    'http_status' => $response->status(),
                    'assinatura_id' => $assinatura->id,
                ]);

                // Extrair o link de diferentes possibilidades
                $link = null;
                $possibleKeys = ['link', 'url', 'checkout_link', 'checkout_url', 'payment_url', 'redirect_url'];

                foreach ($possibleKeys as $key) {
                    if (isset($data[$key])) {
                        $link = $data[$key];
                        break;
                    }
                }

                // Se ainda não encontrou, verificar se é uma resposta aninhada
                if (! $link && isset($data['data'])) {
                    foreach ($possibleKeys as $key) {
                        if (isset($data['data'][$key])) {
                            $link = $data['data'][$key];
                            break;
                        }
                    }
                }

                // Verificar se é uma resposta de sucesso com dados aninhados
                if (! $link && isset($data['success']) && $data['success'] && isset($data['data'])) {
                    $nestedData = $data['data'];
                    foreach ($possibleKeys as $key) {
                        if (isset($nestedData[$key])) {
                            $link = $nestedData[$key];
                            break;
                        }
                    }
                }

                if (! $link) {
                    // Remover assinatura criada em caso de erro
                    $assinatura->delete();

                    return response()->json([
                        'success' => false,
                        'message' => 'Link de pagamento não encontrado na resposta da API',
                        'message' => 'Não foi possível identificar o link de pagamento retornado.',
                    ], 400);
                }

                // Atualizar assinatura com o link gerado
                $assinatura->update([
                    'link_pagamento' => $link,
                ]);

                return response()->json([
                    'success' => true,
                    'link' => $link,
                    'assinatura_id' => $assinatura->id,
                    'order_nsu' => $orderNsu,
                ]);
            } else {
                // Remover assinatura criada em caso de erro
                $assinatura->delete();

                return response()->json([
                    'success' => false,
                    'message' => 'Erro ao gerar link de pagamento',
                    'message' => 'Erro ao gerar link de pagamento.',
                ], 400);
            }

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro interno do servidor',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function consultarStatus(Request $request)
    {
        $request->validate([
            'order_nsu' => 'required|string',
        ]);

        try {
            $assinatura = Assinatura::where('order_nsu', $request->order_nsu)
                ->where('user_id', Auth::id())
                ->first();

            if (! $assinatura) {
                return response()->json([
                    'success' => false,
                    'message' => 'Assinatura não encontrada',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'assinatura' => [
                    'id' => $assinatura->id,
                    'status' => $assinatura->status,
                    'plano' => $assinatura->plano,
                    'valor' => $assinatura->valor,
                    'data_inicio' => $assinatura->data_inicio,
                    'data_fim' => $assinatura->data_fim,
                    'order_nsu' => $assinatura->order_nsu,
                    'link_pagamento' => $assinatura->link_pagamento,
                ],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro interno do servidor',
                'error' => $e->getMessage(),
            ], 500);
        }
    }



    public function webhookHandler(Request $request)
    {
        try {
            $validated = $request->validate([
                'invoice_slug' => ['required', 'string', 'max:255'],
                'amount' => ['required', 'integer', 'min:1'],
                'paid_amount' => ['required', 'integer', 'min:1'],
                'installments' => ['required', 'integer', 'min:1'],
                'capture_method' => ['required', 'string', 'in:credit_card,pix,boleto'],
                'transaction_nsu' => ['required', 'string', 'max:255'],
                'order_nsu' => ['required', 'string', 'max:255'],
            ]);

            $verification = Http::timeout(10)->acceptJson()->post(
                config('services.infinitepay.payment_check_url'),
                [
                    'handle' => config('services.infinitepay.handle'),
                    'order_nsu' => $validated['order_nsu'],
                    'transaction_nsu' => $validated['transaction_nsu'],
                    'slug' => $validated['invoice_slug'],
                ]
            );

            $confirmed = $verification->successful() ? $verification->json() : null;
            if (
                ! is_array($confirmed)
                || ($confirmed['success'] ?? false) !== true
                || ($confirmed['paid'] ?? false) !== true
                || filter_var($confirmed['amount'] ?? null, FILTER_VALIDATE_INT) !== (int) $validated['amount']
                || filter_var($confirmed['paid_amount'] ?? null, FILTER_VALIDATE_INT) !== (int) $validated['paid_amount']
                || filter_var($confirmed['installments'] ?? null, FILTER_VALIDATE_INT) !== (int) $validated['installments']
                || (string) ($confirmed['capture_method'] ?? '') !== $validated['capture_method']
                || (isset($confirmed['order_nsu']) && $confirmed['order_nsu'] !== $validated['order_nsu'])
                || (isset($confirmed['transaction_nsu']) && $confirmed['transaction_nsu'] !== $validated['transaction_nsu'])
            ) {
                Log::warning('infinitepay_webhook_payment_check_rejected', [
                    'provider_http_status' => $verification->status(),
                ]);

                return response()->json(['message' => 'Pagamento não confirmado pela InfinitePay.'], 400);
            }

            $verifiedRequest = Request::create('/internal/infinitepay-confirmed', 'POST', [
                'order_nsu' => $validated['order_nsu'],
                'transaction_nsu' => $validated['transaction_nsu'],
                'invoice_slug' => $confirmed['slug'] ?? $confirmed['invoice_slug'] ?? $validated['invoice_slug'],
                'receipt_url' => $confirmed['receipt_url'] ?? null,
                'amount' => (int) $confirmed['amount'],
                'paid_amount' => (int) $confirmed['paid_amount'],
                'installments' => (int) $confirmed['installments'],
                'capture_method' => $confirmed['capture_method'],
            ]);

            return DB::transaction(function () use ($verifiedRequest, $validated, $confirmed) {
                DB::table('infinitepay_webhook_events')->insertOrIgnore([
                    'transaction_nsu' => $validated['transaction_nsu'],
                    'order_nsu' => $validated['order_nsu'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $event = DB::table('infinitepay_webhook_events')
                    ->where('transaction_nsu', $validated['transaction_nsu'])
                    ->lockForUpdate()
                    ->first();

                $orderNsu = $validated['order_nsu'];
                $model = match (true) {
                    str_starts_with($orderNsu, 'post-') => PostCompra::class,
                    str_starts_with($orderNsu, 'credito-') => CreditPurchase::class,
                    str_starts_with($orderNsu, 'chatmedia-'), str_starts_with($orderNsu, 'chataudio-') => ChatMediaPurchase::class,
                    str_starts_with($orderNsu, 'videocal-') => ChamadaVideo::class,
                    str_starts_with($orderNsu, 'presentinho-') => Presentinho::class,
                    str_starts_with($orderNsu, 'exclusivo-') => ConteudoExclusivo::class,
                    default => Assinatura::class,
                };
                $purchase = $model::where('order_nsu', $orderNsu)->lockForUpdate()->first();
                $this->assertConfirmedWebhookMatchesPurchase($purchase, $event, $orderNsu, (int) $confirmed['amount']);

                if ($event->processed_at !== null) {
                    return response()->json(['message' => 'Webhook já processado anteriormente.'], 200);
                }
                if (str_starts_with($orderNsu, 'post-')) {
                    $response = $this->processarWebhookPostCompra($verifiedRequest);
                } elseif (str_starts_with($orderNsu, 'credito-')) {
                    $response = $this->processarWebhookCredito($verifiedRequest);
                } elseif (str_starts_with($orderNsu, 'chatmedia-') || str_starts_with($orderNsu, 'chataudio-')) {
                    $response = $this->processarWebhookChatMedia($verifiedRequest);
                } elseif (str_starts_with($orderNsu, 'videocal-')) {
                    $response = $this->processarWebhookChamadaVideo($verifiedRequest);
                } elseif (str_starts_with($orderNsu, 'presentinho-')) {
                    $response = $this->processarWebhookPresentinho($verifiedRequest);
                } elseif (str_starts_with($orderNsu, 'exclusivo-')) {
                    $response = $this->processarWebhookConteudoExclusivo($verifiedRequest);
                } else {
                    $assinatura = $purchase;

                    if ($assinatura->status === 'aprovado') {
                        $response = response()->json(['message' => 'Assinatura já aprovada.'], 200);
                    } else {
                        $assinatura->update([
                            'status' => 'aprovado',
                            'transaction_nsu' => $validated['transaction_nsu'],
                            'invoice_slug' => $verifiedRequest->invoice_slug,
                            'receipt_url' => $verifiedRequest->receipt_url,
                            'paid_amount' => $validated['paid_amount'] / 100,
                            'installments' => $validated['installments'],
                            'capture_method' => $validated['capture_method'],
                            'payment_date' => now(),
                        ]);

                        Log::info('infinitepay_subscription_payment_confirmed', [
                            'assinatura_id' => $assinatura->id,
                            'order_nsu' => $orderNsu,
                            'transaction_nsu' => $validated['transaction_nsu'],
                        ]);

                        if ($subscriber = User::find($assinatura->user_id)) {
                            app(WelcomeMessageService::class)->sendOnFirstSubscription($subscriber);
                        }

                        $response = response()->json(['message' => 'Webhook processado com sucesso.'], 200);
                    }
                }

                if ($response->getStatusCode() >= 400) {
                    throw new HttpResponseException($response);
                }

                DB::table('infinitepay_webhook_events')
                    ->where('transaction_nsu', $validated['transaction_nsu'])
                    ->update(['processed_at' => now(), 'updated_at' => now()]);

                return $response;
            });
        } catch (HttpResponseException $e) {
            return $e->getResponse();
        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::warning('infinitepay_webhook_validation_failed', [
                'fields' => array_keys($e->errors()),
                'ip' => $request->ip(),
            ]);

            return response()->json(['message' => 'Dados inválidos.'], 400);
        } catch (\Throwable $e) {
            Log::error('infinitepay_webhook_processing_failed', [
                'exception_class' => $e::class,
            ]);

            return response()->json(['message' => 'Não foi possível processar o webhook.'], 500);
        }
    }

    private function assertConfirmedWebhookMatchesPurchase(?Model $purchase, ?object $event, string $orderNsu, int $confirmedCents): void
    {
        if ($event === null || (string) $event->order_nsu !== $orderNsu) {
            throw new HttpResponseException(response()->json(['message' => 'Transação vinculada a outro pedido.'], 409));
        }

        if ($purchase === null) {
            throw new HttpResponseException(response()->json(['message' => 'Compra não encontrada.'], 404));
        }

        if ((string) $purchase->order_nsu !== $orderNsu) {
            throw new HttpResponseException(response()->json(['message' => 'Transação vinculada a outro pedido.'], 409));
        }

        if ((int) round((float) $purchase->valor * 100) !== $confirmedCents) {
            throw new HttpResponseException(response()->json(['message' => 'Valor do pagamento não corresponde ao pedido.'], 400));
        }
    }

    public function processarCheckoutSuccess(Request $request)
    {
        $validated = $request->validate([
            'order_nsu' => ['required', 'string', 'max:255'],
            'transaction_nsu' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255'],
        ]);

        $orderNsu = $validated['order_nsu'];
        $transactionNsu = $validated['transaction_nsu'];
        $slug = $validated['slug'];
        $authenticatedUser = $request->user();

        // O order_nsu serve somente para localizar uma compra já criada.
        // A propriedade do registro é conferida antes de consultar/aprovar o pagamento.
        if (str_starts_with($orderNsu, 'post-')) {
            $purchase = PostCompra::where('order_nsu', $orderNsu)->first();
            $ownerId = $purchase?->user_id;
        } elseif (str_starts_with($orderNsu, 'credito-')) {
            $purchase = CreditPurchase::where('order_nsu', $orderNsu)->first();
            $ownerId = $purchase?->user_id;
        } elseif (str_starts_with($orderNsu, 'chatmedia-') || str_starts_with($orderNsu, 'chataudio-')) {
            $purchase = ChatMediaPurchase::where('order_nsu', $orderNsu)->first();
            $ownerId = $purchase?->user_id;
        } elseif (str_starts_with($orderNsu, 'videocal-')) {
            $purchase = ChamadaVideo::where('order_nsu', $orderNsu)->first();
            $ownerId = $purchase?->subscriber_id;
        } elseif (str_starts_with($orderNsu, 'presentinho-')) {
            $purchase = Presentinho::where('order_nsu', $orderNsu)->first();
            $ownerId = $purchase?->subscriber_id;
        } elseif (str_starts_with($orderNsu, 'exclusivo-')) {
            $purchase = ConteudoExclusivo::where('order_nsu', $orderNsu)->first();
            $ownerId = $purchase?->subscriber_id;
        } else {
            $purchase = Assinatura::where('order_nsu', $orderNsu)->first();
            $ownerId = $purchase?->user_id;
        }

        if (! $purchase || (int) $ownerId !== (int) $authenticatedUser->id) {
            return response()->json([
                'success' => false,
                'message' => 'Compra não encontrada.',
            ], 404);
        }

        try {
            // transaction_nsu e slug são apenas identificadores para a consulta.
            // Nenhum campo do retorno do navegador é persistido ou usado como prova de pagamento.
            $verification = Http::timeout(10)->acceptJson()->post(
                config('services.infinitepay.payment_check_url'),
                [
                    'handle' => config('services.infinitepay.handle'),
                    'order_nsu' => $purchase->order_nsu,
                    'transaction_nsu' => $transactionNsu,
                    'slug' => $slug,
                ]
            );

            $confirmed = $verification->successful() ? $verification->json() : null;
            $expectedAmount = (int) round((float) $purchase->valor * 100);

            if (
                ! is_array($confirmed)
                || ($confirmed['success'] ?? false) !== true
                || ($confirmed['paid'] ?? false) !== true
                || ! isset($confirmed['amount'])
                || (int) $confirmed['amount'] !== $expectedAmount
                || (isset($confirmed['order_nsu']) && (string) $confirmed['order_nsu'] !== (string) $purchase->order_nsu)
                || (isset($confirmed['transaction_nsu']) && (string) $confirmed['transaction_nsu'] !== $transactionNsu)
            ) {
                Log::warning('infinitepay_checkout_return_rejected', [
                    'order_nsu' => $purchase->order_nsu,
                    'user_id' => $authenticatedUser->id,
                    'provider_http_status' => $verification->status(),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Pagamento ainda não confirmado pela InfinitePay.',
                ], 400);
            }

            // A partir daqui, os dados usados no processamento vêm da consulta oficial.
            $verifiedPayload = [
                'order_nsu' => $purchase->order_nsu,
                'transaction_nsu' => $confirmed['transaction_nsu'] ?? $transactionNsu,
                'invoice_slug' => $confirmed['slug'] ?? $confirmed['invoice_slug'] ?? null,
                'receipt_url' => $confirmed['receipt_url'] ?? null,
                'amount' => (int) $confirmed['amount'],
                'paid_amount' => (int) ($confirmed['paid_amount'] ?? $confirmed['amount']),
                'installments' => isset($confirmed['installments']) ? (int) $confirmed['installments'] : null,
                'capture_method' => $confirmed['capture_method'] ?? null,
            ];
            $verifiedRequest = Request::create('/internal/infinitepay-confirmed', 'POST', $verifiedPayload);

            $response = DB::transaction(function () use ($orderNsu, $purchase, $verifiedRequest, $verifiedPayload) {
                DB::table('infinitepay_webhook_events')->insertOrIgnore([
                    'transaction_nsu' => $verifiedPayload['transaction_nsu'],
                    'order_nsu' => $orderNsu,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $event = DB::table('infinitepay_webhook_events')
                    ->where('transaction_nsu', $verifiedPayload['transaction_nsu'])
                    ->lockForUpdate()
                    ->first();

                if ($event && (string) $event->order_nsu !== $orderNsu) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Transação vinculada a outro pedido.',
                    ], 409);
                }

                if ($event?->processed_at !== null) {
                    return response()->json([
                        'success' => true,
                        'message' => 'Pagamento já processado.',
                    ]);
                }

                if (str_starts_with($orderNsu, 'post-')) {
                    $response = $this->processarWebhookPostCompra($verifiedRequest);
                } elseif (str_starts_with($orderNsu, 'credito-')) {
                    $response = $this->processarWebhookCredito($verifiedRequest);
                } elseif (str_starts_with($orderNsu, 'chatmedia-') || str_starts_with($orderNsu, 'chataudio-')) {
                    $response = $this->processarWebhookChatMedia($verifiedRequest);
                } elseif (str_starts_with($orderNsu, 'videocal-')) {
                    $response = $this->processarWebhookChamadaVideo($verifiedRequest);
                } elseif (str_starts_with($orderNsu, 'presentinho-')) {
                    $response = $this->processarWebhookPresentinho($verifiedRequest);
                } elseif (str_starts_with($orderNsu, 'exclusivo-')) {
                    $response = $this->processarWebhookConteudoExclusivo($verifiedRequest);
                } else {
                    $assinatura = Assinatura::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
                    if ($assinatura->status !== 'aprovado') {
                        $assinatura->update([
                            'status' => 'aprovado',
                            'transaction_nsu' => $verifiedPayload['transaction_nsu'],
                            'invoice_slug' => $verifiedPayload['invoice_slug'],
                            'receipt_url' => $verifiedPayload['receipt_url'],
                            'paid_amount' => $verifiedPayload['paid_amount'] / 100,
                            'installments' => $verifiedPayload['installments'],
                            'capture_method' => $verifiedPayload['capture_method'],
                            'payment_date' => now(),
                        ]);

                        if ($subscriber = User::find($assinatura->user_id)) {
                            app(WelcomeMessageService::class)->sendOnFirstSubscription($subscriber);
                        }
                    }

                    $response = response()->json([
                        'success' => true,
                        'message' => 'Pagamento confirmado pela InfinitePay.',
                        'assinatura' => [
                            'id' => $assinatura->id,
                            'status' => 'aprovado',
                            'order_nsu' => $assinatura->order_nsu,
                            'transaction_nsu' => $verifiedPayload['transaction_nsu'],
                            'paid_amount' => $verifiedPayload['paid_amount'] / 100,
                            'installments' => $verifiedPayload['installments'],
                            'capture_method' => $verifiedPayload['capture_method'],
                            'receipt_url' => $verifiedPayload['receipt_url'],
                        ],
                    ]);
                }

                if ($response->getStatusCode() < 400) {
                    DB::table('infinitepay_webhook_events')
                        ->where('transaction_nsu', $verifiedPayload['transaction_nsu'])
                        ->update(['processed_at' => now(), 'updated_at' => now()]);
                }

                return $response;
            });

            if ($response->getStatusCode() >= 400) {
                return $response;
            }

            $freshPurchase = $purchase->fresh();
            $paid = $freshPurchase?->status === 'aprovado';
            $payload = $response->getData(true);
            if ($paid) {
                $payload = $this->withCheckoutAuth($payload, $authenticatedUser, true);
            }

            return response()->json($payload, $response->getStatusCode());
        } catch (\Throwable $e) {
            Log::error('infinitepay_checkout_return_processing_failed', [
                'order_nsu' => $orderNsu,
                'user_id' => $authenticatedUser->id,
                'exception' => get_class($e),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Não foi possível confirmar o pagamento.',
            ], 502);
        }
    }

    public function minhasAssinaturas(Request $request)
    {
        try {
            $assinaturas = Assinatura::where('user_id', Auth::id())
                ->orderBy('created_at', 'desc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $assinaturas->map(function ($assinatura) {
                    return [
                        'id' => $assinatura->id,
                        'user_id' => $assinatura->user_id,
                        'data_inicio' => $assinatura->data_inicio,
                        'data_fim' => $assinatura->data_fim,
                        'tipo_assinatura' => $assinatura->tipo_assinatura,
                        'status' => $assinatura->status,
                        'order_nsu' => $assinatura->order_nsu,
                        'link_pagamento' => $assinatura->link_pagamento,
                        'valor' => $assinatura->valor,
                        'plano' => $assinatura->plano,
                        'transaction_nsu' => $assinatura->transaction_nsu,
                        'invoice_slug' => $assinatura->invoice_slug,
                        'receipt_url' => $assinatura->receipt_url,
                        'paid_amount' => $assinatura->paid_amount,
                        'installments' => $assinatura->installments,
                        'capture_method' => $assinatura->capture_method,
                        'payment_date' => $assinatura->payment_date,
                        'created_at' => $assinatura->created_at,
                        'updated_at' => $assinatura->updated_at,
                    ];
                }),
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Erro interno do servidor',
                'error' => $e->getMessage(),
            ], 500);
        }
    }



    private function processarWebhookPostCompra(Request $request)
    {
        $compra = PostCompra::where('order_nsu', $request->order_nsu)->first();

        if (! $compra) {
            Log::warning('Compra de post não encontrada para order_nsu:', ['order_nsu' => $request->order_nsu]);

            return response()->json(['message' => 'Compra não encontrada'], 404);
        }

        if ($compra->status === 'aprovado') {
            return response()->json(['message' => 'Webhook já processado'], 200);
        }

        $compra->update([
            'status' => 'aprovado',
            'transaction_nsu' => $request->transaction_nsu,
            'invoice_slug' => $request->invoice_slug,
            'receipt_url' => $request->receipt_url ?? null,
            'paid_amount' => $request->paid_amount / 100,
            'installments' => $request->installments,
            'capture_method' => $request->capture_method,
            'payment_date' => now(),
        ]);

        Log::info('Compra de post aprovada via webhook:', [
            'compra_id' => $compra->id,
            'post_id' => $compra->post_id,
            'user_id' => $compra->user_id,
            'order_nsu' => $request->order_nsu,
        ]);

        return response()->json(['message' => 'Webhook de compra processado com sucesso'], 200);
    }

    private function checkoutAuthPayload(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return app(AuthController::class)->buildAuthResponse($user->fresh());
    }

    private function withCheckoutAuth(array $payload, ?User $user, bool $paid = false): array
    {
        if ($paid && $user) {
            $auth = $this->checkoutAuthPayload($user);
            if ($auth) {
                $payload['auth'] = $auth;
            }
        }

        return $payload;
    }

    private function creditChatPackagePurchase(ChatMediaPurchase $purchase): void
    {
        $field = ($purchase->package_type ?? 'media') === 'audio'
            ? 'chat_audio_credits'
            : 'chat_media_credits';

        User::query()->where('id', $purchase->user_id)->increment($field, $purchase->credits);
    }

    private function processarWebhookCredito(Request $request)
    {
        $purchase = CreditPurchase::where('order_nsu', $request->order_nsu)->first();

        if (! $purchase) {
            Log::warning('[CREDITOS] Recarga não encontrada:', ['order_nsu' => $request->order_nsu]);

            return response()->json(['message' => 'Recarga não encontrada'], 404);
        }

        if ($purchase->status === 'aprovado') {
            return response()->json(['message' => 'Webhook já processado'], 200);
        }

        DB::transaction(function () use ($request) {
            $purchase = CreditPurchase::where('order_nsu', $request->order_nsu)->lockForUpdate()->first();
            if (! $purchase || $purchase->status === 'aprovado') {
                return;
            }

            $purchase->update([
                'status' => 'aprovado',
                'transaction_nsu' => $request->transaction_nsu,
                'invoice_slug' => $request->invoice_slug,
                'receipt_url' => $request->receipt_url ?? null,
                'paid_amount' => $request->paid_amount / 100,
                'installments' => $request->installments,
                'capture_method' => $request->capture_method,
                'payment_date' => now(),
            ]);

            $user = User::findOrFail($purchase->user_id);
            app(CreditService::class)->credit(
                $user,
                (float) $purchase->valor,
                'recarga',
                $purchase->id,
                'Recarga de créditos via InfinitePay',
                $purchase->order_nsu,
            );
        });

        Log::info('[CREDITOS] Recarga aprovada via webhook:', [
            'order_nsu' => $request->order_nsu,
        ]);

        return response()->json(['message' => 'Webhook de recarga processado com sucesso'], 200);
    }

    private function processarWebhookChatMedia(Request $request)
    {
        $purchase = ChatMediaPurchase::where('order_nsu', $request->order_nsu)->first();

        if (! $purchase) {
            Log::warning('[CHAT] Compra de pacote chat não encontrada:', ['order_nsu' => $request->order_nsu]);

            return response()->json(['message' => 'Compra de pacote não encontrada'], 404);
        }

        if ($purchase->status === 'aprovado') {
            return response()->json(['message' => 'Webhook já processado'], 200);
        }

        DB::transaction(function () use ($purchase, $request) {
            $purchase->update([
                'status' => 'aprovado',
                'transaction_nsu' => $request->transaction_nsu,
                'invoice_slug' => $request->invoice_slug,
                'receipt_url' => $request->receipt_url ?? null,
                'paid_amount' => $request->paid_amount / 100,
                'installments' => $request->installments,
                'capture_method' => $request->capture_method,
                'payment_date' => now(),
            ]);

            $this->creditChatPackagePurchase($purchase);
        });

        Log::info('[CHAT] Pacote chat aprovado via webhook:', [
            'purchase_id' => $purchase->id,
            'user_id' => $purchase->user_id,
            'package_type' => $purchase->package_type,
            'credits' => $purchase->credits,
        ]);

        return response()->json(['message' => 'Webhook de pacote chat processado com sucesso'], 200);
    }

    private function processarWebhookChamadaVideo(Request $request)
    {
        $chamada = ChamadaVideo::where('order_nsu', $request->order_nsu)->first();

        if (! $chamada) {
            Log::warning('[CHAT] Chamada de vídeo não encontrada:', ['order_nsu' => $request->order_nsu]);

            return response()->json(['message' => 'Chamada de vídeo não encontrada'], 404);
        }

        if ($chamada->status === 'aprovado') {
            return response()->json(['message' => 'Webhook já processado'], 200);
        }

        DB::transaction(function () use ($chamada, $request) {
            $chamada->update([
                'status' => 'aprovado',
                'transaction_nsu' => $request->transaction_nsu,
                'invoice_slug' => $request->invoice_slug,
                'receipt_url' => $request->receipt_url ?? null,
                'paid_amount' => $request->paid_amount / 100,
                'installments' => $request->installments,
                'capture_method' => $request->capture_method,
                'payment_date' => now(),
            ]);
        });

        try {
            ChamadaVideoController::markPaidAndNotify($chamada->fresh());
        } catch (\Throwable $e) {
            Log::error('[CHAT] Falha ao enviar card pago da chamada:', [
                'chamada_id' => $chamada->id,
                'erro' => $e->getMessage(),
            ]);
        }

        Log::info('[CHAT] Chamada de vídeo aprovada via webhook:', [
            'chamada_id' => $chamada->id,
            'uuid' => $chamada->uuid,
        ]);

        return response()->json(['message' => 'Webhook de chamada de vídeo processado com sucesso'], 200);
    }

    private function processarWebhookPresentinho(Request $request)
    {
        $presentinho = Presentinho::where('order_nsu', $request->order_nsu)->first();

        if (! $presentinho) {
            Log::warning('[CHAT] Presentinho não encontrado:', ['order_nsu' => $request->order_nsu]);

            return response()->json(['message' => 'Presentinho não encontrado'], 404);
        }

        if ($presentinho->status === 'aprovado') {
            return response()->json(['message' => 'Webhook já processado'], 200);
        }

        DB::transaction(function () use ($presentinho, $request) {
            $presentinho->update([
                'status' => 'aprovado',
                'transaction_nsu' => $request->transaction_nsu,
                'invoice_slug' => $request->invoice_slug,
                'receipt_url' => $request->receipt_url ?? null,
                'paid_amount' => $request->paid_amount / 100,
                'installments' => $request->installments,
                'capture_method' => $request->capture_method,
                'payment_date' => now(),
            ]);
        });

        try {
            PresentinhoController::markPaidAndNotify($presentinho->fresh());
        } catch (\Throwable $e) {
            Log::error('[CHAT] Falha ao enviar card do presentinho:', [
                'presentinho_id' => $presentinho->id,
                'erro' => $e->getMessage(),
            ]);
        }

        Log::info('[CHAT] Presentinho aprovado via webhook:', [
            'presentinho_id' => $presentinho->id,
            'uuid' => $presentinho->uuid,
        ]);

        return response()->json(['message' => 'Webhook de presentinho processado com sucesso'], 200);
    }

    private function processarWebhookConteudoExclusivo(Request $request)
    {
        $pedido = ConteudoExclusivo::where('order_nsu', $request->order_nsu)->first();

        if (! $pedido) {
            Log::warning('[CHAT] Conteúdo exclusivo não encontrado:', ['order_nsu' => $request->order_nsu]);

            return response()->json(['message' => 'Conteúdo exclusivo não encontrado'], 404);
        }

        if ($pedido->status === 'aprovado') {
            return response()->json(['message' => 'Webhook já processado'], 200);
        }

        DB::transaction(function () use ($pedido, $request) {
            $pedido->update([
                'status' => 'aprovado',
                'transaction_nsu' => $request->transaction_nsu,
                'invoice_slug' => $request->invoice_slug,
                'receipt_url' => $request->receipt_url ?? null,
                'paid_amount' => $request->paid_amount / 100,
                'installments' => $request->installments,
                'capture_method' => $request->capture_method,
                'payment_date' => now(),
            ]);
        });

        try {
            ConteudoExclusivoController::markPaidAndNotify($pedido->fresh());
        } catch (\Throwable $e) {
            Log::error('[CHAT] Falha ao enviar card do conteúdo exclusivo:', [
                'conteudo_exclusivo_id' => $pedido->id,
                'erro' => $e->getMessage(),
            ]);
        }

        Log::info('[CHAT] Conteúdo exclusivo aprovado via webhook:', [
            'conteudo_exclusivo_id' => $pedido->id,
            'uuid' => $pedido->uuid,
        ]);

        return response()->json(['message' => 'Webhook de conteúdo exclusivo processado com sucesso'], 200);
    }

}
