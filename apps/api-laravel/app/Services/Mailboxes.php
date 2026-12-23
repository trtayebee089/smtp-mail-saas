<?php

namespace App\Services;

use App\Providers\Mail\ProviderAdapter;
use App\Providers\Mail\ProviderError;
use App\Providers\Mail\Registry;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Csv;
use App\Support\Imap\ImapProbe;
use App\Support\Imap\ImapProber;
use App\Support\MailboxRules;
use App\Support\Rows;
use App\Support\Smtp\SmtpProbe;
use App\Support\Smtp\SmtpProber;
use App\Support\Validation;
use App\Support\Vault;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use stdClass;
use Throwable;

/**
 * Mailboxes: inventory, registration of existing mailboxes, CSV import, safe status actions, SMTP tests.
 * Port of apps/api/src/services/mailboxes.ts. Passwords live only in the vault: no query here selects a
 * credential into a response, and nothing here logs one.
 */
final class Mailboxes
{
    public const MAILBOX_STATUSES = ['pending', 'provisioning', 'active', 'testing', 'warning', 'failed', 'paused', 'disabled'];

    /** Explicit allow-list of columns exposed by the API. Credentials are never selected. */
    private const PUBLIC_COLS = 'm.id, m.email, m.local_part, m.first_name, m.last_name, m.external_id, m.domain_id, m.provider_id,
        m.smtp_host, m.smtp_port, m.smtp_security, m.smtp_username, (m.credential_id IS NOT NULL) AS has_credential,
        m.imap_host, m.imap_port, m.status, m.auth_status, m.sending_status, m.daily_limit,
        CASE WHEN m.sent_today_date = UTC_DATE() THEN m.sent_today ELSE 0 END AS sent_today,
        m.last_test_at, m.last_success_test_at, m.last_error, m.paused_reason,
        m.forward_to, m.imap_status, m.last_imap_test_at, m.last_imap_error, m.created_at, m.updated_at,
        d.name AS domain_name, p.name AS provider_name, p.kind AS provider_kind';

    private const SORTS = ['email' => 'm.email', 'created_at' => 'm.created_at', 'status' => 'm.status', 'last_test_at' => 'm.last_test_at', 'domain' => 'd.name'];

    private const DATES = ['last_test_at', 'last_success_test_at', 'last_imap_test_at', 'created_at', 'updated_at'];

    private const ALIASES = [
        'email' => ['email', 'email_address', 'mailbox', 'address', 'email_account', 'from_email'],
        'smtpPassword' => ['smtp_password', 'password', 'pass', 'smtp_pass'],
        'smtpHost' => ['smtp_host', 'smtp_server', 'smtp_hostname'],
        'smtpPort' => ['smtp_port'],
        'smtpSecurity' => ['smtp_security', 'smtp_encryption', 'encryption', 'security'],
        'smtpUsername' => ['smtp_username', 'smtp_user', 'username', 'user_name', 'login', 'smtp_login'],
        'imapHost' => ['imap_host', 'imap_server'],
        'imapPort' => ['imap_port'],
        'firstName' => ['first_name', 'firstname'],
        'lastName' => ['last_name', 'lastname'],
        'fullName' => ['from_name', 'full_name', 'name'],
        'imapPassword' => ['imap_password'],
        'dailyLimit' => ['daily_limit', 'daily_sending_limit'],
        'externalId' => ['external_id', 'mailbox_id', 'id'],
    ];

    /** @var array{allowInvalidCerts?: bool} */
    private static array $probeOverrides = [];

    private static function query()
    {
        return DB::table('mailboxes as m')->join('domains as d', 'd.id', '=', 'm.domain_id')->join('providers as p', 'p.id', '=', 'm.provider_id');
    }

    /** @return array<string, mixed> */
    private static function shape(object $row): array
    {
        $m = Rows::normalize($row, [], ['has_credential'], self::DATES);
        foreach (['smtp_port', 'imap_port', 'daily_limit', 'sent_today'] as $k) {
            $m[$k] = $m[$k] === null ? null : (int) $m[$k];
        }
        $m['has_credential'] = (bool) $m['has_credential'];

        return $m;
    }

    /** @param array<string, mixed> $f */
    private static function applyFilters($q, string $orgId, array $f)
    {
        $q->where('m.org_id', $orgId);
        if (! empty($f['search'])) {
            $q->where('m.email', 'like', '%'.$f['search'].'%');
        }
        if (! empty($f['status'])) {
            $q->where('m.status', $f['status']);
        }
        if (! empty($f['domainId'])) {
            $q->where('m.domain_id', $f['domainId']);
        }
        if (! empty($f['providerId'])) {
            $q->where('m.provider_id', $f['providerId']);
        }
        if (! empty($f['authStatus'])) {
            $q->where('m.auth_status', $f['authStatus']);
        }

        return $q;
    }

