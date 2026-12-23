<?php

namespace Tests\Feature;

use App\Jobs\ProvisionMailbox;
use App\Services\Domains;
use App\Services\Mailboxes;
use App\Services\Providers;
use App\Services\Provisioning;
use App\Support\Actor;
use App\Support\ApiError;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CoreTestSupport;
use Tests\Support\FakeDns;
use Tests\Support\FakeProvider;
use Tests\TestCase;

/** The provisioning workflow. Port of apps/api/test/provisioning.test.ts (the SMTP server is the fake client). */
class ProvisioningTest extends TestCase
{
    use CoreTestSupport, RefreshDatabase;

    private const DOMAIN = 'pilot-one.example';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCore();
        $this->useFakeProvider();
    }

    /** @return array{0: Actor, 1: array<string, mixed>, 2: array<string, mixed>} */
    private function providerAndDomain(int $capacity = 10): array
    {
        $a = $this->actor();
        $p = Providers::create($a, [
            'name' => 'Fake Maildoso', 'kind' => 'maildoso', 'config' => [], 'smtpHost' => '127.0.0.1', 'smtpPort' => 2587, 'smtpSecurity' => 'starttls',
            'maxMailboxesPerDomain' => 50, 'expectedMx' => ['mx.test-provider.example'], 'spfInclude' => '_spf.test-provider.example', 'dkimSelectors' => ['default'],
        ]);
        $d = Domains::create($a, ['name' => self::DOMAIN, 'providerId' => $p['id'], 'mailboxCapacity' => $capacity]);

        return [$a, $p, $d];
    }

    /** @return list<object> */
    private function jobsOf(string $batchId): array
    {
        return DB::table('provisioning_jobs')->where('batch_id', $batchId)->orderBy('created_at')->orderBy('id')->get()->all();
    }

    private function runJob(string $jobId, bool $finalAttempt = false): array
    {
        return Provisioning::runProvisioningJob($jobId, ['finalAttempt' => $finalAttempt, 'dnsLookups' => [FakeDns::healthy(self::DOMAIN)], 'asyncPollMs' => 10]);
    }

    private function mailbox(string $local): object
    {
        return DB::table('mailboxes')->where('email', $local.'@'.self::DOMAIN)->first();
    }

    public function test_provisions_a_mailbox_end_to_end_and_only_marks_it_active_after_auth_and_dns_pass(): void
    {
        Queue::fake();
        [$a, , $d] = $this->providerAndDomain();
        $res = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'anna', 'firstName' => 'Anna', 'lastName' => 'Lee']]]);
        $this->assertSame(1, $res['queued']);
        Queue::assertPushedOn(ProvisionMailbox::QUEUE, ProvisionMailbox::class);
        [$job] = $this->jobsOf($res['batchId']);
        Queue::assertPushed(fn (ProvisionMailbox $j) => $j->jobId === $job->id && $j->generation === 1 && $j->attempt === 1);
        $this->assertSame('provisioning', $this->mailbox('anna')->status);

        $this->assertSame(['outcome' => 'succeeded'], $this->runJob($job->id));
        $m = $this->mailbox('anna');
        $this->assertSame(['active', 'ok', 'enabled', 'ext-anna@'.self::DOMAIN], [$m->status, $m->auth_status, $m->sending_status, $m->external_id]);
        $steps = array_column(json_decode(DB::table('provisioning_jobs')->where('id', $job->id)->value('steps_log'), true), 'step');
        $this->assertSame(['validate_domain', 'capacity', 'validate_address', 'provision', 'smtp_config', 'smtp_auth', 'dns'], $steps);
        $test = DB::table('smtp_tests')->where('mailbox_id', $m->id)->first();
        $this->assertSame([1, 'starttls_ok', 'ok', null], [(int) $test->connected, $test->tls, $test->auth, $test->message_accepted]);
        // The password the provider was given is the one in the vault, and it is used over the provider's SMTP settings.
        $this->assertSame(FakeProvider::$remote['anna@'.self::DOMAIN]['password'], $this->prober->calls[0]['password']);
        $this->assertSame(['127.0.0.1', 2587, 'starttls', 'anna@'.self::DOMAIN], [$this->prober->calls[0]['host'], $this->prober->calls[0]['port'], $this->prober->calls[0]['security'], $this->prober->calls[0]['username']]);
        $this->assertSame('complete', DB::table('domains')->where('id', $d['id'])->value('provisioning_status'));
    }

    public function test_is_idempotent_duplicate_delivery_duplicate_request_and_retries_never_duplicate_the_mailbox(): void
    {
        Queue::fake();
        [$a, , $d] = $this->providerAndDomain();
        $res = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'bob'], ['localPart' => 'bob']]]);
        $this->assertSame(1, $res['queued']);
        $this->assertMatchesRegularExpression('/Duplicate in request/', $res['rejected'][0]['reason']);
        [$job] = $this->jobsOf($res['batchId']);
        $this->runJob($job->id);
        $this->assertSame('skipped', $this->runJob($job->id)['outcome']);     // second delivery of the same queue job
        $again = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'bob']]]);
        $this->assertSame(0, $again['queued']);
        $this->assertMatchesRegularExpression('/Already exists/', $again['rejected'][0]['reason']);
        $this->assertSame(1, FakeProvider::$createCalls);
        $this->assertSame(1, $this->rowCount('mailboxes'));
    }

    public function test_enforces_domain_capacity_atomically(): void
    {
        Queue::fake();
        [$a, , $d] = $this->providerAndDomain(2);
        try {
            Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'a1'], ['localPart' => 'a2'], ['localPart' => 'a3']]]);
            $this->fail('expected a capacity error');
        } catch (ApiError $e) {
            $this->assertMatchesRegularExpression('/Capacity exceeded/', $e->getMessage());
        }
        $this->assertSame(0, $this->rowCount('mailboxes'));
        $this->assertSame(0, $this->rowCount('provisioning_jobs'));
        Queue::assertNothingPushed();
    }

    public function test_waits_for_asynchronous_providers_instead_of_faking_success(): void
    {
        Queue::fake();
        [$a, , $d] = $this->providerAndDomain();
        FakeProvider::$behaviour['pendingPolls'] = 2;                      // creation response + one poll still pending
        $res = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'carl']]]);
        [$job] = $this->jobsOf($res['batchId']);
        $out = $this->runJob($job->id);
        $this->assertSame(['waiting', 10], [$out['outcome'], $out['delayMs']]);
        $this->assertSame('provisioning', $this->mailbox('carl')->status);
        $this->assertSame('waiting_provider', DB::table('provisioning_jobs')->where('id', $job->id)->value('status'));
        $this->assertSame('waiting', $this->runJob($job->id)['outcome']);
        $this->assertSame('succeeded', $this->runJob($job->id)['outcome']);
        $this->assertSame(1, FakeProvider::$createCalls);
    }

    public function test_retries_temporary_provider_errors_and_fails_permanently_on_permanent_ones(): void
    {
        Queue::fake();
        [$a, , $d] = $this->providerAndDomain();
        FakeProvider::$behaviour['failTemporary'] = 1;
        $r1 = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'dan']]]);
        [$j1] = $this->jobsOf($r1['batchId']);
        $this->assertSame('retry', $this->runJob($j1->id)['outcome']);
        $this->assertSame('succeeded', $this->runJob($j1->id)['outcome']);

        FakeProvider::$behaviour['failPermanent'] = true;
        $r2 = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'eve']]]);
        [$j2] = $this->jobsOf($r2['batchId']);
        $this->assertSame('failed', $this->runJob($j2->id)['outcome']);
        $m = $this->mailbox('eve');
        $this->assertSame('failed', $m->status);
        $this->assertMatchesRegularExpression('/domain not found/', $m->last_error);

        // Operator fixes the cause, then retries: same job row, new generation, no duplicate mailbox.
        FakeProvider::$behaviour['failPermanent'] = false;
        $rt = Provisioning::retryJob($a, $j2->id);
        $this->assertSame(2, $rt['generation']);
        Queue::assertPushed(fn (ProvisionMailbox $j) => $j->jobId === $j2->id && $j->generation === 2);
        $this->assertSame('succeeded', $this->runJob($j2->id)['outcome']);
        try {
            Provisioning::retryJob($a, $j2->id);
            $this->fail('expected a conflict');
        } catch (ApiError $e) {
            $this->assertMatchesRegularExpression('/only failed or cancelled/i', $e->getMessage());
        }
        $this->assertSame(2, $this->rowCount('mailboxes'));
    }

    public function test_marks_the_mailbox_warning_not_active_when_required_dns_fails(): void
    {
        Queue::fake();
        [$a, , $d] = $this->providerAndDomain();
        $res = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'fay']]]);
        [$job] = $this->jobsOf($res['batchId']);
        $out = Provisioning::runProvisioningJob($job->id, ['finalAttempt' => false, 'dnsLookups' => [new FakeDns]]);
        $this->assertSame('failed', $out['outcome']);
        $m = $this->mailbox('fay');
        $this->assertSame(['warning', 'ok', 'not_ready'], [$m->status, $m->auth_status, $m->sending_status]);
        $this->assertMatchesRegularExpression('/MX=fail, SPF=fail/', $m->last_error);
    }

    public function test_auth_failure_is_retried_then_fails_on_the_final_attempt(): void
    {
        Queue::fake();
        [$a, , $d] = $this->providerAndDomain();
        $res = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'gus']]]);
        [$job] = $this->jobsOf($res['batchId']);
        // Simulate the provider changing the password behind our back.
        FakeProvider::$remote['gus@'.self::DOMAIN] = ['password' => 'Some-Other-Password-9', 'pendingPolls' => 0];
        $this->assertSame('retry', $this->runJob($job->id)['outcome']);
        $this->assertSame('failed', $this->runJob($job->id, true)['outcome']);
        $m = $this->mailbox('gus');
        $this->assertSame(['failed', 'failed'], [$m->auth_status, $m->status]);
    }

    public function test_refuses_to_create_on_a_manual_provider_and_verifies_imported_mailboxes_instead(): void
    {
        Queue::fake();
        $a = $this->actor();
        $manual = Providers::create($a, ['name' => 'Existing (manual)', 'kind' => 'manual', 'config' => [], 'smtpHost' => '127.0.0.1', 'smtpPort' => 2587, 'smtpSecurity' => 'starttls', 'imapHost' => '127.0.0.1', 'imapPort' => 993]);
        $d = Domains::create($a, ['name' => self::DOMAIN, 'providerId' => $manual['id'], 'mailboxCapacity' => 10]);
        try {
            Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'x']]]);
            $this->fail('expected a refusal');
        } catch (\Throwable $e) {
            $this->assertMatchesRegularExpression('/Manual providers cannot create/', $e->getMessage());
        }

        $dom = self::DOMAIN;
        $this->prober->users["imp1@$dom"] = 'Imported-Pass-1';
        $this->imapProber->users["imp1@$dom"] = 'Wrong-On-Imap';       // IMAP sign-in fails for imp1: it is recorded and gates nothing
        $csv = "email,password,smtp_port\nimp1@$dom,Imported-Pass-1,2587\nimp2@$dom,Wrong-Pass,2587\nbad address,x,1\nimp1@$dom,dup,1\nzed@unknown-domain.example,x,1";
        $imp = Mailboxes::importMailboxesCsv($a, $csv, ['providerId' => $manual['id']]);
        $this->assertSame(['total' => 5, 'created' => 2, 'duplicate' => 1, 'invalid' => 2], $imp['summary']);
        Domains::runDnsCheck($this->orgId, $d['id'], [FakeDns::healthy($dom)]);
        $v = Provisioning::requestVerifyBatch($a, ['mailboxIds' => $imp['createdIds']]);
        foreach ($this->jobsOf($v['batchId']) as $j) {
            $this->runJob($j->id, true);
        }
        $rows = DB::table('mailboxes')->orderBy('email')->get(['email', 'status', 'auth_status'])->map(fn ($r) => (array) $r)->all();
        $this->assertSame([
            ['email' => "imp1@$dom", 'status' => 'active', 'auth_status' => 'ok'],
            ['email' => "imp2@$dom", 'status' => 'failed', 'auth_status' => 'failed'],
        ], $rows);
        // imp1 is active although its IMAP sign-in failed; imp2 never got as far as the IMAP check.
        $this->assertSame(['failed', 'unknown'], DB::table('mailboxes')->orderBy('email')->pluck('imap_status')->all());
        $this->assertCount(1, $this->imapProber->calls);
        $steps = json_decode(DB::table('provisioning_jobs as j')->join('mailboxes as m', 'm.id', '=', 'j.mailbox_id')->where('m.email', "imp1@$dom")->value('j.steps_log'), true);
        $imapStep = collect($steps)->firstWhere('step', 'imap_auth');
        $this->assertFalse($imapStep['ok']);
        $this->assertStringContainsString('does not block the mailbox', $imapStep['detail']);
        $this->assertNotNull(DB::table('mailboxes')->where('email', "imp1@$dom")->value('last_imap_test_at'));
        $this->assertSame(["imp1@$dom", 993], [$this->imapProber->calls[0]['username'], $this->imapProber->calls[0]['port']]);
        $batch = Provisioning::getBatch($this->orgId, $v['batchId']);
        $this->assertSame([1, 1, 0], [$batch['succeeded'], $batch['failed'], $batch['in_flight']]);
        $this->assertSame(0, FakeProvider::$createCalls);
    }

    public function test_never_exposes_credentials_through_listings_details_or_csv_export(): void
    {
        Queue::fake();
        [$a, , $d] = $this->providerAndDomain();
        $res = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'hal']]]);
        [$job] = $this->jobsOf($res['batchId']);
        $this->runJob($job->id);
        $pw = FakeProvider::$remote['hal@'.self::DOMAIN]['password'];
        $list = Mailboxes::listMailboxes($this->orgId, ['page' => 1, 'pageSize' => 50, 'dir' => 'desc']);
        $detail = Mailboxes::getMailbox($this->orgId, $list['items'][0]['id']);
        $csv = Mailboxes::exportMailboxesCsv($this->orgId, []);
        $batch = Provisioning::getBatch($this->orgId, $res['batchId']);
        foreach ([json_encode($list), json_encode($detail), $csv, json_encode($batch), json_encode(DB::table('audit_logs')->get()), json_encode(DB::table('provisioning_jobs')->get())] as $blob) {
            $this->assertStringNotContainsString($pw, $blob);
        }
        foreach ([json_encode($list), json_encode($detail), $csv] as $blob) {
            $this->assertDoesNotMatchRegularExpression('/credential_id|ciphertext/', $blob);
        }
        $this->assertTrue($list['items'][0]['has_credential']);
        $this->assertStringNotContainsString($pw, (string) DB::table('credentials')->value('ciphertext'));
    }

    public function test_processes_a_300_mailbox_batch_through_the_queue(): void
    {
        // The test queue runs jobs inline (QUEUE_CONNECTION=sync), one at a time, when the batch is committed.
        [$a, $p, $d] = $this->providerAndDomain(300);
        Providers::update($a, $p['id'], ['maxMailboxesPerDomain' => 300]);
        Domains::runDnsCheck($this->orgId, $d['id'], [FakeDns::healthy(self::DOMAIN)]);   // fresh DNS so the job uses stored results
        $specs = array_map(fn ($i) => ['localPart' => sprintf('pilot%03d', $i)], range(0, 299));
        $res = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => $specs]);
        $this->assertSame(300, $res['queued']);
        $this->assertSame(300, $this->rowCount('provisioning_jobs', ['batch_id' => $res['batchId'], 'status' => 'succeeded']));
        $this->assertSame(300, FakeProvider::$createCalls);
        $this->assertSame(300, $this->rowCount('mailboxes', ['status' => 'active']));
        $this->assertSame('complete', DB::table('domains')->where('id', $d['id'])->value('provisioning_status'));
    }

    public function test_a_job_run_inline_retries_until_the_last_attempt_and_the_sweep_requeues_waiting_jobs(): void
    {
        [$a, , $d] = $this->providerAndDomain();
        // Temporary provider error twice, then fine: the job re-dispatches itself with the next attempt number.
        FakeProvider::$behaviour['failTemporary'] = 2;
        $this->app->instance('dns.lookups', [FakeDns::healthy(self::DOMAIN)]);
        $res = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'ivy']]]);
        [$job] = $this->jobsOf($res['batchId']);
        $this->assertSame([3, 'succeeded'], [(int) $job->attempts, $job->status]);

        // An error that never goes away: PROVISIONING_MAX_ATTEMPTS tries in all, then the job and the mailbox are failed.
        FakeProvider::$behaviour['failTemporary'] = 99;
        $res = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'lea']]]);
        [$job] = $this->jobsOf($res['batchId']);
        $this->assertSame([(int) config('mailinfra.provisioning.max_attempts'), 'failed'], [(int) $job->attempts, $job->status]);
        $this->assertSame('failed', $this->mailbox('lea')->status);

        // A provider still setting the mailbox up: inline there is nothing to wait on, so the job stays waiting...
        FakeProvider::$behaviour = ['pendingPolls' => 1];
        $res = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'jon']]]);
        [$job] = $this->jobsOf($res['batchId']);
        $this->assertSame('waiting_provider', $job->status);
        $this->assertSame('provisioning', $this->mailbox('jon')->status);
        // ...until the sweep puts it back on the queue.
        $this->artisan('provisioning:recover')->expectsOutputToContain('re-enqueued live provisioning jobs: 1')->assertSuccessful();
        $this->assertSame('succeeded', DB::table('provisioning_jobs')->where('id', $job->id)->value('status'));
        $this->assertSame('active', $this->mailbox('jon')->status);
        $this->artisan('provisioning:recover')->expectsOutputToContain('re-enqueued live provisioning jobs: 0')->assertSuccessful();
    }

    public function test_a_cancelled_job_is_skipped_and_can_be_retried(): void
    {
        Queue::fake();
        [$a, , $d] = $this->providerAndDomain();
        $res = Provisioning::requestCreateBatch($a, ['domainId' => $d['id'], 'mailboxes' => [['localPart' => 'kim']]]);
        [$job] = $this->jobsOf($res['batchId']);
        Provisioning::cancelJob($a, $job->id);
        $this->assertSame('cancelled', DB::table('provisioning_jobs')->where('id', $job->id)->value('status'));
        $this->assertSame('skipped', $this->runJob($job->id)['outcome']);
        $this->assertSame(0, FakeProvider::$createCalls);
        $rt = Provisioning::retryMailbox($a, $this->mailbox('kim')->id);
        $this->assertSame(2, $rt['generation']);
        $this->assertSame('succeeded', $this->runJob($job->id)['outcome']);
        $actions = DB::table('audit_logs')->pluck('action')->all();
        $this->assertContains('provisioning.cancel', $actions);
        $this->assertContains('provisioning.retry', $actions);
    }
}
