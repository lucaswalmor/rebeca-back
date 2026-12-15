<?php

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Redirect;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response('OK');
});

Route::get('/email/verify/{id}/{hash}', function (Request $request, string $id, string $hash) {
    $user = User::findOrFail($id);

    abort_unless(hash_equals(sha1($user->getEmailForVerification()), $hash), 403);

    if (! $user->hasVerifiedEmail()) {
        $user->markEmailAsVerified();
    }

    $frontend = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', '')), '/');

    return $frontend !== ''
        ? Redirect::away($frontend.'/?email_verified=1')
        : response()->json(['message' => 'E-mail verificado com sucesso.']);
})->middleware(['signed', 'throttle:6,1'])->name('verification.verify');
