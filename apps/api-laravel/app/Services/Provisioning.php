<?php

namespace App\Services;

use App\Jobs\ProvisionMailbox;
use App\Providers\Mail\ProviderError;
use App\Providers\Mail\Registry;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Dns\DnsLookup;
use App\Support\MailboxRules;
use App\Support\Passwords;
use App\Support\Rows;
use App\Support\Vault;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Provisioning workflow (one job = one mailbox). Port of apps/api/src/services/provisioning.ts.
 *  1 validate domain · 2 domain ownership/config · 3 capacity · 4 address · 5 job (created at request time)
 *  6 provision via adapter (create-or-adopt) · 7 credentials · 8 SMTP endpoint · 9 connect+auth test
 *  10 DNS prerequisites · 11 record result · 12 mark Active only if every required check passed.
 *
 * Idempotency:
 *  - mailboxes(org_id,email) is unique, so the same address can never be inserted twice.
 *  - A unique key allows at most one live job per mailbox.
 *  - The job claims itself with a conditional UPDATE, so a duplicated queue delivery is a no-op.
 *  - The password is generated and stored in the vault BEFORE the provider call, so a retry reuses it.
 *  - Adapters look the mailbox up before creating it (adopt instead of duplicate).
 *
 * An outcome is one of: {outcome: succeeded} · {outcome: failed, error} · {outcome: retry, error} ·
 * {outcome: waiting, delayMs} · {outcome: skipped, reason}.
 */
final class Provisioning
{
    private const MAX_BATCH = 1000;

    private const LIVE = ['queued', 'running', 'waiting_provider'];

    private static function enqueue(string $jobId, int $generation): void
    {
        ProvisionMailbox::dispatch($jobId, $generation);
    }

