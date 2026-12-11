<?php

namespace Tests\Unit;

use App\Support\Vault;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The vault must read every secret the Node API wrote (migration plan, section 6.1).
 * tests/fixtures/node-vault.json was produced by apps/api/src/lib/vault.ts with throwaway keys.
 */
class VaultTest extends TestCase
{
    private static function fixture(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../fixtures/node-vault.json'), true);
    }

    private static function row(array $r): array
    {
        return [
            'id' => $r['id'], 'org_id' => $r['org_id'], 'kind' => $r['kind'], 'key_version' => $r['key_version'],
            'iv' => base64_decode($r['iv']), 'auth_tag' => base64_decode($r['auth_tag']), 'ciphertext' => base64_decode($r['ciphertext']),
        ];
    }

    public function test_decrypts_rows_written_by_the_node_vault(): void
    {
        $f = self::fixture();
        $vault = new Vault($f['keys'], 'v1');
        $this->assertCount(3, $f['rows']);
        foreach ($f['rows'] as $r) {
            $this->assertSame($r['plaintext'], $vault->decrypt(self::row($r)), "{$r['kind']} ({$r['key_version']})");
        }
    }

    public function test_round_trip_uses_the_active_key(): void
    {
        $f = self::fixture();
        $vault = new Vault($f['keys'], 'v2');
        $enc = $vault->encrypt('id-1', 'org-1', 'smtp_password', 'hello wörld');
        $this->assertSame('v2', $enc['keyVersion']);
        $this->assertSame(12, strlen($enc['iv']));
        $this->assertSame(16, strlen($enc['authTag']));
        $row = ['id' => 'id-1', 'org_id' => 'org-1', 'kind' => 'smtp_password', 'key_version' => 'v2', 'iv' => $enc['iv'], 'auth_tag' => $enc['authTag'], 'ciphertext' => $enc['ciphertext']];
        $this->assertSame('hello wörld', $vault->decrypt($row));
    }

    public function test_a_ciphertext_moved_to_another_row_does_not_decrypt(): void
    {
        $f = self::fixture();
        $vault = new Vault($f['keys'], 'v1');
        foreach (['id' => '00000000-0000-0000-0000-000000000000', 'org_id' => '00000000-0000-0000-0000-000000000000', 'kind' => 'imap_password'] as $field => $other) {
            $row = self::row($f['rows'][0]);
            $row[$field] = $other;
            try {
                $vault->decrypt($row);
                $this->fail("decrypted with a changed $field");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('could not be decrypted', $e->getMessage());
            }
        }
    }

    public function test_a_tampered_ciphertext_does_not_decrypt(): void
    {
        $f = self::fixture();
        $row = self::row($f['rows'][0]);
        $row['ciphertext'][0] = chr(ord($row['ciphertext'][0]) ^ 1);
        $this->expectException(RuntimeException::class);
        (new Vault($f['keys'], 'v1'))->decrypt($row);
    }

    public function test_a_missing_key_version_is_reported(): void
    {
        $f = self::fixture();
        $onlyV1 = explode(',', $f['keys'])[0];
        $row = self::row($f['rows'][2]);                       // encrypted with v2
        $this->expectExceptionMessage('Credential key version v2 is not loaded');
        (new Vault($onlyV1, 'v1'))->decrypt($row);
    }

    public function test_key_ring_validation(): void
    {
        foreach (['' => 'CREDENTIAL_KEYS is empty', 'nocolon' => 'must look like', 'v1:'.base64_encode('short') => 'must be 32 bytes'] as $spec => $msg) {
            try {
                new Vault($spec, 'v1');
                $this->fail("accepted \"$spec\"");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($msg, $e->getMessage());
            }
        }
        $this->expectExceptionMessage('is not present in CREDENTIAL_KEYS');
        new Vault('v1:'.base64_encode(str_repeat('k', 32)), 'v9');
    }
}
