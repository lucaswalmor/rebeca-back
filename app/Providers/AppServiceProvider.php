<?php

namespace App\Providers;

use App\Models\Message;
use App\Models\Post;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Observers\MessageObserver;
use App\Observers\PostObserver;
use App\Observers\UserSecurityObserver;
use App\Observers\AccessTokenSecurityObserver;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use App\Services\EmailVerificationCode;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::define('admin', fn (User $user): bool => $user->isAdmin() && ! $user->is_blocked);
        Gate::policy(User::class, UserPolicy::class);

        RateLimiter::for('auth', function (Request $request) {
            $email = strtolower((string) $request->input('email'));
            return [
                Limit::perMinute(5)->by($request->ip().'|'.$email),
                Limit::perMinute(20)->by($request->ip()),
            ];
        });

        Sanctum::authenticateAccessTokensUsing(static function (PersonalAccessToken $token, bool $valid): bool {
            if (! $valid || ! EmailVerificationCode::isPendingToken($token)) {
                return $valid;
            }

            return request()->isMethod('POST') && request()->is(
                'api/email/code/verify', 'api/email/code/resend', 'api/email/code/change', 'api/logout',
            );
        });

        User::observe(UserSecurityObserver::class);
        PersonalAccessToken::observe(AccessTokenSecurityObserver::class);
        Post::observe(PostObserver::class);
        Message::observe(MessageObserver::class);
    }
}
