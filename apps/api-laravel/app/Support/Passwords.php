<?php

namespace App\Support;

/**
 * Port of apps/api/src/lib/passwords.ts.
 *
 * Admin passwords: the Node API stored scrypt hashes ("scrypt$N$r$p$salt$hash"). PHP has no scrypt with those
 * parameters, so (decision D6 in the migration plan) old hashes are not accepted here: owners reset passwords
 * at cutover with `php artisan admin:create`, and new hashes are Argon2id.
 * Tokens (sessions, API tokens) are SHA-256 hex, identical to Node, so existing API tokens keep working.
 */
final class Passwords
{
    public static function hash(string $password): string
    {
        return password_hash($password, PASSWORD_ARGON2ID);
    }

    public static function verify(string $password, string $stored): bool
    {
        if (str_starts_with($stored, 'scrypt$')) {
            // Legacy Node hash: cannot be checked here. Still spend the same time as a real check.
            password_verify($password, self::dummyHash());

            return false;
        }

        return password_verify($password, $stored);
    }

    /** A real Argon2id hash, used to equalise timing between "unknown user" and "wrong password". */
    public static function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= password_hash('timing-equaliser-not-a-real-password', PASSWORD_ARGON2ID);
    }

    public static function isLegacy(string $stored): bool
    {
        return str_starts_with($stored, 'scrypt$');
    }

    /** Same as Node's randomBytes(n).toString('base64url'). */
    public static function randomToken(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function sha256(string $value): string
    {
        return hash('sha256', $value);
    }

    /** Strong mailbox password: 20 chars, at least one upper, lower and digit (meets Maildoso's rule too). */
    public static function generateMailboxPassword(int $length = 20): string
    {
        $upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        $lower = 'abcdefghijkmnopqrstuvwxyz';
        $digits = '23456789';
        $all = $upper.$lower.$digits;
        $pick = fn (string $set) => $set[random_int(0, strlen($set) - 1)];
        $chars = [$pick($upper), $pick($lower), $pick($digits)];
        while (count($chars) < $length) {
            $chars[] = $pick($all);
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }
}