    /**
     * @param  array{page: int, pageSize: int, sort?: ?string, dir: string, search?: ?string, status?: ?string, domainId?: ?string, providerId?: ?string, authStatus?: ?string}  $f
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pageSize: int}
     */
    public static function listMailboxes(string $orgId, array $f): array
    {
        $col = self::SORTS[$f['sort'] ?? ''] ?? 'm.created_at';
        $dir = ($f['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
        // Rows without a value go last in both directions, as "NULLS LAST" did.
        $rows = self::applyFilters(self::query(), $orgId, $f)->selectRaw(self::PUBLIC_COLS)
            ->orderByRaw("$col IS NULL")->orderBy($col, $dir)->orderBy('m.id')
            ->limit($f['pageSize'])->offset(($f['page'] - 1) * $f['pageSize'])->get();

        return [
            'items' => $rows->map(self::shape(...))->all(),
            'total' => self::applyFilters(self::query(), $orgId, $f)->count(),
            'page' => $f['page'], 'pageSize' => $f['pageSize'],
        ];
    }

    /** @return array<string, mixed> the mailbox with its last 20 SMTP tests and last 10 provisioning jobs */
    public static function getMailbox(string $orgId, string $id): array
    {
        $row = self::query()->selectRaw(self::PUBLIC_COLS)->where('m.id', $id)->where('m.org_id', $orgId)->first();
        if (! $row) {
            throw ApiError::notFound('Mailbox');
        }
        $m = self::shape($row);
        $m['tests'] = DB::table('smtp_tests')->where('mailbox_id', $id)->orderByDesc('created_at')->orderByDesc('id')->limit(20)
            ->get(['id', 'kind', 'connected', 'tls', 'tls_detail', 'auth', 'message_accepted', 'recipient', 'smtp_response', 'error', 'stage_failed', 'duration_ms', 'created_at'])
            ->map(function ($t) {
                $t = Rows::normalize($t, [], ['connected', 'message_accepted'], ['created_at']);
                $t['id'] = (string) $t['id'];                      // a 64-bit id: the Node API sent it as text
                $t['duration_ms'] = (int) $t['duration_ms'];

                return $t;
            })->all();
        $m['jobs'] = DB::table('provisioning_jobs')->where('mailbox_id', $id)->orderByDesc('created_at')->orderByDesc('id')->limit(10)
            ->get(['id', 'mode', 'status', 'step', 'attempts', 'last_error', 'steps_log', 'created_at', 'finished_at'])
            ->map(function ($j) {
                $j = Rows::normalize($j, ['steps_log' => []], [], ['created_at', 'finished_at']);
                $j['attempts'] = (int) $j['attempts'];

                return $j;
            })->all();

        return $m;
    }

    /**
     * The stored SMTP password of one mailbox, for pasting into a sending tool. Decrypted for this response only;
     * the audit entry records who and which mailbox, never the value.
     *
     * @return array{password: string}
     */
    public static function revealMailboxPassword(Actor $actor, string $id): array
    {
        $m = DB::table('mailboxes')->where('id', $id)->where('org_id', $actor->orgId)->first(['email', 'credential_id']);
        if (! $m) {
            throw ApiError::notFound('Mailbox');
        }
        if (! $m->credential_id) {
            throw ApiError::badRequest('No password is stored for this mailbox');
        }
        $password = Vault::fromConfig()->reveal($m->credential_id);
        Audit::log($actor, 'mailbox.reveal_password', ['type' => 'mailbox', 'id' => $id], ['email' => $m->email]);

        return ['password' => $password];
    }

    // ---------------- Registration of existing mailboxes (manual provider / import) ----------------

    /** @return array<string, mixed> normalised providers row */
    private static function loadProviderForOrg(string $orgId, string $providerId): array
    {
        $row = DB::table('providers')->where('id', $providerId)->where('org_id', $orgId)->first();
        if (! $row) {
            throw ApiError::badRequest('Unknown provider');
        }
        $p = Registry::normalize($row);
        if (! $p['enabled']) {
            throw ApiError::badRequest("Provider \"{$p['name']}\" is disabled");
        }

        return $p;
    }

    /** A whole number, or a refusal worded like the database's own (a port such as 587.5 was never stored). */
    private static function wholeNumber(int|float|null $n): ?int
    {
        if ($n === null || is_int($n)) {
            return $n;
        }
        throw ApiError::badRequest('invalid input syntax for type integer: "'.$n.'"');
    }

    /**
     * Inserts a mailbox record for a mailbox that already exists at its provider. Never creates anything remotely.
     * Returns null if the address is already in the inventory (duplicate).
     *
     * @param  array<string, mixed>  $provider
     * @param  array<string, mixed>  $input  RegisterInput (camelCase keys)
     */
    private static function insertExisting(string $orgId, array $provider, object $domain, array $input, string $email, string $localPart): ?string
    {
        $host = ($input['smtpHost'] ?? null) ?: $provider['smtp_host'];
        $port = ($input['smtpPort'] ?? null) ?: $provider['smtp_port'];
        $security = ($input['smtpSecurity'] ?? null) ?: $provider['smtp_security'];
        $problems = MailboxRules::validateSmtpEndpoint($host, $port, $security);
        if ($problems) {
            throw ApiError::badRequest(implode('; ', $problems));
        }
        if (empty($input['smtpPassword'])) {
            throw ApiError::badRequest('SMTP password is required to register an existing mailbox');
        }
        $port = self::wholeNumber($port);
        $imapPort = self::wholeNumber(($input['imapPort'] ?? null) ?: $provider['imap_port']);
        if (DB::table('mailboxes')->where('org_id', $orgId)->where('email', $email)->exists()) {
            return null;
        }
        $id = (string) Str::uuid();
        DB::table('mailboxes')->insert([
            'id' => $id, 'org_id' => $orgId, 'domain_id' => $domain->id, 'provider_id' => $provider['id'], 'email' => $email, 'local_part' => $localPart,
            'first_name' => $input['firstName'] ?? null, 'last_name' => $input['lastName'] ?? null, 'external_id' => $input['externalId'] ?? null,
            'smtp_host' => $host, 'smtp_port' => $port, 'smtp_security' => $security, 'smtp_username' => ($input['smtpUsername'] ?? null) ?: $email,
            'imap_host' => ($input['imapHost'] ?? null) ?: $provider['imap_host'], 'imap_port' => $imapPort,
            'daily_limit' => $input['dailyLimit'] ?? $provider['default_daily_limit'], 'status' => 'pending',
        ]);
        $credId = Vault::fromConfig()->store($orgId, 'smtp_password', $input['smtpPassword']);
        DB::table('mailboxes')->where('id', $id)->update(['credential_id' => $credId]);

        return $id;
    }

    private static function capacityLeft(object $domain): int
    {
        return (int) $domain->mailbox_capacity - DB::table('mailboxes')->where('domain_id', $domain->id)->where('status', '<>', 'disabled')->count();
    }

    /**
     * @param  array<string, mixed>  $input  email, providerId, firstName?, lastName?, externalId?, smtpHost?, smtpPort?, smtpSecurity?,
     *                                       smtpUsername?, smtpPassword, imapHost?, imapPort?, dailyLimit?
     * @return array<string, mixed>
     */
    public static function registerMailbox(Actor $actor, array $input): array
    {
        $v = MailboxRules::validateMailboxAddress($input['email'] ?? null);
        if (! $v['ok']) {
            throw ApiError::badRequest($v['error']);
        }

        return DB::transaction(function () use ($actor, $input, $v) {
            $provider = self::loadProviderForOrg($actor->orgId, $input['providerId']);
            $domain = DB::table('domains')->where('org_id', $actor->orgId)->where('name', $v['domain'])->lockForUpdate()->first();
            if (! $domain) {
                throw ApiError::badRequest("Domain {$v['domain']} is not in the inventory. Add it first.");
            }
            if ($domain->status === 'suspended') {
                throw ApiError::badRequest('Domain is suspended');
            }
            if (self::capacityLeft($domain) < 1) {
                throw ApiError::conflict("Domain {$v['domain']} is at its mailbox capacity ({$domain->mailbox_capacity})");
            }
            $id = self::insertExisting($actor->orgId, $provider, $domain, $input, $v['email'], $v['localPart']);
            if (! $id) {
                throw ApiError::conflict("Mailbox {$v['email']} already exists");
            }
            Audit::log($actor, 'mailbox.register', ['type' => 'mailbox', 'id' => $id], ['email' => $v['email'], 'provider' => $provider['name']]);

            return self::getMailbox($actor->orgId, $id);
        });
    }

    /** @param array<string, string> $r one CSV record */
    private static function pickCol(array $r, string $key): ?string
    {
        foreach (self::ALIASES[$key] as $alias) {
            if (isset($r[$alias]) && $r[$alias] !== '') {
                return $r[$alias];
            }
        }

        return null;
    }

    /** @return 'ssl'|'starttls'|'none'|false false = not a value we know */
    private static function normSecurity(string $v): string|false
    {
        $s = strtolower($v);

        return match (true) {
            in_array($s, ['ssl', 'tls', 'implicit', 'smtps'], true) => 'ssl',
            in_array($s, ['starttls', 'start_tls'], true) => 'starttls',
            in_array($s, ['none', 'plain'], true) => 'none',
            default => false,
        };
    }

    /** What JavaScript's Number("...") gave for a CSV cell: a number, or NAN when it is not one. */
    private static function number(string $v): int|float
    {
        if (! is_numeric($v)) {
            return NAN;
        }
        $n = $v + 0;

        return is_float($n) && is_finite($n) && floor($n) === $n && abs($n) < PHP_INT_MAX ? (int) $n : $n;
    }

    /**
     * Sending-tool layouts (Instantly, Smartlead), e.g. the ready-to-import files Maildoso produces. Their daily-limit
     * column is the tool's own campaign setting, so it is ignored: our provider limit and warm-up ramp govern sending.
     *
     * @param  list<string>  $norm  normalised header names
     * @return 'instantly'|'smartlead'|null
     */
    public static function detectToolLayout(array $norm): ?string
    {
        $all = fn (array $need) => ! array_diff($need, $norm);
        if ($all(['smtp_username', 'smtp_password', 'imap_password', 'warmup_enabled'])) {
            return 'instantly';
        }
        if ($all(['from_email', 'user_name', 'password', 'max_email_per_day'])) {
            return 'smartlead';
        }

        return null;
    }

    private static function normHeader(string $c): string
    {
        return preg_replace('/[\s-]+/', '_', strtolower(trim($c)));
    }

    /**
     * Which of our fields each CSV header maps to; unknown headers are listed so a wrong export is obvious before import.
     *
     * @param  list<string>  $headers
     * @return array{layout: ?string, mapped: array<string, string>|stdClass, ignored: list<string>, missingRequired: list<string>}
     */
    public static function csvColumnMapping(array $headers): array
    {
        $norm = array_map(self::normHeader(...), $headers);
        $layout = self::detectToolLayout($norm);
        $mapped = [];
        foreach (self::ALIASES as $field => $aliases) {
            if ($layout && $field === 'dailyLimit') {
                continue;
            }
            foreach ($aliases as $a) {
                if (in_array($a, $norm, true)) {
                    $mapped[$field] = $a;
                    break;
                }
            }
        }

        return [
            'layout' => $layout,
            'mapped' => $mapped ?: new stdClass,                   // {} in JSON, never []
            'ignored' => array_values(array_filter($norm, fn ($h) => ! in_array($h, $mapped, true))),
            'missingRequired' => array_values(array_filter(['email', 'smtpPassword'], fn ($f) => ! isset($mapped[$f]))),
        ];
    }

    /**
     * The CSV as records keyed by normalised header ("SMTP Host" and "smtp-host" both become smtp_host).
     *
     * @return array{0: list<string>, 1: list<array<string, string>>} headers, records
     */
    private static function parseCsv(string $text): array
    {
        $text = preg_replace('/^\xEF\xBB\xBF/', '', $text);
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $text);
        rewind($fh);
        $header = null;
        $records = [];
        $line = 0;
        try {
            while (($row = fgetcsv($fh, null, ',', '"', '')) !== false) {
                $line++;
                if ($row === [null] || (count($row) === 1 && trim((string) $row[0]) === '')) {
                    continue;                                      // empty line
                }
                $row = array_map(fn ($v) => trim((string) $v), $row);
                if ($header === null) {
                    $header = array_map(self::normHeader(...), $row);

                    continue;
                }
                if (count($row) !== count($header)) {
                    throw ApiError::badRequest('CSV could not be parsed: Invalid Record Length: columns length is '.count($header).', got '.count($row)." on line $line");
                }
                $records[] = array_combine($header, $row);
            }
        } finally {
            fclose($fh);
        }

        return [$records ? array_keys($records[0]) : [], $records];
    }

    private static function dbMessage(Throwable $e): string
    {
        // A QueryException's own message repeats the statement and its values; the driver's message does not.
        return $e instanceof QueryException && $e->getPrevious() ? $e->getPrevious()->getMessage() : $e->getMessage();
    }

    /**
     * Imports mailboxes that already exist at a provider, with their credentials. Passwords are encrypted
     * row by row; the CSV text itself is never stored or logged.
     *
     * @param  array{providerId: string, createMissingDomains?: bool, dryRun?: bool}  $opts
     * @return array{dryRun: bool, columns: array<string, mixed>, summary: array<string, int>, results: list<array<string, mixed>>, createdIds: list<string>}
     */
    public static function importMailboxesCsv(Actor $actor, string $csvText, array $opts): array
    {
        [$headers, $records] = self::parseCsv($csvText);
        if (count($records) > 5000) {
            throw ApiError::badRequest('At most 5000 mailboxes per import');
        }
        $columns = self::csvColumnMapping($headers);
        $dryRun = ! empty($opts['dryRun']);
        $results = [];
        $createdIds = [];
        $seen = [];
        try {
            DB::transaction(function () use ($actor, $records, $opts, $columns, $dryRun, &$results, &$createdIds, &$seen) {
                $provider = self::loadProviderForOrg($actor->orgId, $opts['providerId']);
                $domainCache = [];
                foreach ($records as $i => $r) {
                    $row = $i + 2;
                    $raw = self::pickCol($r, 'email') ?? '';
                    $v = MailboxRules::validateMailboxAddress($raw);
                    $invalid = function (string $message) use (&$results, $row, &$v) {
                        $results[] = ['row' => $row, 'value' => $v['email'], 'result' => 'invalid', 'message' => $message];
                    };
                    if (! $v['ok']) {
                        $results[] = ['row' => $row, 'value' => $raw, 'result' => 'invalid', 'message' => $v['error']];

                        continue;
                    }
                    if (isset($seen[$v['email']])) {
                        $results[] = ['row' => $row, 'value' => $v['email'], 'result' => 'duplicate', 'message' => 'Duplicate within this file'];

                        continue;
                    }
                    $seen[$v['email']] = true;
                    $domain = $domainCache[$v['domain']] ?? null;
                    if (! $domain) {
                        $domain = DB::table('domains')->where('org_id', $actor->orgId)->where('name', $v['domain'])->lockForUpdate()->first();
                        if (! $domain && ! empty($opts['createMissingDomains'])) {
                            $dv = Validation::validateDomain($v['domain']);
                            if ($dv['ok']) {
                                $domainId = (string) Str::uuid();
                                DB::table('domains')->insert([
                                    'id' => $domainId, 'org_id' => $actor->orgId, 'name' => $dv['domain'], 'provider_id' => $provider['id'],
                                    'mailbox_capacity' => $provider['max_mailboxes_per_domain'],
                                ]);
                                $domain = DB::table('domains')->where('id', $domainId)->first();
                            }
                        }
                        if ($domain) {
                            $domainCache[$v['domain']] = $domain;
                        }
                    }
                    if (! $domain) {
                        $invalid("Domain {$v['domain']} is not in the inventory");

                        continue;
                    }
                    if ($domain->status === 'suspended') {
                        $invalid('Domain is suspended');

                        continue;
                    }
                    // Exports often give only the port (Maildoso's API does); infer the mode from the well-known ports.
                    $portRaw = self::pickCol($r, 'smtpPort');
                    $secRaw = self::pickCol($r, 'smtpSecurity');
                    $sec = $secRaw ? self::normSecurity($secRaw) : ($portRaw === '465' ? 'ssl' : ($portRaw === '587' || $portRaw === '25' ? 'starttls' : null));
                    if ($sec === false) {
                        $invalid('smtp_security must be ssl, starttls or none');

                        continue;
                    }
                    $imapPortRaw = self::pickCol($r, 'imapPort');
                    $limitRaw = $columns['layout'] ? null : self::pickCol($r, 'dailyLimit');
                    // One login per mailbox: a separate IMAP password would be lost, so such a row is refused instead.
                    $imapPw = self::pickCol($r, 'imapPassword');
                    if ($imapPw && $imapPw !== self::pickCol($r, 'smtpPassword')) {
                        $invalid('IMAP password differs from the SMTP password; separate IMAP logins are not supported');

                        continue;
                    }
                    $firstName = self::pickCol($r, 'firstName');
                    $lastName = self::pickCol($r, 'lastName');
                    $full = self::pickCol($r, 'fullName');
                    if (! $firstName && ! $lastName && $full) {
                        $parts = preg_split('/\s+/', trim($full));
                        $firstName = $parts[0];
                        $lastName = implode(' ', array_slice($parts, 1)) ?: null;
                    }
                    $num = function (?string $raw): int|float|null {
                        $n = $raw ? self::number($raw) : null;

                        return is_float($n) && is_nan($n) ? null : $n;  // not a number: the mail server's own value is used
                    };
                    $limit = $limitRaw ? self::number($limitRaw) : null;
                    $input = [
                        'email' => $v['email'], 'providerId' => $provider['id'], 'firstName' => $firstName, 'lastName' => $lastName,
                        'externalId' => self::pickCol($r, 'externalId'), 'smtpHost' => self::pickCol($r, 'smtpHost'), 'smtpPort' => $num($portRaw),
                        'smtpSecurity' => $sec, 'smtpUsername' => self::pickCol($r, 'smtpUsername'), 'smtpPassword' => self::pickCol($r, 'smtpPassword'),
                        'imapHost' => self::pickCol($r, 'imapHost'), 'imapPort' => $num($imapPortRaw), 'dailyLimit' => $limit,
                    ];
                    if ($limit !== null && (! is_int($limit) || $limit < 0)) {
                        $invalid('daily_limit must be a non-negative integer');

                        continue;
                    }
                    if (DB::table('mailboxes')->where('org_id', $actor->orgId)->where('email', $v['email'])->exists()) {
                        $results[] = ['row' => $row, 'value' => $v['email'], 'result' => 'duplicate', 'message' => 'Already in inventory'];

                        continue;
                    }
                    if (self::capacityLeft($domain) < 1) {
                        $invalid("Domain at capacity ({$domain->mailbox_capacity})");

                        continue;
                    }
                    try {
                        // Nested transaction (a savepoint) so one bad row does not abort the whole import.
                        $id = DB::transaction(fn () => self::insertExisting($actor->orgId, $provider, $domain, $input, $v['email'], $v['localPart']));
                        if ($id) {
                            $createdIds[] = $id;
                            $results[] = ['row' => $row, 'value' => $v['email'], 'result' => 'created', 'id' => $id];
                        } else {
                            $results[] = ['row' => $row, 'value' => $v['email'], 'result' => 'duplicate', 'message' => 'Already in inventory'];
                        }
                    } catch (Throwable $e) {
                        $invalid(self::dbMessage($e));
                    }
                }
                // Dry run: everything above ran for real inside the transaction (same validation, capacity and duplicate
                // checks), then it is rolled back, so nothing is written and no secret is stored.
                if ($dryRun) {
                    throw new DryRunRollback;
                }
                Audit::log($actor, 'mailbox.import_csv', ['type' => 'mailbox'], ['provider' => $provider['name'], ...Domains::summarize($results)]);
            });
        } catch (DryRunRollback) {
            // rolled back on purpose
        }

        return ['dryRun' => $dryRun, 'columns' => $columns, 'summary' => Domains::summarize($results), 'results' => $results, 'createdIds' => $dryRun ? [] : $createdIds];
    }

    /**
     * @param  array<string, mixed>  $patch  firstName?, lastName?, dailyLimit?, smtpHost?, smtpPort?, smtpSecurity?, smtpUsername?, imapHost?, imapPort?, externalId?
     * @return array<string, mixed>
     */
    public static function updateMailbox(Actor $actor, string $id, array $patch): array
    {
        return DB::transaction(function () use ($actor, $id, $patch) {
            $cur = DB::table('mailboxes')->where('id', $id)->where('org_id', $actor->orgId)->lockForUpdate()->first();
            if (! $cur) {
                throw ApiError::notFound('Mailbox');
            }
            $curPort = $cur->smtp_port === null ? null : (int) $cur->smtp_port;
            $host = $patch['smtpHost'] ?? $cur->smtp_host;
            $port = $patch['smtpPort'] ?? $curPort;
            $sec = $patch['smtpSecurity'] ?? $cur->smtp_security;
            if (! empty($patch['smtpHost']) || ! empty($patch['smtpPort']) || ! empty($patch['smtpSecurity'])) {
                $problems = MailboxRules::validateSmtpEndpoint($host, $port, $sec);
                if ($problems) {
                    throw ApiError::badRequest(implode('; ', $problems));
                }
            }
            $smtpChanged = $host !== $cur->smtp_host || $port !== $curPort || $sec !== $cur->smtp_security
                || (! empty($patch['smtpUsername']) && $patch['smtpUsername'] !== $cur->smtp_username);
            $set = ['smtp_host' => $host, 'smtp_port' => $port, 'smtp_security' => $sec, 'updated_at' => now()];
            // A value replaces the stored one; null (or not sent) leaves it as it is.
            foreach (['firstName' => 'first_name', 'lastName' => 'last_name', 'dailyLimit' => 'daily_limit', 'smtpUsername' => 'smtp_username',
                'imapHost' => 'imap_host', 'imapPort' => 'imap_port', 'externalId' => 'external_id'] as $key => $col) {
                if (isset($patch[$key])) {
                    $set[$col] = $patch[$key];
                }
            }
            if ($smtpChanged) {
                $set['auth_status'] = 'unknown';
            }
            DB::table('mailboxes')->where('id', $id)->where('org_id', $actor->orgId)->update($set);
            // Our own mail server enforces the limit itself; if it cannot be told, the change is not saved.
            if (isset($patch['dailyLimit']) && (int) $patch['dailyLimit'] !== (int) $cur->daily_limit) {
                ServerLimits::pushDailyLimits($actor->orgId, [$id], true);
            }
            Audit::log($actor, 'mailbox.update', ['type' => 'mailbox', 'id' => $id], $patch);

            return self::getMailbox($actor->orgId, $id);
        });
    }

    /** Credential rotation: replace the stored SMTP password. Old ciphertext is overwritten, never kept. */
    public static function setMailboxPassword(Actor $actor, string $id, string $password): void
    {
        if (strlen($password) < 8) {
            throw ApiError::badRequest('Password must be at least 8 characters');
        }
        DB::transaction(function () use ($actor, $id, $password) {
            $m = DB::table('mailboxes')->where('id', $id)->where('org_id', $actor->orgId)->lockForUpdate()->first(['id', 'credential_id']);
            if (! $m) {
                throw ApiError::notFound('Mailbox');
            }
            $vault = Vault::fromConfig();
            if ($m->credential_id) {
                $vault->replace($m->credential_id, $password);
            } else {
                $cred = $vault->store($actor->orgId, 'smtp_password', $password);
                DB::table('mailboxes')->where('id', $id)->update(['credential_id' => $cred]);
            }
            DB::table('mailboxes')->where('id', $id)->update(['auth_status' => 'unknown', 'updated_at' => now()]);
            Audit::log($actor, 'mailbox.credential_rotate', ['type' => 'mailbox', 'id' => $id]);
        });
    }

    /**
     * Pause/resume/disable only change our inventory and sending gate. They never delete anything at the provider.
     *
     * @param  list<string>  $ids
     * @param  'pause'|'resume'|'disable'  $action
     * @return array{affected: int, ids: list<string>}
     */
    public static function applyStatusAction(Actor $actor, array $ids, string $action, ?string $reason = null): array
    {
        if (! $ids) {
            throw ApiError::badRequest('No mailboxes selected');
        }
        if (count($ids) > 1000) {
            throw ApiError::badRequest('At most 1000 mailboxes per bulk action');
        }
        $hit = DB::transaction(function () use ($actor, $ids, $action, $reason) {
            $q = DB::table('mailboxes')->where('org_id', $actor->orgId)->whereIn('id', $ids);
            if ($action === 'pause') {
                $q->where('status', '<>', 'disabled');
            } elseif ($action === 'resume') {
                $q->whereIn('status', ['paused', 'disabled']);
            }
            $hit = $q->lockForUpdate()->pluck('id')->all();
            if (! $hit) {
                return [];
            }
            $set = match ($action) {
                'pause' => ['status' => 'paused', 'sending_status' => 'paused', 'paused_reason' => $reason],
                'disable' => ['status' => 'disabled', 'sending_status' => 'disabled', 'paused_reason' => $reason],
                default => [
                    'status' => DB::raw("CASE WHEN auth_status = 'ok' THEN 'active' ELSE 'pending' END"),
                    'sending_status' => DB::raw("CASE WHEN auth_status = 'ok' THEN 'enabled' ELSE 'not_ready' END"),
                    'paused_reason' => null,
                ],
            };
            DB::table('mailboxes')->where('org_id', $actor->orgId)->whereIn('id', $hit)->update([...$set, 'updated_at' => now()]);

            return $hit;
        });
        $meta = ['requested' => count($ids), 'affected' => count($hit)];
        if ($reason !== null) {
            $meta['reason'] = $reason;
        }
        Audit::log($actor, "mailbox.$action", ['type' => 'mailbox'], $meta);

        return ['affected' => count($hit), 'ids' => $hit];
    }

    /**
     * The inventory as CSV. Credentials are deliberately not exported.
     *
     * @param  array<string, mixed>  $f  the list filters, plus ids?
     */
    public static function exportMailboxesCsv(string $orgId, array $f): string
    {
        $q = self::applyFilters(self::query(), $orgId, $f)->selectRaw(self::PUBLIC_COLS);
        if (! empty($f['ids'])) {
            $q->whereIn('m.id', $f['ids']);
        }
        $rows = $q->orderBy('d.name')->orderBy('m.email')->get()->map(self::shape(...))->all();
        $columns = ['email', 'domain_name', 'provider_name', 'provider_kind', 'external_id', 'smtp_host', 'smtp_port', 'smtp_security', 'smtp_username',
            'imap_host', 'imap_port', 'status', 'auth_status', 'sending_status', 'daily_limit', 'sent_today', 'last_success_test_at', 'last_error', 'created_at', 'forward_to', 'imap_status'];

        return Csv::stringify($rows, $columns);
    }

    // ---------------- SMTP tests ----------------

    /** The SMTP client. Tests bind 'smtp.probe' to a fake so nothing leaves the machine. */
    public static function prober(): SmtpProber
    {
        return app()->bound('smtp.probe') ? app('smtp.probe') : new SmtpProbe;
    }

    /**
     * Test hook (self-signed certificates in a local SMTP test server).
     *
     * @param  array{allowInvalidCerts?: bool}  $o
     */
    public static function _setProbeOverrides(array $o): void
    {
        self::$probeOverrides = $o;
    }

    private static function loadForTest(string $orgId, string $id): object
    {
        $m = DB::table('mailboxes as m')->join('providers as p', 'p.id', '=', 'm.provider_id')->where('m.id', $id)->where('m.org_id', $orgId)
            ->first(['m.*', 'p.connect_timeout_ms', 'p.auth_timeout_ms']);
        if (! $m) {
            throw ApiError::notFound('Mailbox');
        }

        return $m;
    }

    /**
     * @param  array<string, mixed>  $r  a probe result
     * @param  'connect'|'auth'|'send'  $kind
     */
    public static function recordProbe(string $mailboxId, string $kind, array $r, ?string $recipient = null): void
    {
        DB::table('smtp_tests')->insert([
            'mailbox_id' => $mailboxId, 'kind' => $kind, 'connected' => $r['connected'], 'tls' => $r['tls'], 'tls_detail' => $r['tlsDetail'],
            'auth' => $r['auth'], 'message_accepted' => $r['messageAccepted'], 'recipient' => $recipient,
            'smtp_response' => $r['smtpResponse'] === null ? null : mb_substr($r['smtpResponse'], 0, 2000),
            'error' => $r['error'] === null ? null : mb_substr($r['error'], 0, 2000),
            'stage_failed' => $r['stageFailed'], 'duration_ms' => $r['durationMs'],
        ]);
    }

    /**
     * @param  object  $m  a mailboxes row with the provider's connect_timeout_ms and auth_timeout_ms
     * @param  array{to: string}|null  $send
     * @return array<string, mixed> the probe result
     */
    public static function runAuthProbe(object $m, string $password, ?array $send = null): array
    {
        return self::prober()->probe([
            'host' => $m->smtp_host, 'port' => (int) $m->smtp_port, 'security' => $m->smtp_security, 'username' => $m->smtp_username ?: $m->email, 'password' => $password,
            'ehloName' => config('mailinfra.smtp_probe.ehlo_name'),
            'connectTimeoutMs' => min((int) ($m->connect_timeout_ms ?? config('mailinfra.smtp.connect_timeout_ms')), 60000),
            'authTimeoutMs' => min((int) ($m->auth_timeout_ms ?? config('mailinfra.smtp.auth_timeout_ms')), 60000),
            'allowInvalidCerts' => self::$probeOverrides['allowInvalidCerts'] ?? (config('mailinfra.smtp_probe.allow_invalid_certs') && ! app()->isProduction()),
            'send' => $send ? [
                'from' => $m->email, 'to' => $send['to'], 'subject' => 'Infrastructure connectivity test',
                'text' => "This is an internal infrastructure test sent from {$m->email} to an authorized test recipient.\nSMTP acceptance of this message does not prove delivery or inbox placement.",
            ] : null,
        ]);
    }

    /**
     * Connection + TLS + authentication test for one mailbox. Updates auth_status and health fields.
     * Paused/disabled mailboxes keep their status; only their auth data is refreshed.
     *
     * @param  array{sendTo?: ?string}  $opts
     * @return array<string, mixed> the probe result
     */
    public static function testMailbox(Actor $actor, string $id, array $opts = []): array
    {
        $m = self::loadForTest($actor->orgId, $id);
        $sendTo = $opts['sendTo'] ?? null;
        $to = $sendTo ? strtolower(trim($sendTo)) : null;
        if ($to !== null && ! in_array($to, config('mailinfra.authorized_test_recipients'), true)) {
            throw ApiError::forbidden('Recipient is not on AUTHORIZED_TEST_RECIPIENTS');
        }
        $problems = MailboxRules::validateSmtpEndpoint($m->smtp_host, $m->smtp_port === null ? null : (int) $m->smtp_port, $m->smtp_security);
        if ($problems) {
            throw ApiError::badRequest(implode('; ', $problems));
        }
        if (! $m->credential_id) {
            throw ApiError::badRequest('Mailbox has no stored credential');
        }
        $password = Vault::fromConfig()->reveal($m->credential_id);
        $r = self::runAuthProbe($m, $password, $to !== null ? ['to' => $to] : null);
        DB::transaction(function () use ($actor, $id, $r, $sendTo) {
            self::recordProbe($id, $sendTo ? 'send' : 'auth', $r, $sendTo);
            $ok = $r['auth'] === 'ok';
            $now = now();
            $set = ['last_test_at' => $now, 'auth_status' => $ok ? 'ok' : ($r['auth'] === 'not_attempted' ? 'unknown' : 'failed'), 'updated_at' => $now];
            if ($ok) {
                $set['last_success_test_at'] = $now;
                $set['last_error'] = null;
            } else {
                $set['last_error'] = $r['error'];
                // A passing test never promotes a mailbox (promotion needs the full verify pipeline incl. DNS);
                // a failing test demotes an active mailbox to warning and closes its sending gate.
                $set['status'] = DB::raw("CASE WHEN status = 'active' THEN 'warning' ELSE status END");
                $set['sending_status'] = DB::raw("CASE WHEN sending_status = 'enabled' THEN 'not_ready' ELSE sending_status END");
            }
            DB::table('mailboxes')->where('id', $id)->update($set);
            if ($sendTo) {
                Audit::log($actor, 'mailbox.test_send', ['type' => 'mailbox', 'id' => $id], ['recipient' => $sendTo, 'accepted' => $r['messageAccepted']]);
            }
        });
        // Information only: the IMAP result never changes status, the sending gate or the SMTP fields.
        $r['imap'] = self::imapCheck($m, $password);

        return $r;
    }

    // ---------------- IMAP sign-in test ----------------

    /** The IMAP client. Tests bind 'imap.probe' to a fake so nothing leaves the machine. */
    public static function imapProber(): ImapProber
    {
        return app()->bound('imap.probe') ? app('imap.probe') : new ImapProbe;
    }

    /**
     * Signs in to the mailbox's IMAP server and out again (no mail is read) and stores the result on the mailbox.
     * It is information only and never throws: the SMTP test, the queued test and the verify step all go on whatever
     * happens here. null = the mailbox has no IMAP host or port, so nothing was attempted.
     *
     * @param  object  $m  a mailboxes row with the provider's connect_timeout_ms and auth_timeout_ms
     * @return array{connected: bool, tls: string, auth: string, stageFailed: ?string, error: ?string, durationMs: int}|null
     */
    public static function imapCheck(object $m, string $password): ?array
    {
        $attempted = ! empty($m->imap_host) && ! empty($m->imap_port);
        $r = null;
        if ($attempted) {
            $started = microtime(true);
            try {
                $p = self::imapProber()->probe([
                    'host' => $m->imap_host, 'port' => (int) $m->imap_port, 'username' => $m->smtp_username ?: $m->email, 'password' => $password,
                    'connectTimeoutMs' => min((int) ($m->connect_timeout_ms ?? config('mailinfra.smtp.connect_timeout_ms')), 60000),
                    'authTimeoutMs' => min((int) ($m->auth_timeout_ms ?? config('mailinfra.smtp.auth_timeout_ms')), 60000),
                    'allowInvalidCerts' => self::$probeOverrides['allowInvalidCerts'] ?? (config('mailinfra.smtp_probe.allow_invalid_certs') && ! app()->isProduction()),
                    'requireTls' => app()->isProduction(),
                ]);
                $r = [
                    'connected' => (bool) $p['connected'], 'tls' => $p['tls'], 'auth' => $p['auth'], 'stageFailed' => $p['stageFailed'],
                    'error' => $p['error'] === null ? null : mb_substr((string) $p['error'], 0, 2000), 'durationMs' => (int) $p['durationMs'],
                ];
            } catch (Throwable $e) {
                // The password must never reach an error text, whatever threw.
                $r = [
                    'connected' => false, 'tls' => ImapProbe::isImplicitTlsPort((int) $m->imap_port) ? 'implicit' : 'none', 'auth' => 'not_attempted', 'stageFailed' => 'connect',
                    'error' => mb_substr(str_replace($password, '***', $e->getMessage()), 0, 500), 'durationMs' => (int) round((microtime(true) - $started) * 1000),
                ];
            }
        }
        try {
            $ok = $r !== null && $r['auth'] === 'ok' && ! $r['stageFailed'];
            DB::table('mailboxes')->where('id', $m->id)->update($r === null
                ? ['imap_status' => 'unknown', 'last_imap_error' => null]
                : ['imap_status' => $ok ? 'ok' : 'failed', 'last_imap_test_at' => now(), 'last_imap_error' => $ok ? null : ($r['error'] ?? 'IMAP sign-in failed')]);
        } catch (Throwable $e) {
            report($e);
        }

        return $r;
    }

    // ---------------- Our own mail server: sending counts and forwarding ----------------

    private const NO_COUNTS = 'Sending counts are not available for this mailbox.';

    private const UNREACHABLE = 'The mail server could not be reached.';

    private const FORWARD_ADDRESS = '/^[a-z0-9._%+\-]+@[a-z0-9\-]+(\.[a-z0-9\-]+)+$/';

    /**
     * The adapter of a mailbox's mail server when it is our own and offers $method; null otherwise.
     *
     * @param  array<string, ?ProviderAdapter>  $cache  one adapter (one connection) per mail server within a call
     */
    private static function mailServer(string $providerId, string $method, array &$cache = []): ?ProviderAdapter
    {
        if (! array_key_exists($providerId, $cache)) {
            $row = DB::table('providers')->where('id', $providerId)->first();
            $cache[$providerId] = $row && $row->kind === 'dovecot_sql' ? Registry::adapterFor(Registry::normalize($row)) : null;
        }
        $adapter = $cache[$providerId];

        return $adapter && method_exists($adapter, $method) ? $adapter : null;
    }

    /** @return list<string> the last $days UTC days as YYYY-MM-DD, oldest first, ending today */
    private static function dayList(int $days): array
    {
        $now = time();
        $out = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $out[] = gmdate('Y-m-d', $now - $i * 86400);
        }

        return $out;
    }

