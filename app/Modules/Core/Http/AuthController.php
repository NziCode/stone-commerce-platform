<?php

declare(strict_types=1);

namespace App\Modules\Core\Http;

use App\Models\User;
use App\Modules\Core\Domain\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class AuthController
{
    public function csrf(Request $request): Response
    {
        abort_unless($request->hasSession(), 419);

        return response()->noContent();
    }

    public function admin(Request $request): JsonResponse
    {
        return $this->login($request, [Role::Admin]);
    }

    public function accountant(Request $request): JsonResponse
    {
        return $this->login($request, [Role::Accountant, Role::Viewer]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return response()->json(['id' => (string) $user->getKey(), 'role' => $user->role->value, 'permissions' => $user->role->permissions()]);
    }

    public function logout(Request $request): JsonResponse
    {
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['message' => 'از حساب خارج شدید.']);
    }

    /** @param list<Role> $roles */
    private function login(Request $request, array $roles): JsonResponse
    {
        abort_unless($request->hasSession(), 419);
        abort_if(Auth::guard('web')->check(), 409);
        $input = $request->validate(['email' => 'required|email:rfc|max:254', 'password' => 'required|string|max:512']);
        $email = Str::lower((string) $input['email']);
        $key = 'login:'.hash('sha256', $email.'|'.$request->ip());
        abort_if(RateLimiter::tooManyAttempts($key, 5), 429);
        $valid = Auth::guard('web')->attemptWhen(
            ['email' => $email, 'password' => (string) $input['password']],
            fn (User $user): bool => in_array($user->role, $roles, true),
        );
        if (! $valid) {
            RateLimiter::hit($key, 60);
            abort(401);
        }

        RateLimiter::clear($key);
        $request->session()->regenerate();

        return $this->me($request);
    }
}
