<?php

namespace App\Http\Controllers;

use App\Domain\Workspace\Audit;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class SessionController
{
    public static function passwordResetEnabled(): bool
    {
        return config('alms.password_reset')
            && (app()->environment('testing') || ! in_array(config('mail.default'), ['log', 'array', 'failover'], true));
    }

    public function login(Request $request): Response
    {
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }
        $credentials = $request->validate(['email' => ['required', 'email', 'max:254'], 'password' => ['required', 'string', 'max:255']]);
        if (! Auth::guard('web')->attempt($credentials, false)) {
            throw ValidationException::withMessages(['email' => ['Email or password is incorrect.']]);
        }
        $request->session()->regenerate();
        $request->session()->forget('company_id');
        Audit::record('auth.login', $request->user(), request: $request);

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    public function logout(Request $request): Response
    {
        Audit::record('auth.logout', $request->user(), request: $request);
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    public function forgot(Request $request): Response
    {
        abort_unless(self::passwordResetEnabled(), 404);
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }
        $data = $request->validate(['email' => ['required', 'email', 'max:254']]);
        Password::sendResetLink($data);

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    public function reset(Request $request): Response
    {
        abort_unless(self::passwordResetEnabled(), 404);
        $email = $request->input('email');
        if (is_string($email)) {
            $request->merge(['email' => mb_strtolower(trim($email))]);
        }
        $data = $request->validate([
            'token' => ['required', 'string', 'max:256'],
            'email' => ['required', 'email', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);

        $status = Password::reset($data, function (User $user, string $password) use ($request): void {
            DB::transaction(function () use ($user, $password, $request): void {
                $user->forceFill(['password' => $password, 'remember_token' => Str::random(60)])->save();
                if (config('session.driver') === 'database') {
                    DB::connection(config('session.connection'))->table(config('session.table'))->where('user_id', $user->getKey())->delete();
                }
                Audit::record('auth.password_reset', $user, request: $request);
            });
            event(new PasswordReset($user));
        });
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['token' => ['This reset link is invalid or expired.']]);
        }
        if (Auth::guard('web')->check()) {
            Auth::guard('web')->logout();
        }
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent()->header('Cache-Control', 'no-store');
    }
}
