<?php

namespace Tests\Feature;

use App\Jobs\CheckDomainDns;
use App\Jobs\DnsSweep;
use App\Providers\Mail\ProviderError;
use App\Services\Dkim;
use App\Services\DnsAutomation;
use App\Support\ApiError;
use App\Support\DnsProviders\CloudflareClient;
use App\Support\DnsProviders\DigitalOceanClient;
use App\Support\DnsProviders\GoDaddyClient;
use App\Support\DnsProviders\PorkbunClient;
use App\Support\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeCloudflare;
use Tests\Support\FakeDns;
use Tests\Support\FakeNs;
use Tests\Support\SignsIn;
use Tests\TestCase;

/**
 * DNS accounts, plan → approve → apply → rollback, the record manager, DKIM keys and the provider adapters.
 * Ports the DNS parts of apps/api/test/scale.test.ts and connect.test.ts. Every provider call is an Http fake.
 */
class DnsAutomationTest extends TestCase
{
    use RefreshDatabase, SignsIn;

    private const TOKEN = 'cf-test-token-0123456789abcdef';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->makeOrg();
        $this->app->instance('dns.lookups', [new FakeDns]);
        $this->app->instance('dns.ns_lookup', new FakeNs);
    }

    private function provider(array $over = []): string
    {
        $id = (string) Str::uuid();
        DB::table('providers')->insert(['id' => $id, 'org_id' => $this->orgId, 'name' => 'Own MTA', 'kind' => 'manual',
            'expected_mx' => '["mx1.mail.example"]', 'spf_include' => '_spf.mail.example', ...$over]);

        return $id;
    }

    private function domain(string $name, ?string $providerId = null): string
    {
        $id = (string) Str::uuid();
        DB::table('domains')->insert(['id' => $id, 'org_id' => $this->orgId, 'name' => $name, 'provider_id' => $providerId]);

        return $id;
    }

    private function cloudflare(array $zones, ?string $token = self::TOKEN): FakeCloudflare
    {
        $cf = new FakeCloudflare($zones, $token);
        Http::fake(['api.cloudflare.com/*' => fn (HttpRequest $r) => $cf($r)]);

        return $cf;
    }

    /** A domain linked to a Cloudflare account holding $zone. @return array{0: FakeCloudflare, 1: string, 2: string} */
    private function linked(array $zone): array
    {
        $cf = $this->cloudflare(['acme.example' => $zone]);
        $d = $this->domain('acme.example', $this->provider());
        $acc = DnsAutomation::createDnsAccount($this->actor(), ['name' => 'CF', 'kind' => 'cloudflare', 'credentials' => ['token' => self::TOKEN]])['id'];
        DnsAutomation::linkDomain($this->actor(), $d, $acc);

        return [$cf, $d, $acc];
    }

    public function test_only_writes_approved_changes_on_a_write_enabled_account_records_history_and_rolls_back(): void
    {
        $cf = $this->cloudflare(['acme.example' => [FakeCloudflare::rec('TXT', 'acme.example', 'v=spf1 include:_spf.google.com ~all')]]);
        $d = $this->domain('acme.example', $this->provider());
        $owner = $this->actingAsRole('owner');

        $acc = $owner->postJson('/api/dns-accounts', ['name' => ' CF main ', 'token' => self::TOKEN])->assertOk()->json('id');
        $owner->getJson('/api/dns-accounts')->assertOk()->assertExactJson([[
            'id' => $acc, 'name' => 'CF main', 'kind' => 'cloudflare', 'allow_writes' => false, 'has_token' => true, 'last_verified_at' => null,
            'last_verify_ok' => null, 'last_verify_message' => null, 'domains' => 0,
        ]]);
        $owner->postJson("/api/domains/$d/dns-link", ['accountId' => $acc, 'dmarcRua' => 'dmarc@acme.example'])->assertOk()
            ->assertExactJson(['zoneId' => 'zone-acme.example', 'zoneStatus' => 'active']);
        $this->assertSame(['Cloudflare', 'acme.example', 'dmarc@acme.example'], array_values((array) DB::table('domains')->where('id', $d)->first(['dns_provider', 'dns_zone_name', 'dmarc_rua'])));
        $owner->postJson("/api/domains/$d/dkim", ['selector' => 'mi202611'])->assertOk()->assertJsonPath('dnsName', 'mi202611._domainkey.acme.example');

        $admin = $this->actingAsRole('admin');
        $plan = $admin->getJson("/api/domains/$d/dns-plan")->assertOk()->assertJson(['writesEnabled' => false, 'providerKind' => 'cloudflare', 'warnings' => [],
            'current' => ['mx' => [], 'apexTxt' => ['v=spf1 include:_spf.google.com ~all'], 'dmarc' => []]])->json();
        $this->assertSame(['mx', 'spf', 'dmarc', 'dkim'], array_column($plan['changes'], 'purpose'));
        $by = array_column($plan['changes'], null, 'purpose');
        $ids = array_map(fn ($c) => $c['id'], $by);
        // DKIM has not been checked for this domain yet, so the DMARC proposal says why it stays at p=none.
        $this->assertSame('v=DMARC1; p=none; rua=mailto:dmarc@acme.example; adkim=r; aspf=r', $by['dmarc']['content']);
        $this->assertSame(DnsAutomation::DMARC_HOLD_NOTE, $by['dmarc']['note']);
        foreach (['warn', 'fail', 'pending', 'unknown', 'pass'] as $status) {
            DB::table('domains')->where('id', $d)->update(['dkim_status' => $status]);
            $dm = array_column($admin->getJson("/api/domains/$d/dns-plan")->json('changes'), null, 'purpose')['dmarc'];
            $this->assertStringContainsString('; p=none; ', $dm['content']);
            $this->assertSame($status !== 'pass', isset($dm['note']), $status);
            $this->assertSame($ids['dmarc'], $dm['id']);
        }
        DB::table('domains')->where('id', $d)->update(['dkim_status' => 'unknown']);

        // No approval, no write: writes are off, an admin cannot turn them on, and "confirm" must be sent.
        $admin->postJson("/api/domains/$d/dns-apply", ['changeIds' => [$ids['mx']], 'confirm' => true])->assertStatus(403)
            ->assertExactJson(['error' => 'forbidden', 'message' => 'DNS writes are disabled for this account. An owner must enable them explicitly.']);
        $admin->postJson("/api/dns-accounts/$acc/writes", ['allow' => true])->assertStatus(403)->assertJsonPath('message', 'Only an owner can enable DNS writes');
        $this->actingAsRole('owner')->postJson("/api/dns-accounts/$acc/writes", ['allow' => true])->assertOk()->assertExactJson(['ok' => true]);
        $admin = $this->actingAsRole('admin');
        $admin->postJson("/api/domains/$d/dns-apply", ['changeIds' => [$ids['mx']]])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $admin->postJson("/api/domains/$d/dns-apply", ['changeIds' => [$ids['mx']], 'confirm' => false])->assertStatus(400);
        $admin->postJson("/api/domains/$d/dns-apply", ['changeIds' => [], 'confirm' => true])->assertStatus(400);
        $admin->postJson("/api/domains/$d/dns-apply", ['changeIds' => ['not-an-id'], 'confirm' => true])->assertStatus(400);
        $this->actingAsRole('operator')->postJson("/api/domains/$d/dns-apply", ['changeIds' => [$ids['mx']], 'confirm' => true])->assertStatus(403);
        $this->assertSame([], $cf->writes());                     // nothing written so far
        $this->assertSame(0, DB::table('dns_changes')->count());

        $admin = $this->actingAsRole('admin');
        $r = $admin->postJson("/api/domains/$d/dns-apply", ['changeIds' => [$ids['spf'], $ids['dmarc'], $ids['dkim'], '0123456789abcdef'], 'confirm' => true])->assertOk();
        $this->assertSame(['applied', 'applied', 'applied', 'stale'], array_column($r->json('results'), 'status'));
        $apex = fn () => $cf->find('acme.example', fn ($x) => $x['type'] === 'TXT' && $x['name'] === 'acme.example')['content'];
        $this->assertSame('v=spf1 include:_spf.google.com include:_spf.mail.example ~all', $apex());
        $this->assertNull($cf->find('acme.example', fn ($x) => $x['type'] === 'MX'));   // not approved → not written
        $this->assertStringStartsWith('v=DKIM1; k=rsa; p=MII', $cf->find('acme.example', fn ($x) => $x['name'] === 'mi202611._domainkey.acme.example')['content']);
        $this->assertSame('v=DMARC1; p=none; rua=mailto:dmarc@acme.example; adkim=r; aspf=r', $cf->find('acme.example', fn ($x) => $x['name'] === '_dmarc.acme.example')['content']);

        // Idempotent: applied items are gone from the plan.
        $this->assertSame(['mx'], array_column($admin->getJson("/api/domains/$d/dns-plan")->json('changes'), 'purpose'));

        $hist = $this->actingAsRole('viewer')->getJson("/api/domains/$d/dns-history")->assertOk()->json();
        $this->assertCount(3, $hist);
        $this->assertSame(['applied', 'plan', 'admin@test.local'], [$hist[0]['status'], $hist[0]['source'], $hist[0]['applied_by']]);
        $this->assertIsInt($hist[0]['id']);
        $spfChange = array_values(array_filter($hist, fn ($h) => $h['record_type'] === 'TXT' && $h['record_name'] === 'acme.example'))[0];
        $this->assertSame(['update', 'v=spf1 include:_spf.google.com ~all'], [$spfChange['action'], $spfChange['previous_content']]);
        $dmarcChange = array_values(array_filter($hist, fn ($h) => $h['record_name'] === '_dmarc.acme.example'))[0];

        $admin = $this->actingAsRole('admin');
        $admin->postJson("/api/dns-changes/{$spfChange['id']}/rollback", [])->assertStatus(400);
        $admin->postJson('/api/dns-changes/abc/rollback', ['confirm' => true])->assertStatus(400);
        $admin->postJson('/api/dns-changes/999999/rollback', ['confirm' => true])->assertStatus(404)->assertJsonPath('message', 'DNS change not found');
        $admin->postJson("/api/dns-changes/{$spfChange['id']}/rollback", ['confirm' => true])->assertOk()->assertExactJson(['ok' => true]);
        $admin->postJson("/api/dns-changes/{$dmarcChange['id']}/rollback", ['confirm' => true])->assertOk();
        $this->assertSame('v=spf1 include:_spf.google.com ~all', $apex());
        $this->assertNull($cf->find('acme.example', fn ($x) => $x['name'] === '_dmarc.acme.example'));   // we created it, so rollback may delete it
        $admin->postJson("/api/dns-changes/{$spfChange['id']}/rollback", ['confirm' => true])->assertStatus(409)
            ->assertJsonPath('message', 'Only applied create/update/delete changes can be rolled back');
        $this->assertSame(4, DB::table('audit_logs')->whereIn('action', ['dns.apply', 'dns.rollback', 'dns_account.writes_enabled'])->count());
        $this->assertSame(['rollback_create', 'rollback_update', 'create', 'create', 'update'], array_column($admin->getJson("/api/domains/$d/dns-history")->json(), 'action'));

        // With writes off again a rollback is refused too.
        $this->actingAsRole('owner')->postJson("/api/dns-accounts/$acc/writes", ['allow' => false])->assertOk();
        $dkimChange = array_values(array_filter($hist, fn ($h) => str_contains($h['record_name'], '_domainkey')))[0];
        $this->actingAsRole('admin')->postJson("/api/dns-changes/{$dkimChange['id']}/rollback", ['confirm' => true])->assertStatus(403)
            ->assertJsonPath('message', 'DNS writes are disabled for this account');

        // The token never appears in a response, the audit log or the account table.
        $dump = json_encode([DB::table('audit_logs')->get(), DB::table('dns_accounts')->get(), DB::table('dns_changes')->get()]).$owner->getJson('/api/dns-accounts')->getContent();
        $this->assertStringNotContainsString(self::TOKEN, $dump);
    }

    public function test_a_failed_provider_write_is_logged_as_failed_and_reported(): void
    {
        [$cf, $d, $acc] = $this->linked([]);
        DnsAutomation::setDnsWrites($this->actor(), $acc, true);
        $plan = DnsAutomation::planDomainDns($this->orgId, $d);
        $mx = array_column($plan['changes'], null, 'purpose')['mx']['id'];
        // The provider starts refusing writes.
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['api.cloudflare.com/*' => fn (HttpRequest $r) => $r->method() === 'GET' ? $cf($r)
            : Http::response(['success' => false, 'errors' => [['code' => 1004, 'message' => 'DNS Validation Error']]], 400)]);
        $r = DnsAutomation::applyDomainDns($this->actor('admin'), $d, [$mx]);
        $this->assertSame('failed', $r['results'][0]['status']);
        $this->assertStringContainsString('1004: DNS Validation Error', $r['results'][0]['error']);
        $row = DB::table('dns_changes')->first();
        $this->assertSame(['failed', 'create', 'MX'], [$row->status, $row->action, $row->record_type]);
        $this->assertStringContainsString('DNS Validation Error', $row->error);
        $this->expectException(ApiError::class);
        DnsAutomation::applyDomainDns($this->actor('admin'), $d, []);
    }

    public function test_dns_accounts_roles_credentials_and_verification(): void
    {
        $this->cloudflare([]);
        $admin = $this->actingAsRole('admin');
        $admin->postJson('/api/dns-accounts', ['name' => 'X', 'kind' => 'namecheap', 'credentials' => ['token' => 'abcdefghijk']])->assertStatus(400);   // name too short
        $admin->postJson('/api/dns-accounts', ['name' => 'Namecheap', 'kind' => 'namecheap', 'credentials' => ['token' => 'abcdefghijk']])->assertStatus(400)
            ->assertExactJson(['error' => 'bad_request', 'message' => 'No API adapter for "namecheap". Supported: cloudflare, godaddy, digitalocean, porkbun']);
        $admin->postJson('/api/dns-accounts', ['name' => 'Pork', 'kind' => 'porkbun', 'credentials' => ['apiKey' => 'pk1_0123456789']])->assertStatus(400)
            ->assertJsonPath('message', 'Porkbun: Secret API key is required');
        $admin->postJson('/api/dns-accounts', ['name' => 'Short', 'token' => 'short'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $admin->postJson('/api/dns-accounts', ['name' => 'No creds'])->assertStatus(400)->assertJsonPath('message', 'Cloudflare: API token is required');
        $this->assertSame(0, DB::table('dns_accounts')->count() + DB::table('credentials')->count());

        $id = $admin->postJson('/api/dns-accounts', ['name' => 'Pork', 'kind' => 'porkbun', 'credentials' => ['apiKey' => ' pk1_0123456789 ', 'secretKey' => 'sk1_0123456789', 'extra' => 'ignored']])
            ->assertOk()->json('id');
        $row = DB::table('dns_accounts')->where('id', $id)->first();
        $this->assertSame('{"apiKey":"pk1_0123456789","secretKey":"sk1_0123456789"}', Vault::fromConfig()->reveal($row->credential_id));
        $this->assertSame('dns_api_token', DB::table('credentials')->where('id', $row->credential_id)->value('kind'));
        $admin->putJson("/api/dns-accounts/$id/token", ['credentials' => ['apiKey' => 'pk1_new_0123456789']])->assertStatus(400);
        $admin->putJson("/api/dns-accounts/$id/token", ['credentials' => ['apiKey' => 'pk1_new_0123456789', 'secretKey' => 'sk1_new_0123456789']])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertStringContainsString('pk1_new_0123456789', Vault::fromConfig()->reveal($row->credential_id));
        $admin->putJson('/api/dns-accounts/'.Str::uuid().'/token', ['token' => 'whatever-0123'])->assertStatus(404)->assertJsonPath('message', 'DNS account not found');
        $admin->postJson('/api/dns-accounts/'.Str::uuid().'/writes', ['allow' => false])->assertStatus(404);
        $admin->postJson("/api/dns-accounts/$id/writes", ['allow' => 'yes'])->assertStatus(400);
        $admin->postJson("/api/dns-accounts/$id/writes", ['allow' => false])->assertOk();
        $this->assertSame(['dns_account.create', 'dns_account.token_rotate', 'dns_account.writes_disabled'], DB::table('audit_logs')->where('action', '<>', 'auth.login')->orderBy('id')->pluck('action')->all());
        $this->assertStringNotContainsString('pk1_', json_encode(DB::table('audit_logs')->get()));

        // Verification: the result is stored, a refusal is reported and never thrown.
        $cfId = $admin->postJson('/api/dns-accounts', ['name' => 'CF good', 'token' => self::TOKEN])->json('id');
        $badId = $admin->postJson('/api/dns-accounts', ['name' => 'CF bad', 'token' => 'wrong-token-0123456789'])->json('id');
        $op = $this->actingAsRole('operator');
        $op->postJson("/api/dns-accounts/$cfId/verify")->assertOk()->assertExactJson(['ok' => true, 'status' => 'Token active']);
        $op->postJson("/api/dns-accounts/$badId/verify")->assertOk()
            ->assertExactJson(['ok' => false, 'error' => 'Cloudflare GET /user/tokens/verify failed: 9109: Invalid access token']);
        $this->assertSame([1, 'Token active'], [(int) DB::table('dns_accounts')->where('id', $cfId)->value('last_verify_ok'), DB::table('dns_accounts')->where('id', $cfId)->value('last_verify_message')]);
        $this->assertSame(0, (int) DB::table('dns_accounts')->where('id', $badId)->value('last_verify_ok'));
        $op->postJson('/api/dns-accounts', ['name' => 'Nope', 'token' => self::TOKEN])->assertStatus(403);
        $op->putJson("/api/dns-accounts/$cfId/token", ['token' => self::TOKEN])->assertStatus(403);
        $op->postJson("/api/dns-accounts/$cfId/writes", ['allow' => false])->assertStatus(403);

        $viewer = $this->actingAsRole('viewer');
        $viewer->postJson("/api/dns-accounts/$cfId/verify")->assertStatus(403);
        $viewer->getJson('/api/dns-accounts')->assertOk()->assertJsonCount(3)->assertJsonPath('1.last_verify_ok', true)->assertJsonPath('2.last_verify_ok', false);
        $viewer->getJson('/api/dns/providers')->assertOk()->assertJsonCount(4, 'api')->assertJsonPath('api.3.kind', 'porkbun')->assertJsonPath('api.3.fields.1.key', 'secretKey')
            ->assertJsonPath('api.0.liveTested', false)->assertJsonPath('domainConnect', ['configured' => false, 'missing' => ['DOMAIN_CONNECT_PROVIDER_ID', 'DOMAIN_CONNECT_KEY_DOMAIN', 'DOMAIN_CONNECT_PRIVATE_KEY']]);
        $this->getJson('/api/dns-accounts', ['Cookie' => ''])->assertOk();
    }

    public function test_linking_needs_a_zone_the_account_can_see_and_a_linked_domain_for_the_plan(): void
    {
        $this->cloudflare(['acme.example' => []]);
        $d = $this->domain('sub.acme.example');
        $other = $this->domain('elsewhere.example');
        $admin = $this->actingAsRole('admin');
        $acc = $admin->postJson('/api/dns-accounts', ['name' => 'CF', 'token' => self::TOKEN])->json('id');
        $admin->getJson("/api/domains/$d/dns-plan")->assertStatus(400)->assertJsonPath('message', 'Domain is not linked to a DNS account yet');
        $admin->getJson("/api/domains/$d/dns/records")->assertStatus(400);
        $admin->postJson("/api/domains/$other/dns-link", ['accountId' => $acc])->assertStatus(400)
            ->assertJsonPath('message', 'Zone elsewhere.example not found in this Cloudflare account (or the credentials cannot read it)');
        $admin->postJson("/api/domains/$d/dns-link", ['accountId' => (string) Str::uuid()])->assertStatus(404);
        $admin->postJson("/api/domains/$d/dns-link", ['accountId' => $acc, 'dmarcRua' => 'not-an-email'])->assertStatus(400);
        $admin->postJson('/api/domains/'.Str::uuid().'/dns-link', ['accountId' => $acc])->assertStatus(404)->assertJsonPath('message', 'Domain not found');
        // A subdomain finds its parent zone.
        $admin->postJson("/api/domains/$d/dns-link", ['accountId' => $acc])->assertOk()->assertJsonPath('zoneId', 'zone-acme.example');
        $this->assertSame('acme.example', DB::table('domains')->where('id', $d)->value('dns_zone_name'));
        $this->assertSame('dns.link', DB::table('audit_logs')->where('target_id', $d)->value('action'));
        $this->actingAsRole('operator')->postJson("/api/domains/$d/dns-link", ['accountId' => $acc])->assertStatus(403);
        $this->actingAsRole('viewer')->getJson("/api/domains/$d/dns-plan")->assertStatus(403);
    }

    public function test_dkim_keys_sign_and_verify_and_only_the_public_part_is_returned(): void
    {
        $d = $this->domain('sign.example');
        $admin = $this->actingAsRole('admin');
        $res = $admin->postJson("/api/domains/$d/dkim", ['selector' => 'sel1'])->assertOk();
        $this->assertSame(['id', 'selector', 'public_txt', 'created_at', 'dnsName'], array_keys($res->json()));
        $this->assertSame('sel1._domainkey.sign.example', $res->json('dnsName'));
        $row = DB::table('dkim_keys')->where('id', $res->json('id'))->first();
        $this->assertSame([2048, 'active', 'rsa-sha256'], [$row->bits, $row->status, $row->algorithm]);

        // The published TXT matches the private key in the vault (RSA-2048, PKCS#8).
        $priv = Vault::fromConfig()->reveal($row->private_credential_id);
        $this->assertStringStartsWith('-----BEGIN PRIVATE KEY-----', $priv);
        $this->assertSame(1, preg_match('/^v=DKIM1; k=rsa; p=([A-Za-z0-9+\/=]+)$/', $row->public_txt, $m));
        $pub = "-----BEGIN PUBLIC KEY-----\n".chunk_split($m[1], 64, "\n")."-----END PUBLIC KEY-----\n";
        openssl_sign('dkim test', $sig, $priv, OPENSSL_ALGO_SHA256);
        $this->assertSame(1, openssl_verify('dkim test', $sig, $pub, OPENSSL_ALGO_SHA256));
        $this->assertSame(2048, openssl_pkey_get_details(openssl_pkey_get_public($pub))['bits']);
        $this->assertSame('sel1', DB::table('domains')->where('id', $d)->value('dkim_selector'));
        $this->assertSame('dkim_private_key', DB::table('credentials')->where('id', $row->private_credential_id)->value('kind'));

        $admin->postJson("/api/domains/$d/dkim", ['selector' => 'sel1'])->assertStatus(409)->assertJsonPath('message', 'Selector sel1 already exists for sign.example');
        $admin->postJson("/api/domains/$d/dkim", ['selector' => 'Bad_Selector'])->assertStatus(400)->assertJsonPath('message', 'Selector must be lowercase letters, digits and dashes');
        $admin->postJson('/api/domains/'.Str::uuid().'/dkim', [])->assertStatus(404);
        $second = $admin->postJson("/api/domains/$d/dkim")->assertOk()->json();
        $this->assertSame(Dkim::defaultSelector(), $second['selector']);
        $this->assertMatchesRegularExpression('/^mi\d{6}$/', $second['selector']);

        $list = $this->actingAsRole('viewer')->getJson("/api/domains/$d/dkim")->assertOk()->assertJsonCount(2)->json();
        $this->assertEqualsCanonicalizing(['id', 'selector', 'bits', 'status', 'public_txt', 'created_at', 'retired_at', 'domain'], array_keys($list[0]));
        $this->assertSame('sign.example', $list[0]['domain']);
        $everything = $res->getContent().json_encode($list).json_encode([DB::table('dkim_keys')->get(), DB::table('audit_logs')->get()]);
        $this->assertStringNotContainsString('PRIVATE KEY', $everything);
        $this->assertStringNotContainsString('private_credential_id', $res->getContent().json_encode($list));

        // Retiring: admin only, once; the newest active key is the one the plan publishes.
        $this->actingAsRole('operator')->postJson("/api/dkim/{$second['id']}/retire")->assertStatus(403);
        $this->actingAsRole('operator')->postJson("/api/domains/$d/dkim", ['selector' => 'x'])->assertStatus(403);
        $admin = $this->actingAsRole('admin');
        $admin->postJson("/api/dkim/{$second['id']}/retire")->assertOk()->assertExactJson(['ok' => true]);
        $admin->postJson("/api/dkim/{$second['id']}/retire")->assertStatus(404)->assertJsonPath('message', 'Active DKIM key not found');
        $this->assertSame('sel1', Dkim::activeDkimKey($d)->selector);
        $this->assertSame(['dkim.create', 'dkim.create', 'dkim.retire'], DB::table('audit_logs')->where('action', '<>', 'auth.login')->orderBy('id')->pluck('action')->all());

        // dkim:export writes the same files as the Node CLI, keys readable by the owner only.
        $out = sys_get_temp_dir().'/dkim-export-'.Str::random(8);
        $this->artisan('dkim:export')->assertExitCode(1);
        $this->artisan('dkim:export', ['--out' => $out])->assertExitCode(0);
        $this->assertSame("sel1._domainkey.sign.example sign.example:sel1:/etc/opendkim/keys/sign.example/sel1.private\n", file_get_contents("$out/KeyTable"));
        $this->assertSame("*@sign.example sel1._domainkey.sign.example\n", file_get_contents("$out/SigningTable"));
        $this->assertSame($priv, file_get_contents("$out/keys/sign.example/sel1.private"));
        $this->assertSame('0600', substr(sprintf('%o', fileperms("$out/keys/sign.example/sel1.private")), -4));
        $this->assertSame(['.', '..', 'sel1.private'], scandir("$out/keys/sign.example"));
    }

    public function test_record_manager_lists_the_live_zone_and_refuses_writes_until_an_owner_enables_them(): void
    {
        [$cf, $d, $acc] = $this->linked([
            FakeCloudflare::rec('A', 'acme.example', '192.0.2.1'), FakeCloudflare::rec('TXT', 'acme.example', '"v=spf1 include:_spf.google.com ~all"'),
            FakeCloudflare::rec('NS', 'acme.example', 'a.ns.cloudflare.com'), FakeCloudflare::rec('A', 'www.acme.example', '192.0.2.3'),
            FakeCloudflare::rec('TXT', '_x1.acme.example', 'hello'),
        ]);
        $op = $this->actingAsRole('operator');
        $l = $op->getJson("/api/domains/$d/dns/records")->assertOk()->assertJson(['zone' => 'acme.example', 'providerKind' => 'cloudflare', 'accountName' => 'CF', 'writesEnabled' => false])->json();
        $this->assertSame(['NS:false:false', 'A:true:false', 'TXT:true:true', '_x1.acme.example', 'www.acme.example'],
            [...array_map(fn ($r) => $r['type'].':'.json_encode($r['editable']).':'.json_encode($r['sensitive']), array_slice($l['records'], 0, 3)), $l['records'][3]['name'], $l['records'][4]['name']]);
        $this->assertSame('v=spf1 include:_spf.google.com ~all', $l['records'][2]['content']);
        $this->assertArrayNotHasKey('priority', $l['records'][1]);
        $this->actingAsRole('viewer')->getJson("/api/domains/$d/dns/records")->assertStatus(403);
        $op->postJson("/api/domains/$d/dns/records", ['type' => 'A', 'name' => 'www2', 'content' => '192.0.2.2'])->assertStatus(403);

        $admin = $this->actingAsRole('admin');
        $admin->postJson("/api/domains/$d/dns/records", ['type' => 'A', 'name' => 'www2', 'content' => '192.0.2.2'])->assertStatus(403)
            ->assertJsonPath('message', 'DNS writes are disabled for this account. An owner must enable them (Settings → DNS accounts).');
        $this->assertSame([], $cf->writes());
        DnsAutomation::setDnsWrites($this->actor(), $acc, true);
        $created = $admin->postJson("/api/domains/$d/dns/records", ['type' => 'A', 'name' => ' www2 ', 'content' => '192.0.2.2', 'ttl' => 300])->assertOk()
            ->assertJson(['type' => 'A', 'name' => 'www2.acme.example', 'content' => '192.0.2.2', 'ttl' => 300])->json();
        $this->assertSame('192.0.2.2', $cf->find('acme.example', fn ($r) => $r['id'] === $created['id'])['content']);
        foreach ([['type' => 'SRV', 'name' => 'x', 'content' => 'y'], ['type' => 'A', 'content' => '192.0.2.2'], ['type' => 'A', 'name' => 'x', 'content' => '192.0.2.2', 'ttl' => 0],
            ['type' => 'MX', 'name' => '@', 'content' => 'mx.example', 'priority' => '10'], ['type' => 'A', 'name' => 'x', 'content' => '192.0.2.2', 'confirmSensitive' => 'yes']] as $bad) {
            $admin->postJson("/api/domains/$d/dns/records", $bad)->assertStatus(400)->assertJsonPath('error', 'validation_error');
        }
        $h = DB::table('dns_changes')->first();
        $this->assertSame(['create', 'applied', 'manual', 300, 'admin@test.local', $created['id']], [$h->action, $h->status, $h->source, $h->ttl, $h->applied_by, $h->record_id]);
    }

    public function test_record_manager_blocks_edits_that_would_break_mail_auth_and_needs_confirmation_for_auth_records(): void
    {
        $spf = FakeCloudflare::rec('TXT', 'acme.example', 'v=spf1 include:_spf.google.com ~all');
        $ns = FakeCloudflare::rec('NS', 'acme.example', 'a.ns.cloudflare.com');
        [$cf, $d, $acc] = $this->linked([$spf, FakeCloudflare::rec('CNAME', 'track.acme.example', 'x.example.net'), FakeCloudflare::rec('TXT', '_dmarc.acme.example', 'v=DMARC1; p=none'), $ns]);
        DnsAutomation::setDnsWrites($this->actor(), $acc, true);
        $admin = $this->actingAsRole('admin');
        $post = fn (array $b) => $admin->postJson("/api/domains/$d/dns/records", $b);
        $put = fn (string $id, array $b) => $admin->putJson("/api/domains/$d/dns/records/$id", $b);

        $post(['type' => 'TXT', 'name' => '@', 'content' => 'v=spf1 -all', 'confirmSensitive' => true])->assertStatus(409)
            ->assertJsonPath('message', 'acme.example already has an SPF record. Two SPF records make SPF fail: edit the existing one instead');
        $post(['type' => 'TXT', 'name' => '_dmarc', 'content' => 'v=DMARC1; p=reject', 'confirmSensitive' => true])->assertStatus(409)
            ->assertJsonPath('message', '_dmarc.acme.example already has a DMARC record: edit the existing one instead');
        $post(['type' => 'A', 'name' => 'track', 'content' => '192.0.2.9'])->assertStatus(409)->assertJsonPath('message', 'track.acme.example is a CNAME; other records cannot share its name');
        $post(['type' => 'CNAME', 'name' => '_dmarc', 'content' => 'x.example.net', 'confirmSensitive' => true])->assertStatus(409);
        $post(['type' => 'CNAME', 'name' => '@', 'content' => 'x.example.net'])->assertStatus(400)->assertJsonPath('message', 'A CNAME cannot be placed at the zone apex');
        $post(['type' => 'A', 'name' => 'other.example.org.', 'content' => '192.0.2.9'])->assertStatus(400)->assertJsonPath('message', 'Name must be inside acme.example');
        $post(['type' => 'A', 'name' => 'x', 'content' => 'not-an-ip'])->assertStatus(400)->assertJsonPath('message', 'A record needs an IPv4 address');
        $post(['type' => 'AAAA', 'name' => 'x', 'content' => '192.0.2.1'])->assertStatus(400)->assertJsonPath('message', 'AAAA record needs an IPv6 address');
        $post(['type' => 'CNAME', 'name' => 'x', 'content' => '192.0.2.1'])->assertStatus(400)->assertJsonPath('message', 'CNAME target must be a hostname');
        $post(['type' => 'TXT', 'name' => 'x', 'content' => '  '])->assertStatus(400)->assertJsonPath('message', 'TXT value must be 1–2048 characters');
        $post(['type' => 'MX', 'name' => '@', 'content' => 'mx1.mail.example', 'confirmSensitive' => true])->assertStatus(400)->assertJsonPath('message', 'MX needs a priority between 0 and 65535');
        $post(['type' => 'MX', 'name' => '@', 'content' => 'mx1.mail.example', 'priority' => 10])->assertStatus(400)
            ->assertJsonPath('message', 'This is a mail-authentication record (MX/SPF/DKIM/DMARC). Confirm it explicitly.');
        $post(['type' => 'TXT', 'name' => 'sel._domainkey', 'content' => 'v=DKIM1; p=abc'])->assertStatus(400);
        $post(['type' => 'CNAME', 'name' => 'track2', 'content' => 'x.example.net'])->assertOk();
        $post(['type' => 'CNAME', 'name' => 'track2.acme.example', 'content' => 'X.example.net.'])->assertStatus(409);

        $put($spf['id'], ['type' => 'TXT', 'name' => '@', 'content' => 'v=spf1 include:_spf.google.com include:mail.example ~all'])->assertStatus(400)
            ->assertJsonPath('message', 'This is a mail-authentication record (MX/SPF/DKIM/DMARC). Confirm the change explicitly.');
        $put($spf['id'], ['type' => 'MX', 'name' => '@', 'content' => 'mx.example', 'priority' => 10, 'confirmSensitive' => true])->assertStatus(400)
            ->assertJsonPath('message', 'Changing the record type is not allowed: create a new record and delete the old one');
        $put('no-such-record', ['type' => 'A', 'name' => 'x', 'content' => '192.0.2.1'])->assertStatus(404)
            ->assertJsonPath('message', 'DNS record (it may have been changed at the provider; reload) not found');
        $put($ns['id'], ['type' => 'A', 'name' => '@', 'content' => '192.0.2.1'])->assertStatus(403)->assertJsonPath('message', 'NS records are not editable here');
        $admin->deleteJson("/api/domains/$d/dns/records/{$ns['id']}", ['name' => 'acme.example'])->assertStatus(403);

        // Only the one CNAME was written, and every refusal left the zone alone.
        $this->assertSame(['POST /zones/zone-acme.example/dns_records'], $cf->writes());
        $this->assertSame(1, DB::table('dns_changes')->count());
        $this->assertSame('v=spf1 include:_spf.google.com ~all', $cf->find('acme.example', fn ($r) => $r['id'] === $spf['id'])['content']);
    }

    public function test_record_manager_logs_every_manual_change_and_rolls_back_updates_and_deletions(): void
    {
        $spf = FakeCloudflare::rec('TXT', 'acme.example', 'v=spf1 include:_spf.google.com ~all');
        $mx = FakeCloudflare::rec('MX', 'acme.example', 'old-mx.example', 5);
        [$cf, $d, $acc] = $this->linked([$spf, $mx]);
        DnsAutomation::setDnsWrites($this->actor(), $acc, true);
        $admin = $this->actingAsRole('admin');
        $content = fn (string $id) => $cf->find('acme.example', fn ($r) => $r['id'] === $id)['content'] ?? null;

        $admin->putJson("/api/domains/$d/dns/records/{$spf['id']}", ['type' => 'TXT', 'name' => '@', 'content' => 'v=spf1 include:_spf.google.com include:_spf.mail.example ~all', 'confirmSensitive' => true])
            ->assertOk()->assertJsonPath('id', $spf['id']);
        $this->assertStringContainsString('_spf.mail.example', $content($spf['id']));

        $del = fn (array $b) => $admin->deleteJson("/api/domains/$d/dns/records/{$mx['id']}", $b);
        $del(['name' => 'wrong.acme.example', 'confirmSensitive' => true])->assertStatus(400)->assertJsonPath('message', 'Type the record name (acme.example) to confirm the deletion');
        $del(['name' => 'acme.example'])->assertStatus(400)
            ->assertJsonPath('message', 'This is a mail-authentication record (MX/SPF/DKIM/DMARC). Deleting it can stop mail: confirm explicitly.');
        $del([])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $this->actingAsRole('operator')->deleteJson("/api/domains/$d/dns/records/{$mx['id']}", ['name' => 'acme.example', 'confirmSensitive' => true])->assertStatus(403);
        $this->assertNotNull($content($mx['id']));
        $admin = $this->actingAsRole('admin');
        $admin->deleteJson("/api/domains/$d/dns/records/{$mx['id']}", ['name' => 'ACME.example.', 'confirmSensitive' => true])->assertOk()->assertExactJson(['ok' => true]);
        $this->assertNull($cf->find('acme.example', fn ($r) => $r['type'] === 'MX'));

        $h = $admin->getJson("/api/domains/$d/dns-history")->json();
        $this->assertSame(['delete:applied:manual', 'update:applied:manual'], array_map(fn ($x) => "{$x['action']}:{$x['status']}:{$x['source']}", $h));
        $admin->postJson("/api/dns-changes/{$h[0]['id']}/rollback", ['confirm' => true])->assertOk();
        $back = $cf->find('acme.example', fn ($r) => $r['type'] === 'MX');
        $this->assertSame(['old-mx.example', 5], [$back['content'], $back['priority']]);
        $admin->postJson("/api/dns-changes/{$h[1]['id']}/rollback", ['confirm' => true])->assertOk();
        $this->assertSame('v=spf1 include:_spf.google.com ~all', $content($spf['id']));
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'like', 'dns.record_%')->count());
        $this->assertSame(['rollback_update:manual', 'rollback_delete:manual'], array_map(fn ($x) => "{$x['action']}:{$x['source']}", array_slice($admin->getJson("/api/domains/$d/dns-history")->json(), 0, 2)));
    }

    public function test_auto_link_detects_each_domain_and_links_it_to_the_account_that_holds_its_zone(): void
    {
        $p = $this->provider();
        $a = $this->domain('cf-one.example', $p);
        $this->domain('cf-missing.example', $p);
        $this->domain('gd.example', $p);
        $nc = $this->domain('nc.example', $p);
        $this->app->instance('dns.ns_lookup', new FakeNs([
            'cf-one.example' => ['x.ns.cloudflare.com'], 'cf-missing.example' => ['x.ns.cloudflare.com'],
            'gd.example' => ['ns1.domaincontrol.com'], 'nc.example' => ['dns1.registrar-servers.com'],
        ]));
        $cf = $this->cloudflare(['cf-one.example' => []], 'cf-token-0123456789');
        DnsAutomation::createDnsAccount($this->actor(), ['name' => 'CF', 'kind' => 'cloudflare', 'credentials' => ['token' => 'cf-token-0123456789']]);

        $this->actingAsRole('viewer')->postJson('/api/dns/auto-link')->assertStatus(403);
        $op = $this->actingAsRole('operator');
        $r = $op->postJson('/api/dns/auto-link')->assertOk()->json();
        $this->assertSame(['cf-missing.example' => 'not_found', 'cf-one.example' => 'linked', 'gd.example' => 'no_account', 'nc.example' => 'no_api'], array_column($r['results'], 'result', 'domain'));
        $this->assertSame(['not_found' => 1, 'linked' => 1, 'no_account' => 1, 'no_api' => 1], $r['summary']);
        $linked = array_column($r['results'], null, 'domain')['cf-one.example'];
        $this->assertSame(['CF', 'Cloudflare', $a], [$linked['account'], $linked['detected'], $linked['domainId']]);
        $row = DB::table('domains')->where('id', $a)->first();
        $this->assertSame(['zone-cf-one.example', 'Cloudflare', 'cloudflare', '["x.ns.cloudflare.com"]'], [$row->dns_zone_id, $row->dns_provider, $row->dns_detected_kind, $row->nameservers]);
        $this->assertSame('Namecheap', DB::table('domains')->where('id', $nc)->value('dns_provider'));
        $this->assertSame([], $cf->writes());                     // reads only

        // Running again reports the link instead of redoing it; nothing to look at gives {} not [].
        $op->postJson('/api/dns/auto-link', ['domainIds' => [$a]])->assertOk()->assertJsonPath('results.0.result', 'already_linked')->assertJsonCount(1, 'results');
        $this->assertStringContainsString('"summary":{}', $op->postJson('/api/dns/auto-link', ['domainIds' => [(string) Str::uuid()]])->assertOk()->getContent());
        $op->postJson('/api/dns/auto-link', ['domainIds' => ['nope']])->assertStatus(400);

        // A resolver failure is reported per domain, never thrown.
        $this->app->instance('dns.ns_lookup', FakeNs::down());
        $op->postJson('/api/dns/auto-link', ['domainIds' => [$nc]])->assertOk()
            ->assertJsonPath('results.0', ['domainId' => $nc, 'domain' => 'nc.example', 'detected' => 'unknown', 'result' => 'error', 'message' => 'Nameserver lookup failed: SERVFAIL']);

        $overview = $this->actingAsRole('viewer')->getJson('/api/dns/overview')->assertOk()->assertJsonCount(4)->json();
        $one = array_column($overview, null, 'name')['cf-one.example'];
        $this->assertSame(['CF', false, ['x.ns.cloudflare.com'], 'Cloudflare', null, 'unknown', 'Own MTA'],
            [$one['dns_account_name'], $one['allow_writes'], $one['nameservers'], $one['dns_detected_label'], $one['dc_status'], $one['dkim_status'], $one['provider_name']]);
        $this->assertNull(array_column($overview, null, 'name')['gd.example']['allow_writes']);
    }

    public function test_dns_sweep_queues_a_check_for_every_domain_that_is_not_suspended(): void
    {
        $a = $this->domain('a.example');
        $b = $this->domain('b.example');
        DB::table('domains')->where('id', $b)->update(['status' => 'suspended']);
        Queue::fake([CheckDomainDns::class]);
        $this->assertSame(1, (new DnsSweep)->handle());
        Queue::assertPushed(CheckDomainDns::class, 1);
        Queue::assertPushed(CheckDomainDns::class, fn (CheckDomainDns $j) => $j->domainId === $a && $j->orgId === $this->orgId);
    }

    public function test_digitalocean_adapter_fqdn_filter_relative_names_back_mx_target_with_trailing_dot(): void
    {
        $calls = [];
        Http::fake(function (HttpRequest $r) use (&$calls) {
            $calls[] = ['m' => $r->method(), 'url' => $r->url(), 'body' => $r->body() !== '' ? json_decode($r->body(), true) : null];
            if (! $r->hasHeader('Authorization', 'Bearer do-token')) {
                return Http::response(['id' => 'unauthorized', 'message' => 'Unable to authenticate you'], 401);
            }
            $path = parse_url($r->url(), PHP_URL_PATH);
            if ($path === '/v2/domains/acme.example') {
                return Http::response(['domain' => ['name' => 'acme.example', 'ttl' => 1800]]);
            }
            if ($path === '/v2/domains/acme.example/records' && $r->method() === 'GET') {
                return Http::response(['domain_records' => [['id' => 11, 'type' => 'MX', 'name' => '@', 'data' => 'mx.acme.example', 'priority' => 10, 'ttl' => 1800]], 'meta' => ['total' => 1]]);
            }
            if ($path === '/v2/domains/acme.example/records') {
                return Http::response(['domain_record' => ['id' => 12, ...json_decode($r->body(), true)]], 201);
            }
            if ($path === '/v2/domains/acme.example/records/12' && $r->method() === 'DELETE') {
                return Http::response('', 204);
            }

            return Http::response(['id' => 'not_found', 'message' => 'The resource you were accessing could not be found.'], 404);
        });
        $c = new DigitalOceanClient('do-token');
        $zone = $c->findZone('mail.acme.example');
        $this->assertSame('acme.example', $zone['name']);
        $this->assertSame([['id' => '11', 'type' => 'MX', 'name' => 'acme.example', 'content' => 'mx.acme.example', 'priority' => 10, 'ttl' => 1800]], $c->listRecords($zone, 'MX', 'acme.example'));
        $this->assertStringContainsString('name=acme.example', end($calls)['url']);
        $created = $c->createRecord($zone, ['type' => 'MX', 'name' => 'acme.example', 'content' => 'mx1.mail.example', 'priority' => 10]);
        $this->assertSame(['type' => 'MX', 'name' => '@', 'data' => 'mx1.mail.example.', 'ttl' => 1800, 'priority' => 10], end($calls)['body']);
        $this->assertSame(['12', 'acme.example', 'mx1.mail.example'], [$created['id'], $created['name'], $created['content']]);
        $c->deleteRecord($zone, '12');
        try {
            (new DigitalOceanClient('bad'))->verify();
            $this->fail('expected a ProviderError');
        } catch (ProviderError $e) {
            $this->assertSame('DigitalOcean GET /v2/account failed (401): Unable to authenticate you', $e->getMessage());
            $this->assertSame([true, 401], [$e->permanent, $e->httpStatus]);
        }
    }

    public function test_porkbun_adapter_header_auth_subdomain_only_names_string_ids(): void
    {
        $bodies = [];
        Http::fake(function (HttpRequest $r) use (&$bodies) {
            $path = parse_url($r->url(), PHP_URL_PATH);
            $bodies[] = ['path' => $path, 'raw' => $r->body(), 'body' => json_decode($r->body(), true)];
            if (! $r->hasHeader('X-API-Key', 'pk1_x') || ! $r->hasHeader('X-Secret-API-Key', 'sk1_y')) {
                return Http::response(['status' => 'ERROR', 'message' => 'Invalid API key.'], 400);
            }
            if (str_ends_with($path, '/ping')) {
                return Http::response(['status' => 'SUCCESS', 'yourIp' => '198.51.100.1']);
            }
            if (str_ends_with($path, '/dns/retrieve/acme.example')) {
                return Http::response(['status' => 'SUCCESS', 'records' => [['id' => '106926659', 'name' => '_dmarc.acme.example', 'type' => 'TXT', 'content' => 'v=DMARC1; p=none', 'ttl' => '600', 'prio' => null]]]);
            }
            if (str_ends_with($path, '/dns/retrieve/locked.example')) {
                return Http::response(['status' => 'ERROR', 'code' => 'API_ACCESS_DISABLED', 'message' => 'API access is not enabled for this domain.'], 400);
            }
            if (str_ends_with($path, '/dns/create/acme.example')) {
                return Http::response(['status' => 'SUCCESS', 'id' => 106926700]);
            }

            return Http::response(['status' => 'ERROR', 'message' => 'Invalid domain.'], 400);
        });
        $c = new PorkbunClient('pk1_x', 'sk1_y');
        $this->assertSame('API key accepted', $c->verify());
        $this->assertSame('{}', $bodies[0]['raw']);               // an empty JSON object, not []
        $zone = $c->findZone('acme.example');
        $this->assertSame([['id' => '106926659', 'type' => 'TXT', 'name' => '_dmarc.acme.example', 'content' => 'v=DMARC1; p=none', 'ttl' => 600]], $c->listRecords($zone, 'TXT', '_dmarc.acme.example'));
        $r = $c->createRecord($zone, ['type' => 'TXT', 'name' => 'acme.example', 'content' => 'v=spf1 ~all']);
        $this->assertSame(['name' => '', 'type' => 'TXT', 'content' => 'v=spf1 ~all', 'ttl' => '600'], end($bodies)['body']);
        $this->assertSame('106926700', $r['id']);
        $this->assertNull($c->findZone('unknown.example'));
        $this->expectExceptionMessage('API access is off');
        $c->findZone('locked.example');
    }

    public function test_godaddy_adapter_bearer_token_relative_names_record_ids(): void
    {
        $bodies = [];
        Http::fake(function (HttpRequest $r) use (&$bodies) {
            if (! $r->hasHeader('Authorization', 'Bearer gd-pat')) {
                return Http::response(['code' => 'UNABLE_TO_AUTHENTICATE', 'message' => 'Unauthorized'], 401);
            }
            $path = parse_url($r->url(), PHP_URL_PATH);
            if ($r->body() !== '') {
                $bodies[] = json_decode($r->body(), true);
            }
            if ($path === '/v3/domains/zones/acme.example/dns-records' && $r->method() === 'GET') {
                return Http::response(['records' => [['recordId' => 'r1', 'name' => '@', 'type' => 'MX', 'data' => 'mx.acme.example', 'priority' => 10, 'ttl' => 3600]]]);
            }
            if ($path === '/v3/domains/zones/acme.example/dns-records') {
                return Http::response(['recordId' => 'r2', ...json_decode($r->body(), true)], 201);
            }

            return Http::response(['code' => 'NOT_FOUND', 'message' => 'Zone not found'], 404);
        });
        $c = new GoDaddyClient('gd-pat');
        $zone = $c->findZone('www.acme.example');
        $this->assertSame('acme.example', $zone['name']);
        $this->assertSame(['id' => 'r1', 'type' => 'MX', 'name' => 'acme.example', 'content' => 'mx.acme.example', 'priority' => 10, 'ttl' => 3600], $c->listAll($zone)[0]);
        $created = $c->createRecord($zone, ['type' => 'TXT', 'name' => '_dmarc.acme.example', 'content' => 'v=DMARC1; p=none']);
        $this->assertSame(['r2', '_dmarc.acme.example'], [$created['id'], $created['name']]);
        $this->assertSame(['name' => '_dmarc', 'type' => 'TXT', 'data' => 'v=DMARC1; p=none', 'ttl' => 3600], end($bodies));
        try {
            (new GoDaddyClient('bad'))->verify();
            $this->fail('expected a ProviderError');
        } catch (ProviderError $e) {
            $this->assertSame('GoDaddy GET /v3/domains/zones failed (401): UNABLE_TO_AUTHENTICATE: Unauthorized', $e->getMessage());
        }
    }

    public function test_cloudflare_adapter_reports_refusals_and_unreachable_hosts_without_the_token(): void
    {
        Http::fake(fn (HttpRequest $r) => str_contains($r->url(), '/user/tokens/verify') ? Http::response(['success' => false, 'errors' => []], 503)
            : throw new ConnectionException('cURL error 6: Could not resolve host'));
        $c = new CloudflareClient('secret-token-0123456789');
        foreach ([fn () => $c->verify(), fn () => $c->findZone('acme.example')] as $i => $call) {
            try {
                $call();
                $this->fail('expected a ProviderError');
            } catch (ProviderError $e) {
                $this->assertFalse($e->permanent);
                $this->assertStringStartsWith($i === 0 ? 'Cloudflare GET /user/tokens/verify failed: HTTP 503' : 'Cloudflare request failed: ', $e->getMessage());
                $this->assertStringNotContainsString('secret-token', $e->getMessage());
            }
        }
    }
}
