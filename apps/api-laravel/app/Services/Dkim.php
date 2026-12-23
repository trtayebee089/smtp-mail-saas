<?php

namespace App\Services;

use App\Support\Actor;
use App\Support\ApiError;
use App\Support\DomainConnect as Dc;
use App\Support\Rows;
use App\Support\Vault;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * DKIM keys for domains signed by our own MTA. Port of apps/api/src/services/dkim.ts.
 * RSA-2048, private key encrypted in the vault, public key published as "v=DKIM1; k=rsa; p=<base64 SPKI>".
 * Rotation = generate a new selector, publish it, switch the signer, then retire the old one (never delete before the switch).
 * The private key never leaves through a route: only exportOpenDkim() (the dkim:export command, on the server) reveals it.
 */
final class Dkim
{
    /** @return array{publicTxt: string, privatePem: string} */
    public static function generateDkimKeyPair(int $bits = 2048): array
    {
        $k = Dc::generateSigningKey($bits);

        return ['publicTxt' => 'v=DKIM1; k=rsa; p='.Dc::spkiBase64($k['publicKeyPem']), 'privatePem' => $k['privateKeyPem']];
    }

    /** e.g. mi202611 */
    public static function defaultSelector(): string
    {
        return 'mi'.gmdate('Ym');
    }

    /** @return array{id: string, selector: string, public_txt: string, created_at: ?string, dnsName: string} */
    public static function createDkimKey(Actor $actor, string $domainId, ?string $selector = null): array
    {
        $selector ??= self::defaultSelector();
        if (! preg_match('/^[a-z0-9][a-z0-9-]{0,62}\z/', $selector)) {
            throw ApiError::badRequest('Selector must be lowercase letters, digits and dashes');
        }

        return DB::transaction(function () use ($actor, $domainId, $selector) {
            $d = DB::table('domains')->where('id', $domainId)->where('org_id', $actor->orgId)->first(['id', 'name']);
            if (! $d) {
                throw ApiError::notFound('Domain');
            }
            if (DB::table('dkim_keys')->where('domain_id', $domainId)->where('selector', $selector)->exists()) {
                throw ApiError::conflict("Selector $selector already exists for {$d->name}");
            }
            $kp = self::generateDkimKeyPair();
            $cred = Vault::fromConfig()->store($actor->orgId, 'dkim_private_key', $kp['privatePem']);
            $id = (string) Str::uuid();
            DB::table('dkim_keys')->insert([
                'id' => $id, 'org_id' => $actor->orgId, 'domain_id' => $domainId, 'selector' => $selector,
                'public_txt' => $kp['publicTxt'], 'private_credential_id' => $cred,
            ]);
            // The domain's DKIM check should now look for this selector.
            DB::table('domains')->where('id', $domainId)->update(['dkim_selector' => $selector, 'updated_at' => now()]);
            Audit::log($actor, 'dkim.create', ['type' => 'domain', 'id' => $domainId], ['selector' => $selector]);

            return [
                'id' => $id, 'selector' => $selector, 'public_txt' => $kp['publicTxt'],
                'created_at' => Rows::iso(DB::table('dkim_keys')->where('id', $id)->value('created_at')),
                'dnsName' => "$selector._domainkey.{$d->name}",
            ];
        });
    }

    /** @return list<array<string, mixed>> public parts only */
    public static function listDkimKeys(string $orgId, string $domainId): array
    {
        return DB::table('dkim_keys as k')->join('domains as d', 'd.id', '=', 'k.domain_id')
            ->where('k.org_id', $orgId)->where('k.domain_id', $domainId)->orderByDesc('k.created_at')
            ->get(['k.id', 'k.selector', 'k.bits', 'k.status', 'k.public_txt', 'k.created_at', 'k.retired_at', 'd.name as domain'])
            ->map(fn ($r) => Rows::normalize($r, [], [], ['created_at', 'retired_at']))->all();
    }

    /** The key the domain signs with now (newest active), or null. Includes private_credential_id: never return it from a route. */
    public static function activeDkimKey(string $domainId): ?object
    {
        return DB::table('dkim_keys')->where('domain_id', $domainId)->where('status', 'active')->orderByDesc('created_at')->first();
    }

    public static function retireDkimKey(Actor $actor, string $keyId): void
    {
        DB::transaction(function () use ($actor, $keyId) {
            $k = DB::table('dkim_keys')->where('id', $keyId)->where('org_id', $actor->orgId)->where('status', 'active')->lockForUpdate()->first(['domain_id', 'selector']);
            if (! $k) {
                throw ApiError::notFound('Active DKIM key');
            }
            DB::table('dkim_keys')->where('id', $keyId)->update(['status' => 'retired', 'retired_at' => now()]);
            Audit::log($actor, 'dkim.retire', ['type' => 'domain', 'id' => $k->domain_id], ['selector' => $k->selector]);
        });
    }

    /**
     * OpenDKIM KeyTable / SigningTable entries for the own MTA (keys are only revealed server-side,
     * to an owner, for deployment, never through list endpoints).
     *
     * @return array{keyTable: string, signingTable: string, files: list<array{path: string, pem: string}>}
     */
    public static function exportOpenDkim(string $orgId): array
    {
        $keys = DB::table('dkim_keys as k')->join('domains as d', 'd.id', '=', 'k.domain_id')
            ->where('k.org_id', $orgId)->where('k.status', 'active')->orderBy('d.name')
            ->get(['k.selector', 'k.private_credential_id', 'd.name as domain']);
        $vault = Vault::fromConfig();
        $keyTable = $signingTable = $files = [];
        foreach ($keys as $k) {
            $path = "/etc/opendkim/keys/{$k->domain}/{$k->selector}.private";
            $keyTable[] = "{$k->selector}._domainkey.{$k->domain} {$k->domain}:{$k->selector}:$path";
            $signingTable[] = "*@{$k->domain} {$k->selector}._domainkey.{$k->domain}";
            $files[] = ['path' => $path, 'pem' => $vault->reveal($k->private_credential_id)];
        }

        return ['keyTable' => implode("\n", $keyTable)."\n", 'signingTable' => implode("\n", $signingTable)."\n", 'files' => $files];
    }
}
