<?php

namespace App\Services;

use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Passwords;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Port of apps/api/src/auth/auth.ts: cookie sessions (stored as SHA-256 of the cookie value), a CSRF token per
 * session, and Bearer API tokens (stored as SHA-256). Laravel's own session and auth guards are not used.
 */
final class Auth
{
    public const COOKIE = 'mi_session';

    /** @return array{token: string, csrf: string, expires: CarbonImmutable} */
    public static function createSession(string $userId, ?string $ip, ?string $userAgent): array
    {
        $token = Passwords::randomToken(32);
        $csrf = Passwords::randomToken(24);
        $expires = CarbonImmutable::now()->addSeconds((int) round((float) config('mailinfra.session_ttl_hours') * 3600));
        DB::table('sessions')->insert([
            'id' => Passwords::sha256($token),
            'user_id' => $userId,
            'csrf_token' => $csrf,
            'ip' => $ip,
            'user_agent' => $userAgent === null ? null : mb_substr($userAgent, 0, 300),
            'expires_at' => $expires,
        ]);
        DB::table('sessions')->where('expires_at', '<', now())->delete();

        return ['token' => $token, 'csrf' => $csrf, 'expires' => $expires];
    }

    /** Returns the user row, or null for unknown email, wrong password or a disabled account (same timing). */
    public static function verifyLogin(string $email, string $password): ?object
    {
        $user = DB::table('users')->where('email', strtolower(trim($email)))->first();
        $ok = Passwords::verify($password, $user->password_hash ?? Passwords::dummyHash());
        if (! $user || ! $ok || $user->disabled_at) {
            return null;
        }
        DB::table('users')->where('id', $user->id)->update(['last_login_at' => now()]);

        return $user;
    }

    public static function destroySession(string $token): void
    {
        DB::table('sessions')->where('id', Passwords::sha256($token))->delete();
    }

    /** Resolves the caller from a Bearer API token or the session cookie. Does not enforce a role. */
    public static function resolveActor(Request $request): Actor
    {
        if ($existing = $request->attributes->get('actor')) {
            return $existing;
        }
        $authz = (string) $request->header('Authorization', '');
        if (str_starts_with($authz, 'Bearer ')) {
            $raw = trim(substr($authz, 7));
            $t = DB::table('api_tokens')->where('token_hash', Passwords::sha256($raw))->whereNull('revoked_at')->first();
            if (! $t) {
                throw ApiError::unauthorized('Invalid API token');
            }
            DB::table('api_tokens')->where('id', $t->id)->update(['last_used_at' => now()]);
            $actor = new Actor($t->org_id, "token:{$t->name}", $t->role, 'token', tokenId: $t->id, ip: $request->ip());
        } else {
            $cookie = $request->cookie(self::COOKIE);
            if (! is_string($cookie) || $cookie === '') {
                throw ApiError::unauthorized();
            }
            $s = DB::table('sessions as s')->join('users as u', 'u.id', '=', 's.user_id')
                ->where('s.id', Passwords::sha256($cookie))
                ->where('s.expires_at', '>', now())
                ->whereNull('u.disabled_at')
                ->first(['s.csrf_token', 'u.id as user_id', 'u.org_id', 'u.email', 'u.name', 'u.role']);
            if (! $s) {
                throw ApiError::unauthorized('Session expired');
            }
            $actor = new Actor($s->org_id, $s->email, $s->role, 'session', userId: $s->user_id, ip: $request->ip(), csrfToken: $s->csrf_token, name: $s->name);
        }
        $request->attributes->set('actor', $actor);

        return $actor;
    }

    /** @return array{raw: string, hash: string, prefix: string} */
    public static function newApiToken(): array
    {
        $raw = 'mi_'.Passwords::randomToken(30);

        return ['raw' => $raw, 'hash' => Passwords::sha256($raw), 'prefix' => substr($raw, 0, 10)];
    }
}