    /**
     * What the mail server counted for one mailbox per UTC day (recipients accepted at submission).
     * When the counts cannot be read the answer says so; zeros are never made up.
     *
     * @return array{available: bool, reason: ?string, dailyLimit: int, days: list<array{day: string, sent: int}>}
     */
    public static function mailboxVolume(string $orgId, string $id, int $days): array
    {
        $m = DB::table('mailboxes')->where('id', $id)->where('org_id', $orgId)->first(['email', 'daily_limit', 'provider_id']);
        if (! $m) {
            throw ApiError::notFound('Mailbox');
        }
        $out = fn (bool $available, ?string $reason, array $series) => ['available' => $available, 'reason' => $reason, 'dailyLimit' => (int) $m->daily_limit, 'days' => $series];
        $adapter = self::mailServer($m->provider_id, 'mailboxSendingHistory');
        if (! $adapter) {
            return $out(false, self::NO_COUNTS, []);
        }
        try {
            $rows = $adapter->mailboxSendingHistory([$m->email], $days);
        } catch (Throwable $e) {
            Log::warning('Sending counts could not be read from the mail server', ['error' => $e->getMessage()]);

            return $out(false, self::UNREACHABLE, []);
        }
        $sent = [];
        foreach ($rows as $row) {
            $sent[$row['day']] = (int) $row['sent'];
        }

        return $out(true, null, array_map(fn ($d) => ['day' => $d, 'sent' => $sent[$d] ?? 0], self::dayList($days)));
    }

