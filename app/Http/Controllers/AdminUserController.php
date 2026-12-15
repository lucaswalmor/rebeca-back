<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AdminUserController extends Controller
{
    public function updateRole(Request $request, User $user)
    {
        $validated = $request->validate([
            'is_admin' => ['required', 'boolean'],
            'is_blocked' => ['sometimes', 'boolean'],
        ]);

        $actor = $request->user();
        $old = [
            'is_admin' => (bool) $user->is_admin,
            'is_blocked' => (bool) $user->is_blocked,
        ];

        $user->is_admin = (bool) $validated['is_admin'];
        if (array_key_exists('is_blocked', $validated)) {
            $user->is_blocked = (bool) $validated['is_blocked'];
        }
        $user->save();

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
}
