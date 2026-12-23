<?php

namespace Tests\Feature;

use App\Jobs\CheckDomainDns;
use App\Support\Passwords;
use App\Support\Rdap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\FakeDns;
use Tests\Support\FakeNs;
use Tests\TestCase;

/** Domains and their DNS health check: same paths, JSON and rules as the Fastify routes. Nothing here touches real DNS. */
class DomainsTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery staple';

    private string $orgId;

    private string $providerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        DB::table('organizations')->insert(['name' => 'Test org']);
        $this->orgId = DB::table('organizations')->value('id');
        $this->providerId = (string) Str::uuid();
        DB::table('providers')->insert([
            'id' => $this->providerId, 'org_id' => $this->orgId, 'name' => 'Test provider', 'kind' => 'manual', 'max_mailboxes_per_domain' => 5,
            'expected_mx' => '["mx.test-provider.example"]', 'spf_include' => '_spf.test-provider.example', 'dkim_selectors' => '["default"]',
        ]);
        // Any DNS check in a test asks this table, never a real resolver.
        $this->app->instance('dns.lookups', [new FakeDns]);
        // The automatic setup after adding a domain asks these fakes: nameservers, then the registry (RDAP) for the registrar.
        $this->app->instance('dns.ns_lookup', new FakeNs(['plain.example' => ['ada.ns.cloudflare.com', 'bob.ns.cloudflare.com']]));
        Rdap::resetCache();
        Http::preventStrayRequests();
        Http::fake([
            'data.iana.org/rdap/dns.json' => Http::response(['version' => '1.0', 'services' => [[['example'], ['https://rdap.registry.example/v1/']]]]),
            'rdap.registry.example/v1/domain/plain.example' => Http::response(['ldhName' => 'plain.example', 'entities' => [
                ['roles' => ['registrar'], 'vcardArray' => ['vcard', [['version', (object) [], 'text', '4.0'], ['fn', (object) [], 'text', 'Example Registrar, LLC']]]],
            ]]),
            'rdap.registry.example/*' => Http::response(['errorCode' => 404], 404),
        ]);
    }

    private function actingAsRole(string $role): static
    {
        $email = "$role@test.local";
        if (! DB::table('users')->where('email', $email)->exists()) {
            DB::table('users')->insert(['org_id' => $this->orgId, 'email' => $email, 'name' => ucfirst($role), 'role' => $role, 'password_hash' => Passwords::hash(self::PASSWORD)]);
        }
        $res = $this->postJson('/api/auth/login', ['email' => $email, 'password' => self::PASSWORD])->assertOk();

        return $this->withUnencryptedCookie('mi_session', $res->getCookie('mi_session', false)->getValue())
            ->withHeader('X-CSRF-Token', $res->json('csrfToken'));
    }

    private function addMailbox(string $domainId, string $email, string $status = 'active', string $auth = 'ok'): void
    {
        DB::table('mailboxes')->insert([
            'org_id' => $this->orgId, 'domain_id' => $domainId, 'provider_id' => $this->providerId, 'email' => $email,
            'local_part' => explode('@', $email)[0], 'status' => $status, 'auth_status' => $auth,
        ]);
    }

    public function test_add_a_domain_by_name_and_read_it_back(): void
    {
        $op = $this->actingAsRole('operator');
        $res = $op->postJson('/api/domains', ['name' => '  Brand-One.Example. ', 'providerId' => $this->providerId, 'notes' => 'first', 'autoSetup' => false])->assertOk();
        $res->assertJson([
            'name' => 'brand-one.example', 'org_id' => $this->orgId, 'provider_id' => $this->providerId, 'provider_name' => 'Test provider', 'provider_kind' => 'manual',
            'mailbox_capacity' => 5, 'status' => 'pending', 'provisioning_status' => 'not_started', 'mx_status' => 'unknown', 'spf_status' => 'unknown',
            'readiness_score' => null, 'notes' => 'first', 'dkim_selector' => null, 'mailbox_count' => 0, 'active_mailbox_count' => 0,
            'sending_ip' => null, 'sending_ips' => [], 'dns_records' => [], 'last_dns_run' => null, 'dns_checked_at' => null,
        ])->assertJsonMissingPath('setup');
        $id = $res->json('id');
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $res->json('created_at'));
        $this->assertSame('brand-one.example', json_decode(DB::table('audit_logs')->where('action', 'domain.create')->value('metadata'), true)['name']);

        $op->getJson("/api/domains/$id")->assertOk()->assertJsonPath('name', 'brand-one.example');
        $op->postJson('/api/domains', ['name' => 'BRAND-ONE.example', 'autoSetup' => false])->assertStatus(409)
            ->assertExactJson(['error' => 'conflict', 'message' => 'Domain brand-one.example already exists', 'details' => ['id' => $id]]);
        $op->postJson('/api/domains', ['name' => 'https://brand.example', 'autoSetup' => false])->assertStatus(400)->assertJsonPath('error', 'bad_request');
        $op->postJson('/api/domains', ['name' => 'ok.example', 'providerId' => (string) Str::uuid(), 'autoSetup' => false])->assertStatus(400)->assertJsonPath('message', 'Unknown provider');
        $op->postJson('/api/domains', ['name' => 'ok.example', 'mailboxCapacity' => '10'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/domains', [])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $this->assertSame(1, DB::table('domains')->count());

        // Added by name only: the automatic setup detects the DNS host and the registrar, picks the only mail server
        // (with its capacity) and returns the records still to add. It reads; it writes no DNS.
        $res = $op->postJson('/api/domains', ['name' => 'plain.example'])->assertOk()->assertJson([
            'provider_id' => $this->providerId, 'mailbox_capacity' => 5, 'registrar' => 'Example Registrar, LLC', 'dns_provider' => 'Cloudflare',
            'setup' => [
                'dnsHost' => ['detected' => 'Cloudflare', 'link' => 'no_account', 'account' => null, 'message' => 'Add a Cloudflare API account to automate this domain'],
                'registrar' => ['status' => 'found', 'value' => 'Example Registrar, LLC'],
                'provider' => ['status' => 'only_provider', 'id' => $this->providerId, 'name' => 'Test provider', 'message' => 'Test provider is the only mail provider configured'],
                'connect' => ['recommended' => 'manual', 'upToDate' => false, 'detected' => ['kind' => 'cloudflare', 'apiSupported' => true, 'error' => null],
                    'domainConnect' => ['status' => 'unsupported'], 'manual' => ['missing' => 3]],
            ],
        ]);
        $this->assertSame(['mx:false', 'spf:false', 'dmarc:false'], array_map(fn ($r) => $r['group'].':'.json_encode($r['present']), $res->json('setup.connect.manual.records')));
        $this->assertSame('only_provider', json_decode(DB::table('domains')->where('name', 'plain.example')->value('auto_setup'), true)['provider']['status']);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'domain.auto_setup')->count());

        // A capacity the operator typed is kept, and a failing detection never blocks the domain: it is reported.
        $op->postJson('/api/domains', ['name' => 'typed.example', 'mailboxCapacity' => 2])->assertOk()->assertJsonPath('mailbox_capacity', 2)
            ->assertJsonPath('provider_id', $this->providerId)->assertJsonPath('setup.registrar.status', 'not_found');
        $this->app->instance('dns.ns_lookup', FakeNs::down());
        $this->app->instance('dns.lookups', [FakeDns::down()]);
        $op->postJson('/api/domains', ['name' => 'dark.example'])->assertOk()->assertJsonPath('setup.dnsHost.link', 'error')
            ->assertJsonPath('setup.dnsHost.message', 'Nameserver lookup failed: SERVFAIL')->assertJsonPath('setup.provider.status', 'only_provider');
        $this->assertSame(4, DB::table('domains')->count());
    }

    public function test_roles_viewers_read_operators_change_admins_suspend_and_delete(): void
    {
        $id = $this->actingAsRole('operator')->postJson('/api/domains', ['name' => 'roles.example', 'autoSetup' => false])->json('id');

        $viewer = $this->actingAsRole('viewer');
        $viewer->getJson('/api/domains')->assertOk()->assertJsonPath('total', 1);
        $viewer->postJson('/api/domains', ['name' => 'no.example'])->assertStatus(403);
        $viewer->patchJson("/api/domains/$id", ['notes' => 'x'])->assertStatus(403);
        $viewer->postJson("/api/domains/$id/dns-check")->assertStatus(403);

        $op = $this->actingAsRole('operator');
        $op->patchJson("/api/domains/$id", ['status' => 'suspended'])->assertStatus(403)->assertJsonPath('message', 'Suspending a domain requires admin');
        $op->deleteJson("/api/domains/$id")->assertStatus(403)->assertJsonPath('message', 'Requires admin role');

        $admin = $this->actingAsRole('admin');
        $admin->patchJson("/api/domains/$id", ['status' => 'suspended'])->assertOk()->assertJsonPath('status', 'suspended');
        $admin->patchJson("/api/domains/$id", ['status' => 'active'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $this->actingAsRole('operator')->patchJson("/api/domains/$id", ['status' => 'pending'])->assertOk()->assertJsonPath('status', 'pending');
        $this->actingAsRole('admin')->deleteJson("/api/domains/$id")->assertOk()->assertExactJson(['ok' => true]);
        $this->assertSame(0, DB::table('domains')->count());
    }

    public function test_update_changes_only_what_was_sent(): void
    {
        $op = $this->actingAsRole('operator');
        $id = $op->postJson('/api/domains', ['name' => 'edit.example', 'registrar' => 'Namecheap', 'dkimSelector' => 'mi1', 'notes' => 'keep', 'autoSetup' => false])->json('id');
        $this->addMailbox($id, 'a@edit.example');
        $this->addMailbox($id, 'b@edit.example', 'failed', 'failed');
        $this->addMailbox($id, 'gone@edit.example', 'disabled', 'unknown');

        $op->patchJson("/api/domains/$id", ['providerId' => $this->providerId, 'mailboxCapacity' => 8, 'name' => 'renamed.example'])->assertOk()->assertJson([
            'name' => 'edit.example', 'provider_id' => $this->providerId, 'mailbox_capacity' => 8, 'registrar' => 'Namecheap', 'dkim_selector' => 'mi1', 'notes' => 'keep',
            'mailbox_count' => 2, 'active_mailbox_count' => 1,
        ]);
        $op->patchJson("/api/domains/$id", ['dkimSelector' => '', 'notes' => null, 'providerId' => null])->assertOk()
            ->assertJson(['dkim_selector' => null, 'notes' => null, 'provider_id' => null, 'registrar' => 'Namecheap', 'mailbox_capacity' => 8]);
        $op->patchJson("/api/domains/$id", ['mailboxCapacity' => 1])->assertStatus(400)
            ->assertJsonPath('message', 'Capacity cannot be lower than the 2 mailboxes already on this domain');
        $op->patchJson("/api/domains/$id", ['dkimSelector' => 'bad selector'])->assertStatus(400);
        $op->patchJson('/api/domains/'.Str::uuid(), ['notes' => 'x'])->assertStatus(404)->assertExactJson(['error' => 'not_found', 'message' => 'Domain not found']);

        // The health card counts sign-in results; a domain with mailbox records is not deleted.
        $op->getJson("/api/domains/$id/health")->assertOk()->assertExactJson([
            'name' => 'edit.example', 'status' => 'pending', 'readiness_score' => null, 'mx_status' => 'unknown', 'spf_status' => 'unknown',
            'dkim_status' => 'unknown', 'dmarc_status' => 'unknown', 'dns_checked_at' => null, 'mailboxes' => 3, 'auth_ok' => 1, 'auth_failed' => 1, 'unhealthy' => 1,
        ]);
        $this->actingAsRole('admin')->deleteJson("/api/domains/$id")->assertStatus(409)
            ->assertJsonPath('message', 'Domain has 3 mailbox record(s); disable them instead. Deleting inventory never touches the provider or DNS.');
    }

    public function test_list_filters_sorts_and_pages(): void
    {
        $op = $this->actingAsRole('operator');
        foreach (['alpha.example', 'beta.example', 'gamma.example'] as $i => $name) {
            $ids[$name] = $op->postJson('/api/domains', ['name' => $name, 'providerId' => $i === 0 ? $this->providerId : null, 'autoSetup' => false])->json('id');
        }
        DB::table('domains')->where('id', $ids['beta.example'])->update(['status' => 'active', 'readiness_score' => 90]);
        DB::table('domains')->where('id', $ids['gamma.example'])->update(['readiness_score' => 40]);
        $names = fn (string $query) => array_column($op->getJson("/api/domains?$query")->assertOk()->json('items'), 'name');

        $this->assertSame(['alpha.example', 'beta.example', 'gamma.example'], $names('sort=name&dir=asc'));
        $this->assertSame(['gamma.example', 'beta.example', 'alpha.example'], $names('sort=name&dir=desc'));
        // Domains never checked have no score: they come last in both directions.
        $this->assertSame(['gamma.example', 'beta.example', 'alpha.example'], $names('sort=readiness_score&dir=asc'));
        $this->assertSame(['beta.example', 'gamma.example', 'alpha.example'], $names('sort=readiness_score&dir=desc'));
        $this->assertSame(['beta.example'], $names('status=active'));
        $this->assertSame(['alpha.example'], $names("providerId={$this->providerId}"));
        $this->assertSame(['gamma.example'], $names('search=GAMM'));
        $op->getJson('/api/domains?sort=name&dir=asc&page=2&pageSize=2')->assertOk()
            ->assertJson(['total' => 3, 'page' => 2, 'pageSize' => 2])->assertJsonCount(1, 'items')->assertJsonPath('items.0.name', 'gamma.example');
        $op->getJson('/api/domains')->assertOk()->assertJson(['total' => 3, 'page' => 1, 'pageSize' => 50]);
        foreach (['pageSize=500', 'page=0', 'dir=up', 'status=great', 'providerId=nope'] as $bad) {
            $op->getJson("/api/domains?$bad")->assertStatus(400)->assertJsonPath('error', 'validation_error');
        }
    }

    public function test_a_domain_shows_its_fixed_sending_ips_in_pool_order(): void
    {
        $op = $this->actingAsRole('operator');
        $id = $op->postJson('/api/domains', ['name' => 'pool.example', 'providerId' => $this->providerId, 'autoSetup' => false])->json('id');
        foreach ([['192.0.2.2', 'ip2', null, 1], ['192.0.2.1', 'ip1', now(), 0]] as [$ip, $transport, $paused, $position]) {
            $ipId = (string) Str::uuid();
            DB::table('sending_ips')->insert(['id' => $ipId, 'org_id' => $this->orgId, 'ip' => $ip, 'provider_id' => $this->providerId, 'transport' => $transport, 'paused_at' => $paused]);
            DB::table('domain_sending_ips')->insert(['domain_id' => $id, 'sending_ip_id' => $ipId, 'position' => $position]);
        }
        $res = $op->getJson("/api/domains/$id")->assertOk()->assertJsonPath('sending_ip', '192.0.2.1, 192.0.2.2');
        $this->assertSame([['192.0.2.1', 'ip1', true], ['192.0.2.2', 'ip2', false]], array_map(fn ($s) => [$s['ip'], $s['transport'], $s['paused']], $res->json('sending_ips')));
        $op->getJson('/api/domains')->assertJsonPath('items.0.sending_ip', '192.0.2.1, 192.0.2.2');
    }

    public function test_dns_check_stores_the_report_and_moves_the_domain_to_active(): void
    {
        $op = $this->actingAsRole('operator');
        $id = $op->postJson('/api/domains', ['name' => 'healthy.example', 'providerId' => $this->providerId, 'autoSetup' => false])->json('id');
        $this->app->instance('dns.lookups', [FakeDns::healthy('healthy.example')]);

        $res = $op->postJson("/api/domains/$id/dns-check")->assertOk()->assertJson([
            'domain' => 'healthy.example', 'score' => 100, 'domainStatus' => 'active',
            'checks' => ['mx' => ['status' => 'pass', 'actual' => ['10 mx.test-provider.example']], 'spf' => ['status' => 'pass'], 'dkim' => ['status' => 'pass'], 'dmarc' => ['status' => 'pass']],
        ]);
        $this->assertStringContainsString('not a deliverability guarantee', $res->json('disclaimer'));

        $d = $op->getJson("/api/domains/$id")->assertOk()->assertJson([
            'status' => 'active', 'readiness_score' => 100, 'mx_status' => 'pass', 'spf_status' => 'pass', 'dkim_status' => 'pass', 'dmarc_status' => 'pass',
            'last_dns_run' => ['score' => 100, 'summary' => ['breakdown' => [['type' => 'mx', 'points' => 30]]]],
        ])->json();
        $this->assertNotNull($d['dns_checked_at']);
        $this->assertNotNull($d['dns_verified_at']);
        $this->assertSame(['dkim', 'dmarc', 'mx', 'spf'], array_column($d['dns_records'], 'record_type'));
        $this->assertSame(['v=spf1 include:_spf.test-provider.example ~all'], $d['dns_records'][3]['actual']);
        $this->assertSame([], $d['dns_records'][3]['issues']);
        $op->getJson("/api/domains/$id/health")->assertJsonPath('readiness_score', 100);

        // A second run replaces the four records and adds to the history.
        $op->postJson("/api/domains/$id/dns-check")->assertOk();
        $this->assertSame(4, DB::table('domain_dns_records')->count());
        $this->assertSame(2, DB::table('dns_check_runs')->count());
    }

    public function test_dns_check_reports_what_is_missing_and_resolver_trouble_is_pending(): void
    {
        $op = $this->actingAsRole('operator');
        $id = $op->postJson('/api/domains', ['name' => 'empty.example', 'providerId' => $this->providerId, 'autoSetup' => false])->json('id');

        // Nothing published at all.
        $op->postJson("/api/domains/$id/dns-check")->assertOk()->assertJson([
            'score' => 0, 'domainStatus' => 'configuring',
            'checks' => ['mx' => ['status' => 'fail', 'recommendation' => 'Create MX record(s): 10 mx.test-provider.example'], 'spf' => ['status' => 'fail'], 'dkim' => ['status' => 'fail'], 'dmarc' => ['status' => 'fail']],
        ]);
        $this->assertNull(DB::table('domains')->where('id', $id)->value('dns_verified_at'));

        // Resolvers unreachable: "pending", never "missing", and a domain that was active only drops to warning.
        DB::table('domains')->where('id', $id)->update(['status' => 'active']);
        $this->app->instance('dns.lookups', [FakeDns::down()]);
        $op->postJson("/api/domains/$id/dns-check")->assertOk()->assertJsonPath('checks.mx.status', 'pending')->assertJsonPath('domainStatus', 'warning');

        // A suspended domain stays suspended whatever DNS says.
        DB::table('domains')->where('id', $id)->update(['status' => 'suspended']);
        $this->app->instance('dns.lookups', [FakeDns::healthy('empty.example')]);
        $op->postJson("/api/domains/$id/dns-check")->assertOk()->assertJsonPath('score', 100)->assertJsonPath('domainStatus', 'suspended');
        $op->postJson('/api/domains/'.Str::uuid().'/dns-check')->assertStatus(404);
    }

    public function test_bulk_dns_check_queues_one_job_per_own_domain(): void
    {
        $op = $this->actingAsRole('operator');
        $a = $op->postJson('/api/domains', ['name' => 'a.example', 'autoSetup' => false])->json('id');
        $b = $op->postJson('/api/domains', ['name' => 'b.example', 'autoSetup' => false])->json('id');
        DB::table('organizations')->insert(['name' => 'Other org']);
        $foreign = (string) Str::uuid();
        DB::table('domains')->insert(['id' => $foreign, 'org_id' => DB::table('organizations')->where('name', 'Other org')->value('id'), 'name' => 'theirs.example']);

        Queue::fake();
        $op->postJson('/api/domains/dns-check', ['ids' => [$a, $b, $foreign, (string) Str::uuid()]])->assertOk()->assertExactJson(['queued' => 2]);
        Queue::assertPushed(CheckDomainDns::class, 2);
        Queue::assertPushed(CheckDomainDns::class, fn (CheckDomainDns $j) => $j->orgId === $this->orgId && in_array($j->domainId, [$a, $b], true));
        $op->postJson('/api/domains/dns-check', ['ids' => []])->assertStatus(400);
        $op->postJson('/api/domains/dns-check', ['ids' => ['not-a-uuid']])->assertStatus(400);

        // The job itself runs the check; a domain deleted meanwhile is skipped quietly.
        (new CheckDomainDns($this->orgId, $a))->handle();
        $this->assertSame('fail', DB::table('domains')->where('id', $a)->value('mx_status'));
        (new CheckDomainDns($this->orgId, (string) Str::uuid()))->handle();

        // Another organization's domain is invisible everywhere.
        $op->getJson("/api/domains/$foreign")->assertStatus(404);
        $op->postJson("/api/domains/$foreign/dns-check")->assertStatus(404);
        $op->getJson('/api/domains')->assertJsonPath('total', 2);
    }

    public function test_csv_import_reports_every_row(): void
    {
        $op = $this->actingAsRole('operator');
        $op->postJson('/api/domains', ['name' => 'existing.example', 'autoSetup' => false])->assertOk();
        $csv = "\u{FEFF}Domain, Registrar ,Provider,Mailbox Capacity,notes\n"
            ."new-one.example,Porkbun,test provider,,\"line one\nline two\"\n"
            ."\n"
            ."NEW-two.example,,,3,\n"
            ."new-one.example,,,,\n"
            ."existing.example,,,,\n"
            ."not a domain,,,,\n"
            ."p.example,,Nobody,,\n"
            ."c.example,,,many,\n";
        $res = $op->postJson('/api/domains/import', ['csv' => $csv])->assertOk()->assertJson([
            'summary' => ['total' => 7, 'created' => 2, 'duplicate' => 2, 'invalid' => 3], 'autoSetup' => ['ran' => 2, 'skipped' => 0],
        ]);
        $this->assertSame([
            // Row numbers count data rows (header = row 1); empty lines are skipped, as in the Node import.
            [2, 'created', null], [3, 'created', null], [4, 'duplicate', 'Duplicate within this file'], [5, 'duplicate', 'Already in inventory'],
            [6, 'invalid', 'Enter a bare domain such as example.com (no scheme, path, port, @ or wildcard)'],
            [7, 'invalid', 'Unknown provider "Nobody"'], [8, 'invalid', 'mailbox_capacity must be an integer 0-1000'],
        ], array_map(fn ($r) => [$r['row'], $r['result'], $r['message'] ?? null], $res->json('results')));

        $one = DB::table('domains')->where('name', 'new-one.example')->first();
        $this->assertSame([$this->providerId, 5, 'Porkbun', "line one\nline two"], [$one->provider_id, $one->mailbox_capacity, $one->registrar, $one->notes]);
        $two = DB::table('domains')->where('name', 'new-two.example')->first();
        // The automatic setup gave the row without a provider the only mail server; the capacity from the file is kept.
        $this->assertSame([$this->providerId, 3], [$two->provider_id, $two->mailbox_capacity]);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'domain.auto_setup')->count());
        $this->assertSame(2, json_decode(DB::table('audit_logs')->where('action', 'domain.import_csv')->value('metadata'), true)['created']);

        $op->postJson('/api/domains/import', ['csv' => "domain,notes\nbroken.example\n"])->assertStatus(400)->assertJsonPath('error', 'bad_request');
        $op->postJson('/api/domains/import', ['csv' => "domain\ndefault.example\n", 'providerId' => $this->providerId, 'autoSetup' => false])->assertOk()
            ->assertJsonPath('autoSetup', ['ran' => 0, 'skipped' => 1]);
        // More than 25 new domains: the automatic setup is left to "Detect & link all".
        $many = "domain\n".implode("\n", array_map(fn ($i) => "bulk-$i.example", range(1, 26)))."\n";
        $op->postJson('/api/domains/import', ['csv' => $many])->assertOk()->assertJsonPath('summary.created', 26)->assertJsonPath('autoSetup', ['ran' => 0, 'skipped' => 26]);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'domain.auto_setup')->count());
        $this->assertSame($this->providerId, DB::table('domains')->where('name', 'default.example')->value('provider_id'));
        $this->actingAsRole('viewer')->postJson('/api/domains/import', ['csv' => "domain\nx.example\n"])->assertStatus(403);
    }
}