    /**
     * Step 1-5 for "create" mode: validate everything, reserve capacity, insert mailbox + job rows atomically.
     *
     * @param  array{domainId: string, mailboxes: list<array{localPart: string, firstName?: ?string, lastName?: ?string}>, label?: ?string, dailyLimit?: ?int}  $input
     * @return array{batchId: string, queued: int, rejected: list<array{value: string, reason: string}>}
     */
    public static function requestCreateBatch(Actor $actor, array $input): array
    {
        $specs = $input['mailboxes'] ?? [];
        if (! $specs) {
            throw ApiError::badRequest('No mailboxes requested');
        }
        if (count($specs) > self::MAX_BATCH) {
            throw ApiError::badRequest('At most '.self::MAX_BATCH.' mailboxes per batch');
        }

        $result = DB::transaction(function () use ($actor, $input, $specs) {
            $domain = DB::table('domains')->where('id', $input['domainId'])->where('org_id', $actor->orgId)->lockForUpdate()->first();
            if (! $domain) {
                throw ApiError::notFound('Domain');
            }
            if (in_array($domain->status, ['suspended', 'failed'], true)) {
                throw ApiError::badRequest("Domain is {$domain->status}");
            }
            if (! $domain->provider_id) {
                throw ApiError::badRequest('Domain has no provider assigned. Set its email infrastructure provider first.');
            }
            $row = DB::table('providers')->where('id', $domain->provider_id)->first();
            $provider = $row ? Registry::normalize($row) : null;
            if (! $provider || ! $provider['enabled']) {
                throw ApiError::badRequest('Domain provider is disabled');
            }
            $adapter = Registry::adapterFor($provider);
            $blocked = $adapter->createBlockedReason() ?? ($adapter->capabilities()['createMailbox'] ? null : 'Provider cannot create mailboxes');
            if ($blocked) {
                throw ApiError::conflict("Provisioning blocked: $blocked");
            }

            // Step 3: capacity (domain row is locked, so concurrent batches cannot both pass this check)
            $n = DB::table('mailboxes')->where('domain_id', $domain->id)->where('status', '<>', 'disabled')->count();
            $cap = min((int) $domain->mailbox_capacity, (int) $provider['max_mailboxes_per_domain']);

            $rejected = [];
            $accepted = [];
            $seen = [];
            foreach ($specs as $spec) {
                $v = MailboxRules::validateMailboxAddress("{$spec['localPart']}@{$domain->name}"); // step 4
                if (! $v['ok']) {
                    $rejected[] = ['value' => $spec['localPart'], 'reason' => $v['error']];

                    continue;
                }
                if (isset($seen[$v['email']])) {
                    $rejected[] = ['value' => $v['email'], 'reason' => 'Duplicate in request'];

                    continue;
                }
                $seen[$v['email']] = true;
                $accepted[] = ['email' => $v['email'], 'localPart' => $v['localPart'], 'spec' => $spec];
            }
            if ($n + count($accepted) > $cap) {
                throw ApiError::conflict("Capacity exceeded: domain has $n of $cap mailboxes, request adds ".count($accepted), ['current' => $n, 'capacity' => $cap]);
            }

            $batchId = (string) Str::uuid();
            DB::table('provisioning_batches')->insert([
                'id' => $batchId, 'org_id' => $actor->orgId, 'label' => $input['label'] ?? "{$domain->name}: ".count($accepted).' mailbox(es)',
                'mode' => 'create', 'created_by' => $actor->userId,
            ]);
            $vault = Vault::fromConfig();
            $jobs = [];
            foreach ($accepted as $a) {
                if (DB::table('mailboxes')->where('org_id', $actor->orgId)->where('email', $a['email'])->exists()) {
                    $rejected[] = ['value' => $a['email'], 'reason' => 'Already exists in inventory'];

                    continue;
                }
                $mailboxId = (string) Str::uuid();
                DB::table('mailboxes')->insert([
                    'id' => $mailboxId, 'org_id' => $actor->orgId, 'domain_id' => $domain->id, 'provider_id' => $provider['id'],
                    'email' => $a['email'], 'local_part' => $a['localPart'], 'first_name' => $a['spec']['firstName'] ?? null, 'last_name' => $a['spec']['lastName'] ?? null,
                    'smtp_host' => $provider['smtp_host'], 'smtp_port' => $provider['smtp_port'], 'smtp_security' => $provider['smtp_security'], 'smtp_username' => $a['email'],
                    'imap_host' => $provider['imap_host'], 'imap_port' => $provider['imap_port'],
                    'daily_limit' => $input['dailyLimit'] ?? $provider['default_daily_limit'], 'status' => 'provisioning',
                ]);
                $cred = $vault->store($actor->orgId, 'smtp_password', Passwords::generateMailboxPassword()); // step 7 (pre-generated)
                DB::table('mailboxes')->where('id', $mailboxId)->update(['credential_id' => $cred]);
                $jobId = (string) Str::uuid();
                DB::table('provisioning_jobs')->insert(['id' => $jobId, 'org_id' => $actor->orgId, 'batch_id' => $batchId, 'mailbox_id' => $mailboxId, 'mode' => 'create', 'step' => 'queued']);
                $jobs[] = ['id' => $jobId, 'generation' => 1];
            }
            DB::table('provisioning_batches')->where('id', $batchId)->update(['total' => count($jobs)]);
            DB::table('domains')->where('id', $domain->id)->update(['provisioning_status' => 'in_progress', 'updated_at' => now()]);
            Audit::log($actor, 'provisioning.batch_create', ['type' => 'batch', 'id' => $batchId],
                ['domain' => $domain->name, 'requested' => count($specs), 'queued' => count($jobs), 'rejected' => count($rejected)]);

            return ['batchId' => $batchId, 'jobs' => $jobs, 'rejected' => $rejected];
        });
        foreach ($result['jobs'] as $j) {
            self::enqueue($j['id'], $j['generation']);
        }

        return ['batchId' => $result['batchId'], 'queued' => count($result['jobs']), 'rejected' => $result['rejected']];
    }

