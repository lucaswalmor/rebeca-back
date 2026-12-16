<?php

namespace App\Http\Controllers;

use App\Exceptions\InsufficientCreditsException;
use App\Models\Post;
use App\Models\PostCompra;
use App\Services\CreditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PostCompraController extends Controller
{
    public function __construct(private CreditService $credits) {}

    /**
     * Desbloqueia o conteúdo do post debitando créditos do usuário.
     */
    public function comprar(Request $request, string $id)
    {
        $user = Auth::user();
        $post = Post::findOrFail($id);

        if (! $user->hasAssinaturaAprovadaAtiva() && ! $user->isAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'É necessário ter uma assinatura ativa para comprar conteúdos.',
                'requires_subscription' => true,
            ], 403);
        }

        if ($user->isAdmin()) {
            return response()->json([
                'success' => true,
                'already_owned' => true,
                'message' => 'Administradora tem acesso total.',
            ]);
        }

        $valor = round((float) $post->preco, 2);

        if ($valor <= 0) {
            return response()->json([
                'success' => false,
                'message' => 'Este conteúdo ainda não possui preço definido.',
            ], 422);
        }

        $compraPendente = PostCompra::query()
            ->where('user_id', $user->id)
            ->where('post_id', $post->id)
            ->where('status', 'pendente')
            ->lockForUpdate()
            ->first();

        if ($compraPendente) {
            if ($compraPendente->link_pagamento) {
                return response()->json([
                    'success' => true,
                    'link' => $compraPendente->link_pagamento,
                    'compra_id' => $compraPendente->id,
                ]);
            }

            try {
                $orderNsu = $compraPendente->order_nsu ?: 'post-'.$compraPendente->id.'-'.(string) Str::uuid();
                $compraPendente->update(['order_nsu' => $orderNsu]);

                $checkout = Http::timeout(15)->post(config('services.infinitepay.links_url'), [
                    'handle' => config('services.infinitepay.handle'),
                    'redirect_url' => rtrim((string) config('services.infinitepay.frontend_url'), '/').'/checkout/success',
                    'webhook_url' => config('services.infinitepay.webhook_url'),
                    'order_nsu' => $orderNsu,
                    'items' => [[
                        'quantity' => 1,
                        'price' => (int) round($valor * 100),
                        'description' => 'Compra de conteúdo #'.$post->id,
                    ]],
                ]);

                $checkoutData = $checkout->successful() ? $checkout->json() : [];
                $link = $checkoutData['link']
                    ?? $checkoutData['url']
                    ?? $checkoutData['checkout_link']
                    ?? $checkoutData['checkout_url']
                    ?? data_get($checkoutData, 'data.link')
                    ?? data_get($checkoutData, 'data.checkout_url');

                if (! is_string($link) || ! filter_var($link, FILTER_VALIDATE_URL)) {
                    Log::warning('[POST_COMPRA] InfinitePay não retornou link para compra pendente.', [
                        'compra_id' => $compraPendente->id,
                        'provider_http_status' => $checkout->status(),
                    ]);

                    return response()->json([
                        'success' => false,
                        'message' => 'Não foi possível gerar o link de pagamento.',
                    ], 502);
                }

                $compraPendente->update(['link_pagamento' => $link]);

                return response()->json([
                    'success' => true,
                    'link' => $link,
                    'compra_id' => $compraPendente->id,
                ]);
            } catch (\Throwable $e) {
                Log::error('[POST_COMPRA] Falha ao gerar link para compra pendente.', [
                    'compra_id' => $compraPendente->id,
                    'exception' => get_class($e),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Não foi possível gerar o link de pagamento.',
                ], 502);
            }
        }

        $compraAprovada = PostCompra::where('user_id', $user->id)
            ->where('post_id', $post->id)
            ->where('status', 'aprovado')
            ->first();

        if ($compraAprovada) {
            return response()->json([
                'success' => true,
                'already_owned' => true,
                'message' => 'Você já comprou este conteúdo.',
                'creditos' => $this->credits->balance($user),
            ]);
        }

        try {
            $compra = DB::transaction(function () use ($user, $post, $valor) {
                $existing = PostCompra::where('user_id', $user->id)
                    ->where('post_id', $post->id)
                    ->where('status', 'aprovado')
                    ->lockForUpdate()
                    ->first();

                if ($existing) {
                    return $existing;
                }

                $compra = PostCompra::create([
                    'user_id' => $user->id,
                    'post_id' => $post->id,
                    'status' => 'aprovado',
                    'valor' => $valor,
                    'paid_amount' => $valor,
                    'payment_date' => now(),
                    'capture_method' => 'creditos',
                    'order_nsu' => 'post-credito-'.$post->id.'-'.$user->id.'-'.time(),
                ]);

                $this->credits->debit(
                    $user,
                    $valor,
                    'post_compra',
                    $compra->id,
                    'Desbloqueio do post #'.$post->id,
                );

                return $compra;
            });
        } catch (InsufficientCreditsException $e) {
            return $e->render();
        } catch (\Throwable $e) {
            Log::error('[CREDITOS] Erro ao comprar post com créditos:', [
                'post_id' => $post->id,
                'user_id' => $user->id,
                'erro' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Erro ao desbloquear conteúdo.',
            ], 500);
        }

        $saldo = $this->credits->balance($user);

        return response()->json([
            'success' => true,
            'unlocked' => true,
            'compra_id' => $compra->id,
            'valor' => $valor,
            'creditos' => $saldo,
            'message' => 'Conteúdo desbloqueado com créditos.',
        ]);
    }
}
