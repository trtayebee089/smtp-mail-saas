<?php

namespace Tests\Unit;

use App\Services\DnsAutomation;
use App\Support\Dns\NsLookup;
use App\Support\DnsProviders\Names;
use App\Support\DomainConnect;
use App\Support\NsDetect;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeNs;

/** Pure DNS rules: the plan, host detection, name helpers and Domain Connect signing. Ports the unit parts of scale.test.ts and connect.test.ts. */
class DnsPlanTest extends TestCase
{
    private const DESIRED = ['domain' => 'acme.example', 'expectedMx' => ['mx1.mail.example', 'mx2.mail.example'], 'spfInclude' => '_spf.mail.example',
        'dmarcRua' => 'dmarc@acme.example', 'dkim' => ['selector' => 'mi202611', 'txt' => 'v=DKIM1; k=rsa; p=AAAA']];

    private static function zone(array $over = []): array
    {
        return [...['mx' => [], 'apexTxt' => [], 'dmarcTxt' => [], 'dkimTxt' => [], 'dkimCname' => []], ...$over];
    }

    private static function rec(string $type, string $name, string $content, ?int $priority = null): array
    {
        return Names::record(uniqid('r'), $type, $name, $content, $priority, 1);
    }

    private static function dmarc(array $plan): ?array
    {
        return array_values(array_filter($plan['changes'], fn ($c) => $c['purpose'] === 'dmarc'))[0] ?? null;
    }

