<?php

namespace Tests\Feature;

use App\Jobs\WorkerHeartbeat;
use App\Services\Analytics;
use App\Services\Audit;
use App\Services\Readiness;
use App\Services\SendingIps;
use App\Support\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\InsightsFixtures;
use Tests\TestCase;

/** Dashboard numbers, capacity report, activity log and the two key commands. */
class InsightsDashboardTest extends TestCase
{
    use InsightsFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        $this->makeOrg();
    }

    public function test_an_empty_dashboard_reports_zeros_and_nulls_never_invented_figures(): void
    {
        $this->getJson('/api/dashboard')->assertStatus(401);
        $res = $this->actingAsRole('viewer')->getJson('/api/dashboard')->assertOk();
        $res->assertExactJson([
            'range' => $res->json('range'),
            'inventory' => [
                'domains' => ['total' => 0, 'active' => 0, 'unhealthy' => 0, 'never_checked' => 0, 'avg_readiness' => null, 'auth' => [
                    'mx' => ['pass' => 0, 'warn' => 0, 'fail' => 0, 'other' => 0], 'spf' => ['pass' => 0, 'warn' => 0, 'fail' => 0, 'other' => 0],
                    'dkim' => ['pass' => 0, 'warn' => 0, 'fail' => 0, 'other' => 0], 'dmarc' => ['pass' => 0, 'warn' => 0, 'fail' => 0, 'other' => 0]]],
                'mailboxes' => ['total' => 0, 'active' => 0, 'failed' => 0, 'warning' => 0, 'awaiting' => 0, 'paused' => 0, 'disabled' => 0, 'auth_ok' => 0, 'auth_failed' => 0],
            ],
            'smtp' => ['total' => 0, 'connected' => 0, 'tls_ok' => 0, 'auth_attempted' => 0, 'auth_ok' => 0, 'sends' => 0, 'sends_accepted' => 0, 'avg_ms' => null,
                'connectRate' => null, 'tlsRate' => null, 'authSuccessRate' => null, 'byDay' => [],
                'note' => 'SMTP connectivity and authentication only. Not delivery, not inbox placement.'],
            'provisioning' => ['succeeded' => 0, 'failed' => 0, 'in_flight' => 0, 'successRate' => null],
            'sending' => ['hasData' => false, 'sent' => 0, 'accepted' => 0, 'delivered' => 0, 'hard_bounces' => 0, 'soft_bounces' => 0, 'complaints' => 0, 'unsubscribes' => 0,
                'rejected' => 0, 'deferred' => 0, 'hardBounceRate' => null, 'complaintRate' => null, 'volumeByDomain' => [], 'volumeByMailbox' => [],
                'note' => '"Accepted" means the SMTP server accepted the message; it is not proof of delivery.'],
            'errors' => [],
            'pausedSendingIps' => [],
        ]);
        $from = strtotime($res->json('range.from'));
        $to = strtotime($res->json('range.to'));
        $this->assertSame(30 * 86400, $to - $from);
        $this->assertEqualsWithDelta(time() + 60, $to, 5);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $res->json('range.to'));

        $this->getJson('/api/dashboard?domainId=nope')->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $this->getJson('/api/dashboard?mailboxStatus=asleep')->assertStatus(400);
        $this->getJson('/api/dashboard?from=not-a-date')->assertStatus(400);
    }

    public function test_dashboard_counts_real_rows_within_the_range_and_filters(): void
    {
        $p = $this->makeProvider('Existing');
        $p2 = $this->makeProvider('Other');
        $d = $this->makeDomain('ramp.example', $p, ['status' => 'active', 'readiness_score' => 90, 'mx_status' => 'pass', 'spf_status' => 'warn', 'dkim_status' => 'fail', 'dmarc_status' => 'unknown', 'dns_checked_at' => now()]);
        $d2 = $this->makeDomain('two.example', $p2, ['status' => 'warning', 'readiness_score' => 61]);
        $a = $this->makeMailbox('a@ramp.example', $d, $p, ['status' => 'active', 'auth_status' => 'ok']);
        $b = $this->makeMailbox('b@ramp.example', $d, $p, ['status' => 'failed', 'auth_status' => 'failed']);
        $this->makeMailbox('c@two.example', $d2, $p2, ['status' => 'pending']);

        $test = fn (string $mb, array $o) => DB::table('smtp_tests')->insert(['mailbox_id' => $mb, 'kind' => 'auth', 'duration_ms' => 100, ...$o]);
        $test($a, ['connected' => true, 'tls' => 'starttls_ok', 'auth' => 'ok', 'duration_ms' => 120]);
        $test($a, ['connected' => true, 'tls' => 'starttls_ok', 'auth' => 'ok', 'kind' => 'send', 'message_accepted' => true, 'duration_ms' => 81]);
        $test($b, ['connected' => true, 'tls' => 'failed', 'auth' => 'failed', 'error' => '535 bad login', 'stage_failed' => 'auth']);
        $test($b, ['connected' => false, 'error' => 'old one', 'created_at' => now()->subDays(40)]);

        $batch = (string) Str::uuid();
        DB::table('provisioning_batches')->insert(['id' => $batch, 'org_id' => $this->orgId, 'mode' => 'create', 'label' => 'Batch', 'total' => 2]);
        foreach ([[$a, 'succeeded', null], [$b, 'failed', 'Provider refused']] as [$mb, $status, $err]) {
            DB::table('provisioning_jobs')->insert(['id' => (string) Str::uuid(), 'org_id' => $this->orgId, 'batch_id' => $batch, 'mailbox_id' => $mb, 'status' => $status, 'last_error' => $err, 'step' => $err ? 'create' : null, 'mode' => 'create']);
        }
        $ev = fn (string $type, int $n, ?string $mb = null) => DB::table('email_events')->insert(array_fill(0, $n, ['org_id' => $this->orgId, 'mailbox_id' => $mb ?? $a, 'domain_id' => $d, 'type' => $type, 'source' => 'smtp_session']));
        $ev('accepted', 8);
        $ev('accepted', 1, $b);
        $ev('hard_bounce', 3);
        $ev('complaint', 1);
        $ev('rejected', 1);

        $res = $this->actingAsRole('admin')->getJson('/api/dashboard')->assertOk();
        $res->assertJsonPath('inventory.mailboxes', ['total' => 3, 'active' => 1, 'failed' => 1, 'warning' => 0, 'awaiting' => 1, 'paused' => 0, 'disabled' => 0, 'auth_ok' => 1, 'auth_failed' => 1])
            ->assertJsonPath('inventory.domains.total', 2)->assertJsonPath('inventory.domains.active', 1)->assertJsonPath('inventory.domains.unhealthy', 1)
            ->assertJsonPath('inventory.domains.never_checked', 1)->assertJsonPath('inventory.domains.avg_readiness', 76)
            ->assertJsonPath('inventory.domains.auth.mx', ['pass' => 1, 'warn' => 0, 'fail' => 0, 'other' => 1])
            ->assertJsonPath('inventory.domains.auth.dkim.fail', 1)
            ->assertJsonPath('smtp.total', 3)->assertJsonPath('smtp.connected', 3)->assertJsonPath('smtp.tls_ok', 2)->assertJsonPath('smtp.auth_attempted', 3)
            ->assertJsonPath('smtp.auth_ok', 2)->assertJsonPath('smtp.sends', 1)->assertJsonPath('smtp.sends_accepted', 1)->assertJsonPath('smtp.avg_ms', 100)
            ->assertJsonPath('smtp.connectRate', 100)->assertJsonPath('smtp.tlsRate', 66.67)->assertJsonPath('smtp.authSuccessRate', 66.67)
            ->assertJsonPath('smtp.byDay', [['day' => gmdate('Y-m-d'), 'ok' => 2, 'failed' => 1]])
            ->assertJsonPath('provisioning', ['succeeded' => 1, 'failed' => 1, 'in_flight' => 0, 'successRate' => 50])
            ->assertJsonPath('sending.hasData', true)->assertJsonPath('sending.sent', 10)->assertJsonPath('sending.accepted', 9)
            ->assertJsonPath('sending.hard_bounces', 3)->assertJsonPath('sending.hardBounceRate', 33.33)->assertJsonPath('sending.complaintRate', 11.11)
            ->assertJsonPath('sending.volumeByDomain', [['domain' => 'ramp.example', 'accepted' => 9]])
            ->assertJsonPath('sending.volumeByMailbox', [['email' => 'a@ramp.example', 'accepted' => 8], ['email' => 'b@ramp.example', 'accepted' => 1]])
            ->assertJsonCount(2, 'errors')->assertJsonPath('pausedSendingIps', []);
        $this->assertStringContainsString('"connectRate":100,', $res->getContent());             // a whole number, as before
        $errors = collect($res->json('errors'))->keyBy('source');
        $this->assertSame(['source' => 'smtp_test', 'subject' => 'b@ramp.example', 'message' => '535 bad login', 'detail' => 'auth'], array_diff_key($errors['smtp_test'], ['at' => 1]));
        $this->assertSame(['source' => 'provisioning', 'subject' => 'b@ramp.example', 'message' => 'Provider refused', 'detail' => 'create'], array_diff_key($errors['provisioning'], ['at' => 1]));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $errors['smtp_test']['at']);

        // Filters narrow every block; a wider range brings the old test back.
        $this->getJson("/api/dashboard?providerId=$p2")->assertOk()->assertJsonPath('inventory.mailboxes.total', 1)->assertJsonPath('inventory.domains.total', 1)
            ->assertJsonPath('smtp.total', 0)->assertJsonPath('sending.hasData', false);
        $this->getJson('/api/dashboard?mailboxStatus=failed')->assertJsonPath('inventory.mailboxes.total', 1)->assertJsonPath('smtp.total', 1)->assertJsonPath('smtp.authSuccessRate', 0);
        $this->getJson("/api/dashboard?domainId=$d2")->assertJsonPath('sending.accepted', 0)->assertJsonPath('inventory.mailboxes.total', 1);
        $this->getJson('/api/dashboard?from='.urlencode(now()->subDays(60)->toIso8601String()))->assertJsonPath('smtp.total', 4);
        $this->getJson('/api/dashboard?to='.urlencode(now()->subDays(35)->toIso8601String()))->assertJsonPath('smtp.total', 1)->assertJsonPath('sending.sent', 0);
    }

    public function test_paused_sending_ips_are_shown_to_the_owner_only(): void
    {
        if (! class_exists(SendingIps::class)) {
            $this->markTestSkipped('waits for the mailops module');
        }
        $p = $this->makeProvider('Own', 'dovecot_sql');
        DB::table('sending_ips')->insert(['id' => (string) Str::uuid(), 'org_id' => $this->orgId, 'ip' => '203.0.113.9', 'provider_id' => $p, 'transport' => 'out1', 'paused_at' => now(), 'paused_reason' => 'Listed on zen']);
        $this->actingAsRole('admin')->getJson('/api/dashboard')->assertOk()->assertJsonPath('pausedSendingIps', []);
        $this->actingAsRole('owner')->getJson('/api/dashboard')->assertOk()
            ->assertJsonPath('pausedSendingIps', [['ip' => '203.0.113.9', 'paused_reason' => 'Listed on zen', 'domains' => 0]]);
    }

    public function test_capacity_report_measures_inventory_and_reports_queue_counts_honestly(): void
    {
        $viewer = $this->actingAsRole('viewer');
        $viewer->getJson('/api/capacity')->assertOk()->assertJsonPath('totals', ['mailboxes' => 0, 'capacity' => 0, 'domains' => 0, 'available' => 0])
            ->assertJsonPath('recommendations', ['No domains in inventory yet. Import domains first.']);

        $p = $this->makeProvider('Existing', 'manual', ['max_mailboxes_per_domain' => 2]);
        $d = $this->makeDomain('full.example', $p, ['mailbox_capacity' => 2]);
        $this->makeMailbox('a@full.example', $d, $p, ['status' => 'active', 'daily_limit' => 25]);
        $this->makeMailbox('b@full.example', $d, $p, ['status' => 'pending']);
        $this->makeMailbox('gone@full.example', $d, $p, ['status' => 'disabled']);

        $res = $viewer->getJson('/api/capacity')->assertOk();
        $res->assertJsonPath('totals', ['mailboxes' => 2, 'capacity' => 2, 'domains' => 1, 'available' => 0])
            ->assertJsonPath('providers.0.name', 'Existing')->assertJsonPath('providers.0.enabled', true)->assertJsonPath('providers.0.domains', 1)
            ->assertJsonPath('providers.0.domain_capacity', 2)->assertJsonPath('providers.0.mailboxes', 2)->assertJsonPath('providers.0.active', 1)->assertJsonPath('providers.0.daily_send_capacity', 25)
            ->assertJsonPath('fullDomains', [['name' => 'full.example', 'mailbox_capacity' => 2, 'used' => 2]])
            ->assertJsonPath('throughput', ['finished_1h' => 0, 'finished_24h' => 0, 'avg_job_seconds' => null, 'backlog' => 0])
            ->assertJsonPath('settings', ['concurrency' => config('mailinfra.provisioning.concurrency'), 'ratePerMinute' => config('mailinfra.provisioning.rate_per_minute')])
            ->assertJsonPath('resources.redisMemory', null)
            ->assertJsonPath('recommendations', ['Only 0 mailbox slots left across all domains. Add domains before the next batch.']);
        $this->assertSame([...Analytics::QUEUE_NAMES, 'default'], array_keys($res->json('queues')));
        // The sync test queue holds nothing; finished and prioritised jobs have no source in Laravel, so they are null.
        $q = $res->json('queues.provisioning');
        $this->assertSame(['waiting' => 0, 'active' => 0, 'delayed' => 0, 'completed' => null, 'prioritized' => null], array_diff_key($q, ['failed' => 1]));
        $this->assertArrayHasKey('failed', $q);
        $this->assertMatchesRegularExpression('/^\d+ (bytes|kB|MB|GB|TB)$/', $res->json('resources.database.size'));
        $this->assertGreaterThanOrEqual(1, $res->json('resources.database.connections'));
        $this->assertGreaterThan(0, $res->json('resources.apiProcess.rssMb'));
    }

    public function test_the_activity_log_is_paged_filtered_scoped_and_holds_no_secret(): void
    {
        $actor = $this->ownerActor();
        Audit::log($actor, 'provider.secret_set', ['type' => 'provider', 'id' => 'p1'], ['rotated' => false, 'secret' => 'pat_super_secret_value', 'nested' => ['apiKey' => 'k']]);
        Audit::log($actor, 'domain.create', ['type' => 'domain', 'id' => 'd1'], ['name' => 'a.example']);
        Audit::log($actor, 'domain.delete', ['type' => 'domain', 'id' => 'd1']);
        DB::table('organizations')->insert(['name' => 'Other org']);
        DB::table('audit_logs')->insert(['org_id' => DB::table('organizations')->where('name', 'Other org')->value('id'), 'actor_label' => 'them@other', 'action' => 'domain.create', 'metadata' => '{}']);

        $this->getJson('/api/audit-logs')->assertStatus(401);
        $viewer = $this->actingAsRole('viewer');                     // signing in adds an auth.login entry
        $all = $viewer->getJson('/api/audit-logs')->assertOk()->assertJsonPath('total', 4)->assertJsonPath('page', 1)->assertJsonPath('pageSize', 50);
        $this->assertSame(['auth.login', 'domain.delete', 'domain.create', 'provider.secret_set'], array_column($all->json('items'), 'action'));
        $this->assertStringNotContainsString('pat_super_secret_value', $all->getContent());
        $this->assertStringNotContainsString('them@other', $all->getContent());
        $item = $all->json('items.3');
        $this->assertSame(['id', 'actor_label', 'action', 'target_type', 'target_id', 'metadata', 'ip', 'created_at'], array_keys($item));
        $this->assertIsString($item['id']);
        $this->assertEquals(['rotated' => false, 'secret' => '[redacted]', 'nested' => ['apiKey' => '[redacted]']], $item['metadata']);
        $this->assertSame(['provider', 'p1', 'owner@example.com'], [$item['target_type'], $item['target_id'], $item['actor_label']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $item['created_at']);
        $this->assertStringContainsString('"metadata":{}', $all->getContent());                 // an empty object, never []

        $viewer->getJson('/api/audit-logs?action=domain.')->assertJsonPath('total', 2)->assertJsonCount(2, 'items');
        $viewer->getJson('/api/audit-logs?actor=VIEWER')->assertJsonPath('total', 1)->assertJsonPath('items.0.action', 'auth.login');
        $viewer->getJson('/api/audit-logs?pageSize=1&page=2')->assertJsonPath('total', 4)->assertJsonCount(1, 'items')->assertJsonPath('items.0.action', 'domain.delete')->assertJsonPath('pageSize', 1);
        $viewer->getJson('/api/audit-logs?pageSize=500')->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $viewer->getJson('/api/audit-logs?page=0')->assertStatus(400);
    }

    public function test_keys_generate_prints_a_usable_key_entry(): void
    {
        $this->artisan('keys:generate', ['version' => 'v9'])->expectsOutputToContain('v9:')->assertExitCode(0);
        Artisan::call('keys:generate');
        $line = trim(Artisan::output());
        $this->assertMatchesRegularExpression('/^v\d{10}:[A-Za-z0-9+\/]{43}=$/', $line);
        $this->assertCount(1, Vault::parseKeyRing($line, explode(':', $line)[0]));
    }

    public function test_keys_rotate_re_encrypts_every_credential_with_the_active_key(): void
    {
        $id1 = Vault::fromConfig()->store($this->orgId, 'smtp_password', 'first-secret');
        $id2 = Vault::fromConfig()->store($this->orgId, 'tool_api_key', 'second-secret');
        $this->artisan('keys:rotate')->expectsOutput('Re-encrypted 0 credential(s) with the active key.')->assertExitCode(0);

        $old = config('mailinfra.credential_keys');
        config(['mailinfra.credential_keys' => $old.',v2:'.base64_encode(str_repeat('k', 32)), 'mailinfra.credential_active_key' => 'v2']);
        $this->artisan('keys:rotate')->expectsOutput('Re-encrypted 2 credential(s) with the active key.')->assertExitCode(0);
        $this->assertSame(['v2'], DB::table('credentials')->distinct()->pluck('key_version')->all());
        $this->assertSame('first-secret', Vault::fromConfig()->reveal($id1));
        $this->assertSame('second-secret', Vault::fromConfig()->reveal($id2));

        // The old key is gone but a row still needs it: the command fails and changes nothing.
        DB::table('credentials')->where('id', $id1)->update(['key_version' => 'v1']);
        config(['mailinfra.credential_keys' => 'v2:'.base64_encode(str_repeat('k', 32))]);
        $this->artisan('keys:rotate')->expectsOutputToContain('Credential key version v1 is not loaded')->assertExitCode(1);
        $this->assertSame('v1', DB::table('credentials')->where('id', $id1)->value('key_version'));
    }

    public function test_the_worker_heartbeat_job_records_when_a_worker_ran(): void
    {
        $this->assertSame(0, Readiness::sendWorkers());
        WorkerHeartbeat::dispatch();                                // the sync test queue runs it at once
        $this->assertSame(1, Readiness::sendWorkers());
        $this->travel(6)->minutes();
        $this->assertSame(0, Readiness::sendWorkers());
    }
}