    /**
     * "Verify" batch: run steps 7-12 for mailboxes that already exist (imported / manual provider).
     *
     * @param  array{mailboxIds: list<string>, label?: ?string}  $input
     * @return array{batchId: string, queued: int, skipped: int}
     */
    public static function requestVerifyBatch(Actor $actor, array $input): array
    {
        $ids = $input['mailboxIds'] ?? [];
        if (! $ids) {
            throw ApiError::badRequest('No mailboxes selected');
        }
        if (count($ids) > self::MAX_BATCH * 5) {
            throw ApiError::badRequest('Too many mailboxes in one request');
        }
        $result = DB::transaction(function () use ($actor, $input, $ids) {
            $batchId = (string) Str::uuid();
            DB::table('provisioning_batches')->insert([
                'id' => $batchId, 'org_id' => $actor->orgId, 'label' => $input['label'] ?? 'Verify '.count($ids).' mailbox(es)',
                'mode' => 'verify', 'created_by' => $actor->userId,
            ]);
            $rows = [];
            foreach (array_chunk($ids, 1000) as $chunk) {
                $found = DB::table('mailboxes as m')->where('m.org_id', $actor->orgId)->whereIn('m.id', $chunk)->whereNotIn('m.status', ['disabled', 'paused'])
                    ->whereNotExists(fn ($q) => $q->from('provisioning_jobs as j')->whereColumn('j.mailbox_id', 'm.id')->whereIn('j.status', self::LIVE))
                    ->pluck('m.id')->all();
                array_push($rows, ...$found);
            }
            $jobs = [];
            foreach ($rows as $mailboxId) {
                $jobId = (string) Str::uuid();
                try {
                    DB::table('provisioning_jobs')->insert(['id' => $jobId, 'org_id' => $actor->orgId, 'batch_id' => $batchId, 'mailbox_id' => $mailboxId, 'mode' => 'verify', 'step' => 'queued']);
                } catch (UniqueConstraintViolationException) {
                    continue;                                      // a live job appeared meanwhile: one per mailbox
                }
                $jobs[] = ['id' => $jobId, 'generation' => 1];
            }
            if ($jobs) {
                foreach (array_chunk($rows, 1000) as $chunk) {
                    DB::table('mailboxes')->whereIn('id', $chunk)->update(['status' => 'testing', 'updated_at' => now()]);
                }
            }
            DB::table('provisioning_batches')->where('id', $batchId)->update(['total' => count($jobs)]);
            Audit::log($actor, 'provisioning.batch_verify', ['type' => 'batch', 'id' => $batchId], ['requested' => count($ids), 'queued' => count($jobs)]);

            return ['batchId' => $batchId, 'jobs' => $jobs, 'skipped' => count($ids) - count($jobs)];
        });
        foreach ($result['jobs'] as $j) {
            self::enqueue($j['id'], $j['generation']);
        }

        return ['batchId' => $result['batchId'], 'queued' => count($result['jobs']), 'skipped' => $result['skipped']];
    }

    /**
     * Retry a failed/cancelled job: same row, new generation (so the queue sees a new job), attempts reset.
     *
     * @return array{jobId: string, generation: int}
     */
    public static function retryJob(Actor $actor, string $jobId): array
    {
        $job = DB::transaction(function () use ($actor, $jobId) {
            $j = DB::table('provisioning_jobs')->where('id', $jobId)->where('org_id', $actor->orgId)->lockForUpdate()->first(['id', 'status', 'run_generation', 'mailbox_id', 'mode']);
            if (! $j) {
                throw ApiError::notFound('Job');
            }
            if (! in_array($j->status, ['failed', 'cancelled'], true)) {
                throw ApiError::conflict("Job is {$j->status}; only failed or cancelled jobs can be retried");
            }
            $generation = (int) $j->run_generation + 1;
            DB::table('provisioning_jobs')->where('id', $jobId)->update([
                'status' => 'queued', 'run_generation' => $generation, 'attempts' => 0, 'last_error' => null, 'step' => 'queued',
                'waiting_since' => null, 'finished_at' => null, 'updated_at' => now(),
            ]);
            DB::table('mailboxes')->where('id', $j->mailbox_id)->whereNotIn('status', ['paused', 'disabled'])
                ->update(['status' => $j->mode === 'create' ? 'provisioning' : 'testing', 'updated_at' => now()]);
            Audit::log($actor, 'provisioning.retry', ['type' => 'job', 'id' => $jobId]);

            return ['id' => $j->id, 'run_generation' => $generation];
        });
        self::enqueue($job['id'], $job['run_generation']);

        return ['jobId' => $job['id'], 'generation' => $job['run_generation']];
    }