    public function test_creates_everything_on_an_empty_zone(): void
    {
        $p = DnsAutomation::computePlan(self::DESIRED, self::zone());
        $this->assertSame([
            'create MX acme.example mx1.mail.example', 'create MX acme.example mx2.mail.example',
            'create TXT acme.example v=spf1 include:_spf.mail.example ~all',
            'create TXT _dmarc.acme.example v=DMARC1; p=none; rua=mailto:dmarc@acme.example; adkim=r; aspf=r',
            'create TXT mi202611._domainkey.acme.example v=DKIM1; k=rsa; p=AAAA',
        ], array_map(fn ($c) => "{$c['action']} {$c['type']} {$c['name']} {$c['content']}", $p['changes']));
        $this->assertSame([], $p['warnings']);
        $this->assertSame([10, 20], [$p['changes'][0]['priority'], $p['changes'][1]['priority']]);
        // Change ids are the same 16 hex characters the Node API computes: sha256("create|MX|acme.example|mx1.mail.example|10").
        $this->assertSame(substr(hash('sha256', 'create|MX|acme.example|mx1.mail.example|10'), 0, 16), $p['changes'][0]['id']);
        foreach ($p['changes'] as $c) {
            $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $c['id']);
        }
    }

    public function test_merges_into_an_existing_spf_instead_of_replacing_it(): void
    {
        $z = self::zone(['apexTxt' => [self::rec('TXT', 'acme.example', '"v=spf1 include:_spf.google.com -all"'), self::rec('TXT', 'acme.example', 'google-site-verification=x')]]);
        $c = array_values(array_filter(DnsAutomation::computePlan(self::DESIRED, $z)['changes'], fn ($x) => $x['purpose'] === 'spf'))[0];
        $this->assertSame(['update', 'v=spf1 include:_spf.google.com -all', 'v=spf1 include:_spf.google.com include:_spf.mail.example -all', 'medium', $z['apexTxt'][0]['id']],
            [$c['action'], $c['previous'], $c['content'], $c['risk'], $c['recordId']]);
    }

    public function test_never_touches_multiple_spf_existing_dmarc_a_different_dkim_key_or_a_dkim_cname_and_never_removes_mx(): void
    {
        $z = self::zone([
            'apexTxt' => [self::rec('TXT', 'acme.example', 'v=spf1 -all'), self::rec('TXT', 'acme.example', 'v=spf1 a ~all')],
            'dmarcTxt' => [self::rec('TXT', '_dmarc.acme.example', 'v=DMARC1; p=reject')],
            'dkimTxt' => [self::rec('TXT', 'mi202611._domainkey.acme.example', 'v=DKIM1; k=rsa; p=OTHER')],
            'mx' => [self::rec('MX', 'acme.example', 'aspmx.l.google.com', 1), self::rec('MX', 'acme.example', 'mx1.mail.example', 10)],
        ]);
        $p = DnsAutomation::computePlan(self::DESIRED, $z);
        $this->assertSame(['mx:create:high'], array_map(fn ($c) => "{$c['purpose']}:{$c['action']}:{$c['risk']}", $p['changes']));
        $w = implode("\n", $p['warnings']);
        $this->assertStringContainsString('aspmx.l.google.com', $w);
        $this->assertStringContainsString('2 SPF records', $w);
        $this->assertStringContainsString('NOT overwritten', $w);
        $cn = self::zone(['dkimCname' => [self::rec('CNAME', 'mi202611._domainkey.acme.example', 'x.y')]]);
        $this->assertStringContainsString('is a CNAME', implode(',', DnsAutomation::computePlan(self::DESIRED, $cn)['warnings']));
    }

    public function test_holds_a_proposed_dmarc_record_at_p_none_with_a_note_until_dkim_is_confirmed_passing(): void
    {
        // DKIM not confirmed (the default, and any stored status other than "pass").
        foreach ([self::DESIRED, [...self::DESIRED, 'dkimPassing' => false]] as $d) {
            $c = self::dmarc(DnsAutomation::computePlan($d, self::zone()));
            $this->assertSame('v=DMARC1; p=none; rua=mailto:dmarc@acme.example; adkim=r; aspf=r', $c['content']);
            $this->assertSame(DnsAutomation::DMARC_HOLD_NOTE, $c['note']);
            $this->assertStringContainsString('tightened once DKIM passes', $c['note']);
        }
        // DKIM passing: the note goes away; the plan itself still starts in monitoring mode.
        $ok = self::dmarc(DnsAutomation::computePlan([...self::DESIRED, 'dkimPassing' => true], self::zone()));
        $this->assertStringStartsWith('v=DMARC1; p=none; ', $ok['content']);
        $this->assertArrayNotHasKey('note', $ok);
        // The note does not change the change id, so an approval given before the DKIM check still matches.
        $this->assertSame($ok['id'], self::dmarc(DnsAutomation::computePlan(self::DESIRED, self::zone()))['id']);
        // The rua is kept as it was, and left out when the domain has none.
        $this->assertSame('v=DMARC1; p=none; adkim=r; aspf=r', self::dmarc(DnsAutomation::computePlan([...self::DESIRED, 'dmarcRua' => null], self::zone()))['content']);
        // An existing DMARC record is never overwritten, whatever the DKIM status.
        $z = self::zone(['dmarcTxt' => [self::rec('TXT', '_dmarc.acme.example', 'v=DMARC1; p=reject')]]);
        foreach ([true, false] as $passing) {
            $this->assertNull(self::dmarc(DnsAutomation::computePlan([...self::DESIRED, 'dkimPassing' => $passing], $z)));
        }
        // No policy the plan can propose is stricter than none.
        $this->assertSame(['none', 'none'], [DnsAutomation::plannedDmarcPolicy(false), DnsAutomation::plannedDmarcPolicy(true)]);
    }

    public function test_names_the_dns_host_and_whether_we_have_an_api_adapter(): void
    {
        $c = fn (array $ns) => NsDetect::classifyNameservers($ns);
        $cf = $c(['bob.ns.cloudflare.com', 'ada.ns.cloudflare.com.', 'ADA.ns.cloudflare.com']);
        $this->assertSame(['cloudflare', 'Cloudflare', true, ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com']], [$cf['kind'], $cf['label'], $cf['apiSupported'], $cf['nameservers']]);
        $this->assertSame(['godaddy', true], [$c(['ns07.domaincontrol.com', 'ns08.domaincontrol.com'])['kind'], $c(['ns07.domaincontrol.com'])['apiSupported']]);
        $this->assertSame('digitalocean', $c(['ns1.digitalocean.com', 'ns2.digitalocean.com'])['kind']);
        $this->assertSame('porkbun', $c(['curitiba.ns.porkbun.com', 'fortaleza.ns.porkbun.com'])['kind']);
        $this->assertSame(['namecheap', false], [$c(['dns1.registrar-servers.com', 'dns2.registrar-servers.com'])['kind'], $c(['dns1.registrar-servers.com'])['apiSupported']]);
        $this->assertSame('route53', $c(['ns-1.awsdns-01.org', 'ns-2.awsdns-02.co.uk'])['kind']);
        $this->assertSame([null, 'Unknown (example-host.net)'], [$c(['ns1.example-host.net'])['kind'], $c(['ns1.example-host.net'])['label']]);
        $mixed = $c(['ada.ns.cloudflare.com', 'ns1.other.net']);
        $this->assertSame(['cloudflare', false, 'Cloudflare (mixed nameservers)'], [$mixed['kind'], $mixed['apiSupported'], $mixed['label']]);
        $this->assertSame('No nameservers found', $c([])['label']);
        // Walks up from a subdomain to the zone that has NS records.
        $det = NsDetect::detectDnsProvider('mail.acme.example', new FakeNs(['acme.example' => ['a.ns.cloudflare.com', 'b.ns.cloudflare.com']]));
        $this->assertSame('cloudflare', $det['kind']);
        $this->assertInstanceOf(NsLookup::class, new FakeNs);
    }

    public function test_name_helpers_match_the_node_ones(): void
    {
        $this->assertSame('acme.example', Names::fqdn('Acme.Example.'));
        $this->assertSame(['@', 'www', '', '_dmarc'], [Names::relName('acme.example', 'acme.example'), Names::relName('www.acme.example.', 'acme.example'), Names::relName('acme.example', 'acme.example', ''), Names::relName('_dmarc.acme.example', 'acme.example')]);
        $this->assertSame(['acme.example', 'acme.example', 'www.acme.example', 'www.acme.example', 'other.example'],
            [Names::absName('@', 'acme.example'), Names::absName('', 'acme.example'), Names::absName('www', 'acme.example'), Names::absName('www.acme.example', 'acme.example'), Names::absName('other.example.', 'acme.example')]);
        $this->assertSame(['token' => 'bare-token'], Names::parseCredential(' bare-token '));
        $this->assertSame(['apiKey' => 'a', 'secretKey' => 'b'], Names::parseCredential('{"apiKey":"a","secretKey":"b"}'));
        $this->assertSame('v=spf1 include:a ~all', Names::normTxt('"v=spf1 include:a" " ~all"'));
        $this->assertSame('plain', Names::normTxt(' plain '));
        $this->assertSame("a!b'c(d)e*f~g%20h%2B%2F%3D", Names::enc("a!b'c(d)e*f~g h+/="));
        $this->expectExceptionMessage('is not inside zone');
        Names::relName('www.other.example', 'acme.example');
    }

    public function test_domain_connect_signs_the_same_query_string_the_node_api_signs(): void
    {
        $fx = json_decode(file_get_contents(__DIR__.'/../fixtures/node-domainconnect.json'), true);
        $cfg = ['providerId' => 'mailinfra.example', 'providerName' => 'MailInfra', 'serviceId' => 'mailbox-auth', 'keyDomain' => 'mailinfra.example',
            'keyHost' => '_dck1', 'privateKeyPem' => $fx['privateKeyPem'], 'redirectDomain' => 'panel.example'];
        $settings = ['providerId' => 'x', 'providerName' => 'ExampleDNS', 'urlAPI' => 'https://api.dnsprovider.example', 'urlSyncUX' => 'https://connect.dnsprovider.example'];
        $url = DomainConnect::buildApplyUrl($settings, $cfg, $fx['params']);

        // Same canonical query (order, encodeURIComponent escaping), same RSA-SHA256 signature bytes, same URL as Node.
        $query = explode('&sig=', explode('?', $url, 2)[1])[0];
        $this->assertSame($fx['query'], $query);
        $this->assertSame($fx['signature'], DomainConnect::signQuery($query, $fx['privateKeyPem']));
        $this->assertSame($fx['url'], $url);

        // And it verifies against the public key, over the query string without sig and key.
        parse_str(parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame(1, openssl_verify($query, base64_decode($q['sig']), $fx['publicKeyPem'], OPENSSL_ALGO_SHA256));
        $this->assertSame(0, openssl_verify($query.'&x=1', base64_decode($q['sig']), $fx['publicKeyPem'], OPENSSL_ALGO_SHA256));
        $this->assertSame('_dck1', $q['key']);
        $this->assertSame('spf,dkim,dmarc', $q['groupId']);

        // Public key records and a freshly generated key.
        $this->assertSame($fx['publicKeyRecords'], DomainConnect::publicKeyRecords($fx['publicKeyPem']));
        $this->assertSame($fx['publicKeyRecords'], DomainConnect::publicKeyRecords(DomainConnect::publicPemOf($fx['privateKeyPem'])));
        $k = DomainConnect::generateSigningKey();
        $this->assertStringStartsWith('-----BEGIN PRIVATE KEY-----', $k['privateKeyPem']);
        $this->assertSame(1, openssl_verify('x', base64_decode(DomainConnect::signQuery('x', $k['privateKeyPem'])), $k['publicKeyPem'], OPENSSL_ALGO_SHA256));
        $recs = DomainConnect::publicKeyRecords($k['publicKeyPem']);
        $this->assertGreaterThan(1, count($recs));
        $this->assertStringStartsWith('p=1,a=RS256,d=', $recs[0]);
    }

    public function test_domain_connect_template_and_the_hosts_it_will_talk_to(): void
    {
        $t = DomainConnect::buildTemplate(['providerId' => 'mailinfra.example', 'providerName' => 'MailInfra', 'serviceId' => 'mailbox-auth',
            'keyDomain' => 'mailinfra.example', 'keyHost' => '_dck1', 'redirectDomain' => 'panel.example']);
        $this->assertSame('mailinfra.example', $t['syncPubKeyDomain']);
        $by = array_column($t['records'], null, 'groupId');
        $this->assertSame(['SPFM', 'include:%spfinclude%'], [$by['spf']['type'], $by['spf']['spfRules']]);
        $this->assertSame(['Prefix', 'v=DMARC1'], [$by['dmarc']['txtConflictMatchingMode'], $by['dmarc']['txtConflictMatchingPrefix']]);

        // Hosts come from public DNS: only plain https host names are accepted.
        $this->assertSame('https://api.dnsprovider.example', DomainConnect::safeHttpsBase('api.dnsprovider.example'));
        $this->assertSame('https://api.dnsprovider.example/dc', DomainConnect::safeHttpsBase('https://API.dnsprovider.example/dc/'));
        foreach (['http://api.example.com', 'https://api.example.com:8443', 'https://user:pw@api.example.com', '127.0.0.1', 'https://10.0.0.5/x', '127.1',
            '0x7f.0.0.1', 'localhost', 'app.localhost', 'intranet', '[::1]', 'a b.example', 'ftp://x.example'] as $bad) {
            $this->assertNull(DomainConnect::safeHttpsBase($bad), $bad);
        }
    }
}
