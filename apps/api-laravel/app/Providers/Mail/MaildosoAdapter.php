<?php

namespace App\Providers\Mail;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Maildoso REST adapter, written against Maildoso's published OpenAPI document (info.version 0.1.0).
 * Port of apps/api/src/providers/maildoso.ts.
 *
 * Facts taken from the spec:
 *  - Auth: `Authorization: Bearer <PAT>` (PAT from app.maildoso.com → Settings → API Keys).
 *  - GET  /v1/user/accounts-lookup?keyword=&limit=&offset=  → { items: EmailAccount[], meta }
 *  - POST /v1/user/accounts  body EmailAccountInsert[] → 202 { results, task_id }. Async lifecycle:
 *         setup_awaiting → setup_processing → active | failed. No task-status endpoint is documented,
 *         so completion is detected by polling the lookup endpoint.
 *  - GET  /v1/user/domains → EmailDomain[] (no pagination).
 *  - GET  /v1/user/stats   → quotas { maildoso_accounts: { total, in_use }, ... }.
 *
 * NOT in the spec (and therefore configuration, not assumption):
 *  - The REST base URL: `config.baseUrl` is required.
 *  - The SMTP username: the account's email is used and the SMTP auth test confirms it.
 *  - SMTP encryption: inferred from the port (465 → ssl, otherwise starttls) and verified by the probe.
 *
 * Creating accounts consumes paid Maildoso plan quota, so it is refused unless `config.allowCreate === true`.
 */
final class MaildosoAdapter implements ProviderAdapter
{
    private const ACTIVE = ['active'];

    private const PENDING = ['pending', 'setup_awaiting', 'setup_processing'];

    private const FAILED = ['failed'];

    /**
     * @param  array<string, mixed>  $provider  normalised providers row (Registry::normalize)
     * @param  Closure(): ?string  $getSecret
     */
    public function __construct(private readonly array $provider, private readonly Closure $getSecret) {}

    public function kind(): string
    {
        return 'maildoso';
    }