    /**
     * Retry for a mailbox: retries its latest failed job, or starts a verify job if it never had one.
     *
     * @return array<string, mixed>
     */
    public static function retryMailbox(Actor $actor, string $mailboxId): array
    {
        $latest = DB::table('provisioning_jobs')->where('mailbox_id', $mailboxId)->where('org_id', $actor->orgId)
            ->orderByDesc('created_at')->orderByDesc('id')->first(['id', 'status']);
        if ($latest && in_array($latest->status, ['failed', 'cancelled'], true)) {
            return self::retryJob($actor, $latest->id);
        }
        if ($latest && in_array($latest->status, self::LIVE, true)) {
            throw ApiError::conflict('A provisioning job is already in progress for this mailbox');
        }

        return self::requestVerifyBatch($actor, ['mailboxIds' => [$mailboxId], 'label' => 'Re-verify']);
    }

    /** @return array{cancelled: true} */
    public static function cancelJob(Actor $actor, string $jobId): array
    {
        $now = now();
        $mailboxId = DB::transaction(function () use ($actor, $jobId, $now) {
            $j = DB::table('provisioning_jobs')->where('id', $jobId)->where('org_id', $actor->orgId)->whereIn('status', ['queued', 'waiting_provider'])
                ->lockForUpdate()->first(['mailbox_id']);
            if (! $j) {
                throw ApiError::conflict('Only queued or waiting jobs can be cancelled');
            }
            DB::table('provisioning_jobs')->where('id', $jobId)->update(['status' => 'cancelled', 'finished_at' => $now, 'updated_at' => $now]);

            return $j->mailbox_id;
        });
        DB::table('mailboxes')->where('id', $mailboxId)->whereIn('status', ['provisioning', 'testing'])
            ->update(['status' => 'failed', 'last_error' => 'Provisioning cancelled by operator', 'updated_at' => $now]);
        Audit::log($actor, 'provisioning.cancel', ['type' => 'job', 'id' => $jobId]);

        return ['cancelled' => true];
    }

    // ---------------- Runner ----------------

