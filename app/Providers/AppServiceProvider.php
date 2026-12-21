<?php

namespace App\Providers;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        RateLimiter::for('login', fn (Request $request): array => [
            Limit::perMinute(30)->by('ip:'.$request->ip()),
            Limit::perMinute(5)->by('account:'.$this->accountKey($request)),
        ]);
        RateLimiter::for('password-reset', fn (Request $request): array => [
            Limit::perMinute(12)->by($request->path().':ip:'.$request->ip()),
            Limit::perMinute(3)->by($request->path().':account:'.$this->accountKey($request)),
        ]);
        ResetPassword::createUrlUsing(fn ($user, string $token): string => rtrim((string) config('app.url'), '/').'/reset?'.http_build_query([
            'token' => $token,
            'email' => $user->getEmailForPasswordReset(),
        ], '', '&', PHP_QUERY_RFC3986)
        );
    }

    private function accountKey(Request $request): string
    {
        $email = $request->input('email');

        return hash('sha256', (is_string($email) ? mb_strtolower(trim($email)) : '').'|'.$request->ip());
    }
}
