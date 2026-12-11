<?php

namespace App\Http\Controllers;

use App\Services\Audit;
use App\Services\Auth;
use App\Support\Actor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Cookie;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $b = $this->body($request, ['email' => 'required|string|email', 'password' => 'required|string|min:1|max:500']);
        $user = Auth::verifyLogin($b['email'], $b['password']);
        if (! $user) {
            Log::warning('login failed', ['email' => $b['email']]);

            return response()->json(['error' => 'invalid_credentials', 'message' => 'Invalid email or password'], 401);
        }
        $s = Auth::createSession($user->id, $request->ip(), $request->userAgent());
        Audit::log(new Actor($user->org_id, $user->email, $user->role, 'session', userId: $user->id, ip: $request->ip()), 'auth.login');

        return response()->json([
            'user' => ['id' => $user->id, 'email' => $user->email, 'name' => $user->name, 'role' => $user->role],
            'csrfToken' => $s['csrf'],
            'mode' => config('mailinfra.product_mode'),
        ])->withCookie(Cookie::create(
            Auth::COOKIE, $s['token'], $s['expires'], '/', null,
            (bool) config('mailinfra.cookie_secure'), true, false, Cookie::SAMESITE_STRICT,
        ));
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->cookie(Auth::COOKIE);
        if (is_string($token) && $token !== '') {
            Auth::destroySession($token);
        }

        return response()->json(['ok' => true])->withoutCookie(Auth::COOKIE, '/');
    }

    public function me(Request $request): array
    {
        $a = Auth::resolveActor($request);
        $user = ['email' => $a->label, 'role' => $a->role];
        if ($a->via === 'session') {
            $user = ['id' => $a->userId, 'email' => $a->label, 'name' => $a->name, 'role' => $a->role];
        }

        return ['user' => $user, 'csrfToken' => $a->csrfToken, 'mode' => config('mailinfra.product_mode')];
    }
}
