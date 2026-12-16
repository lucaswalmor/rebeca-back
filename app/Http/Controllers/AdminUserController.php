<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;

class AdminUserController extends Controller
{
    public function updateRole(Request $request, User $user)
    {
        $validated = $request->validate([
            'is_admin' => ['required', 'boolean'],
            'is_blocked' => ['sometimes', 'boolean'],
        ]);

        $actor = $request->user();
        [$user, $old] = DB::transaction(function () use ($user, $validated): array {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $old = [
                'is_admin' => (bool) $user->is_admin,
                'is_blocked' => (bool) $user->is_blocked,
            ];
            $user->is_admin = (bool) $validated['is_admin'];
            if (array_key_exists('is_blocked', $validated)) {
                $user->is_blocked = (bool) $validated['is_blocked'];
            }
            $user->save();

            return [$user, $old];
        });

        Log::warning('admin_user_privileges_changed', [
            'actor_user_id' => $actor?->id,
            'target_user_id' => $user->id,
            'old' => $old,
            'new' => [
                'is_admin' => (bool) $user->is_admin,
                'is_blocked' => (bool) $user->is_blocked,
            ],
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'message' => 'Permissões do usuário atualizadas.',
            'data' => [
                'id' => $user->id,
                'is_admin' => (bool) $user->is_admin,
                'is_blocked' => (bool) $user->is_blocked,
            ],
        ]);
    }
    public function updatePricing(Request $request, User $user)
    {
        $validated = $request->validate([
            'valor_assinatura_mensal' => ['sometimes', 'numeric', 'min:0'],
            'valor_assinatura_trimestral' => ['sometimes', 'numeric', 'min:0'],
            'valor_assinatura_semestral' => ['sometimes', 'numeric', 'min:0'],
            'valor_desconto_trimestral' => ['sometimes', 'numeric', 'between:0,100'],
            'valor_desconto_semestral' => ['sometimes', 'numeric', 'between:0,100'],
            'valor_pacote_midia_chat' => ['sometimes', 'numeric', 'min:0'],
            'valor_pacote_audio_chat' => ['sometimes', 'numeric', 'min:0'],
            'valor_imagem_exclusiva_chat' => ['sometimes', 'numeric', 'min:0'],
            'valor_video_exclusivo_chat' => ['sometimes', 'numeric', 'min:0'],
        ]);

        $old = [];
        foreach (array_keys($validated) as $field) {
            $old[$field] = $user->{$field};
            $user->{$field} = $validated[$field];
        }
        $user->save();

        Log::info('admin_user_pricing_updated', [
            'actor_user_id' => $request->user()?->id,
            'target_user_id' => $user->id,
            'old' => $old,
            'new' => $validated,
            'ip' => $request->ip(),
        ]);

        return response()->json([
            'message' => 'Preços atualizados.',
            'data' => $user->only(['id', ...array_keys($validated)]),
        ]);
    }

}
