<?php

namespace Tests\Feature;

use App\Services\Dkim;
use App\Services\DomainConnect;
use App\Services\DomainSetup;
use App\Services\Providers;
use App\Support\ApiError;
use App\Support\DomainConnect as Dc;
use App\Support\Rdap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakeDns;
use Tests\Support\FakeNs;
use Tests\Support\SignsIn;
use Tests\TestCase;

/**
 * Domain Connect, the registrar lookup (RDAP) and the automatic setup of a new domain.
 * Ports apps/api/test/domainSetup.test.ts and the Domain Connect part of connect.test.ts. All lookups and HTTP are fakes.
 */
class DomainConnectTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    /** @var list<string> every URL asked through Http */
    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Rdap::resetCache();
        $this->makeOrg();
        $this->app->instance('dns.lookups', [new FakeDns]);
        $this->app->instance('dns.ns_lookup', new FakeNs);
    }

    /** IANA bootstrap, one registry and one Domain Connect DNS provider, shaped like the real responses. */
    private function fakeHttp(array $registry = [], bool $templateKnown = false): void
    {
        Http::fake(function (HttpRequest $r) use ($registry, $templateKnown) {
            $url = $r->url();
            $this->calls[] = $url;
            $u = parse_url($url);
            if ($url === 'https://data.iana.org/rdap/dns.json') {
                return Http::response(['version' => '1.0', 'services' => [[['example', 'test'], ['https://rdap.registry.example/v1/']]]]);
            }
            if (preg_match('#^https://rdap\.registry\.example/v1/domain/(.+)$#', $url, $m)) {
                $name = rawurldecode($m[1]);
                if (! isset($registry[$name])) {
                    return Http::response(['errorCode' => 404], 404);
                }

                return Http::response(['ldhName' => $name, 'entities' => [
                    ['roles' => ['registrant'], 'vcardArray' => ['vcard', [['fn', (object) [], 'text', 'REDACTED']]]],
                    ['roles' => ['registrar'], 'vcardArray' => ['vcard', [['version', (object) [], 'text', '4.0'], ['fn', (object) [], 'text', $registry[$name]]]],
                        'publicIds' => [['type' => 'IANA Registrar ID', 'identifier' => '1234']]],
                ]]);
            }
            if ($u['host'] === 'api.dnsprovider.example' && $u['path'] === '/v2/acme.example/settings') {
                return Http::response(['providerId' => 'dnsprovider.example', 'providerName' => 'ExampleDNS', 'urlAPI' => 'https://api.dnsprovider.example', 'urlSyncUX' => 'https://connect.dnsprovider.example']);
            }
            if ($u['path'] === '/v2/domainTemplates/providers/mailinfra.example/services/mailbox-auth') {
                return $templateKnown ? Http::response(['version' => 1]) : Http::response(null, 404);
            }

            return Http::response(null, 404);
        });
    }

    private function provider(string $name, array $mx, ?string $spf = null, int $cap = 10): array
    {
        return Providers::create($this->actor(), ['name' => $name, 'kind' => 'manual', 'config' => [], 'expectedMx' => $mx, 'spfInclude' => $spf, 'maxMailboxesPerDomain' => $cap]);
    }

    private function domain(string $name, array $over = []): string
    {
        $id = (string) Str::uuid();
        DB::table('domains')->insert(['id' => $id, 'org_id' => $this->orgId, 'name' => $name, ...$over]);

        return $id;
    }

    // ---------------- RDAP ----------------

    public function test_finds_the_registrar_through_the_iana_bootstrap_walking_up_from_a_subdomain(): void
    {
        $this->fakeHttp(['acme.example' => 'Example Registrar, LLC']);
        $r = Rdap::lookupRegistrar('mail.acme.example');
        $this->assertSame(['found', 'Example Registrar, LLC', '1234'], [$r['status'], $r['registrar'], $r['ianaId']]);
        $this->assertContains('https://rdap.registry.example/v1/domain/acme.example', $this->calls);
        Rdap::lookupRegistrar('acme.example');                    // the bootstrap file is cached
        $this->assertCount(1, array_filter($this->calls, fn ($c) => str_contains($c, 'iana.org')));
    }

    public function test_says_so_for_a_tld_without_rdap_an_unregistered_name_and_a_dead_registry_never_guesses(): void
    {
        $this->fakeHttp();
        $this->assertSame('unsupported', Rdap::lookupRegistrar('acme.io')['status']);
        $this->assertSame('not_found', Rdap::lookupRegistrar('nobody.example')['status']);
        Rdap::resetCache();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(fn (HttpRequest $r) => str_contains($r->url(), 'iana') ? Http::response(['services' => [[['example'], ['https://rdap.registry.example/v1/']]]]) : Http::response([], 503));
        $this->assertSame('error', Rdap::lookupRegistrar('acme.example')['status']);
    }

    // ---------------- Automatic setup ----------------

    public function test_detects_the_dns_host_registrar_and_provider_by_mx_and_returns_the_records_still_to_add(): void
    {
        $this->provider('Maildoso', ['mx1.maildoso.example', 'mx2.maildoso.example'], '_spf.maildoso.example', 10);
        $own = $this->provider('Own MTA', ['mx.own-mail.example'], '_spf.own-mail.example', 25);
        $this->app->instance('dns.ns_lookup', new FakeNs(['acme.example' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com']]));
        $this->app->instance('dns.lookups', [new FakeDns(['acme.example' => [['exchange' => 'mx.own-mail.example', 'priority' => 10]]], ['acme.example' => ['v=spf1 -all']])]);
        $this->fakeHttp(['acme.example' => 'Example Registrar, LLC']);
        $d = $this->domain('acme.example');

        $r = $this->actingAsRole('operator')->postJson("/api/domains/$d/auto-setup")->assertOk()->json();
        $this->assertSame(['detected' => 'Cloudflare', 'link' => 'no_account', 'account' => null, 'message' => 'Add a Cloudflare API account to automate this domain'], $r['dnsHost']);
        $this->assertSame(['status' => 'found', 'value' => 'Example Registrar, LLC'], $r['registrar']);
        $this->assertSame(['status' => 'mx_match', 'id' => $own['id'], 'name' => 'Own MTA', 'message' => "The domain's MX (mx.own-mail.example) already points at Own MTA"], $r['provider']);
        $row = DB::table('domains')->where('id', $d)->first();
        // The route passes capacityGiven, so the capacity stays; the service default takes the provider's.
        $this->assertSame(['Example Registrar, LLC', 'Cloudflare', $own['id'], 10], [$row->registrar, $row->dns_provider, $row->provider_id, $row->mailbox_capacity]);
        $this->assertSame('mx_match', json_decode($row->auto_setup, true)['provider']['status']);
        $this->assertNotNull($row->auto_setup_at);

        // The records come from the picked provider; the existing SPF is merged, never replaced.
        $this->assertSame(['mx:true', 'spf:false', 'dmarc:false'], array_map(fn ($x) => $x['group'].':'.json_encode($x['present']), $r['connect']['manual']['records']));
        $this->assertStringStartsWith('merge include:_spf.own-mail.example into: v=spf1 -all', $r['connect']['manual']['records'][1]['value']);
        $this->assertSame('Add the include to the existing SPF record (one SPF record per domain)', $r['connect']['manual']['records'][1]['note']);
        $this->assertSame(['Cloudflare', true], [$r['connect']['detected']['label'], $r['connect']['detected']['apiSupported']]);
        $this->assertSame(['id' => $d, 'name' => 'acme.example', 'provider' => 'Own MTA'], $r['connect']['domain']);

        // Called from code without capacityGiven the provider's capacity is taken.
        $d2 = $this->domain('acme2.example');
        $this->app->instance('dns.lookups', [new FakeDns(['acme2.example' => [['exchange' => 'alt.own-mail.example', 'priority' => 10]]])]);
        $this->assertSame('mx_match', DomainSetup::autoSetupDomain($this->actor(), $d2)['provider']['status']);   // same parent host
        $this->assertSame(25, DB::table('domains')->where('id', $d2)->value('mailbox_capacity'));
        $this->actingAsRole('viewer')->postJson("/api/domains/$d/auto-setup")->assertStatus(403);
        $this->actingAsRole('operator')->postJson('/api/domains/'.Str::uuid().'/auto-setup')->assertStatus(404);
    }

    public function test_never_replaces_what_the_operator_entered_and_asks_instead_of_guessing_between_providers(): void
    {
        $maildoso = $this->provider('Maildoso', ['mx1.maildoso.example'], '_spf.maildoso.example', 10);
        $this->provider('Own MTA', ['mx.own-mail.example'], '_spf.own-mail.example', 25);
        $this->app->instance('dns.ns_lookup', new FakeNs(['typed.example' => ['ns1.domaincontrol.com'], 'new.example' => ['ns1.domaincontrol.com']]));
        $this->fakeHttp(['typed.example' => 'RDAP Registrar', 'new.example' => 'RDAP Registrar']);
        $a = $this->actor();

        $typed = $this->domain('typed.example', ['registrar' => 'Dynadot', 'provider_id' => $maildoso['id'], 'mailbox_capacity' => 3]);
        $r1 = DomainSetup::autoSetupDomain($a, $typed, ['capacityGiven' => true]);
        $this->assertSame(['status' => 'kept', 'value' => 'Dynadot'], $r1['registrar']);
        $this->assertSame(['kept', $maildoso['id'], 'Chosen when the domain was added'], [$r1['provider']['status'], $r1['provider']['id'], $r1['provider']['message']]);
        $this->assertSame(['Dynadot', $maildoso['id'], 3], array_values((array) DB::table('domains')->where('id', $typed)->first(['registrar', 'provider_id', 'mailbox_capacity'])));

        // The first provider became the default, so a new domain with unrelated MX goes there without asking.
        $this->assertTrue($maildoso['is_default']);
        $viaDefault = $this->domain('default.example');
        $r = DomainSetup::autoSetupDomain($a, $viaDefault);
        $this->assertSame(['default', $maildoso['id'], 'Maildoso is the default mail server'], [$r['provider']['status'], $r['provider']['id'], $r['provider']['message']]);
        $this->assertSame($maildoso['id'], DB::table('domains')->where('id', $viaDefault)->value('provider_id'));

        // With no default it asks rather than guessing.
        Providers::update($a, $maildoso['id'], ['isDefault' => false]);
        $fresh = $this->domain('new.example');
        $r2 = DomainSetup::autoSetupDomain($a, $fresh);
        $this->assertSame('choose', $r2['provider']['status']);
        $this->assertSame(['Maildoso', 'Own MTA'], array_column($r2['provider']['candidates'], 'name'));
        $this->assertNull(DB::table('domains')->where('id', $fresh)->value('provider_id'));
        $this->assertSame('GoDaddy', $r2['dnsHost']['detected']);
        $this->assertSame('RDAP Registrar', DB::table('domains')->where('id', $fresh)->value('registrar'));
    }

    public function test_uses_the_default_provider_and_reports_a_failed_lookup_without_failing_the_setup(): void
    {
        $only = $this->provider('Solo', ['mx.solo.example'], null, 7);
        $this->app->instance('dns.ns_lookup', FakeNs::down());
        Http::fake(fn () => throw new ConnectionException('network down'));
        $d = $this->domain('solo.example');
        $r = DomainSetup::autoSetupDomain($this->actor(), $d);
        $this->assertSame(['default', $only['id']], [$r['provider']['status'], $r['provider']['id']]);
        $this->assertSame('error', $r['registrar']['status']);
        $this->assertSame(['detected' => 'unknown', 'link' => 'error', 'account' => null, 'message' => 'Nameserver lookup failed: SERVFAIL'], $r['dnsHost']);
        $this->assertSame('Nameserver lookup failed: SERVFAIL', $r['connect']['detected']['error']);
        $this->assertSame([$only['id'], 7, null], array_values((array) DB::table('domains')->where('id', $d)->first(['provider_id', 'mailbox_capacity', 'registrar'])));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'domain.auto_setup')->count());

        // No mail server at all: said plainly, nothing invented.
        DB::table('domains')->where('id', $d)->update(['provider_id' => null]);
        DB::table('providers')->delete();
        $this->assertSame(['status' => 'none', 'message' => 'No mail server is set up yet. The platform owner adds one under Mail providers.'], DomainSetup::autoSetupDomain($this->actor(), $d)['provider']);
    }

    // ---------------- Domain Connect ----------------

    private function configure(?array $key): void
    {
        config(['mailinfra.app_origin' => 'https://panel.example', 'mailinfra.domain_connect' => [
            'provider_id' => $key ? 'mailinfra.example' : '', 'provider_name' => 'MailInfra', 'service_id' => 'mailbox-auth',
            'key_domain' => $key ? 'mailinfra.example' : '', 'key_host' => '_dck1', 'private_key' => $key['privateKeyPem'] ?? '', 'private_key_file' => '',
        ]]);
    }

    /** @return array{0: string, 1: \Closure} the domain id and a function that replaces what public DNS shows */
    private function connectSetup(array $mx = [], array $txt = []): array
    {
        $p = $this->provider('Own MTA', ['mx1.mail.example'], '_spf.mail.example');
        $d = $this->domain('acme.example', ['provider_id' => $p['id']]);
        Dkim::createDkimKey($this->actor(), $d, 'mi1');
        $this->app->instance('dns.ns_lookup', new FakeNs(['acme.example' => ['ns1.dnsprovider.example']]));
        $live = fn (array $mx, array $txt) => $this->app->instance('dns.lookups', [new FakeDns($mx, ['_domainconnect.acme.example' => ['api.dnsprovider.example'], ...$txt])]);
        $live($mx, $txt);

        return [$d, $live];
    }

    public function test_is_reported_honestly_when_our_template_is_not_onboarded_or_the_panel_is_not_configured(): void
    {
        [$d] = $this->connectSetup();
        $this->configure(Dc::generateSigningKey());
        $this->fakeHttp([], false);
        $op = $this->actingAsRole('operator');
        $o = $op->getJson("/api/domains/$d/dns/connect?refresh=true")->assertOk()->json();
        $this->assertSame(['status' => 'template_missing', 'message' => 'ExampleDNS supports Domain Connect but has not onboarded our template yet (mailinfra.example/mailbox-auth)', 'providerName' => 'ExampleDNS'], $o['domainConnect']);
        $this->assertSame('manual', $o['recommended']);
        $this->assertSame(['mx:false', 'spf:false', 'dkim:false', 'dmarc:false'], array_map(fn ($r) => $r['group'].':'.json_encode($r['present']), $o['manual']['records']));
        $this->assertSame([null, 'Unknown (dnsprovider.example)', false, ['ns1.dnsprovider.example']], [$o['detected']['kind'], $o['detected']['label'], $o['detected']['apiSupported'], $o['detected']['nameservers']]);
        $this->assertSame(['linked' => null, 'candidates' => [], 'zoneId' => null], $o['api']);
        $this->assertSame([4, false], [$o['manual']['missing'], $o['upToDate']]);
        $op->getJson('/api/dns/providers')->assertJsonPath('domainConnect', ['configured' => true, 'missing' => []]);
        $row = $this->actingAsRole('viewer')->getJson('/api/dns/overview')->json('0');
        $this->assertSame(['found', 'ExampleDNS', 'Own MTA'], [$row['dc_status'], $row['dc_provider'], $row['provider_name']]);   // what discovery found, as stored
        $op = $this->actingAsRole('operator');
        $this->assertSame('ExampleDNS', DB::table('domains')->where('id', $d)->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(domain_connect, '$.settings.providerName')) AS p")->value('p'));

        // The discovery is cached for six hours: no second settings call without ?refresh.
        $before = count($this->calls);
        $op->getJson("/api/domains/$d/dns/connect")->assertOk();
        $this->assertCount(0, array_filter(array_slice($this->calls, $before), fn ($c) => str_contains($c, '/settings')));

        $this->configure(null);
        $o = $op->getJson("/api/domains/$d/dns/connect?refresh=1")->assertOk()->json();
        $this->assertSame('not_configured', $o['domainConnect']['status']);
        $this->assertStringContainsString('missing DOMAIN_CONNECT_PROVIDER_ID, DOMAIN_CONNECT_KEY_DOMAIN, DOMAIN_CONNECT_PRIVATE_KEY', $o['domainConnect']['message']);
        $this->actingAsRole('admin')->postJson("/api/domains/$d/dns/domain-connect")->assertStatus(400)
            ->assertJsonPath('message', 'Domain Connect is not configured (missing DOMAIN_CONNECT_PROVIDER_ID, DOMAIN_CONNECT_KEY_DOMAIN, DOMAIN_CONNECT_PRIVATE_KEY). See docs/DNS_CONNECT.md.');
        $this->actingAsRole('viewer')->getJson("/api/domains/$d/dns/connect")->assertStatus(403);
    }

    public function test_builds_a_signed_apply_link_that_leaves_out_groups_that_would_replace_existing_records(): void
    {
        [$d] = $this->connectSetup(['acme.example' => [['exchange' => 'aspmx.l.google.com', 'priority' => 1]]], ['acme.example' => ['v=spf1 include:_spf.google.com ~all']]);
        $key = Dc::generateSigningKey();
        $this->configure($key);
        $this->fakeHttp([], true);
        $o = DomainConnect::connectOverview($this->orgId, $d, ['refresh' => true]);
        $this->assertSame(['available', ['spf', 'dkim', 'dmarc']], [$o['domainConnect']['status'], $o['domainConnect']['groups']]);
        $this->assertSame('mx', $o['skippedGroups'][0]['group']);
        $this->assertStringContainsString('Domain Connect would replace them', $o['skippedGroups'][0]['reason']);
        $this->assertSame('domain_connect', $o['recommended']);

        $this->actingAsRole('operator')->postJson("/api/domains/$d/dns/domain-connect")->assertStatus(403);
        $r = $this->actingAsRole('admin')->postJson("/api/domains/$d/dns/domain-connect")->assertOk()->assertJson(['groups' => ['spf', 'dkim', 'dmarc'], 'providerName' => 'ExampleDNS'])->json();
        $u = parse_url($r['url']);
        parse_str($u['query'], $q);
        $this->assertSame('https://connect.dnsprovider.example/v2/domainTemplates/providers/mailinfra.example/services/mailbox-auth/apply', "{$u['scheme']}://{$u['host']}{$u['path']}");
        $this->assertSame('spf,dkim,dmarc', $q['groupId']);
        $this->assertArrayNotHasKey('mx', $q);
        $this->assertSame(['_spf.mail.example', 'mi1._domainkey', 'https://panel.example/dns/connect-return', '_dck1', 'acme.example'], [$q['spfinclude'], $q['dkimhost'], $q['redirect_uri'], $q['key'], $q['domain']]);
        $this->assertSame('v=DMARC1; p=none; adkim=r; aspf=r', $q['dmarc']);
        // The signature verifies against our public key over the query string without sig and key.
        $signed = explode('&sig=', explode('?', $r['url'], 2)[1])[0];
        $this->assertSame(1, openssl_verify($signed, base64_decode($q['sig']), $key['publicKeyPem'], OPENSSL_ALGO_SHA256));
        $s = DB::table('domain_connect_sessions')->first();
        $this->assertSame(['started', '["spf","dkim","dmarc"]', 'admin@test.local', $q['state'], 'ExampleDNS'], [$s->status, str_replace(' ', '', $s->groups), $s->started_by, $s->state, $s->provider_name]);
        $this->assertSame(['spf', 'dkim', 'dmarc'], json_decode(DB::table('audit_logs')->where('action', 'dns.domain_connect_start')->value('metadata'), true)['groups']);
        $this->assertStringNotContainsString('PRIVATE KEY', json_encode($r).json_encode(DB::table('domain_connect_sessions')->get()));
        $this->actingAsRole('viewer')->getJson("/api/domains/$d/dns/domain-connect")->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.groups', ['spf', 'dkim', 'dmarc'])->assertJsonPath('0.status', 'started')->assertJsonPath('0.returned_at', null);
    }

    public function test_trusts_public_dns_not_the_redirect_when_the_owner_comes_back(): void
    {
        [$d, $live] = $this->connectSetup();
        $this->configure(Dc::generateSigningKey());
        $this->fakeHttp([], true);
        $admin = $this->actor('admin');
        $state = function () use ($admin, $d): string {
            parse_str(parse_url(DomainConnect::startDomainConnect($admin, $d)['url'], PHP_URL_QUERY), $q);

            return $q['state'];
        };
        $st = $state();
        // The owner approved, but only MX and DMARC have propagated so far.
        $live(['acme.example' => [['exchange' => 'mx1.mail.example', 'priority' => 10]]], ['_dmarc.acme.example' => ['v=DMARC1; p=none; adkim=r; aspf=r']]);
        $op = $this->actingAsRole('operator');
        $back = $op->postJson('/api/domain-connect/complete', ['state' => $st])->assertOk()->json();
        $this->assertSame(['incomplete', $d, 'Approved at the provider. Still not visible in public DNS: spf, dkim (propagation can take a few minutes; re-check later)'],
            [$back['status'], $back['domainId'], $back['message']]);
        $op->postJson('/api/domain-connect/complete', ['state' => $st])->assertOk()->assertJsonPath('status', 'incomplete');   // idempotent
        $this->assertSame('pass', DB::table('domains')->where('id', $d)->value('mx_status'));   // the DNS check really ran

        $op->postJson('/api/domain-connect/complete', ['state' => $state(), 'error' => 'access_denied'])->assertOk()
            ->assertJson(['status' => 'error', 'message' => 'The change was cancelled at the DNS provider']);
        $op->postJson('/api/domain-connect/complete', ['state' => str_repeat('x', 30)])->assertStatus(404)->assertJsonPath('message', 'Domain Connect session not found');
        $op->postJson('/api/domain-connect/complete', ['state' => 'short'])->assertStatus(400);
        $this->actingAsRole('viewer')->postJson('/api/domain-connect/complete', ['state' => $st])->assertStatus(403);

        // Everything visible → verified; an old link expires instead of being trusted.
        $st3 = $state();
        $pub = DB::table('dkim_keys')->value('public_txt');
        $live(['acme.example' => [['exchange' => 'mx1.mail.example', 'priority' => 10]]], ['_dmarc.acme.example' => ['v=DMARC1; p=none; adkim=r; aspf=r'],
            'acme.example' => ['v=spf1 include:_spf.mail.example ~all'], 'mi1._domainkey.acme.example' => [$pub]]);
        $this->assertSame(['verified', 'All requested records are now visible in public DNS'], array_values(array_intersect_key(DomainConnect::completeDomainConnect($admin, ['state' => $st3]), ['status' => 1, 'message' => 1])));
        try {
            DomainConnect::startDomainConnect($admin, $d);
            $this->fail('nothing is left to add');
        } catch (ApiError $e) {
            $this->assertStringStartsWith('Nothing to add', $e->getMessage());
        }
        $old = (string) Str::uuid();
        DB::table('domain_connect_sessions')->insert(['id' => $old, 'org_id' => $this->orgId, 'domain_id' => $d, 'state' => str_repeat('o', 32), 'groups' => '["spf"]',
            'variables' => '{}', 'started_by' => 'x', 'created_at' => now()->subHours(2)]);
        $this->assertSame('expired', DomainConnect::completeDomainConnect($admin, ['state' => str_repeat('o', 32)])['status']);
        $this->assertSame(['dns.domain_connect_return', 'dns.domain_connect_error', 'dns.domain_connect_return'],
            DB::table('audit_logs')->whereIn('action', ['dns.domain_connect_return', 'dns.domain_connect_error'])->orderBy('id')->pluck('action')->all());
    }

    public function test_domainconnect_setup_writes_the_key_template_and_public_key_records_and_reuses_the_key(): void
    {
        $out = sys_get_temp_dir().'/dc-setup-'.Str::random(8);
        $args = ['--provider-id' => 'mailinfra.example', '--key-domain' => 'mailinfra.example', '--panel' => 'panel.example', '--out' => $out];
        $this->artisan('domainconnect:setup')->assertExitCode(2);
        $this->artisan('domainconnect:setup', $args)->assertExitCode(0);
        $pem = file_get_contents("$out/private-key.pem");
        $this->assertStringStartsWith('-----BEGIN PRIVATE KEY-----', $pem);
        $this->assertSame('0600', substr(sprintf('%o', fileperms("$out/private-key.pem")), -4));
        $tpl = json_decode(file_get_contents("$out/mailinfra.example.mailbox-auth.json"), true);
        $this->assertSame(['mailinfra.example', 'mailbox-auth', 'mailinfra.example', 'panel.example'], [$tpl['providerId'], $tpl['serviceId'], $tpl['syncPubKeyDomain'], $tpl['syncRedirectDomain']]);
        $this->assertStringContainsString("{\n  \"providerId\": \"mailinfra.example\",\n", file_get_contents("$out/mailinfra.example.mailbox-auth.json"));
        $recs = file("$out/public-key-records.txt", FILE_IGNORE_NEW_LINES);
        $this->assertSame(array_map(fn ($r) => "_dck1.mailinfra.example  TXT  \"$r\"", Dc::publicKeyRecords(Dc::publicPemOf($pem))), $recs);
        $this->artisan('domainconnect:setup', $args)->expectsOutputToContain('Reusing existing key')->assertExitCode(0);
        $this->assertSame($pem, file_get_contents("$out/private-key.pem"));
    }
}