    private static function logStep(string $jobId, string $step, bool $ok, ?string $detail = null): void
    {
        $entry = json_encode(['step' => $step, 'ok' => $ok, 'detail' => $detail === null ? null : mb_substr($detail, 0, 500), 'at' => Rows::iso(now())],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        DB::update("UPDATE provisioning_jobs SET step = ?, steps_log = JSON_ARRAY_APPEND(steps_log, '$', CAST(? AS JSON)), updated_at = ? WHERE id = ?",
            [$step, $entry, now(), $jobId]);
    }

    private static function refreshDomainProvisioningState(string $domainId): void
    {
        $s = DB::table('mailboxes')->where('domain_id', $domainId)->where('status', '<>', 'disabled')
            ->selectRaw("count(*) AS total, coalesce(sum(status IN ('provisioning', 'testing', 'pending')), 0) AS busy, coalesce(sum(status = 'failed'), 0) AS failed")->first();
        [$total, $busy, $failed] = [(int) $s->total, (int) $s->busy, (int) $s->failed];
        $state = match (true) {
            $busy > 0 => 'in_progress',
            $total === 0 => 'not_started',
            $failed === $total => 'failed',
            $failed > 0 => 'partial',
            default => 'complete',
        };
        DB::table('domains')->where('id', $domainId)->update(['provisioning_status' => $state, 'updated_at' => now()]);
    }

    /**
     * Runs one provisioning job. Safe to call twice for the same job: the second call is skipped.
     *
     * @param  array{finalAttempt: bool, dnsLookups?: list<DnsLookup>|null, asyncPollMs?: ?int}  $opts
     * @return array{outcome: string, error?: string, delayMs?: int, reason?: string}
     */
    public static function runProvisioningJob(string $jobId, array $opts): array
    {
        // Claim: only a queued/waiting job can start; a duplicate delivery or a cancelled job is skipped.
        // A worker that crashed mid-run leaves 'running'; the queue redelivers the stalled job and we may reclaim it.
        $claimed = DB::update(
            "UPDATE provisioning_jobs SET status = 'running', attempts = attempts + 1, started_at = COALESCE(started_at, ?), updated_at = ?
             WHERE id = ? AND (status IN ('queued', 'waiting_provider') OR (status = 'running' AND updated_at < ?))",
            [now(), now(), $jobId, now()->subMinutes(10)]);
        if ($claimed !== 1) {
            return ['outcome' => 'skipped', 'reason' => 'Job is not in a runnable state (already finished, running or cancelled)'];
        }
        $job = DB::table('provisioning_jobs')->where('id', $jobId)->first();

        $m = DB::table('mailboxes')->where('id', $job->mailbox_id)->first();
        if (! $m) {
            return self::finish($job, null, ['outcome' => 'failed', 'error' => 'Mailbox record no longer exists']);
        }
        $vault = Vault::fromConfig();
        try {
            // 1-2. Domain
            $domain = DB::table('domains')->where('id', $m->domain_id)->first();
            if (! $domain) {
                throw new StepFailure('validate_domain', 'Domain record missing', true);
            }
            if (in_array($domain->status, ['suspended', 'failed'], true)) {
                throw new StepFailure('validate_domain', "Domain is {$domain->status}", true);
            }
            self::logStep($jobId, 'validate_domain', true, $domain->name);

            // 3. Capacity
            $n = DB::table('mailboxes')->where('domain_id', $domain->id)->where('status', '<>', 'disabled')->count();
            if ($n > (int) $domain->mailbox_capacity) {
                throw new StepFailure('capacity', "Domain is over capacity ($n/{$domain->mailbox_capacity})", true);
            }
            self::logStep($jobId, 'capacity', true, "$n/{$domain->mailbox_capacity}");

            // 4. Address
            $v = MailboxRules::validateMailboxAddress($m->email);
            if (! $v['ok']) {
                throw new StepFailure('validate_address', $v['error'], true);
            }
            self::logStep($jobId, 'validate_address', true);

            $row = DB::table('providers')->where('id', $m->provider_id)->first();
            if (! $row) {
                throw new StepFailure('provider', 'Provider record missing', true);
            }
            $provider = Registry::normalize($row);
            if (! $provider['enabled']) {
                throw new StepFailure('provider', 'Provider is disabled', true);
            }
            $adapter = Registry::adapterFor($provider);

            // 6-7. Provision at provider (create mode only)
            if ($job->mode === 'create') {
                if (! $m->credential_id) {
                    throw new StepFailure('credentials', 'No pre-generated credential on mailbox', true);
                }
                $password = $vault->reveal($m->credential_id);
                // Own mail server: the domain sends from its fixed pool of IPs, bound now if this is its first mailbox.
                $domainTransports = [];
                if ($provider['kind'] === 'dovecot_sql') {
                    $b = SendingIps::bindDomainSendingIps($domain->id, $provider['id']);
                    $domainTransports = $b['transports'];
                    self::logStep($jobId, 'sending_ip', true, $b['ips']
                        ? implode(', ', $b['ips']).' ('.implode(', ', $b['transports']).')'.($b['newlyBound'] ? ', newly bound' : '')
                        : 'server default IP');
                }
                try {
                    $remote = $adapter->createMailbox([
                        'email' => $m->email, 'firstName' => $m->first_name ?? $m->local_part, 'lastName' => $m->last_name ?? '-',
                        'password' => $password, 'domainTransports' => $domainTransports, 'dailyLimit' => (int) $m->daily_limit,
                    ]);
                } catch (Throwable $e) {
                    throw new StepFailure('provision', $e->getMessage(), $e instanceof ProviderError ? $e->permanent : false);
                }
                $rawStatus = $remote['rawStatus'] ?? null;
                if ($remote['state'] === 'failed') {
                    throw new StepFailure('provision', 'Provider reports mailbox setup failed ('.($rawStatus ?? 'failed').')', true);
                }
                // Persist whatever the provider told us (identifier, SMTP endpoint, adopted password).
                DB::transaction(function () use ($vault, $m, $remote, $password) {
                    if (! empty($remote['password']) && $remote['password'] !== $password) {
                        $vault->replace($m->credential_id, $remote['password']);
                    }
                    $set = array_filter([
                        'external_id' => $remote['externalId'] ?? null, 'smtp_host' => $remote['smtp']['host'] ?? null, 'smtp_port' => $remote['smtp']['port'] ?? null,
                        'smtp_security' => $remote['smtp']['security'] ?? null, 'smtp_username' => $remote['username'] ?? null,
                        'imap_host' => $remote['imap']['host'] ?? null, 'imap_port' => $remote['imap']['port'] ?? null,
                    ], fn ($x) => $x !== null);
                    DB::table('mailboxes')->where('id', $m->id)->update([...$set, 'updated_at' => now()]);
                });
                if ($remote['state'] === 'pending') {
                    $since = $job->waiting_since ? Carbon::parse($job->waiting_since, 'UTC') : now();
                    $limit = (int) config('mailinfra.provisioning.async_timeout_minutes');
                    if ($since->diffInSeconds(now(), true) > $limit * 60) {
                        throw new StepFailure('provision', "Provider did not finish setup within $limit minutes (last status: $rawStatus)", true);
                    }
                    DB::update("UPDATE provisioning_jobs SET status = 'waiting_provider', waiting_since = COALESCE(waiting_since, ?), attempts = GREATEST(attempts - 1, 0), updated_at = ? WHERE id = ?",
                        [now(), now(), $jobId]);
                    self::logStep($jobId, 'provision', true, 'Provider status '.($rawStatus ?? 'pending').'; waiting');

                    return ['outcome' => 'waiting', 'delayMs' => $opts['asyncPollMs'] ?? 60_000];
                }
                self::logStep($jobId, 'provision', true, 'Provider status '.($rawStatus ?? $remote['state']).(! empty($remote['externalId']) ? ", id {$remote['externalId']}" : ''));
            } else {
                self::logStep($jobId, 'provision', true, 'verify mode: mailbox already exists at provider; nothing created');
            }

            // 8. SMTP endpoint
            $fresh = DB::table('mailboxes as m')->join('providers as p', 'p.id', '=', 'm.provider_id')->where('m.id', $m->id)
                ->first(['m.*', 'p.connect_timeout_ms', 'p.auth_timeout_ms']);
            $problems = MailboxRules::validateSmtpEndpoint($fresh->smtp_host, $fresh->smtp_port === null ? null : (int) $fresh->smtp_port, $fresh->smtp_security);
            if ($problems) {
                throw new StepFailure('smtp_config', implode('; ', $problems), true);
            }
            if (! $fresh->credential_id) {
                throw new StepFailure('credentials', 'No SMTP credential stored', true);
            }
            self::logStep($jobId, 'smtp_config', true, "{$fresh->smtp_host}:{$fresh->smtp_port} {$fresh->smtp_security}");

            // 9. Connect + TLS + AUTH
            $password = $vault->reveal($fresh->credential_id);
            $probe = Mailboxes::runAuthProbe($fresh, $password);
            Mailboxes::recordProbe($m->id, 'auth', $probe);
            $authOk = $probe['auth'] === 'ok';
            $now = now();
            DB::table('mailboxes')->where('id', $m->id)->update(['last_test_at' => $now, 'auth_status' => $authOk ? 'ok' : 'failed', ...($authOk ? ['last_success_test_at' => $now] : [])]);
            if (! $authOk) {
                throw new StepFailure('smtp_auth', 'SMTP '.($probe['stageFailed'] ?? 'auth').' failed: '.($probe['error'] ?? 'unknown error'), false);
            }
            self::logStep($jobId, 'smtp_auth', true, "TLS {$probe['tls']}".($probe['tlsDetail'] ? " ({$probe['tlsDetail']})" : '').", AUTH ok in {$probe['durationMs']}ms");

            // 9b. IMAP sign-in. Information only: it is stored on the mailbox and never decides whether the mailbox goes active.
            try {
                $imap = Mailboxes::imapCheck($fresh, $password);
                if ($imap) {
                    self::logStep($jobId, 'imap_auth', $imap['auth'] === 'ok', $imap['auth'] === 'ok'
                        ? "IMAP sign-in ok in {$imap['durationMs']}ms"
                        : 'IMAP '.($imap['stageFailed'] ?? 'auth').' failed: '.($imap['error'] ?? 'unknown error').' (does not block the mailbox)');
                }
            } catch (Throwable) {
                // never fails the job
            }

            // 10. DNS prerequisites (re-check if stale)
            $stale = ! $domain->dns_checked_at || Carbon::parse($domain->dns_checked_at, 'UTC')->diffInSeconds(now(), true) > 30 * 60;
            if ($stale) {
                $rep = Domains::runDnsCheck($domain->org_id, $domain->id, $opts['dnsLookups'] ?? null);
                $statuses = ['mx' => $rep['checks']['mx']['status'], 'spf' => $rep['checks']['spf']['status'], 'dkim' => $rep['checks']['dkim']['status'], 'dmarc' => $rep['checks']['dmarc']['status']];
            } else {
                $statuses = ['mx' => $domain->mx_status, 'spf' => $domain->spf_status, 'dkim' => $domain->dkim_status, 'dmarc' => $domain->dmarc_status];
            }
            $failing = array_values(array_filter(config('mailinfra.provisioning.required_dns'), fn ($t) => ! in_array($statuses[$t] ?? null, ['pass', 'warn'], true)));
            if ($failing) {
                throw new StepFailure('dns', 'Required DNS checks not passing: '.implode(', ', array_map(fn ($t) => strtoupper($t).'='.($statuses[$t] ?? 'undefined'), $failing)).'. Fix DNS, then retry.', true, 'warning');
            }
            self::logStep($jobId, 'dns', true, implode(' ', array_map(fn ($k) => "$k:{$statuses[$k]}", array_keys($statuses))));

            // 11-12. Record + activate (the sending gate first: MySQL reads the already-updated status in later assignments)
            DB::update("UPDATE mailboxes SET sending_status = CASE WHEN status IN ('paused', 'disabled') THEN sending_status ELSE 'enabled' END,
                 status = CASE WHEN status IN ('paused', 'disabled') THEN status ELSE 'active' END, last_error = NULL, updated_at = ? WHERE id = ?", [now(), $m->id]);

            return self::finish($job, $m, ['outcome' => 'succeeded']);
        } catch (Throwable $e) {
            $f = $e instanceof StepFailure ? $e : new StepFailure('internal', $e->getMessage(), false);
            self::logStep($jobId, $f->step, false, $f->getMessage());
            if (! $f->permanent && ! $opts['finalAttempt']) {
                DB::table('provisioning_jobs')->where('id', $jobId)->update(['status' => 'queued', 'last_error' => $f->getMessage(), 'updated_at' => now()]);
                DB::table('mailboxes')->where('id', $m->id)->update(['last_error' => $f->getMessage(), 'updated_at' => now()]);

                return ['outcome' => 'retry', 'error' => $f->getMessage()];
            }
            DB::update("UPDATE mailboxes SET sending_status = CASE WHEN status IN ('paused', 'disabled') THEN sending_status ELSE 'not_ready' END,
                 status = CASE WHEN status IN ('paused', 'disabled') THEN status ELSE ? END, last_error = ?, updated_at = ? WHERE id = ?",
                [$f->mailboxStatus, $f->getMessage(), now(), $m->id]);

            return self::finish($job, $m, ['outcome' => 'failed', 'error' => $f->getMessage()]);
        }
    }

    /**
     * @param  array{outcome: string, error?: string}  $out
     * @return array{outcome: string, error?: string}
     */
    private static function finish(object $job, ?object $m, array $out): array
    {
        $now = now();
        DB::table('provisioning_jobs')->where('id', $job->id)->update([
            'status' => $out['outcome'] === 'succeeded' ? 'succeeded' : 'failed', 'last_error' => $out['outcome'] === 'failed' ? $out['error'] : null,
            'finished_at' => $now, 'updated_at' => $now,
        ]);
        if ($m) {
            self::refreshDomainProvisioningState($m->domain_id);
        }

        return $out;
    }

    // ---------------- Read models ----------------

    /** @return list<array<string, mixed>> */
    public static function listBatches(string $orgId, int $limit = 25): array
    {
        return DB::table('provisioning_batches as b')->leftJoin('provisioning_jobs as j', 'j.batch_id', '=', 'b.id')->leftJoin('users as u', 'u.id', '=', 'b.created_by')
            ->where('b.org_id', $orgId)->groupBy('b.id', 'u.email')->orderByDesc('b.created_at')->orderByDesc('b.id')->limit($limit)
            ->selectRaw("b.id, b.org_id, b.label, b.mode, b.total, b.created_by, b.created_at, u.email AS created_by_email,
                coalesce(sum(j.status = 'succeeded'), 0) AS succeeded, coalesce(sum(j.status = 'failed'), 0) AS failed,
                coalesce(sum(j.status = 'queued'), 0) AS queued, coalesce(sum(j.status = 'running'), 0) AS running,
                coalesce(sum(j.status = 'waiting_provider'), 0) AS waiting, coalesce(sum(j.status = 'cancelled'), 0) AS cancelled,
                max(j.finished_at) AS last_finished_at")
            ->get()->map(function ($b) {
                $b = Rows::normalize($b, [], [], ['created_at', 'last_finished_at']);
                foreach (['total', 'succeeded', 'failed', 'queued', 'running', 'waiting', 'cancelled'] as $k) {
                    $b[$k] = (int) $b[$k];
                }

                return $b;
            })->all();
    }

    /** @return array<string, mixed> */
    public static function getBatch(string $orgId, string $id): array
    {
        $b = DB::table('provisioning_batches as b')->leftJoin('provisioning_jobs as j', 'j.batch_id', '=', 'b.id')
            ->where('b.id', $id)->where('b.org_id', $orgId)->groupBy('b.id')
            ->selectRaw("b.id, b.org_id, b.label, b.mode, b.total, b.created_by, b.created_at,
                coalesce(sum(j.status = 'succeeded'), 0) AS succeeded, coalesce(sum(j.status = 'failed'), 0) AS failed,
                coalesce(sum(j.status IN ('queued', 'running', 'waiting_provider')), 0) AS in_flight")
            ->first();
        if (! $b) {
            throw ApiError::notFound('Batch');
        }
        $b = Rows::normalize($b, [], [], ['created_at']);
        foreach (['total', 'succeeded', 'failed', 'in_flight'] as $k) {
            $b[$k] = (int) $b[$k];
        }
        $b['jobs'] = DB::table('provisioning_jobs as j')->join('mailboxes as m', 'm.id', '=', 'j.mailbox_id')->where('j.batch_id', $id)->orderBy('m.email')
            ->get(['j.id', 'j.status', 'j.step', 'j.attempts', 'j.last_error', 'j.mode', 'j.updated_at', 'm.email', 'm.id as mailbox_id'])
            ->map(function ($j) {
                $j = Rows::normalize($j, [], [], ['updated_at']);
                $j['attempts'] = (int) $j['attempts'];

                return $j;
            })->all();

        return $b;
    }
}