    /**
     * Mailboxes × days: one page of mailboxes sorted by address, with what each sent per UTC day.
     * One mail server query per mail server on the page.
     *
     * @param  array{days: int, page: int, pageSize: int, search?: ?string, domainId?: ?string}  $f
     * @return array{days: list<string>, items: list<array<string, mixed>>, total: int, page: int, pageSize: int}
     */
    public static function volumeOverview(string $orgId, array $f): array
    {
        $days = self::dayList($f['days']);
        $filters = ['search' => $f['search'] ?? null, 'domainId' => $f['domainId'] ?? null];
        $rows = self::applyFilters(self::query(), $orgId, $filters)->orderBy('m.email')->orderBy('m.id')
            ->limit($f['pageSize'])->offset(($f['page'] - 1) * $f['pageSize'])
            ->get(['m.id', 'm.email', 'd.name as domain_name', 'm.daily_limit', 'm.provider_id']);
        $available = [];
        $sent = [];
        foreach ($rows->groupBy('provider_id') as $providerId => $group) {
            $available[$providerId] = false;
            $adapter = self::mailServer((string) $providerId, 'mailboxSendingHistory');
            if (! $adapter) {
                continue;
            }
            try {
                foreach ($adapter->mailboxSendingHistory($group->pluck('email')->all(), count($days)) as $row) {
                    $sent[strtolower($row['email'])][$row['day']] = (int) $row['sent'];
                }
                $available[$providerId] = true;
            } catch (Throwable $e) {
                Log::warning('Sending counts could not be read from the mail server', ['error' => $e->getMessage()]);
            }
        }
        $items = [];
        foreach ($rows as $m) {
            $ok = $available[$m->provider_id];
            $counts = $ok ? array_map(fn ($d) => $sent[strtolower($m->email)][$d] ?? 0, $days) : null;
            $items[] = [
                'id' => $m->id, 'email' => $m->email, 'domain_name' => $m->domain_name, 'daily_limit' => (int) $m->daily_limit,
                'available' => $ok, 'counts' => $counts, 'total' => $ok ? array_sum($counts) : null,
            ];
        }

        return [
            'days' => $days, 'items' => $items, 'total' => self::applyFilters(self::query(), $orgId, $filters)->count(),
            'page' => $f['page'], 'pageSize' => $f['pageSize'],
        ];
    }

