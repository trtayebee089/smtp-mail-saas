<?php

namespace Tests\Feature;

use App\Jobs\ProvisionMailbox;
use App\Jobs\TestMailbox;
use App\Providers\Mail\Registry;
use App\Support\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\Support\CoreTestSupport;
use Tests\Support\FakeMailServerAdapter;
use Tests\TestCase;

/** The /api/mailboxes routes: same paths, roles, JSON and rules as the Fastify routes. */
class MailboxesApiTest extends TestCase
{
    use CoreTestSupport, RefreshDatabase;

    private const SECRET = 'S3cret-mailbox-pass';

    private string $providerId;

    private string $domainId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCore();
        $this->providerId = (string) Str::uuid();
        DB::table('providers')->insert([
            'id' => $this->providerId, 'org_id' => $this->orgId, 'name' => 'Manual', 'kind' => 'manual', 'config' => '{}',
            'smtp_host' => 'smtp.reveal.example', 'smtp_port' => 587, 'smtp_security' => 'starttls', 'imap_host' => 'imap.reveal.example', 'imap_port' => 993,
            'expected_mx' => '["mx.test-provider.example"]', 'spf_include' => '_spf.test-provider.example', 'dkim_selectors' => '["default"]',
        ]);
        $this->domainId = (string) Str::uuid();
        DB::table('domains')->insert(['id' => $this->domainId, 'org_id' => $this->orgId, 'name' => 'reveal.example', 'provider_id' => $this->providerId, 'mailbox_capacity' => 10]);
    }

    private function mailbox(string $local = 'anna', string $status = 'active', ?string $password = self::SECRET): string
    {
        $id = (string) Str::uuid();
        DB::table('mailboxes')->insert([
            'id' => $id, 'org_id' => $this->orgId, 'domain_id' => $this->domainId, 'provider_id' => $this->providerId, 'email' => "$local@reveal.example",
            'local_part' => $local, 'status' => $status, 'smtp_host' => 'smtp.reveal.example', 'smtp_port' => 587, 'smtp_security' => 'starttls',
            'smtp_username' => "$local@reveal.example", 'sending_status' => $status === 'active' ? 'enabled' : 'not_ready',
            'credential_id' => $password === null ? null : Vault::fromConfig()->store($this->orgId, 'smtp_password', $password),
        ]);
        if ($password !== null) {
            $this->prober->users["$local@reveal.example"] = $password;
        }

        return $id;
    }

    public function test_reveals_one_mailbox_password_to_admins_only_audited_without_the_value(): void
    {
        $id = $this->mailbox();
        $url = "/api/mailboxes/$id/reveal-password";
        $this->postJson($url)->assertStatus(401);
        $this->actingAsRole('viewer')->postJson($url)->assertStatus(403)->assertJsonPath('message', 'Requires admin role');
        $this->actingAsRole('operator')->postJson($url)->assertStatus(403);
        $admin = $this->actingAsRole('admin');
        $admin->withHeader('X-CSRF-Token', '')->postJson($url)->assertStatus(403)->assertJsonPath('message', 'Missing or invalid CSRF token');

        $res = $this->actingAsRole('admin')->postJson($url)->assertOk()->assertExactJson(['password' => self::SECRET]);
        $this->assertStringContainsString('no-store', $res->headers->get('Cache-Control'));
        $logs = $this->actingAsRole('owner')->getJson('/api/audit-logs')->assertOk();
        $this->assertContains('mailbox.reveal_password', array_column($logs->json('items'), 'action'));
        $this->assertStringNotContainsString(self::SECRET, $logs->getContent());
        $this->assertStringNotContainsString(self::SECRET, json_encode(DB::table('audit_logs')->get()));

        $this->actingAsRole('admin')->postJson('/api/mailboxes/'.Str::uuid().'/reveal-password')->assertStatus(404)->assertJsonPath('error', 'not_found');
        $this->actingAsRole('admin')->postJson('/api/mailboxes/nope/reveal-password')->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $bare = $this->mailbox('nopass', 'pending', null);
        $this->actingAsRole('admin')->postJson("/api/mailboxes/$bare/reveal-password")->assertStatus(400)->assertJsonPath('message', 'No password is stored for this mailbox');
    }

    public function test_reveals_are_limited_to_60_an_hour(): void
    {
        $id = $this->mailbox();
        $admin = $this->actingAsRole('admin');
        for ($i = 0; $i < 60; $i++) {
            RateLimiter::hit('reveal-password:127.0.0.1', 3600);
        }
        $admin->postJson("/api/mailboxes/$id/reveal-password")->assertStatus(429)
            ->assertExactJson(['error' => 'request_error', 'message' => 'Rate limit exceeded, retry in 1 hour'])->assertHeader('Retry-After');
        $this->assertSame(0, DB::table('audit_logs')->where('action', 'mailbox.reveal_password')->count());
        RateLimiter::clear('reveal-password:127.0.0.1');
        $admin->postJson("/api/mailboxes/$id/reveal-password")->assertOk();
    }

    public function test_lists_filters_shows_and_exports_without_any_credential(): void
    {
        $anna = $this->mailbox('anna');
        $this->mailbox('bert', 'paused');
        $this->getJson('/api/mailboxes')->assertStatus(401);
        $viewer = $this->actingAsRole('viewer');

        $list = $viewer->getJson('/api/mailboxes')->assertOk()->assertJsonPath('total', 2)->assertJsonPath('page', 1)->assertJsonPath('pageSize', 50);
        $this->assertSame(['items', 'total', 'page', 'pageSize'], array_keys($list->json()));
        $item = collect($list->json('items'))->firstWhere('email', 'anna@reveal.example');
        $this->assertTrue($item['has_credential']);
        $this->assertSame(['reveal.example', 'Manual', 'manual'], [$item['domain_name'], $item['provider_name'], $item['provider_kind']]);
        $this->assertSame(587, $item['smtp_port']);

        $viewer->getJson('/api/mailboxes?status=paused')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.email', 'bert@reveal.example');
        $viewer->getJson('/api/mailboxes?search=ANN')->assertOk()->assertJsonPath('total', 1);
        $viewer->getJson('/api/mailboxes?sort=email&dir=asc&pageSize=1&page=2')->assertOk()->assertJsonPath('items.0.email', 'bert@reveal.example')->assertJsonPath('pageSize', 1);
        $viewer->getJson("/api/mailboxes?domainId={$this->domainId}&providerId={$this->providerId}&authStatus=unknown")->assertOk()->assertJsonPath('total', 2);
        foreach (['status=nope', 'pageSize=201', 'page=0', 'domainId=abc', 'dir=up', 'authStatus=maybe'] as $bad) {
            $viewer->getJson("/api/mailboxes?$bad")->assertStatus(400)->assertJsonPath('error', 'validation_error');
        }

        $show = $viewer->getJson("/api/mailboxes/$anna")->assertOk()->assertJsonPath('email', 'anna@reveal.example');
        $this->assertIsArray($show->json('tests'));
        $this->assertIsArray($show->json('jobs'));
        $viewer->getJson('/api/mailboxes/'.Str::uuid())->assertStatus(404);
        $viewer->getJson('/api/mailboxes/not-a-uuid')->assertStatus(400);

        $csv = $viewer->get('/api/mailboxes/export.csv?status=active')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="mailboxes-'.gmdate('Y-m-d').'.csv"');
        $this->assertStringContainsString('anna@reveal.example', $csv->getContent());
        $this->assertStringNotContainsString('bert@reveal.example', $csv->getContent());
        $audit = DB::table('audit_logs')->where('action', 'mailbox.export')->first();
        $this->assertSame(['filters' => ['status' => 'active']], json_decode($audit->metadata, true));
        $viewer->get('/api/mailboxes/export.csv')->assertOk();
        $this->assertSame('{"filters":{}}', str_replace(' ', '', DB::table('audit_logs')->where('action', 'mailbox.export')->orderByDesc('id')->value('metadata')));

        foreach ([$list->getContent(), $show->getContent(), $csv->getContent()] as $blob) {
            $this->assertStringNotContainsString(self::SECRET, $blob);
            $this->assertDoesNotMatchRegularExpression('/credential_id|ciphertext|password/i', $blob);
        }
        $viewer->getJson('/api/test-recipients')->assertOk()->assertExactJson(config('mailinfra.authorized_test_recipients'));
    }

    public function test_registers_an_existing_mailbox_and_queues_its_verification(): void
    {
        Queue::fake();
        $body = ['email' => 'New.Person@Reveal.example', 'providerId' => $this->providerId, 'firstName' => 'New', 'lastName' => 'Person', 'smtpPassword' => 'Registered-Pass-1'];
        $this->actingAsRole('viewer')->postJson('/api/mailboxes', $body)->assertStatus(403)->assertJsonPath('message', 'Requires operator role');
        $op = $this->actingAsRole('operator');

        $res = $op->postJson('/api/mailboxes', $body)->assertOk();
        $this->assertSame(['mailbox', 'verifyBatch'], array_keys($res->json()));
        $res->assertJsonPath('mailbox.email', 'new.person@reveal.example')->assertJsonPath('mailbox.status', 'pending')
            ->assertJsonPath('mailbox.smtp_host', 'smtp.reveal.example')->assertJsonPath('mailbox.smtp_port', 587)
            ->assertJsonPath('mailbox.imap_host', 'imap.reveal.example')->assertJsonPath('mailbox.has_credential', true)
            ->assertJsonPath('verifyBatch.queued', 1);
        $this->assertStringNotContainsString('Registered-Pass-1', $res->getContent());
        Queue::assertPushed(ProvisionMailbox::class, 1);
        $row = DB::table('mailboxes')->where('email', 'new.person@reveal.example')->first();
        $this->assertSame('Registered-Pass-1', Vault::fromConfig()->reveal($row->credential_id));
        $this->assertSame('Verify new.person@reveal.example', DB::table('provisioning_batches')->value('label'));
        $this->assertSame('verify', DB::table('provisioning_jobs')->value('mode'));
        $this->assertStringNotContainsString('Registered-Pass-1', json_encode(DB::table('audit_logs')->get()));

        $op->postJson('/api/mailboxes', $body)->assertStatus(409);
        $op->postJson('/api/mailboxes', [...$body, 'email' => 'second@reveal.example', 'verify' => false])->assertOk()->assertJsonPath('verifyBatch', null);
        Queue::assertPushed(ProvisionMailbox::class, 1);

        $op->postJson('/api/mailboxes', [...$body, 'email' => 'x@unknown-domain.example'])->assertStatus(400);
        $op->postJson('/api/mailboxes', [...$body, 'email' => 'postmaster@reveal.example'])->assertStatus(400);
        foreach ([['smtpPassword' => ''], ['smtpPort' => 70000], ['smtpPort' => '587'], ['smtpSecurity' => 'tls'], ['providerId' => 'abc'], ['dailyLimit' => 10001], ['verify' => 'yes'], ['firstName' => str_repeat('a', 101)]] as $bad) {
            $op->postJson('/api/mailboxes', [...$body, 'email' => 'third@reveal.example', ...$bad])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        }
        $op->postJson('/api/mailboxes', ['providerId' => $this->providerId])->assertStatus(400);
        $this->assertSame(2, $this->rowCount('mailboxes'));
    }

    public function test_imports_a_csv_with_a_preview_that_writes_nothing(): void
    {
        Queue::fake();
        $csv = "email,password,first_name\nimp1@reveal.example,Imported-Pass-1,Ima\nbad address,x,\nimp1@reveal.example,dup,\nzed@unknown-domain.example,Zed-Pass-11,Zed";
        $body = ['csv' => $csv, 'providerId' => $this->providerId];
        $this->actingAsRole('viewer')->postJson('/api/mailboxes/import', $body)->assertStatus(403);
        $op = $this->actingAsRole('operator');

        $preview = $op->postJson('/api/mailboxes/import', [...$body, 'dryRun' => true])->assertOk()
            ->assertJsonPath('dryRun', true)->assertJsonPath('verifyBatch', null)
            ->assertJsonPath('summary', ['total' => 4, 'created' => 1, 'duplicate' => 1, 'invalid' => 2]);
        $this->assertSame(['dryRun', 'columns', 'summary', 'results', 'verifyBatch'], array_keys($preview->json()));
        $this->assertSame(0, $this->rowCount('mailboxes') + $this->rowCount('credentials') + $this->rowCount('provisioning_jobs'));
        Queue::assertNothingPushed();

        $withDomains = $op->postJson('/api/mailboxes/import', [...$body, 'dryRun' => true, 'createMissingDomains' => true])->assertOk()->assertJsonPath('summary.created', 2);
        $this->assertSame(1, $this->rowCount('domains'));

        $res = $op->postJson('/api/mailboxes/import', $body)->assertOk()->assertJsonPath('dryRun', false)
            ->assertJsonPath('summary', ['total' => 4, 'created' => 1, 'duplicate' => 1, 'invalid' => 2])->assertJsonPath('verifyBatch.queued', 1);
        $this->assertSame('Verify CSV import', DB::table('provisioning_batches')->value('label'));
        $this->assertSame(1, $this->rowCount('mailboxes'));
        Queue::assertPushed(ProvisionMailbox::class, 1);
        foreach ([$preview, $withDomains, $res] as $r) {
            $this->assertStringNotContainsString('Imported-Pass-1', $r->getContent());
            $this->assertStringNotContainsString('Zed-Pass-11', $r->getContent());
            $this->assertArrayNotHasKey('createdIds', $r->json());
        }
        $this->assertStringNotContainsString('Imported-Pass-1', json_encode(DB::table('audit_logs')->get()));

        $op->postJson('/api/mailboxes/import', [...$body, 'csv' => "email,password\nimp2@reveal.example,Imported-Pass-2", 'verify' => false])->assertOk()->assertJsonPath('verifyBatch', null);
        $op->postJson('/api/mailboxes/import', ['csv' => '', 'providerId' => $this->providerId])->assertStatus(400);
        $op->postJson('/api/mailboxes/import', ['csv' => $csv])->assertStatus(400);
        $op->postJson('/api/mailboxes/import', [...$body, 'dryRun' => 'yes'])->assertStatus(400);
    }

    public function test_edits_a_mailbox_and_replaces_its_password(): void
    {
        $id = $this->mailbox();
        $this->actingAsRole('viewer')->patchJson("/api/mailboxes/$id", ['dailyLimit' => 5])->assertStatus(403);
        $op = $this->actingAsRole('operator');
        $op->patchJson("/api/mailboxes/$id", ['firstName' => 'Anna', 'lastName' => null, 'dailyLimit' => 12, 'imapHost' => 'imap.other.example', 'imapPort' => 993, 'externalId' => 'ext-1'])
            ->assertOk()->assertJsonPath('first_name', 'Anna')->assertJsonPath('daily_limit', 12)->assertJsonPath('imap_host', 'imap.other.example')->assertJsonPath('external_id', 'ext-1');
        // Changing where the mailbox signs in voids the last test result.
        DB::table('mailboxes')->where('id', $id)->update(['auth_status' => 'ok']);
        $op->patchJson("/api/mailboxes/$id", ['smtpHost' => 'smtp.new.example', 'smtpPort' => 465, 'smtpSecurity' => 'ssl'])->assertOk()
            ->assertJsonPath('smtp_host', 'smtp.new.example')->assertJsonPath('smtp_port', 465)->assertJsonPath('auth_status', 'unknown');
        $op->patchJson("/api/mailboxes/$id", ['smtpPort' => 587])->assertStatus(400);                 // 587 with ssl
        foreach ([['dailyLimit' => -1], ['dailyLimit' => null], ['smtpPort' => 0], ['smtpSecurity' => 'x'], ['smtpHost' => null], ['firstName' => 5]] as $bad) {
            $op->patchJson("/api/mailboxes/$id", $bad)->assertStatus(400)->assertJsonPath('error', 'validation_error');
        }
        $op->patchJson('/api/mailboxes/'.Str::uuid(), ['dailyLimit' => 5])->assertStatus(404);
        $this->assertContains('mailbox.update', DB::table('audit_logs')->pluck('action')->all());

        $op->putJson("/api/mailboxes/$id/password", ['password' => 'Brand-New-Pass-22'])->assertStatus(403)->assertJsonPath('message', 'Requires admin role');
        $admin = $this->actingAsRole('admin');
        $admin->putJson("/api/mailboxes/$id/password", ['password' => 'short'])->assertStatus(400);
        $admin->putJson("/api/mailboxes/$id/password", ['password' => 'Brand-New-Pass-22'])->assertOk()->assertExactJson(['ok' => true]);
        $row = DB::table('mailboxes')->where('id', $id)->first();
        $this->assertSame('Brand-New-Pass-22', Vault::fromConfig()->reveal($row->credential_id));
        $this->assertSame(1, $this->rowCount('credentials'));
        $this->assertStringNotContainsString('Brand-New-Pass-22', json_encode(DB::table('audit_logs')->get()));
        $this->assertContains('mailbox.credential_rotate', DB::table('audit_logs')->pluck('action')->all());
    }

    public function test_tests_a_mailbox_and_a_failed_test_closes_its_sending_gate(): void
    {
        $id = $this->mailbox();
        $this->actingAsRole('viewer')->postJson("/api/mailboxes/$id/test")->assertStatus(403);
        $op = $this->actingAsRole('operator');
        $res = $op->postJson("/api/mailboxes/$id/test")->assertOk()->assertJsonPath('auth', 'ok')->assertJsonPath('tls', 'starttls_ok')->assertJsonPath('messageAccepted', null);
        $this->assertSame(['connected', 'tls', 'tlsDetail', 'auth', 'messageAccepted', 'smtpResponse', 'error', 'stageFailed', 'durationMs', 'greeting', 'imap'], array_keys($res->json()));
        $res->assertJsonPath('imap', null);                                              // this mailbox has no IMAP host
        $call = $this->prober->calls[0];
        $this->assertSame(['smtp.reveal.example', 587, 'starttls', 'anna@reveal.example', self::SECRET], [$call['host'], $call['port'], $call['security'], $call['username'], $call['password']]);
        $this->assertArrayNotHasKey('send', array_filter($call, fn ($v) => $v !== null));
        $row = DB::table('mailboxes')->where('id', $id)->first();
        $this->assertSame(['ok', 'active', 'enabled'], [$row->auth_status, $row->status, $row->sending_status]);
        $this->assertNotNull($row->last_success_test_at);
        $this->assertSame('auth', DB::table('smtp_tests')->value('kind'));

        $this->prober->users['anna@reveal.example'] = 'changed-at-the-provider';
        $op->postJson("/api/mailboxes/$id/test")->assertOk()->assertJsonPath('auth', 'failed')->assertJsonPath('stageFailed', 'auth');
        $row = DB::table('mailboxes')->where('id', $id)->first();
        $this->assertSame(['failed', 'warning', 'not_ready'], [$row->auth_status, $row->status, $row->sending_status]);
        $this->assertStringContainsString('535', $row->last_error);
        $detail = $op->getJson("/api/mailboxes/$id")->assertOk();
        $this->assertCount(2, $detail->json('tests'));
        $this->assertStringNotContainsString(self::SECRET, $detail->getContent());

        $bare = $this->mailbox('nopass', 'pending', null);
        $op->postJson("/api/mailboxes/$bare/test")->assertStatus(400)->assertJsonPath('message', 'Mailbox has no stored credential');
        $this->assertCount(2, $this->prober->calls);
    }

    public function test_a_test_message_goes_only_to_an_authorised_recipient(): void
    {
        config(['mailinfra.authorized_test_recipients' => ['seed@test.example']]);
        $id = $this->mailbox();
        $this->actingAsRole('operator')->postJson("/api/mailboxes/$id/test-send", ['recipient' => 'seed@test.example'])->assertStatus(403)->assertJsonPath('message', 'Requires admin role');
        $admin = $this->actingAsRole('admin');
        $admin->postJson("/api/mailboxes/$id/test-send", ['recipient' => 'stranger@elsewhere.example'])->assertStatus(403)
            ->assertJsonPath('message', 'Recipient is not on AUTHORIZED_TEST_RECIPIENTS');
        $admin->postJson("/api/mailboxes/$id/test-send", ['recipient' => 'not an address'])->assertStatus(400);
        $this->assertCount(0, $this->prober->calls);

        $admin->postJson("/api/mailboxes/$id/test-send", ['recipient' => 'Seed@Test.example'])->assertOk()->assertJsonPath('auth', 'ok')->assertJsonPath('messageAccepted', true);
        $this->assertSame('seed@test.example', $this->prober->calls[0]['send']['to']);
        $this->assertSame('anna@reveal.example', $this->prober->calls[0]['send']['from']);
        $test = DB::table('smtp_tests')->first();
        $this->assertSame(['send', 1], [$test->kind, (int) $test->message_accepted]);
        $audit = DB::table('audit_logs')->where('action', 'mailbox.test_send')->first();
        $this->assertEquals(['recipient' => 'Seed@Test.example', 'accepted' => true], json_decode($audit->metadata, true));
        $admin->getJson('/api/test-recipients')->assertOk()->assertExactJson(['seed@test.example']);
    }

    public function test_bulk_actions_follow_the_roles_and_queue_tests_and_verification(): void
    {
        Queue::fake();
        $a = $this->mailbox('anna');
        $b = $this->mailbox('bert');
        $bare = $this->mailbox('nopass', 'pending', null);
        $this->actingAsRole('viewer')->postJson('/api/mailboxes/bulk', ['ids' => [$a], 'action' => 'pause'])->assertStatus(403);
        $op = $this->actingAsRole('operator');

        $op->postJson('/api/mailboxes/bulk', ['ids' => [$a, $b], 'action' => 'pause', 'reason' => 'holiday'])->assertOk();
        $this->assertSame(['paused', 'paused'], DB::table('mailboxes')->whereIn('id', [$a, $b])->pluck('status')->all());
        $op->postJson('/api/mailboxes/bulk', ['ids' => [$a, $b], 'action' => 'resume'])->assertOk();
        $this->assertSame(0, $this->rowCount('mailboxes', ['status' => 'paused']));

        $op->postJson('/api/mailboxes/bulk', ['ids' => [$a], 'action' => 'disable'])->assertStatus(403)->assertJsonPath('message', 'Disabling mailboxes requires admin');
        $this->actingAsRole('admin')->postJson('/api/mailboxes/bulk', ['ids' => [$a], 'action' => 'disable'])->assertOk();
        $this->assertSame('disabled', DB::table('mailboxes')->where('id', $a)->value('status'));

        $op = $this->actingAsRole('operator');
        $op->postJson('/api/mailboxes/bulk', ['ids' => [$a, $b, $bare], 'action' => 'test'])->assertOk()->assertExactJson(['queued' => 2]);
        Queue::assertPushedOn(TestMailbox::QUEUE, TestMailbox::class);
        Queue::assertPushed(TestMailbox::class, 2);
        $this->assertSame(['queued' => 2], json_decode(DB::table('audit_logs')->where('action', 'mailbox.bulk_test')->value('metadata'), true));

        $op->postJson('/api/mailboxes/bulk', ['ids' => [$b], 'action' => 'verify'])->assertOk()->assertJsonPath('queued', 1);
        Queue::assertPushed(ProvisionMailbox::class, 1);
        $op->postJson("/api/mailboxes/$b/retry")->assertStatus(409);                     // its job is still live

        foreach ([['ids' => [], 'action' => 'pause'], ['ids' => ['x'], 'action' => 'pause'], ['ids' => [$a], 'action' => 'delete'], ['action' => 'pause'], ['ids' => [$a], 'action' => 'pause', 'reason' => str_repeat('r', 501)]] as $bad) {
            $op->postJson('/api/mailboxes/bulk', $bad)->assertStatus(400)->assertJsonPath('error', 'validation_error');
        }
    }

    public function test_a_queued_test_runs_the_same_check_as_the_button(): void
    {
        $a = $this->mailbox('anna');
        $this->prober->users['anna@reveal.example'] = 'wrong-now';
        $this->actingAsRole('operator')->postJson('/api/mailboxes/bulk', ['ids' => [$a], 'action' => 'test'])->assertOk()->assertExactJson(['queued' => 1]);
        $row = DB::table('mailboxes')->where('id', $a)->first();                          // the test queue runs inline here
        $this->assertSame(['failed', 'warning'], [$row->auth_status, $row->status]);
        $this->assertSame(1, $this->rowCount('smtp_tests'));
    }

    public function test_provisioning_routes_create_show_retry_and_cancel(): void
    {
        Queue::fake();
        $this->useFakeProvider();
        $pid = (string) Str::uuid();
        DB::table('providers')->insert(['id' => $pid, 'org_id' => $this->orgId, 'name' => 'Creatable', 'kind' => 'maildoso', 'config' => '{}',
            'smtp_host' => 'smtp.x.example', 'smtp_port' => 587, 'smtp_security' => 'starttls', 'max_mailboxes_per_domain' => 5]);
        $did = (string) Str::uuid();
        DB::table('domains')->insert(['id' => $did, 'org_id' => $this->orgId, 'name' => 'create.example', 'provider_id' => $pid, 'mailbox_capacity' => 5]);
        $body = ['domainId' => $did, 'label' => 'Wave 1', 'dailyLimit' => 20, 'mailboxes' => [['localPart' => 'anna', 'firstName' => 'Anna', 'lastName' => 'Lee'], ['localPart' => 'bad part'], ['localPart' => 'abuse']]];
        $this->actingAsRole('viewer')->postJson('/api/provisioning/batches', $body)->assertStatus(403);
        $op = $this->actingAsRole('operator');

        $res = $op->postJson('/api/provisioning/batches', $body)->assertOk()->assertJsonPath('queued', 1);
        $this->assertSame(['batchId', 'queued', 'rejected'], array_keys($res->json()));
        $this->assertCount(2, $res->json('rejected'));
        $batchId = $res->json('batchId');
        $this->assertSame(20, (int) DB::table('mailboxes')->where('email', 'anna@create.example')->value('daily_limit'));
        $this->assertStringNotContainsString('password', strtolower($res->getContent()));

        foreach ([['domainId' => 'x'], ['mailboxes' => []], ['mailboxes' => [['firstName' => 'No local']]], ['mailboxes' => [['localPart' => str_repeat('a', 65)]]], ['dailyLimit' => 10001], ['label' => str_repeat('l', 201)], ['mailboxes' => 'anna']] as $bad) {
            $op->postJson('/api/provisioning/batches', [...$body, ...$bad])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        }
        $op->postJson('/api/provisioning/batches', [...$body, 'domainId' => $this->domainId, 'mailboxes' => [['localPart' => 'x']]])->assertStatus(409)
            ->assertJsonPath('error', 'conflict');                                         // a manual mail server cannot create

        $viewer = $this->actingAsRole('viewer');
        $viewer->getJson('/api/provisioning/batches')->assertOk()->assertJsonCount(1)->assertJsonPath('0.id', $batchId)->assertJsonPath('0.label', 'Wave 1')->assertJsonPath('0.queued', 1)->assertJsonPath('0.mode', 'create');
        $show = $viewer->getJson("/api/provisioning/batches/$batchId")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('jobs.0.email', 'anna@create.example')->assertJsonPath('jobs.0.status', 'queued');
        $viewer->getJson('/api/provisioning/batches/'.Str::uuid())->assertStatus(404);
        $jobId = $show->json('jobs.0.id');

        $viewer->postJson("/api/provisioning/jobs/$jobId/cancel")->assertStatus(403);
        $op = $this->actingAsRole('operator');
        $op->postJson("/api/provisioning/jobs/$jobId/retry")->assertStatus(409);
        $op->postJson("/api/provisioning/jobs/$jobId/cancel")->assertOk();
        $this->assertSame('cancelled', DB::table('provisioning_jobs')->where('id', $jobId)->value('status'));
        $op->postJson("/api/provisioning/jobs/$jobId/retry")->assertOk()->assertJsonPath('generation', 2);
        $op->postJson("/api/provisioning/jobs/$jobId/cancel")->assertOk();
        $mailboxId = DB::table('mailboxes')->where('email', 'anna@create.example')->value('id');
        $op->postJson("/api/mailboxes/$mailboxId/retry")->assertOk()->assertJsonPath('generation', 3);
        $op->postJson('/api/provisioning/jobs/'.Str::uuid().'/retry')->assertStatus(404);
        Queue::assertPushed(ProvisionMailbox::class, 3);
    }

    public function test_capacity_reports_measured_numbers_only(): void
    {
        $this->mailbox('anna');
        $this->mailbox('gone', 'disabled');
        $this->getJson('/api/capacity')->assertStatus(401);
        $res = $this->actingAsRole('viewer')->getJson('/api/capacity')->assertOk();
        $this->assertSame(['totals', 'providers', 'fullDomains', 'throughput', 'queues', 'settings', 'resources', 'recommendations'], array_keys($res->json()));
        $res->assertJsonPath('totals', ['mailboxes' => 1, 'capacity' => 10, 'domains' => 1, 'available' => 9])
            ->assertJsonPath('providers.0.name', 'Manual')->assertJsonPath('providers.0.mailboxes', 1)->assertJsonPath('providers.0.active', 1)
            ->assertJsonPath('providers.0.domains', 1)->assertJsonPath('providers.0.domain_capacity', 10)->assertJsonPath('providers.0.daily_send_capacity', 30)
            ->assertJsonPath('fullDomains', [])
            ->assertJsonPath('throughput', ['finished_1h' => 0, 'finished_24h' => 0, 'avg_job_seconds' => null, 'backlog' => 0])
            ->assertJsonPath('settings', ['concurrency' => (int) config('mailinfra.provisioning.concurrency'), 'ratePerMinute' => (int) config('mailinfra.provisioning.rate_per_minute')])
            ->assertJsonPath('recommendations', ['No capacity pressure detected from current measurements.']);
        $this->assertMatchesRegularExpression('/^\d+ (bytes|kB|MB|GB)$/', $res->json('resources.database.size'));
        $this->assertGreaterThanOrEqual(1, $res->json('resources.database.connections'));

        DB::table('domains')->where('id', $this->domainId)->update(['mailbox_capacity' => 1]);
        $jobId = (string) Str::uuid();
        $batch = (string) Str::uuid();
        DB::table('provisioning_batches')->insert(['id' => $batch, 'org_id' => $this->orgId, 'mode' => 'verify', 'total' => 1]);
        DB::table('provisioning_jobs')->insert(['id' => $jobId, 'org_id' => $this->orgId, 'batch_id' => $batch, 'mailbox_id' => DB::table('mailboxes')->where('local_part', 'anna')->value('id'), 'mode' => 'verify', 'status' => 'queued']);
        $this->actingAsRole('viewer')->getJson('/api/capacity')->assertOk()
            ->assertJsonPath('totals.available', 0)->assertJsonPath('fullDomains', [['name' => 'reveal.example', 'mailbox_capacity' => 1, 'used' => 1]])
            ->assertJsonPath('throughput.backlog', 1)
            ->assertJsonPath('recommendations', [
                'Only 0 mailbox slots left across all domains. Add domains before the next batch.',
                'Backlog of 1 jobs with no completions in the last hour. Check that the worker is running.',
            ]);
    }

    // ---------------- IMAP sign-in test ----------------

    public function test_the_test_also_checks_the_imap_sign_in_and_never_changes_the_sending_state(): void
    {
        $id = $this->mailbox();
        DB::table('mailboxes')->where('id', $id)->update(['imap_host' => 'imap.reveal.example', 'imap_port' => 993]);
        $this->imapProber->users['anna@reveal.example'] = self::SECRET;
        $op = $this->actingAsRole('operator');

        $res = $op->postJson("/api/mailboxes/$id/test")->assertOk()->assertJsonPath('auth', 'ok');
        $this->assertSame(['connected', 'tls', 'auth', 'stageFailed', 'error', 'durationMs'], array_keys($res->json('imap')));
        $res->assertJsonPath('imap.connected', true)->assertJsonPath('imap.tls', 'implicit')->assertJsonPath('imap.auth', 'ok')->assertJsonPath('imap.stageFailed', null)->assertJsonPath('imap.error', null);
        $call = $this->imapProber->calls[0];
        $this->assertSame(['imap.reveal.example', 993, 'anna@reveal.example', self::SECRET, false], [$call['host'], $call['port'], $call['username'], $call['password'], $call['requireTls']]);
        $row = DB::table('mailboxes')->where('id', $id)->first();
        $this->assertSame(['ok', null], [$row->imap_status, $row->last_imap_error]);
        $this->assertNotNull($row->last_imap_test_at);

        // IMAP fails, SMTP is fine: the mailbox stays active and may send; only the IMAP fields say so.
        $this->imapProber->users['anna@reveal.example'] = 'changed';
        $op->postJson("/api/mailboxes/$id/test")->assertOk()->assertJsonPath('auth', 'ok')->assertJsonPath('imap.auth', 'failed')->assertJsonPath('imap.stageFailed', 'auth');
        $row = DB::table('mailboxes')->where('id', $id)->first();
        $this->assertSame(['failed', 'ok', 'active', 'enabled', null], [$row->imap_status, $row->auth_status, $row->status, $row->sending_status, $row->last_error]);
        $this->assertStringContainsString('Sign-in failed', $row->last_imap_error);
        $show = $op->getJson("/api/mailboxes/$id")->assertOk()->assertJsonPath('imap_status', 'failed')->assertJsonPath('forward_to', null);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT[\d:.]+Z$/', $show->json('last_imap_test_at'));
        $this->assertStringContainsString('Sign-in failed', $show->json('last_imap_error'));
        $this->assertStringNotContainsString(self::SECRET, $show->getContent());

        // The check itself breaks: the SMTP test still answers.
        $this->imapProber->explode = true;
        $op->postJson("/api/mailboxes/$id/test")->assertOk()->assertJsonPath('auth', 'ok')->assertJsonPath('imap.auth', 'not_attempted')->assertJsonPath('imap.stageFailed', 'connect');
        $this->assertSame('IMAP client blew up', DB::table('mailboxes')->where('id', $id)->value('last_imap_error'));
        $this->assertSame('failed', DB::table('mailboxes')->where('id', $id)->value('imap_status'));
        $this->imapProber->explode = false;

        // No IMAP host: nothing is attempted and nothing is claimed.
        $before = DB::table('mailboxes')->where('id', $id)->value('last_imap_test_at');
        DB::table('mailboxes')->where('id', $id)->update(['imap_host' => null]);
        $calls = count($this->imapProber->calls);
        $op->postJson("/api/mailboxes/$id/test")->assertOk()->assertJsonPath('imap', null);
        $this->assertCount($calls, $this->imapProber->calls);
        $row = DB::table('mailboxes')->where('id', $id)->first();
        $this->assertSame(['unknown', null, $before], [$row->imap_status, $row->last_imap_error, $row->last_imap_test_at]);
    }

    public function test_a_queued_test_stores_the_imap_result_too(): void
    {
        $a = $this->mailbox('anna');
        DB::table('mailboxes')->where('id', $a)->update(['imap_host' => 'imap.reveal.example', 'imap_port' => 143]);
        $this->imapProber->users['anna@reveal.example'] = self::SECRET;
        $op = $this->actingAsRole('operator');
        $op->postJson('/api/mailboxes/bulk', ['ids' => [$a], 'action' => 'test'])->assertOk();
        $this->assertSame(['ok', 'ok'], (array) array_values((array) DB::table('mailboxes')->where('id', $a)->first(['auth_status', 'imap_status'])));
        $this->imapProber->explode = true;
        $op->postJson('/api/mailboxes/bulk', ['ids' => [$a], 'action' => 'test'])->assertOk();
        $row = DB::table('mailboxes')->where('id', $a)->first();
        $this->assertSame(['ok', 'active', 'failed'], [$row->auth_status, $row->status, $row->imap_status]);
    }

    // ---------------- Our own mail server: sending counts and forwarding ----------------

    /** @return array{string, string} a mail server of our own (answered by the fake) and a domain on it */
    private function ownServer(): array
    {
        FakeMailServerAdapter::reset();
        $this->restores[] = Registry::override('dovecot_sql', fn () => new FakeMailServerAdapter);
        $pid = (string) Str::uuid();
        DB::table('providers')->insert(['id' => $pid, 'org_id' => $this->orgId, 'name' => 'Own', 'kind' => 'dovecot_sql', 'config' => '{}',
            'smtp_host' => 'mail.own.example', 'smtp_port' => 587, 'smtp_security' => 'starttls']);
        $did = (string) Str::uuid();
        DB::table('domains')->insert(['id' => $did, 'org_id' => $this->orgId, 'name' => 'own.example', 'provider_id' => $pid, 'mailbox_capacity' => 10]);

        return [$pid, $did];
    }

    /** @param array{string, string} $own */
    private function ownMailbox(array $own, string $local, int $limit = 30): string
    {
        $id = (string) Str::uuid();
        DB::table('mailboxes')->insert(['id' => $id, 'org_id' => $this->orgId, 'domain_id' => $own[1], 'provider_id' => $own[0], 'email' => "$local@own.example",
            'local_part' => $local, 'status' => 'active', 'sending_status' => 'enabled', 'daily_limit' => $limit]);

        return $id;
    }

    private static function day(int $ago): string
    {
        return gmdate('Y-m-d', time() - $ago * 86400);
    }

    public function test_volume_of_one_mailbox_is_the_mail_servers_count_per_day_with_zeros_filled(): void
    {
        $own = $this->ownServer();
        $a = $this->ownMailbox($own, 'a', 5);
        $manual = $this->mailbox('anna');
        FakeMailServerAdapter::$counters = [
            ['email' => 'a@own.example', 'day' => self::day(0), 'sent' => 5], ['email' => 'a@own.example', 'day' => self::day(1), 'sent' => 3],
            ['email' => 'a@own.example', 'day' => self::day(40), 'sent' => 9], ['email' => 'b@own.example', 'day' => self::day(0), 'sent' => 7],
        ];
        $this->getJson("/api/mailboxes/$a/volume")->assertStatus(401);
        $viewer = $this->actingAsRole('viewer');

        $res = $viewer->getJson("/api/mailboxes/$a/volume")->assertOk()->assertJsonPath('available', true)->assertJsonPath('reason', null)->assertJsonPath('dailyLimit', 5);
        $this->assertSame(['available', 'reason', 'dailyLimit', 'days'], array_keys($res->json()));
        $days = $res->json('days');
        $this->assertCount(14, $days);
        $this->assertSame(['day' => self::day(13), 'sent' => 0], $days[0]);
        $this->assertSame([['day' => self::day(1), 'sent' => 3], ['day' => self::day(0), 'sent' => 5]], array_slice($days, 12));
        $this->assertSame([[['a@own.example'], 14]], FakeMailServerAdapter::$historyCalls);
        $this->assertCount(3, $viewer->getJson("/api/mailboxes/$a/volume?days=3")->assertOk()->json('days'));
        $this->assertSame(17, array_sum(array_column($viewer->getJson("/api/mailboxes/$a/volume?days=90")->assertOk()->json('days'), 'sent')));
        foreach (['days=0', 'days=91', 'days=x'] as $bad) {
            $viewer->getJson("/api/mailboxes/$a/volume?$bad")->assertStatus(400)->assertJsonPath('error', 'validation_error');
        }
        $viewer->getJson('/api/mailboxes/'.Str::uuid().'/volume')->assertStatus(404);

        // Another mail server cannot report counts, and an unreachable one is said to be unreachable: never zeros.
        $viewer->getJson("/api/mailboxes/$manual/volume")->assertOk()
            ->assertExactJson(['available' => false, 'reason' => 'Sending counts are not available for this mailbox.', 'dailyLimit' => 30, 'days' => []]);
        FakeMailServerAdapter::$down = true;
        $viewer->getJson("/api/mailboxes/$a/volume")->assertOk()
            ->assertExactJson(['available' => false, 'reason' => 'The mail server could not be reached.', 'dailyLimit' => 5, 'days' => []]);
    }

    public function test_volume_table_lists_a_page_of_mailboxes_with_one_mail_server_query(): void
    {
        $own = $this->ownServer();
        $a = $this->ownMailbox($own, 'a', 5);
        $this->ownMailbox($own, 'b');
        $this->mailbox('anna');
        FakeMailServerAdapter::$counters = [
            ['email' => 'a@own.example', 'day' => self::day(0), 'sent' => 5], ['email' => 'a@own.example', 'day' => self::day(1), 'sent' => 3],
            ['email' => 'a@own.example', 'day' => self::day(10), 'sent' => 2],
        ];
        $this->getJson('/api/volume')->assertStatus(401);
        $viewer = $this->actingAsRole('viewer');

        $res = $viewer->getJson('/api/volume')->assertOk()->assertJsonPath('total', 3)->assertJsonPath('page', 1)->assertJsonPath('pageSize', 50);
        $this->assertSame(['days', 'items', 'total', 'page', 'pageSize'], array_keys($res->json()));
        $this->assertSame(array_map(self::day(...), [6, 5, 4, 3, 2, 1, 0]), $res->json('days'));
        $this->assertSame(['a@own.example', 'anna@reveal.example', 'b@own.example'], array_column($res->json('items'), 'email'));
        $this->assertSame(['id' => $a, 'email' => 'a@own.example', 'domain_name' => 'own.example', 'daily_limit' => 5, 'available' => true, 'counts' => [0, 0, 0, 0, 0, 3, 5], 'total' => 8], $res->json('items.0'));
        $res->assertJsonPath('items.1.available', false)->assertJsonPath('items.1.counts', null)->assertJsonPath('items.1.total', null)
            ->assertJsonPath('items.2.counts', [0, 0, 0, 0, 0, 0, 0])->assertJsonPath('items.2.total', 0);
        $this->assertSame([[['a@own.example', 'b@own.example'], 7]], FakeMailServerAdapter::$historyCalls);

        $viewer->getJson('/api/volume?days=14')->assertOk()->assertJsonPath('items.0.total', 10)->assertJsonCount(14, 'days');
        $viewer->getJson('/api/volume?days=30&search=OWN')->assertOk()->assertJsonPath('total', 2)->assertJsonCount(30, 'items.0.counts');
        $viewer->getJson("/api/volume?domainId={$this->domainId}")->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.email', 'anna@reveal.example');
        $viewer->getJson('/api/volume?pageSize=1&page=3')->assertOk()->assertJsonPath('total', 3)->assertJsonPath('items.0.email', 'b@own.example')->assertJsonCount(1, 'items');
        foreach (['days=5', 'days=90', 'pageSize=201', 'page=0', 'domainId=abc'] as $bad) {
            $viewer->getJson("/api/volume?$bad")->assertStatus(400)->assertJsonPath('error', 'validation_error');
        }

        FakeMailServerAdapter::$down = true;
        $down = $viewer->getJson('/api/volume')->assertOk();
        $this->assertSame([false, false, false], array_column($down->json('items'), 'available'));
        $this->assertSame([null, null, null], array_column($down->json('items'), 'counts'));
    }

    public function test_forwarding_is_written_to_the_mail_server_first_and_audited(): void
    {
        $own = $this->ownServer();
        $a = $this->ownMailbox($own, 'a');
        $b = $this->ownMailbox($own, 'b');
        $manual = $this->mailbox('anna');
        $url = "/api/mailboxes/$a/forwarding";
        $this->actingAsRole('operator')->putJson($url, ['forwardTo' => 'boss@elsewhere.example'])->assertStatus(403)->assertJsonPath('message', 'Requires admin role');
        $admin = $this->actingAsRole('admin');

        $admin->putJson($url, ['forwardTo' => ' Boss@Elsewhere.example '])->assertOk()->assertJsonPath('id', $a)->assertJsonPath('forward_to', 'boss@elsewhere.example')->assertJsonPath('email', 'a@own.example');
        $this->assertSame([['a@own.example', 'boss@elsewhere.example']], FakeMailServerAdapter::$forwards);
        $audit = DB::table('audit_logs')->where('action', 'mailbox.forwarding_set')->first();
        $this->assertSame([$a, ['forwardTo' => 'boss@elsewhere.example']], [$audit->target_id, json_decode($audit->metadata, true)]);
        $this->actingAsRole('viewer')->getJson('/api/mailboxes?search=a@own')->assertOk()->assertJsonPath('items.0.forward_to', 'boss@elsewhere.example')->assertJsonPath('items.0.imap_status', 'unknown');

        $admin = $this->actingAsRole('admin');
        foreach ([['forwardTo' => 'not an address'], ['forwardTo' => 'a..b@y.example'], ['forwardTo' => 'x@y.example, z@y.example'], ['forwardTo' => str_repeat('a', 250).'@y.example'], ['forwardTo' => 'A@Own.example'], ['forwardTo' => 7], []] as $bad) {
            $admin->putJson($url, $bad)->assertStatus(400);
        }
        $admin->putJson($url, ['forwardTo' => 'a@own.example'])->assertStatus(400)->assertJsonPath('error', 'bad_request')->assertJsonPath('message', 'A mailbox cannot forward to its own address.');
        // No chains: b may not forward to a, because a forwards its own mail.
        $admin->putJson("/api/mailboxes/$b/forwarding", ['forwardTo' => 'a@own.example'])->assertStatus(400)->assertJsonPath('message', 'That mailbox forwards its own mail. Choose an address that does not forward.');
        $admin->putJson("/api/mailboxes/$manual/forwarding", ['forwardTo' => 'boss@elsewhere.example'])->assertStatus(400)->assertJsonPath('message', 'Forwarding is not available for this mailbox.');
        $admin->putJson('/api/mailboxes/'.Str::uuid().'/forwarding', ['forwardTo' => null])->assertStatus(404);
        $this->assertCount(1, FakeMailServerAdapter::$forwards);

        // The mail server cannot be written: nothing is saved.
        FakeMailServerAdapter::$down = true;
        $admin->putJson($url, ['forwardTo' => null])->assertStatus(502)->assertJsonPath('error', 'provider_error');
        $this->assertSame('boss@elsewhere.example', DB::table('mailboxes')->where('id', $a)->value('forward_to'));
        FakeMailServerAdapter::$down = false;
        // An alias somebody wrote by hand on the mail server is left alone.
        FakeMailServerAdapter::$handWritten = ['b@own.example'];
        $admin->putJson("/api/mailboxes/$b/forwarding", ['forwardTo' => 'boss@elsewhere.example'])->assertStatus(422);
        $this->assertNull(DB::table('mailboxes')->where('id', $b)->value('forward_to'));

        $admin->putJson($url, ['forwardTo' => '  '])->assertOk()->assertJsonPath('forward_to', null);       // empty = off, like null
        $this->assertSame(['a@own.example', null], FakeMailServerAdapter::$forwards[1]);
        $this->assertSame(1, $this->rowCount('audit_logs', ['action' => 'mailbox.forwarding_cleared', 'target_id' => $a]));
        $this->assertSame(1, $this->rowCount('audit_logs', ['action' => 'mailbox.forwarding_set']));
        $csv = $admin->get('/api/mailboxes/export.csv')->assertOk()->getContent();
        $this->assertStringEndsWith(',forward_to,imap_status', trim(strtok($csv, "\n")));
    }

    public function test_bulk_forwarding_handles_each_mailbox_on_its_own(): void
    {
        $own = $this->ownServer();
        $a = $this->ownMailbox($own, 'a');
        $b = $this->ownMailbox($own, 'b');
        $c = $this->ownMailbox($own, 'c');
        $manual = $this->mailbox('anna');
        $gone = (string) Str::uuid();
        FakeMailServerAdapter::$handWritten = ['c@own.example'];
        $body = ['ids' => [$a, $b, $c, $manual, $gone, $a], 'forwardTo' => 'Boss@Elsewhere.example'];
        $this->actingAsRole('operator')->postJson('/api/mailboxes/forwarding', $body)->assertStatus(403);
        $admin = $this->actingAsRole('admin');

        $res = $admin->postJson('/api/mailboxes/forwarding', $body)->assertOk()->assertJsonPath('updated', 2);
        $this->assertSame(['updated', 'failed'], array_keys($res->json()));
        $this->assertSame([
            ['id' => $c, 'email' => 'c@own.example', 'error' => 'The mail server already has its own forwarding rule for this address. It was not changed.'],
            ['id' => $manual, 'email' => 'anna@reveal.example', 'error' => 'Forwarding is not available for this mailbox.'],
            ['id' => $gone, 'email' => '', 'error' => 'Mailbox not found'],
        ], $res->json('failed'));
        $this->assertSame(['boss@elsewhere.example', 'boss@elsewhere.example', null], DB::table('mailboxes')->whereIn('id', [$a, $b, $c])->orderBy('email')->pluck('forward_to')->all());
        $this->assertSame(2, $this->rowCount('audit_logs', ['action' => 'mailbox.forwarding_set']));

        // One of the selected mailboxes is the target itself: only that one is refused.
        $res = $admin->postJson('/api/mailboxes/forwarding', ['ids' => [$a, $b], 'forwardTo' => 'b@own.example'])->assertOk();
        $this->assertSame([0, 'That mailbox forwards its own mail. Choose an address that does not forward.', 'A mailbox cannot forward to its own address.'],
            [$res->json('updated'), $res->json('failed.0.error'), $res->json('failed.1.error')]);

        $admin->postJson('/api/mailboxes/forwarding', ['ids' => [$a, $b], 'forwardTo' => null])->assertOk()->assertExactJson(['updated' => 2, 'failed' => []]);
        $this->assertSame(0, DB::table('mailboxes')->whereNotNull('forward_to')->count());
        $this->assertSame(2, $this->rowCount('audit_logs', ['action' => 'mailbox.forwarding_cleared']));

        foreach ([['ids' => [], 'forwardTo' => null], ['ids' => ['x'], 'forwardTo' => null], ['ids' => [$a]], ['forwardTo' => null], ['ids' => array_fill(0, 501, $a), 'forwardTo' => null]] as $bad) {
            $admin->postJson('/api/mailboxes/forwarding', $bad)->assertStatus(400)->assertJsonPath('error', 'validation_error');
        }
        $admin->postJson('/api/mailboxes/forwarding', ['ids' => [$a], 'forwardTo' => 'nope'])->assertStatus(400)->assertJsonPath('message', 'Enter a valid email address to forward to.');
    }
}
