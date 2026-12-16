<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EmailVerificationCode;
use App\Services\SecurityAudit;
use App\Rules\UniqueNickname;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use Illuminate\Http\Request;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /**
     * Realiza o login do usuário.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required',
        ]);

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['As credenciais fornecidas estão incorretas.'],
            ]);
        }

        if ($user->is_blocked) {
            throw ValidationException::withMessages([
                'email' => ['Sua conta está bloqueada. Entre em contato com o suporte.'],
            ]);
        }

        if (config('email-verification.code_enabled') && ! $user->hasVerifiedEmail()) {
            return response()->json(app(EmailVerificationCode::class)->start($user));
        }

        return DB::transaction(function () use ($user, $request) {
            $token = $user->createToken('auth-token')->plainTextToken;
            app(SecurityAudit::class)->recordLogin($user, $request);

            return response()->json($this->buildAuthResponse($user, $token));
        });
    }

    /**
     * Monta payload de sessão (usado no login e no restore pós-checkout).
     */
    public function buildAuthResponse(User $user, ?string $token = null): array
    {
        $token ??= DB::transaction(fn () => $user->createToken('checkout-restore')->plainTextToken);
        $userData = $this->prepareUserData($user);

        if (! $user->isAdmin()) {
            $userData['chat_media_credits'] = (int) $user->chat_media_credits;
            $userData['chat_audio_credits'] = (int) $user->chat_audio_credits;
            $userData['creditos'] = round((float) $user->creditos, 2);
        }

        return [
            'user' => $userData,
            'token' => $token,
        ];
    }

    /**
     * Prepara os dados do usuário para retorno.
     */
    public function prepareUserData(User $user): array
    {
        if ($user->isAdmin()) {
            // Admin: todos os campos menos created_at e updated_at
            $userData = $user->toArray();
            unset($userData['created_at'], $userData['updated_at']);

            return $userData;
        }

        // Verificar se o usuário tem assinatura ativa
        $assinaturaAtiva = $this->verificarAssinaturaAtiva($user);

        // Obter status detalhado da assinatura
        $statusAssinaturaDescricao = $this->obterStatusAssinatura($user);

        // Obter status real da assinatura (da tabela)
        $statusAssinaturaReal = $this->obterStatusRealAssinatura($user);

        // Usuário normal: apenas campos específicos, resto como nulll
        return [
            'id' => $user->id,
            'nome' => $user->nome,
            'sobrenome' => $user->sobrenome,
            'telefone' => $user->telefone,
            'email' => $user->email,
            'is_admin' => $user->is_admin,
            'apelido' => $user->apelido,
            'path_img_avatar' => $user->path_img_avatar,
            'notify_new_posts_email' => (bool) $user->notify_new_posts_email,
            'notify_new_chat_message_email' => (bool) $user->notify_new_chat_message_email,
            'notify_live_email' => (bool) $user->notify_live_email,
            'assinatura' => $assinaturaAtiva,
            'status_assinatura_descricao' => $statusAssinaturaDescricao,
            'status_assinatura' => $statusAssinaturaReal,
            'creditos' => round((float) $user->creditos, 2),
        ];
    }

    /**
     * Verifica se o usuário possui uma assinatura ativa.
     */
    private function verificarAssinaturaAtiva(User $user): bool
    {
        $hoje = now()->startOfDay();

        $assinaturaAtiva = $user->assinaturas()
            ->where('data_inicio', '<=', $hoje)
            ->where('data_fim', '>=', $hoje)
            ->exists();

        return $assinaturaAtiva;
    }

    /**
     * Obtém o status real da assinatura do usuário (da tabela).
     */
    private function obterStatusRealAssinatura(User $user): string
    {
        // Buscar a assinatura mais recente
        $assinatura = $user->assinaturas()
            ->orderBy('created_at', 'desc')
            ->first();

        return $assinatura ? $assinatura->status : 'sem_assinatura';
    }

    /**
     * Obtém o status detalhado da assinatura do usuário.
     */
    private function obterStatusAssinatura(User $user): string
    {
        $hoje = now()->startOfDay();

        // Primeiro, verificar se há assinaturas pendentes (mais prioritárias)
        $assinaturaPendente = $user->assinaturas()
            ->where('status', 'pendente')
            ->orderBy('created_at', 'desc')
            ->first();

        if ($assinaturaPendente) {
            return 'Assinatura Pendente';
        }

        // Se não há pendentes, verificar assinaturas aprovadas
        $assinaturaAprovada = $user->assinaturas()
            ->where('status', 'aprovado')
            ->orderBy('data_fim', 'desc')
            ->first();

        if (! $assinaturaAprovada) {
            return 'Sem Assinatura';
        }

        $dataFim = $assinaturaAprovada->data_fim->startOfDay();
        $diasRestantes = $hoje->diffInDays($dataFim, false);

        if ($dataFim < $hoje) {
            // Assinatura vencida
            return 'Assinatura Vencida';
        } elseif ($diasRestantes <= 5) {
            // Assinatura à vencer (5 dias ou menos)
            return 'Assinatura À Vencer';
        } else {
            // Assinatura ativa
            return 'Assinatura Ativa';
        }
    }

    /**
     * Realiza o registro de um novo usuário.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function register(Request $request)
    {
        $request->validate([
            'nome' => 'required|string|max:255',
            'sobrenome' => 'required|string|max:255',
            'apelido' => ['bail', 'required', 'string', 'max:255', new UniqueNickname],
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:6',
            'telefone' => 'required|string|max:20',
            'data_nascimento' => 'required|date',
        ]);

        // Verificar se email já existe
        if (User::where('email', $request->email)->exists()) {
            return response()->json([
                'message' => 'Este email já está cadastrado.',
                'errors' => [
                    'email' => ['Este email já está cadastrado.'],
                ],
            ], 422);
        }

        // Criar usuário
        $user = User::create([
            'nome' => $request->nome,
            'sobrenome' => $request->sobrenome,
            'apelido' => $request->apelido,
            'email' => $request->email,
            'password' => Hash::make($request->password),
            'telefone' => $request->telefone,
            'data_nascimento' => $request->data_nascimento,
            'is_admin' => false,
            'notify_new_posts_email' => true,
            'notify_new_chat_message_email' => true,
            'notify_live_email' => true,
        ]);
        $user->is_admin = false;
        $user->is_blocked = false;
        $user->save();

        if (config('email-verification.code_enabled')) {
            return response()->json(app(EmailVerificationCode::class)->start($user), 201);
        }

        event(new Registered($user));

        return response()->json([
            'message' => 'Usuário criado com sucesso.',
            'user' => [
                'id' => $user->id,
                'nome' => $user->nome,
                'sobrenome' => $user->sobrenome,
                'apelido' => $user->apelido,
                'email' => $user->email,
            ],
        ], 201);
    }

    /**
     * Realiza o logout do usuário.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function logout(Request $request)
    {
        // Revoga somente o token utilizado nesta sessão.
        $token = $request->user()->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            DB::transaction(fn () => $token->delete());
        }

        return response()->json([
            'message' => 'Logout realizado com sucesso.',
        ]);
    }
}
