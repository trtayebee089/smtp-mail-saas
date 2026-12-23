<?php

namespace App\Services;

use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Csv;
use App\Support\Rows;
use App\Support\SendingTools;
use App\Support\SendingTools\SendingToolClient;
use App\Support\Vault;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Port of apps/api/src/services/toolExport.ts: getting mailboxes into Instantly / Smartlead.
 *
 *  - PUSH (with passwords): server to server through the tool's API, using the org's API key from the vault.
 *    Passwords are decrypted only in memory for the request body; they never appear in a file, a log, an error or a
 *    response. Only mailboxes whose login we verified (auth_status = ok) and that have names are sent. A mailbox
 *    already pushed to the same tool account is skipped, and the tool's own duplicate check is respected. Warm-up in
 *    the tool is not switched on.
 *  - CSV (without passwords): the tool's column layout with the password columns left empty, per the rule that
 *    passwords never appear in CSV exports. The one exception is the owner-only file (see exportToolCsv).
 */
final class ToolExport
{
    public const TOOL_KINDS = ['instantly' => 'Instantly', 'smartlead' => 'Smartlead'];

    /** Typed by an owner to include passwords; checked server-side. */
    public const PASSWORD_EXPORT_CONFIRMATION = 'INCLUDE PASSWORDS';

    public const TOOL_CSV_HEADERS = [
        'instantly' => ['Email', 'First Name', 'Last Name', 'IMAP Username', 'IMAP Password', 'IMAP Host', 'IMAP Port', 'SMTP Username', 'SMTP Password', 'SMTP Host', 'SMTP Port',
            'Daily Limit', 'Warmup Enabled', 'Warmup Limit', 'Warmup Increment'],
        'smartlead' => ['from_name', 'from_email', 'user_name', 'password', 'smtp_host', 'smtp_port', 'imap_user_name', 'imap_password', 'imap_host', 'imap_port',
            'custom_tracking_url', 'max_email_per_day', 'warmup_enabled', 'total_warmup_per_day', 'daily_rampup', 'reply_rate_percentage', 'bcc', 'signature', 'different_reply_to_address'],
    ];

    private const MB_SELECT = 'm.id, m.email, m.first_name, m.last_name, m.status, m.auth_status, m.credential_id, m.daily_limit,
        COALESCE(m.smtp_host, p.smtp_host) AS smtp_host, COALESCE(m.smtp_port, p.smtp_port) AS smtp_port,
        COALESCE(m.imap_host, p.imap_host) AS imap_host, COALESCE(m.imap_port, p.imap_port) AS imap_port, m.smtp_username';

    /** @var (Closure(string, string): SendingToolClient)|null */
    private static ?Closure $factory = null;

    /** Tests only: swap the client factory (kind, key) => client. Null restores the real clients. */
    public static function _setToolFactory(?callable $f): void
    {
        self::$factory = $f === null ? null : Closure::fromCallable($f);
    }

    private static function mailboxQuery()
    {
        return DB::table('mailboxes as m')->join('providers as p', 'p.id', '=', 'm.provider_id')->selectRaw(self::MB_SELECT);
    }