    public function capabilities(): array
    {
        return [
            'createMailbox' => true, 'lookupMailbox' => true, 'listMailboxes' => true, 'listDomains' => true,
            'asyncCreation' => true, 'returnsPasswords' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $a  one EmailAccount from Maildoso
     * @return array<string, mixed>
     */
    public static function mapAccount(array $a): array
    {
        $status = strtolower((string) ($a['status'] ?? ''));
        $state = match (true) {
            in_array($status, self::ACTIVE, true) => 'active',
            in_array($status, self::PENDING, true) => 'pending',
            in_array($status, self::FAILED, true) => 'failed',
            $status !== '' => 'inactive',
            default => 'unknown',
        };
        $name = fn ($v) => is_string($v) && trim($v) !== '' ? trim($v) : null;
        $out = [
            'externalId' => (string) $a['id'], 'email' => strtolower((string) $a['email_account']), 'state' => $state,
            'rawStatus' => $a['status'] ?? null, 'username' => $a['email_account'],
            'domainExternalId' => isset($a['domain_id']) ? (string) $a['domain_id'] : null,
            'firstName' => $name($a['first_name'] ?? null), 'lastName' => $name($a['last_name'] ?? null),
        ];
        if (! empty($a['smtp']['smtp_host']) && ! empty($a['smtp']['port'])) {
            $port = (int) $a['smtp']['port'];
            $out['smtp'] = ['host' => $a['smtp']['smtp_host'], 'port' => $port, 'security' => $port === 465 ? 'ssl' : 'starttls', 'securityInferred' => true];
        }
        if (! empty($a['imap']['imap_host']) && ! empty($a['imap']['port'])) {
            $out['imap'] = ['host' => $a['imap']['imap_host'], 'port' => (int) $a['imap']['port']];
        }
        if (! empty($a['password'])) {
            $out['password'] = $a['password'];
        }

        return $out;
    }

    private function baseUrl(): ?string
    {
        $u = $this->provider['config']['baseUrl'] ?? null;

        return is_string($u) && $u !== '' ? rtrim($u, '/') : null;
    }

    public function createBlockedReason(): ?string
    {
        if (! $this->baseUrl()) {
            return 'Maildoso base URL is not configured (it is not stated in Maildoso\'s OpenAPI spec; confirm it with Maildoso).';
        }
        if (empty($this->provider['secret_credential_id'])) {
            return 'Maildoso API token (PAT) is not configured.';
        }
        if (($this->provider['config']['allowCreate'] ?? false) !== true) {
            return 'Mailbox creation on Maildoso is disabled for this provider (allowCreate=false). It uses paid plan quota; enable it explicitly.';
        }

        return null;
    }

    /** @return array{status: int, data: mixed} */
    private function request(string $method, string $path, mixed $body = null): array
    {
        $base = $this->baseUrl();
        if (! $base) {
            throw new NotSupportedError('Maildoso base URL is not configured');
        }
        $token = ($this->getSecret)();
        if (! $token) {
            throw new NotSupportedError('Maildoso API token is not configured');
        }
        try {
            $res = Http::withToken($token)->acceptJson()->timeout(20)->connectTimeout(10)
                ->send($method, $base.$path, $body !== null ? ['json' => $body] : []);
        } catch (ConnectionException $e) {
            $timeout = str_contains(strtolower($e->getMessage()), 'timed out');
            throw new ProviderError('Maildoso request failed: '.($timeout ? 'timeout' : self::withoutToken($e->getMessage(), $token)), false);
        }
        $text = $res->body();
        $data = $text !== '' ? json_decode($text, true) : null;
        if ($text !== '' && json_last_error() !== JSON_ERROR_NONE) {
            $data = $text;
        }
        if ($res->successful()) {
            return ['status' => $res->status(), 'data' => $data];
        }
        $detail = is_array($data)
            ? substr((string) json_encode($data['detail'] ?? $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 0, 400)
            : substr($text, 0, 400);
        // 429 and 5xx are temporary; 4xx are permanent (bad request, auth, quota, duplicates).
        $status = $res->status();
        $permanent = $status >= 400 && $status < 500 && $status !== 429 && $status !== 408;
        throw new ProviderError("Maildoso $method $path → HTTP $status: $detail", $permanent, $status);
    }

    private static function withoutToken(string $message, string $token): string
    {
        return str_replace($token, '[redacted]', $message);
    }

    public function healthCheck(): array
    {
        if (! $this->baseUrl()) {
            return ['ok' => false, 'message' => 'Base URL not configured'];
        }
        if (empty($this->provider['secret_credential_id'])) {
            return ['ok' => false, 'message' => 'API token not configured'];
        }
        try {
            $data = $this->request('GET', '/v1/user/stats')['data'];
            $acc = is_array($data) ? ($data['maildoso_accounts'] ?? null) : null;

            return [
                'ok' => true,
                'message' => is_array($acc) ? "Connected. Maildoso mailboxes in use: {$acc['in_use']} of {$acc['total']}." : 'Connected.',
                'details' => ['quotas' => $data],
            ];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    public function lookupMailbox(string $email): ?array
    {
        $target = strtolower($email);
        $qs = http_build_query(['keyword' => $target, 'limit' => '50', 'offset' => '0']);
        $data = $this->request('GET', "/v1/user/accounts-lookup?$qs")['data'];
        foreach ((is_array($data) ? ($data['items'] ?? []) : []) as $a) {
            if (strtolower((string) ($a['email_account'] ?? '')) === $target) {
                return self::mapAccount($a);
            }
        }

        return null;
    }

    public function createMailbox(array $req): array
    {
        $blocked = $this->createBlockedReason();
        if ($blocked) {
            throw new NotSupportedError($blocked);
        }
        // Idempotency: adopt an existing account rather than creating a duplicate (Maildoso returns 400 on duplicates).
        $existing = $this->lookupMailbox($req['email']);
        if ($existing) {
            return $existing;
        }
        $data = $this->request('POST', '/v1/user/accounts', [
            ['email_account' => $req['email'], 'first_name' => $req['firstName'], 'last_name' => $req['lastName'], 'password' => $req['password']],
        ])['data'];
        foreach ((is_array($data) ? ($data['results'] ?? []) : []) as $a) {
            if (strtolower((string) ($a['email_account'] ?? '')) === strtolower($req['email'])) {
                $mapped = self::mapAccount($a);
                $mapped['password'] ??= $req['password'];

                return $mapped;
            }
        }

        return ['externalId' => null, 'email' => $req['email'], 'state' => 'pending', 'rawStatus' => 'submitted'];
    }

    public function listMailboxes(): array
    {
        $out = [];
        $limit = 500;
        for ($offset = 0; $offset < 100000; $offset += $limit) {
            $qs = http_build_query(['limit' => (string) $limit, 'offset' => (string) $offset, 'order_by' => 'id']);
            $data = $this->request('GET', "/v1/user/accounts-lookup?$qs")['data'];
            $items = is_array($data) ? ($data['items'] ?? []) : [];
            foreach ($items as $a) {
                $out[] = self::mapAccount($a);
            }
            $total = is_array($data) ? ($data['meta']['total'] ?? null) : null;
            if (count($items) < $limit || ($total !== null && count($out) >= $total)) {
                break;
            }
        }

        return $out;
    }

    public function listDomains(): array
    {
        $data = $this->request('GET', '/v1/user/domains')['data'];
        $out = [];
        foreach ((is_array($data) ? $data : []) as $d) {
            $out[] = [
                'externalId' => (string) $d['id'], 'name' => strtolower((string) $d['domain_name']), 'rawStatus' => $d['domain_status'] ?? null,
                'accountsLimit' => $d['accounts_limit'] ?? null, 'linkedAccounts' => $d['linked_accounts'] ?? null,
            ];
        }

        return $out;
    }
}