    /** The address to forward to, lower-cased and trimmed; null or empty = forwarding off. */
    public static function forwardTarget(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $to = strtolower(trim($value));
        if ($to === '') {
            return null;
        }
        if (strlen($to) > 254 || ! preg_match(self::FORWARD_ADDRESS, $to) || str_contains($to, '..')) {
            throw ApiError::badRequest('Enter a valid email address to forward to.');
        }

        return $to;
    }

    /**
     * Sets or clears the forwarding of one mailbox. The mail server is written first; when that fails nothing is saved.
     *
     * @param  array<string, ?ProviderAdapter>  $adapters
     */
    private static function applyForwarding(Actor $actor, string $id, ?string $to, array &$adapters): void
    {
        DB::transaction(function () use ($actor, $id, $to, &$adapters) {
            $m = DB::table('mailboxes')->where('id', $id)->where('org_id', $actor->orgId)->lockForUpdate()->first(['id', 'email', 'provider_id']);
            if (! $m) {
                throw ApiError::notFound('Mailbox');
            }
            if ($to !== null) {
                if ($to === strtolower($m->email)) {
                    throw ApiError::badRequest('A mailbox cannot forward to its own address.');
                }
                if (DB::table('mailboxes')->where('org_id', $actor->orgId)->where('email', $to)->whereNotNull('forward_to')->exists()) {
                    throw ApiError::badRequest('That mailbox forwards its own mail. Choose an address that does not forward.');
                }
            }
            $adapter = self::mailServer($m->provider_id, 'setMailboxForward', $adapters);
            if (! $adapter) {
                throw ApiError::badRequest('Forwarding is not available for this mailbox.');
            }
            $adapter->setMailboxForward($m->email, $to);
            DB::table('mailboxes')->where('id', $id)->update(['forward_to' => $to, 'updated_at' => now()]);
            if ($to !== null) {
                Audit::log($actor, 'mailbox.forwarding_set', ['type' => 'mailbox', 'id' => $id], ['forwardTo' => $to]);
            } else {
                Audit::log($actor, 'mailbox.forwarding_cleared', ['type' => 'mailbox', 'id' => $id]);
            }
        });
    }