    /** @return list<array<string, mixed>> */
    public static function listToolAccounts(string $orgId): array
    {
        return DB::table('tool_accounts as t')->where('t.org_id', $orgId)->orderBy('t.created_at')
            ->selectRaw("t.id, t.kind, t.name, t.last_verified_at, t.last_verify_ok, t.last_verify_message, t.created_at,
                (SELECT count(DISTINCT p.mailbox_id) FROM tool_pushes p WHERE p.tool_account_id = t.id AND p.status IN ('pushed','exists')) AS mailboxes")
            ->get()->map(function ($r) {
                $a = Rows::normalize($r, [], ['last_verify_ok'], ['last_verified_at', 'created_at']);
                $a['mailboxes'] = (int) $a['mailboxes'];

                return $a;
            })->all();
    }

    /**
     * @param  array{kind: string, name: string, apiKey: string}  $input
     * @return array{id: string}
     */
    public static function createToolAccount(Actor $actor, array $input): array
    {
        if (! isset(self::TOOL_KINDS[$input['kind']])) {
            throw ApiError::badRequest('Unknown tool');
        }
        if (strlen(trim($input['apiKey'])) < 10) {
            throw ApiError::badRequest('That does not look like an API key');
        }

        return DB::transaction(function () use ($actor, $input) {
            $cred = Vault::fromConfig()->store($actor->orgId, 'tool_api_key', trim($input['apiKey']));
            $id = (string) Str::uuid();
            DB::table('tool_accounts')->insert(['id' => $id, 'org_id' => $actor->orgId, 'kind' => $input['kind'], 'name' => $input['name'], 'credential_id' => $cred]);
            Audit::log($actor, 'tool_account.create', ['type' => 'tool_account', 'id' => $id], ['kind' => $input['kind'], 'name' => $input['name']]);

            return ['id' => $id];
        });
    }

    public static function setToolAccountKey(Actor $actor, string $id, string $apiKey): void
    {
        $a = DB::table('tool_accounts')->where('id', $id)->where('org_id', $actor->orgId)->first(['credential_id']);
        if (! $a) {
            throw ApiError::notFound('Tool account');
        }
        Vault::fromConfig()->replace($a->credential_id, trim($apiKey));
        Audit::log($actor, 'tool_account.key_rotate', ['type' => 'tool_account', 'id' => $id]);
    }

    public static function deleteToolAccount(Actor $actor, string $id): void
    {
        DB::transaction(function () use ($actor, $id) {
            $a = DB::table('tool_accounts')->where('id', $id)->where('org_id', $actor->orgId)->lockForUpdate()->first(['credential_id']);
            if (! $a) {
                throw ApiError::notFound('Tool account');
            }
            DB::table('tool_accounts')->where('id', $id)->delete();
            DB::table('credentials')->where('id', $a->credential_id)->delete();
            Audit::log($actor, 'tool_account.delete', ['type' => 'tool_account', 'id' => $id]);
        });
    }

    /** @return array{account: object, key: string, client: SendingToolClient} */
    private static function clientFor(string $orgId, string $id): array
    {
        $a = DB::table('tool_accounts')->where('id', $id)->where('org_id', $orgId)->first();
        if (! $a) {
            throw ApiError::notFound('Tool account');
        }
        $key = Vault::fromConfig()->reveal($a->credential_id);
        $client = self::$factory ? (self::$factory)($a->kind, $key) : SendingTools::defaultToolFactory($a->kind, $key);

        return ['account' => $a, 'key' => $key, 'client' => $client];
    }

    /** @return array{ok: true, status: string}|array{ok: false, error: string} */
    public static function verifyToolAccount(Actor $actor, string $id): array
    {
        ['client' => $client, 'key' => $key] = self::clientFor($actor->orgId, $id);
        try {
            $status = $client->verify();
            DB::table('tool_accounts')->where('id', $id)->update(['last_verified_at' => now(), 'last_verify_ok' => true, 'last_verify_message' => $status]);

            return ['ok' => true, 'status' => $status];
        } catch (Throwable $e) {
            $msg = SendingTools::scrub($e->getMessage(), [$key]);
            DB::table('tool_accounts')->where('id', $id)->update(['last_verified_at' => now(), 'last_verify_ok' => false, 'last_verify_message' => $msg]);

            return ['ok' => false, 'error' => $msg];
        }
    }

    /** Why a mailbox can't be sent to a tool, or null when it can. */
    public static function pushBlocker(object|array $m): ?string
    {
        $m = (array) $m;
        if (empty($m['credential_id'])) {
            return 'no stored password';
        }
        if (in_array($m['status'] ?? null, ['disabled', 'failed'], true)) {
            return "mailbox is {$m['status']}";
        }
        if (($m['auth_status'] ?? null) !== 'ok') {
            return 'login not verified: run a login test first';
        }
        if (empty($m['first_name']) || empty($m['last_name'])) {
            return 'first and last name are required by the tool';
        }
        if (empty($m['smtp_host']) || empty($m['smtp_port'])) {
            return 'missing SMTP host/port';
        }
        if (empty($m['imap_host']) || empty($m['imap_port'])) {
            return 'missing IMAP host/port';
        }

        return null;
    }

    /**
     * @param  array{toolAccountId: string, mailboxIds?: list<string>, providerId?: string, force?: bool}  $input
     * @return array{account: array<string, mixed>, summary: array<string, int>, items: list<array<string, mixed>>}
     */
    public static function pushPreview(string $orgId, array $input): array
    {
        $acc = DB::table('tool_accounts')->where('id', $input['toolAccountId'])->where('org_id', $orgId)->first(['id', 'kind', 'name']);
        if (! $acc) {
            throw ApiError::notFound('Tool account');
        }
        $rows = self::selectMailboxes($orgId, $input);
        $done = array_flip(DB::table('tool_pushes')->where('tool_account_id', $acc->id)->whereIn('status', ['pushed', 'exists'])->distinct()->pluck('mailbox_id')->all());
        $force = ! empty($input['force']);
        $items = [];
        $summary = ['total' => 0, 'ready' => 0, 'already' => 0, 'blocked' => 0];
        foreach ($rows as $m) {
            $blocker = self::pushBlocker($m);
            $already = isset($done[$m->id]) && ! $force;
            $state = $blocker ? 'blocked' : ($already ? 'already' : 'ready');
            $items[] = ['id' => $m->id, 'email' => $m->email, 'state' => $state, 'reason' => $blocker ?? ($already ? "already sent to {$acc->name}" : null)];
            $summary[$state]++;
        }
        $summary['total'] = count($items);

        return ['account' => (array) $acc, 'summary' => $summary, 'items' => $items];
    }

    /** @return list<object> */
    private static function selectMailboxes(string $orgId, array $input): array
    {
        $ids = $input['mailboxIds'] ?? [];
        $providerId = $input['providerId'] ?? null;
        if (! $ids && ! $providerId) {
            throw ApiError::badRequest('Choose mailboxes or a provider');
        }
        $q = self::mailboxQuery()->where('m.org_id', $orgId);
        if ($ids) {
            $q->whereIn('m.id', $ids);
        }
        if ($providerId) {
            $q->where('m.provider_id', $providerId);
        }

        return $q->orderBy('m.email')->limit(5000)->get()->all();
    }

    /**
     * Create a run with one row per ready mailbox; the worker (or inline for small runs) does the pushing.
     *
     * @param  array{toolAccountId: string, mailboxIds?: list<string>, providerId?: string, force?: bool}  $input
     * @return array{runId: string, queued: int, skipped: int}
     */
    public static function startPush(Actor $actor, array $input): array
    {
        $prev = self::pushPreview($actor->orgId, $input);
        $ready = array_values(array_filter($prev['items'], fn ($i) => $i['state'] === 'ready'));
        if (! $ready) {
            throw ApiError::badRequest($prev['summary']['total'] ? 'None of these mailboxes can be sent: see the reasons in the preview' : 'No mailboxes match');
        }
        $skipped = $prev['summary']['total'] - count($ready);

        return DB::transaction(function () use ($actor, $input, $ready, $skipped) {
            $runId = (string) Str::uuid();
            DB::table('tool_push_runs')->insert([
                'id' => $runId, 'org_id' => $actor->orgId, 'tool_account_id' => $input['toolAccountId'], 'total' => count($ready), 'skipped' => $skipped, 'started_by' => $actor->label,
            ]);
            foreach (array_chunk($ready, 500) as $chunk) {
                DB::table('tool_pushes')->insert(array_map(fn ($r) => ['run_id' => $runId, 'tool_account_id' => $input['toolAccountId'], 'mailbox_id' => $r['id']], $chunk));
            }
            Audit::log($actor, 'tool_push.start', ['type' => 'tool_account', 'id' => $input['toolAccountId']], ['run' => $runId, 'mailboxes' => count($ready), 'skipped' => $skipped]);

            return ['runId' => $runId, 'queued' => count($ready), 'skipped' => $skipped];
        });
    }

    /**
     * Process a run. Safe to call again after a crash: only 'pending' rows are pushed.
     *
     * @param  array{spacingMs?: int}  $opts
     * @return array<string, mixed>
     */
    public static function runPush(string $runId, array $opts = []): array
    {
        $run = DB::transaction(function () use ($runId) {
            $r = DB::table('tool_push_runs')->where('id', $runId)->whereIn('status', ['queued', 'running'])->lockForUpdate()->first();
            if ($r) {
                DB::table('tool_push_runs')->where('id', $runId)->update(['status' => 'running']);
            }

            return $r;
        });
        if (! $run) {
            return ['skipped' => 'run not found or finished'];
        }
        ['client' => $client, 'key' => $key] = self::clientFor($run->org_id, $run->tool_account_id);
        $spacing = $opts['spacingMs'] ?? ($client->kind() === 'smartlead' ? 400 : 150);
        $vault = Vault::fromConfig();
        $pending = self::mailboxQuery()->join('tool_pushes as tp', 'tp.mailbox_id', '=', 'm.id')->addSelect('tp.id as push_id')
            ->where('tp.run_id', $runId)->where('tp.status', 'pending')->orderBy('m.email')->get();
        foreach ($pending as $m) {
            $blocker = self::pushBlocker($m);
            if ($blocker) {
                DB::table('tool_pushes')->where('id', $m->push_id)->update(['status' => 'skipped', 'error' => $blocker, 'updated_at' => now()]);

                continue;
            }
            $password = '';
            try {
                $password = $vault->reveal($m->credential_id);
                $r = $client->push([
                    'email' => $m->email, 'firstName' => $m->first_name, 'lastName' => $m->last_name, 'smtpHost' => $m->smtp_host, 'smtpPort' => (int) $m->smtp_port,
                    'imapHost' => $m->imap_host, 'imapPort' => (int) $m->imap_port, 'username' => $m->smtp_username ?: $m->email, 'password' => $password, 'dailyLimit' => (int) $m->daily_limit,
                ]);
                DB::table('tool_pushes')->where('id', $m->push_id)->update(['status' => $r['status'], 'remote_id' => $r['remoteId'], 'error' => $r['message'] ?? null, 'updated_at' => now()]);
            } catch (Throwable $e) {
                DB::table('tool_pushes')->where('id', $m->push_id)
                    ->update(['status' => 'failed', 'error' => SendingTools::scrub($e->getMessage(), [$password, $key]), 'updated_at' => now()]);
            } finally {
                $password = '';
            }
            if ($spacing) {
                Sleep::for($spacing)->milliseconds();
            }
        }
        $by = DB::table('tool_pushes')->where('run_id', $runId)->groupBy('status')->selectRaw('status, count(*) AS n')->pluck('n', 'status');
        $c = [
            'pushed' => (int) ($by['pushed'] ?? 0), 'already' => (int) ($by['exists'] ?? 0), 'failed' => (int) ($by['failed'] ?? 0),
            'skipped' => (int) ($by['skipped'] ?? 0), 'pending' => (int) ($by['pending'] ?? 0),
        ];
        DB::table('tool_push_runs')->where('id', $runId)->update([
            'status' => $c['pending'] > 0 ? 'running' : 'done', 'pushed' => $c['pushed'], 'already' => $c['already'], 'failed' => $c['failed'],
            'skipped' => DB::raw('skipped + '.$c['skipped']), 'finished_at' => $c['pending'] > 0 ? null : now(),
        ]);
        Audit::log(Actor::system($run->org_id), 'tool_push.finish', ['type' => 'tool_account', 'id' => $run->tool_account_id], ['run' => $runId, ...$c]);

        return $c;
    }

    /** @return array<string, mixed> */
    public static function getPushRun(string $orgId, string $runId): array
    {
        $run = DB::table('tool_push_runs as r')->join('tool_accounts as t', 't.id', '=', 'r.tool_account_id')
            ->where('r.id', $runId)->where('r.org_id', $orgId)->first(['r.*', 't.name as account_name', 't.kind']);
        if (! $run) {
            throw ApiError::notFound('Push run');
        }
        $items = DB::table('tool_pushes as tp')->join('mailboxes as m', 'm.id', '=', 'tp.mailbox_id')->where('tp.run_id', $runId)->orderBy('m.email')
            ->get(['tp.status', 'tp.remote_id', 'tp.error', 'm.email'])->map(fn ($i) => (array) $i)->all();

        return [...Rows::normalize($run, [], [], ['created_at', 'finished_at']), 'items' => $items];
    }

    /** @return list<array<string, mixed>> */
    public static function listPushRuns(string $orgId): array
    {
        return DB::table('tool_push_runs as r')->join('tool_accounts as t', 't.id', '=', 'r.tool_account_id')->where('r.org_id', $orgId)
            ->orderByDesc('r.created_at')->limit(20)
            ->get(['r.id', 'r.status', 'r.total', 'r.pushed', 'r.already', 'r.failed', 'r.skipped', 'r.started_by', 'r.created_at', 'r.finished_at', 't.name as account_name', 't.kind'])
            ->map(fn ($r) => Rows::normalize($r, [], [], ['created_at', 'finished_at']))->all();
    }

    // ---------------- CSV layouts ----------------

    /**
     * Exactly the files Maildoso hands out for these tools (same headers, same order), so they import the same way.
     * IMAP uses the mailbox's SMTP login, as in Maildoso's files. Tool warm-up stays off here as in the API push;
     * the warm-up columns keep Maildoso's values only so the file shape matches.
     *
     * @return array<string, mixed> header => value
     */
    private static function csvRow(string $format, object $m, string $pw): array
    {
        $user = $m->smtp_username ?: $m->email;

        return $format === 'instantly' ? [
            'Email' => $m->email, 'First Name' => $m->first_name, 'Last Name' => $m->last_name,
            'IMAP Username' => $user, 'IMAP Password' => $pw, 'IMAP Host' => $m->imap_host, 'IMAP Port' => $m->imap_port,
            'SMTP Username' => $user, 'SMTP Password' => $pw, 'SMTP Host' => $m->smtp_host, 'SMTP Port' => $m->smtp_port,
            'Daily Limit' => $m->daily_limit, 'Warmup Enabled' => 'FALSE', 'Warmup Limit' => 80, 'Warmup Increment' => 4,
        ] : [
            'from_name' => implode(' ', array_filter([$m->first_name, $m->last_name], fn ($x) => $x !== null && $x !== '')), 'from_email' => $m->email,
            'user_name' => $user, 'password' => $pw, 'smtp_host' => $m->smtp_host, 'smtp_port' => $m->smtp_port,
            'imap_user_name' => $user, 'imap_password' => $pw, 'imap_host' => $m->imap_host, 'imap_port' => $m->imap_port,
            'custom_tracking_url' => '', 'max_email_per_day' => $m->daily_limit, 'warmup_enabled' => 'FALSE',
            'total_warmup_per_day' => 50, 'daily_rampup' => 50, 'reply_rate_percentage' => 30,
            'bcc' => '', 'signature' => '', 'different_reply_to_address' => '',
        ];
    }

    /**
     * Tool CSV. Without `includePasswords` the password columns are empty (any viewer may export).
     * With it, the caller must be an owner (enforced by the route) and passwords are decrypted for this response
     * only: never stored, cached or logged; the audit entry records who, how many and which format, not the values.
     *
     * @param  'instantly'|'smartlead'  $format
     * @param  array{mailboxIds?: list<string>|null, providerId?: string|null, status?: string|null}  $filter
     * @param  array{includePasswords?: bool}  $opts
     * @return array{count: int, withPassword: int, csv: string}
     */
    public static function exportToolCsv(string $orgId, string $format, array $filter, array $opts = []): array
    {
        $include = ! empty($opts['includePasswords']);
        $q = self::mailboxQuery()->where('m.org_id', $orgId);
        if (! empty($filter['mailboxIds'])) {
            $q->whereIn('m.id', $filter['mailboxIds']);
        }
        if (! empty($filter['providerId'])) {
            $q->where('m.provider_id', $filter['providerId']);
        }
        if (! empty($filter['status'])) {
            $q->where('m.status', $filter['status']);
        }
        if ($include) {
            $q->where('m.status', '<>', 'disabled');
        }
        $rows = $q->orderBy('m.email')->get();
        $vault = $include ? Vault::fromConfig() : null;
        $withPassword = 0;
        $data = [];
        foreach ($rows as $m) {
            $pw = '';
            if ($vault && $m->credential_id) {
                $pw = $vault->reveal($m->credential_id);
                $withPassword++;
            }
            $data[] = self::csvRow($format, $m, $pw);
            $pw = '';
        }

        return ['count' => $rows->count(), 'withPassword' => $withPassword, 'csv' => Csv::stringify($data, self::TOOL_CSV_HEADERS[$format])];
    }
}
