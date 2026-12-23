<?php

namespace Tests\Feature;

use App\Jobs\ProvisionMailbox;
use App\Providers\Mail\NotSupportedError;
use App\Services\Allocation;
use App\Services\Domains;
use App\Services\Mailboxes;
use App\Services\Providers;
use App\Services\ToolExport;
use App\Support\Actor;
use App\Support\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CoreTestSupport;
use Tests\TestCase;

/**
 * Port of apps/api/test/importScale.test.ts, maildosoSync.test.ts and the allocation part of scale.test.ts:
 * the Maildoso-sized CSV import, the read-only inventory sync and the bulk allocation planner.
 */
class CoreImportAndSyncTest extends TestCase
{
    use CoreTestSupport, RefreshDatabase;

    private const PASSWORD = 'Md-S3cret-pa55word!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCore();
    }

    // ---------------- Maildoso-sized import ----------------

    /** A synthetic file shaped like Maildoso's real export. Fake domains and passwords only. */
    private static function maildosoInstantlyFile(int $domains = 100, int $perDomain = 10): string
    {
        $lines = ['Email,First Name,Last Name,IMAP Username,IMAP Password,IMAP Host,IMAP Port,SMTP Username,SMTP Password,SMTP Host,SMTP Port,Daily Limit,Warmup Enabled,Warmup Limit,Warmup Increment'];
        for ($d = 0; $d < $domains; $d++) {
            for ($i = 0; $i < $perDomain; $i++) {
                $email = "user$i@scale-$d.example";
                $pw = "Fake-pw-$d-$i-xyz";
                $imap = 'imap'.(($d * $perDomain + $i) % 12).'.mail.example';
                $lines[] = "$email,First$i,Last$d,$email,$pw,$imap,993,$email,$pw,smtp.mail.example,587,30,FALSE,80,4";
            }
        }

        return implode("\n", $lines)."\n";
    }

    public function test_previews_and_imports_1000_mailboxes_on_100_new_domains_keeping_each_mailboxs_imap_host(): void
    {
        $a = $this->actor('owner');
        $p = Providers::create($a, ['name' => 'Maildoso', 'kind' => 'manual', 'config' => [], 'smtpHost' => 'smtp.mail.example', 'smtpPort' => 587, 'smtpSecurity' => 'starttls', 'defaultDailyLimit' => 30, 'maxMailboxesPerDomain' => 10]);
        $csv = self::maildosoInstantlyFile();
        $this->assertLessThan(5_000_000, strlen($csv));                    // the route's limit

        $t = microtime(true);
        $preview = Mailboxes::importMailboxesCsv($a, $csv, ['providerId' => $p['id'], 'createMissingDomains' => true, 'dryRun' => true]);
        $previewMs = (microtime(true) - $t) * 1000;
        $this->assertSame(1000, $preview['summary']['created']);
        $this->assertSame('instantly', $preview['columns']['layout']);
        $this->assertSame([0, 0, 0], [$this->rowCount('mailboxes'), $this->rowCount('domains'), $this->rowCount('credentials')]);

        $t = microtime(true);
        $res = Mailboxes::importMailboxesCsv($a, $csv, ['providerId' => $p['id'], 'createMissingDomains' => true]);
        $importMs = (microtime(true) - $t) * 1000;
        $this->assertCount(1000, $res['createdIds']);
        $this->assertSame([100, 1000], [$this->rowCount('domains'), $this->rowCount('credentials')]);
        $this->assertCount(12, DB::table('mailboxes')->distinct()->pluck('imap_host'));
        $distinct = DB::table('mailboxes')->distinct()->get(['daily_limit', 'smtp_security'])->map(fn ($r) => [(int) $r->daily_limit, $r->smtp_security])->all();
        $this->assertSame([[30, 'starttls']], $distinct);
        $one = DB::table('mailboxes')->where('email', 'user3@scale-7.example')->first();
        $this->assertSame(['First3', 'Last7', 'imap1.mail.example', 993, 'pending'], [$one->first_name, $one->last_name, $one->imap_host, (int) $one->imap_port, $one->status]);
        $this->assertSame('Fake-pw-7-3-xyz', Vault::fromConfig()->reveal($one->credential_id));
        // Nothing secret in the stored audit entry or the response.
        $this->assertStringNotContainsString('Fake-pw-', json_encode($res));
        $this->assertStringNotContainsString('Fake-pw-', json_encode(DB::table('audit_logs')->get()));

        // Re-running the same file is a no-op: everything is reported as already in the inventory.
        $again = Mailboxes::importMailboxesCsv($a, $csv, ['providerId' => $p['id'], 'createMissingDomains' => true, 'dryRun' => true]);
        $this->assertSame([0, 1000], [$again['summary']['created'], $again['summary']['duplicate']]);

        // Round trip: our Instantly file carries the same per-mailbox IMAP host back out (the export is another module).
        if (class_exists(ToolExport::class) && method_exists(ToolExport::class, 'exportToolCsv')) {
            $out = ToolExport::exportToolCsv($this->orgId, 'instantly', [], ['includePasswords' => true]);
            $this->assertSame(1000, $out['count']);
            $this->assertStringContainsString('user3@scale-7.example,First3,Last7,user3@scale-7.example,Fake-pw-7-3-xyz,imap1.mail.example,993', $out['csv']);
        }

        // Generous bounds: a real run on a dev laptop takes a few seconds each.
        fwrite(STDERR, sprintf("\n1,000-row import: preview %d ms, import %d ms\n", $previewMs, $importMs));
        $this->assertLessThan(60000, $previewMs);
        $this->assertLessThan(60000, $importMs);
    }

    public function test_reads_the_smartlead_layout_with_one_name_column(): void
    {
        $a = $this->actor('owner');
        $p = Providers::create($a, ['name' => 'Maildoso', 'kind' => 'manual', 'config' => [], 'smtpHost' => 'smtp.mail.example', 'smtpPort' => 587, 'smtpSecurity' => 'starttls']);
        $csv = "from_name,from_email,user_name,password,smtp_host,smtp_port,imap_host,imap_port,max_email_per_day,custom_tracking_url,bcc,signature,warmup_enabled,total_warmup_per_day,daily_rampup,reply_rate_percentage,client_id,different_reply_to_address,imap_user_name\n"
            ."Ana Maria Lee,ana@smart.example,ana@smart.example,Smart-pw-1,smtp.other.example,465,imap3.mail.example,993,40,,,,,,,,,,\n";
        $res = Mailboxes::importMailboxesCsv($a, $csv, ['providerId' => $p['id'], 'createMissingDomains' => true]);
        $this->assertSame('smartlead', $res['columns']['layout']);
        $this->assertSame(1, $res['summary']['created']);
        $m = DB::table('mailboxes')->first();
        $this->assertSame(['Ana', 'Maria Lee', 'smtp.other.example', 465, 'ssl', 'imap3.mail.example'], [$m->first_name, $m->last_name, $m->smtp_host, (int) $m->smtp_port, $m->smtp_security, $m->imap_host]);
        $this->assertSame(30, (int) $m->daily_limit);                      // the tool's own limit column is not ours
        $this->assertStringNotContainsString('Smart-pw-1', json_encode($res));
    }

    // ---------------- Maildoso inventory sync ----------------

    private static function acct(int $id, string $email, string $status, array $extra = []): array
    {
        return [
            'id' => $id, 'email_account' => $email, 'password' => self::PASSWORD, 'status' => $status, 'domain_id' => str_ends_with($email, 'alpha.example') ? 11 : 12,
            'first_name' => 'Ana', 'last_name' => 'Lee', 'smtp' => ['smtp_host' => 'smtp.maildoso.example', 'port' => 587], 'imap' => ['imap_host' => 'imap.maildoso.example', 'port' => 993], ...$extra,
        ];
    }

    /** @return array{0: Actor, 1: array<string, mixed>} */
    private function maildoso(): array
    {
        $accounts = [
            self::acct(1, 'ana@alpha.example', 'active'),
            self::acct(2, 'ben@alpha.example', 'active', ['first_name' => 'Ben', 'last_name' => null]),
            self::acct(3, 'cara@alpha.example', 'setup_processing'),
            self::acct(4, 'dan@beta.example', 'deletion_scheduled'),
            array_diff_key(self::acct(5, 'eve@beta.example', 'active'), ['password' => 1]),
            self::acct(6, 'old@beta.example', 'active', ['first_name' => 'Olga', 'last_name' => 'Old']),
        ];
        // Fake Maildoso REST API shaped like the OpenAPI spec. A sync must never write at the provider.
        Http::fake(function (HttpRequest $r) use ($accounts) {
            $this->assertSame('GET', $r->method());
            $this->assertSame('Bearer pat_test_0123456789', $r->header('Authorization')[0]);
            $path = parse_url($r->url(), PHP_URL_PATH);
            parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
            if ($path === '/v1/user/domains') {
                return Http::response([
                    ['id' => 11, 'domain_name' => 'alpha.example', 'domain_status' => 'active', 'accounts_limit' => 10, 'linked_accounts' => 3],
                    ['id' => 12, 'domain_name' => 'beta.example', 'domain_status' => 'active', 'accounts_limit' => 10, 'linked_accounts' => 2],
                ]);
            }
            if ($path === '/v1/user/accounts-lookup') {
                return Http::response(['items' => array_slice($accounts, (int) ($q['offset'] ?? 0), (int) ($q['limit'] ?? 100)), 'meta' => ['total' => count($accounts)]]);
            }

            return Http::response(['detail' => 'Not Found'], 404);
        });
        $a = $this->actor('owner');
        $p = Providers::create($a, ['name' => 'Maildoso', 'kind' => 'maildoso', 'config' => ['baseUrl' => 'https://api.maildoso.example'], 'maxMailboxesPerDomain' => 10]);
        Providers::setSecret($a, $p['id'], 'pat_test_0123456789');
        // One mailbox already in the inventory (e.g. from an earlier CSV import), without names.
        $d = Domains::create($a, ['name' => 'beta.example', 'providerId' => $p['id']]);
        DB::table('mailboxes')->insert(['id' => (string) Str::uuid(), 'org_id' => $this->orgId, 'domain_id' => $d['id'], 'provider_id' => $p['id'], 'email' => 'old@beta.example', 'local_part' => 'old', 'status' => 'active']);

        return [$a, $p];
    }

    private function counts(): array
    {
        return [$this->rowCount('mailboxes'), $this->rowCount('domains'), $this->rowCount('credentials')];
    }

    public function test_sync_previews_without_writing_anything_with_a_reason_for_every_skipped_account_and_no_passwords(): void
    {
        [$a, $p] = $this->maildoso();
        $before = $this->counts();
        $r = Providers::syncFromProvider($a, $p['id'], ['dryRun' => true]);
        $this->assertTrue($r['dryRun']);
        $this->assertSame(
            ['remoteDomains' => 2, 'remoteMailboxes' => 6, 'domainsCreated' => 1, 'domainsExisting' => 1, 'mailboxesCreated' => 2, 'mailboxesExisting' => 1, 'mailboxesSkipped' => 3, 'namesFilled' => 0],
            array_intersect_key($r, array_flip(['remoteDomains', 'remoteMailboxes', 'domainsCreated', 'domainsExisting', 'mailboxesCreated', 'mailboxesExisting', 'mailboxesSkipped', 'namesFilled'])),
        );
        $this->assertSame(['dryRun', 'remoteDomains', 'remoteMailboxes', 'domainsCreated', 'domainsExisting', 'mailboxesCreated', 'mailboxesExisting', 'mailboxesSkipped', 'namesFilled', 'mailboxes', 'domains', 'verifyBatch'], array_keys($r));
        $by = array_column($r['mailboxes'], null, 'email');
        $this->assertSame(['email' => 'ana@alpha.example', 'domain' => 'alpha.example', 'remoteStatus' => 'active', 'smtp' => 'smtp.maildoso.example:587', 'name' => 'Ana Lee', 'action' => 'create', 'reason' => null], $by['ana@alpha.example']);
        $this->assertSame(['skip', 'Not active at the provider (setup_processing)'], [$by['cara@alpha.example']['action'], $by['cara@alpha.example']['reason']]);
        $this->assertSame(['skip', 'Not active at the provider (deletion_scheduled)'], [$by['dan@beta.example']['action'], $by['dan@beta.example']['reason']]);
        $this->assertSame(['skip', 'The provider returned no password'], [$by['eve@beta.example']['action'], $by['eve@beta.example']['reason']]);
        $this->assertSame(['existing', 'Already in the inventory; left unchanged'], [$by['old@beta.example']['action'], $by['old@beta.example']['reason']]);
        $this->assertSame(['create', 'create', 'skip', 'skip', 'skip', 'existing'], array_column($r['mailboxes'], 'action'));
        $this->assertSame([['alpha.example', 'create', 2], ['beta.example', 'existing', 0]], array_map(fn ($d) => [$d['name'], $d['action'], $d['mailboxes']], $r['domains']));
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($r));
        $this->assertSame($before, $this->counts());
        $this->assertSame(0, $this->rowCount('audit_logs', ['action' => 'provider.sync']));
    }

    public function test_sync_imports_only_active_accounts_with_names_stores_passwords_encrypted_fills_missing_names_and_is_idempotent(): void
    {
        Queue::fake();
        [$a, $p] = $this->maildoso();
        $r = Providers::syncFromProvider($a, $p['id'], []);
        $this->assertSame([false, 2, 1, 3, 1, 1, null], [$r['dryRun'], $r['mailboxesCreated'], $r['mailboxesExisting'], $r['mailboxesSkipped'], $r['domainsCreated'], $r['namesFilled'], $r['verifyBatch']]);
        $rows = DB::table('mailboxes')->orderBy('email')->get()->all();
        $this->assertSame(['ana@alpha.example', 'ben@alpha.example', 'old@beta.example'], array_column($rows, 'email'));
        $ana = $rows[0];
        $this->assertSame(
            ['Ana', 'Lee', 'pending', 'smtp.maildoso.example', 587, 'starttls', 'ana@alpha.example', '1', 'imap.maildoso.example', 993],
            [$ana->first_name, $ana->last_name, $ana->status, $ana->smtp_host, (int) $ana->smtp_port, $ana->smtp_security, $ana->smtp_username, $ana->external_id, $ana->imap_host, (int) $ana->imap_port],
        );
        $this->assertSame(['Ben', null], [$rows[1]->first_name, $rows[1]->last_name]);
        $this->assertSame(['Olga', 'Old', 'active', null], [$rows[2]->first_name, $rows[2]->last_name, $rows[2]->status, $rows[2]->credential_id]);   // names filled, nothing else touched
        $this->assertSame(self::PASSWORD, Vault::fromConfig()->reveal($ana->credential_id));
        foreach (DB::table('credentials')->pluck('ciphertext') as $c) {
            $this->assertStringNotContainsString(self::PASSWORD, (string) $c);
        }
        $alpha = DB::table('domains')->where('name', 'alpha.example')->first();
        $this->assertSame([10, '11', 'Synced from Maildoso; remote status active'], [(int) $alpha->mailbox_capacity, $alpha->external_id, $alpha->notes]);
        $logs = DB::table('audit_logs')->where('action', 'provider.sync')->pluck('metadata');
        $this->assertCount(1, $logs);
        $this->assertStringNotContainsString(self::PASSWORD, $logs[0]);
        $this->assertSame(2, json_decode($logs[0], true)['mailboxesCreated']);
        $this->assertFalse(json_decode($logs[0], true)['includeNotActive']);
        $this->assertStringNotContainsString(self::PASSWORD, json_encode($r));

        $again = Providers::syncFromProvider($a, $p['id'], ['verify' => true]);
        $this->assertSame([0, 3, 0, 0, null], [$again['mailboxesCreated'], $again['mailboxesExisting'], $again['domainsCreated'], $again['namesFilled'], $again['verifyBatch']]);
        Queue::assertNothingPushed();
    }

    public function test_sync_includes_setup_pending_and_other_non_active_accounts_only_when_asked_and_can_queue_verification(): void
    {
        Queue::fake();
        [$a, $p] = $this->maildoso();
        $r = Providers::syncFromProvider($a, $p['id'], ['dryRun' => true, 'includeNotActive' => true]);
        $create = array_column(array_filter($r['mailboxes'], fn ($m) => $m['action'] === 'create'), 'email');
        sort($create);
        $this->assertSame(['ana@alpha.example', 'ben@alpha.example', 'cara@alpha.example', 'dan@beta.example'], $create);

        $done = Providers::syncFromProvider($a, $p['id'], ['verify' => true]);
        $this->assertSame(2, $done['verifyBatch']['queued']);
        $this->assertSame('Verify synced from Maildoso', DB::table('provisioning_batches')->value('label'));
        Queue::assertPushed(ProvisionMailbox::class, 2);
    }

    public function test_the_sync_route_is_owner_only_and_refuses_mail_servers_without_an_inventory(): void
    {
        [, $p] = $this->maildoso();
        $url = "/api/providers/{$p['id']}/sync";
        $this->postJson($url)->assertStatus(401);
        $this->actingAsRole('admin')->postJson($url, ['dryRun' => true])->assertStatus(403)->assertJsonPath('message', 'Requires owner role');
        $owner = $this->actingAsRole('owner');
        $res = $owner->postJson($url, ['dryRun' => true])->assertOk()->assertJsonPath('dryRun', true)->assertJsonPath('mailboxesCreated', 2)->assertJsonPath('verifyBatch', null);
        $this->assertStringNotContainsString(self::PASSWORD, $res->getContent());
        $this->assertSame(1, $this->rowCount('mailboxes'));
        $owner->postJson($url, ['dryRun' => 'yes'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $owner->postJson('/api/providers/'.Str::uuid().'/sync', ['dryRun' => true])->assertStatus(404);

        // No body at all = a real sync with the defaults.
        $owner->postJson($url)->assertOk()->assertJsonPath('dryRun', false)->assertJsonPath('mailboxesCreated', 2);
        $this->assertSame(3, $this->rowCount('mailboxes'));

        $manual = Providers::create($this->actor('owner'), ['name' => 'Hand made', 'kind' => 'manual', 'config' => []]);
        try {
            Providers::syncFromProvider($this->actor('owner'), $manual['id']);
            $this->fail('expected a refusal');
        } catch (NotSupportedError $e) {
            $this->assertSame('manual providers have no remote inventory to sync', $e->getMessage());
        }
        $owner->postJson("/api/providers/{$manual['id']}/sync", ['dryRun' => true])->assertStatus(422)
            ->assertExactJson(['error' => 'provider_error', 'message' => 'manual providers have no remote inventory to sync']);
    }

    // ---------------- Bulk allocation planner ----------------

    public function test_spreads_real_identities_evenly_over_ready_domains_with_free_capacity_and_skips_taken_addresses(): void
    {
        Queue::fake();
        $this->useFakeProvider();
        $a = $this->actor();
        $p = Providers::create($a, ['name' => 'Creatable', 'kind' => 'maildoso', 'config' => [], 'smtpHost' => 'smtp.x.example', 'smtpPort' => 587, 'smtpSecurity' => 'starttls', 'maxMailboxesPerDomain' => 4]);
        $manual = Providers::create($a, ['name' => 'Manual', 'kind' => 'manual', 'config' => []]);
        $ds = [];
        foreach (['a-one.example', 'b-two.example', 'c-three.example'] as $n) {
            $ds[] = Domains::create($a, ['name' => $n, 'providerId' => $p['id'], 'mailboxCapacity' => 4]);
        }
        Domains::create($a, ['name' => 'd-manual.example', 'providerId' => $manual['id']]);
        Domains::create($a, ['name' => 'e-dns-pending.example', 'providerId' => $p['id']]);
        DB::table('domains')->whereIn('id', array_column($ds, 'id'))->update(['status' => 'active']);
        // One existing mailbox: ana.lee is taken on a-one
        DB::table('mailboxes')->insert(['id' => (string) Str::uuid(), 'org_id' => $this->orgId, 'domain_id' => $ds[0]['id'], 'provider_id' => $p['id'], 'email' => 'ana.lee@a-one.example', 'local_part' => 'ana.lee', 'status' => 'active']);

        $people = array_map(fn ($n) => ['firstName' => explode(' ', $n)[0], 'lastName' => explode(' ', $n)[1]],
            ['Ana Lee', 'Bo Chen', 'Cy Diaz', 'Dee Ray', 'Eli Moss', 'Fay Kim', 'Gus Hill', 'Hal Ito', 'Ivy Ng', 'Jo Park', 'Kai Lund', 'Lu Wong']);
        $plan = Allocation::planAllocation($this->orgId, ['identities' => $people]);
        $this->assertSame(['requested' => 12, 'allocated' => 11, 'domainsUsed' => 3, 'unallocated' => 1, 'freeSlots' => 11], $plan['summary']);
        $sizes = array_map(fn ($x) => count($x['mailboxes']), $plan['allocation']);
        sort($sizes);
        $this->assertSame([3, 4, 4], $sizes);                              // a-one had 1 used → 3 free
        $aOne = collect($plan['allocation'])->firstWhere('domain', 'a-one.example');
        $this->assertNotContains('ana.lee', array_column($aOne['mailboxes'], 'localPart'));
        $this->assertSame(3, $aOne['freeBefore']);
        $excluded = array_column($plan['excluded'], 'reason', 'domain');
        ksort($excluded);
        $this->assertSame(['d-manual.example', 'e-dns-pending.example'], array_keys($excluded));
        $this->assertSame('DNS not ready (status pending)', $excluded['e-dns-pending.example']);
        $this->assertSame('No domain with free capacity where this address is still available', $plan['unallocated'][0]['reason']);
        $this->assertSame(0, $this->rowCount('provisioning_jobs'));

        $flast = Allocation::planAllocation($this->orgId, ['identities' => [$people[0]], 'pattern' => 'flast', 'maxPerDomain' => 1, 'domainIds' => [$ds[0]['id']]]);
        $this->assertSame([['localPart' => 'alee', 'firstName' => 'Ana', 'lastName' => 'Lee']], $flast['allocation'][0]['mailboxes']);
        $this->assertSame(1, $flast['summary']['freeSlots']);

        $applied = Allocation::applyAllocation($a, ['identities' => array_slice($people, 0, 6), 'label' => 'Wave 1']);
        $this->assertSame(6, array_sum(array_map(fn ($b) => $b['queued'] ?? 0, $applied['batches'])));
        $this->assertSame(6, $this->rowCount('mailboxes', ['status' => 'provisioning']));
        $this->assertStringStartsWith('Wave 1 · ', DB::table('provisioning_batches')->value('label'));
        Queue::assertPushed(ProvisionMailbox::class, 6);
    }

    public function test_the_allocation_routes_check_the_body_and_need_a_confirmation_to_apply(): void
    {
        Queue::fake();
        $this->useFakeProvider();
        $a = $this->actor();
        $p = Providers::create($a, ['name' => 'Creatable', 'kind' => 'maildoso', 'config' => [], 'smtpHost' => 'smtp.x.example', 'smtpPort' => 587, 'smtpSecurity' => 'starttls', 'maxMailboxesPerDomain' => 4]);
        $d = Domains::create($a, ['name' => 'a-one.example', 'providerId' => $p['id'], 'mailboxCapacity' => 4]);
        $body = ['identities' => [['firstName' => 'Ana', 'lastName' => 'Lee'], ['localPart' => 'sales']], 'includeNotReady' => true];
        $this->actingAsRole('viewer')->postJson('/api/provisioning/allocation/plan', $body)->assertStatus(403);
        $op = $this->actingAsRole('operator');

        $op->postJson('/api/provisioning/allocation/plan', ['identities' => $body['identities']])->assertOk()
            ->assertJsonPath('summary.allocated', 0)->assertJsonPath('excluded.0.reason', 'DNS not ready (status pending)')
            ->assertJsonPath('unallocated.0.reason', 'No eligible domains (see the excluded list for why)');
        $plan = $op->postJson('/api/provisioning/allocation/plan', $body)->assertOk()->assertJsonPath('summary.allocated', 2)->assertJsonPath('allocation.0.domainId', $d['id']);
        $this->assertSame(['allocation', 'unallocated', 'excluded', 'summary'], array_keys($plan->json()));
        $this->assertSame(['anna.lee' => false, 'ana.lee' => true, 'sales' => true], array_map(fn ($lp) => in_array($lp, array_column($plan->json('allocation.0.mailboxes'), 'localPart'), true), ['anna.lee' => 'anna.lee', 'ana.lee' => 'ana.lee', 'sales' => 'sales']));
        $this->assertSame(0, $this->rowCount('mailboxes'));

        foreach ([['identities' => []], ['identities' => 'Ana'], ['identities' => [['firstName' => str_repeat('a', 101)]]], ['pattern' => 'last.first'], ['maxPerDomain' => 0], ['maxPerDomain' => 1001], ['domainIds' => ['x']], ['includeNotReady' => 1], ['dailyLimit' => -1]] as $bad) {
            $op->postJson('/api/provisioning/allocation/plan', [...$body, ...$bad])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        }

        $op->postJson('/api/provisioning/allocation/apply', $body)->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/provisioning/allocation/apply', [...$body, 'confirm' => 'true'])->assertStatus(400);
        $this->assertSame(0, $this->rowCount('mailboxes'));
        $op->postJson('/api/provisioning/allocation/apply', [...$body, 'confirm' => true, 'label' => 'Wave 2', 'dailyLimit' => 15])->assertOk()
            ->assertJsonPath('batches.0.domain', 'a-one.example')->assertJsonPath('batches.0.queued', 2)->assertJsonPath('batches.0.rejected', 0)->assertJsonPath('summary.allocated', 2);
        $this->assertSame(2, $this->rowCount('mailboxes', ['daily_limit' => 15]));
        Queue::assertPushed(ProvisionMailbox::class, 2);
    }
}