    /**
     * A copy of every incoming message goes to $forwardTo; the mailbox keeps its own copy. null turns it off.
     *
     * @return array<string, mixed> the mailbox
     */
    public static function setForwarding(Actor $actor, string $id, ?string $forwardTo): array
    {
        $adapters = [];
        self::applyForwarding($actor, $id, self::forwardTarget($forwardTo), $adapters);

        return self::getMailbox($actor->orgId, $id);
    }

    /**
     * The same change for many mailboxes. Each is handled on its own; a failure is listed and the rest go on.
     *
     * @param  list<string>  $ids
     * @return array{updated: int, failed: list<array{id: string, email: string, error: string}>}
     */
    public static function setForwardingBulk(Actor $actor, array $ids, ?string $forwardTo): array
    {
        $to = self::forwardTarget($forwardTo);
        $ids = array_values(array_unique($ids));
        $emails = DB::table('mailboxes')->where('org_id', $actor->orgId)->whereIn('id', $ids)->pluck('email', 'id');
        $adapters = [];
        $updated = 0;
        $failed = [];
        foreach ($ids as $id) {
            try {
                self::applyForwarding($actor, $id, $to, $adapters);
                $updated++;
            } catch (ApiError|ProviderError $e) {
                $failed[] = ['id' => $id, 'email' => $emails[$id] ?? '', 'error' => $e->getMessage()];
            } catch (Throwable $e) {
                report($e);
                $failed[] = ['id' => $id, 'email' => $emails[$id] ?? '', 'error' => 'The change could not be saved.'];
            }
        }

        return ['updated' => $updated, 'failed' => $failed];
    }
}
