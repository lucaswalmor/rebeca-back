<?php

namespace App\Http\Controllers;

use App\Services\EmailVerificationCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class EmailVerificationCodeController extends Controller
{
    public function verify(Request $request, EmailVerificationCode $codes, AuthController $auth): JsonResponse
    {
        $this->assertPending($request);
        $validated = $request->validate(['code' => ['required', 'string', 'regex:/^\d{6}$/D']]);
        [$data, $status] = $codes->verify($request->user(), $validated['code']);
        if ($status === 200) {
            return response()->json($auth->buildAuthResponse($data['user'], $data['token']));
        }

        return response()->json($data, $status);
    }

    public function resend(Request $request, EmailVerificationCode $codes): JsonResponse
    {
        $this->assertPending($request);
        [$body, $status] = $codes->send($request->user());

        return response()->json($body, $status);
    }

    public function change(Request $request, EmailVerificationCode $codes): JsonResponse
    {
        $this->assertPending($request);
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'current_password' => ['required', 'string', 'max:1024'],
        ]);
        [$body, $status] = $codes->send($request->user(), $validated['email'], $validated['current_password']);

        return response()->json($body, $status);
    }

    private function assertPending(Request $request): void
    {
        abort_unless(config('email-verification.code_enabled') && EmailVerificationCode::isPendingToken($request->user()->currentAccessToken()), 403);
    }
}
