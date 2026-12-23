<?php

namespace App\Services;

use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Rdap;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Automatic setup right after a domain is added, so nobody types a DNS host, registrar or provider.
 * Port of apps/api/src/services/domainSetup.ts:
 *   - DNS host: from the domain's public NS records (and, if an API account of that host holds the zone, it is linked, read-only);
 *   - registrar: from the registry over RDAP;
 *   - mail provider: the provider whose expected MX hosts the domain already points at, else the default provider, else the only enabled one;
 *     with several candidates and no MX match, the operator picks one (nothing is guessed).
 * Values the operator entered are never replaced. Nothing writes DNS. The result includes the records still to add.
 */
final class DomainSetup
{
    private static function bare(string $h): string
    {
        return preg_replace('/\.\z/', '', strtolower($h));
    }

    private static function parent(string $h): string
    {
        return implode('.', array_slice(explode('.', self::bare($h)), 1));
    }

    /**
     * @param  array{name: string, provider_id: ?string}  $domain
     * @return array<string, mixed> status kept | mx_match | default | only_provider (id, name, message), choose (candidates, message) or none (message)
     */
    public static function pickProvider(string $orgId, array $domain): array
    {
        if (! empty($domain['provider_id'])) {
            $p = DB::table('providers')->where('id', $domain['provider_id'])->first(['id', 'name']);

            return ['status' => 'kept', 'id' => $p->id, 'name' => $p->name, 'message' => 'Chosen when the domain was added'];
        }
        $providers = DB::table('providers')->where('org_id', $orgId)->where('enabled', true)->orderBy('created_at')->get(['id', 'name', 'expected_mx', 'is_default'])
            ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'is_default' => (bool) $p->is_default,
                'expected_mx' => array_values(array_filter((array) json_decode($p->expected_mx ?? '[]', true), 'is_string'))])->all();
        if (! $providers) {
            return ['status' => 'none', 'message' => 'No mail server is set up yet. The platform owner adds one under Mail providers.'];
        }

        $mx = [];
        foreach (DomainConnect::lookups() as $l) {
            try {
                $mx = array_map(fn ($m) => self::bare($m['exchange']), $l->mx($domain['name']));
                break;
            } catch (Throwable) {
                // next resolver
            }
        }
        if ($mx) {
            $exact = array_values(array_filter($providers, fn ($p) => (bool) array_filter($p['expected_mx'], fn ($e) => in_array(self::bare($e), $mx, true))));
            $near = $exact ?: array_values(array_filter($providers, fn ($p) => (bool) array_filter($p['expected_mx'],
                fn ($e) => self::parent($e) !== '' && array_filter($mx, fn ($h) => self::parent($h) === self::parent($e)))));
            if (count($near) === 1) {
                return ['status' => 'mx_match', 'id' => $near[0]['id'], 'name' => $near[0]['name'], 'message' => "The domain's MX (".implode(', ', $mx).") already points at {$near[0]['name']}"];
            }
        }
        foreach ($providers as $p) {
            if ($p['is_default']) {
                return ['status' => 'default', 'id' => $p['id'], 'name' => $p['name'], 'message' => "{$p['name']} is the default mail server"];
            }
        }
        if (count($providers) === 1) {
            return ['status' => 'only_provider', 'id' => $providers[0]['id'], 'name' => $providers[0]['name'], 'message' => "{$providers[0]['name']} is the only mail provider configured"];
        }

        return ['status' => 'choose', 'candidates' => array_map(fn ($p) => ['id' => $p['id'], 'name' => $p['name']], $providers),
            'message' => 'Several mail providers are configured; pick the one this domain will use'];
    }

    /**
     * @param  array{capacityGiven?: bool}  $opts
     * @return array<string, mixed> dnsHost, registrar, provider and connect (the records still to add)
     */
    public static function autoSetupDomain(Actor $actor, string $domainId, array $opts = []): array
    {
        $d = DB::table('domains')->where('id', $domainId)->where('org_id', $actor->orgId)->first(['id', 'name', 'registrar', 'provider_id']);
        if (! $d) {
            throw ApiError::notFound('Domain');
        }

        // DNS host (NS) + read-only auto-link, then the registrar, then the mail provider.
        try {
            $link = DnsAutomation::autoLinkDomains($actor, [$domainId])['results'][0] ?? null;
        } catch (Throwable $e) {
            $link = ['result' => 'error', 'message' => $e->getMessage()];
        }
        $registrar = $d->registrar ? ['status' => 'kept', 'registrar' => $d->registrar] : Rdap::lookupRegistrar($d->name);
        $provider = self::pickProvider($actor->orgId, ['name' => $d->name, 'provider_id' => $d->provider_id]);

        if ($registrar['status'] === 'found') {
            DB::table('domains')->where('id', $domainId)->whereNull('registrar')->update(['registrar' => $registrar['registrar']]);
        }
        if (in_array($provider['status'], ['mx_match', 'default', 'only_provider'], true)) {
            $p = DB::table('providers')->where('id', $provider['id'])->where('org_id', $actor->orgId)->first(['id', 'max_mailboxes_per_domain']);
            if ($p) {
                $set = ['provider_id' => $p->id];
                if (empty($opts['capacityGiven'])) {
                    $set['mailbox_capacity'] = $p->max_mailboxes_per_domain;
                }
                DB::table('domains')->where('id', $domainId)->whereNull('provider_id')->update($set);
            }
        }
        $summary = [
            'dnsHost' => $link ? ['detected' => $link['detected'] ?? null, 'link' => $link['result'], 'account' => $link['account'] ?? null, 'message' => $link['message'] ?? null] : null,
            'registrar' => in_array($registrar['status'], ['found', 'kept'], true)
                ? ['status' => $registrar['status'], 'value' => $registrar['registrar']] : ['status' => $registrar['status'], 'message' => $registrar['message'] ?? null],
            'provider' => match ($provider['status']) {
                'choose' => ['status' => 'choose', 'message' => $provider['message'], 'candidates' => $provider['candidates']],
                'none' => ['status' => 'none', 'message' => $provider['message']],
                default => ['status' => $provider['status'], 'id' => $provider['id'], 'name' => $provider['name'], 'message' => $provider['message']],
            },
        ];
        DB::table('domains')->where('id', $domainId)->update(['auto_setup' => json_encode($summary, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'auto_setup_at' => now()]);
        Audit::log($actor, 'domain.auto_setup', ['type' => 'domain', 'id' => $domainId], [
            ...($summary['dnsHost'] ? ['dnsHost' => $summary['dnsHost']['detected'], 'link' => $summary['dnsHost']['link']] : []),
            'registrar' => $summary['registrar']['status'], 'provider' => $summary['provider']['status'],
        ]);

        return [...$summary, 'connect' => DomainConnect::connectOverview($actor->orgId, $domainId)];
    }
}
