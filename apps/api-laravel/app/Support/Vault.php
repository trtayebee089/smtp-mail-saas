<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Port of apps/api/src/lib/vault.ts, byte-for-byte compatible with rows written by the Node API.
 *
 * AES-256-GCM, a random 96-bit IV per secret, a 128-bit tag, and AAD "<credential id>|<org id>|<kind>" so a
 * ciphertext cannot be moved onto another row. Keys come from CREDENTIAL_KEYS ("v1:<base64 32 bytes>,v2:...")
 * with CREDENTIAL_ACTIVE_KEY naming the one used for new secrets. Do NOT replace this with Laravel's Crypt:
 * it uses a different format and every stored secret would become unreadable.
 *
 * Plaintext only leaves this class through reveal(), which server-side code calls. No route returns a secret.
 */
final class Vault
{
    public const KINDS = ['smtp_password', 'provider_api_token', 'provider_db_url', 'dkim_private_key', 'dns_api_token', 'imap_password', 'tool_api_key'];

    /** @var array<string, string> version => raw 32-byte key */
    private array $keys;

    public function __construct(string $spec, private readonly string $active)
    {
        $this->keys = self::parseKeyRing($spec, $active);
    }

    public static function fromConfig(): self
    {
        return new self((string) config('mailinfra.credential_keys'), (string) config('mailinfra.credential_active_key'));
    }

    /** @return array<string, string> */
    public static function parseKeyRing(string $spec, string $active): array
    {
        $keys = [];
        foreach (array_filter(array_map('trim', explode(',', $spec))) as $part) {
            $idx = strpos($part, ':');
            if ($idx === false || $idx < 1) {
                throw new RuntimeException('CREDENTIAL_KEYS entries must look like "<version>:<base64key>"');
            }
            $version = substr($part, 0, $idx);
            $key = base64_decode(substr($part, $idx + 1), true);
            if ($key === false || strlen($key) !== 32) {
                throw new RuntimeException("Credential key $version must be 32 bytes (base64-encoded)");
            }
            $keys[$version] = $key;
        }
        if (! $keys) {
            throw new RuntimeException('CREDENTIAL_KEYS is empty. Generate one with `npm run keys:generate -w apps/api`.');
        }
        if (! isset($keys[$active])) {
            throw new RuntimeException("CREDENTIAL_ACTIVE_KEY \"$active\" is not present in CREDENTIAL_KEYS");
        }

        return $keys;
    }

    private static function aad(string $id, string $orgId, string $kind): string
    {
        return "$id|$orgId|$kind";
    }

    /** @return array{keyVersion: string, iv: string, authTag: string, ciphertext: string} raw bytes */
    public function encrypt(string $id, string $orgId, string $kind, string $plaintext): array
    {
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $this->keys[$this->active], OPENSSL_RAW_DATA, $iv, $tag, self::aad($id, $orgId, $kind), 16);
        if ($ciphertext === false) {
            throw new RuntimeException('Encryption failed');
        }

        return ['keyVersion' => $this->active, 'iv' => $iv, 'authTag' => $tag, 'ciphertext' => $ciphertext];
    }

    /** @param object|array{id: string, org_id: string, kind: string, key_version: string, iv: string, auth_tag: string, ciphertext: string} $row */
    public function decrypt(object|array $row): string
    {
        $row = (object) $row;
        $key = $this->keys[$row->key_version] ?? null;
        if ($key === null) {
            throw new RuntimeException("Credential key version {$row->key_version} is not loaded; cannot decrypt");
        }
        $plain = openssl_decrypt($row->ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $row->iv, $row->auth_tag, self::aad($row->id, $row->org_id, $row->kind));
        if ($plain === false) {
            throw new RuntimeException('Credential could not be decrypted (wrong key or tampered row)');
        }

        return $plain;
    }

    /** Stores a secret and returns its credential reference id. */
    public function store(string $orgId, string $kind, string $plaintext): string
    {
        if ($plaintext === '') {
            throw new RuntimeException('Refusing to store an empty secret');
        }
        if (! in_array($kind, self::KINDS, true)) {
            throw new RuntimeException("Unknown credential kind $kind");
        }
        $id = (string) Str::uuid();
        $enc = $this->encrypt($id, $orgId, $kind, $plaintext);
        DB::table('credentials')->insert([
            'id' => $id, 'org_id' => $orgId, 'kind' => $kind, 'key_version' => $enc['keyVersion'],
            'iv' => $enc['iv'], 'auth_tag' => $enc['authTag'], 'ciphertext' => $enc['ciphertext'],
        ]);

        return $id;
    }

    /** Replace the secret behind an existing reference (operator rotates a credential). */
    public function replace(string $credentialId, string $plaintext): void
    {
        $row = DB::table('credentials')->where('id', $credentialId)->first(['id', 'org_id', 'kind']);
        if (! $row) {
            throw new RuntimeException('Credential not found');
        }
        $enc = $this->encrypt($row->id, $row->org_id, $row->kind, $plaintext);
        DB::table('credentials')->where('id', $credentialId)->update([
            'key_version' => $enc['keyVersion'], 'iv' => $enc['iv'], 'auth_tag' => $enc['authTag'],
            'ciphertext' => $enc['ciphertext'], 'rotated_at' => now(),
        ]);
    }

    public function reveal(string $credentialId): string
    {
        $row = DB::table('credentials')->where('id', $credentialId)->first();
        if (! $row) {
            throw new RuntimeException('Credential not found');
        }

        return $this->decrypt($row);
    }

    /** Re-encrypts every credential not on the active key version. Returns the count re-keyed. */
    public function rekeyAll(): int
    {
        $rows = DB::table('credentials')->where('key_version', '<>', $this->active)->get();
        foreach ($rows as $row) {
            $enc = $this->encrypt($row->id, $row->org_id, $row->kind, $this->decrypt($row));
            DB::table('credentials')->where('id', $row->id)->update([
                'key_version' => $enc['keyVersion'], 'iv' => $enc['iv'], 'auth_tag' => $enc['authTag'],
                'ciphertext' => $enc['ciphertext'], 'rotated_at' => now(),
            ]);
        }

        return $rows->count();
    }
}
