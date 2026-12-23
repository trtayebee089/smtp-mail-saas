<?php

namespace App\Support\SendingTools;

use App\Providers\Mail\ProviderError;
use App\Support\SendingTools;

final class InstantlyClient implements SendingToolClient
{
    public function __construct(private readonly string $key, private readonly string $base = 'https://api.instantly.ai') {}

    public function kind(): string
    {
        return 'instantly';
    }

    /** @return array<string, string> */
    private function h(): array
    {
        return ['Authorization' => "Bearer {$this->key}", 'Content-Type' => 'application/json', 'Accept' => 'application/json'];
    }

    public function verify(): string
    {
        $r = SendingTools::request('GET', "{$this->base}/api/v2/accounts?limit=1", $this->h(), null, 'Instantly', [$this->key]);
        if ($r['status'] === 401) {
            throw new ProviderError('Instantly rejected the API key (401)', true, 401);
        }
        if ($r['status'] === 403) {
            throw new ProviderError('The Instantly API key lacks the accounts:read / accounts:create scopes (403)', true, 403);
        }
        if ($r['status'] >= 400) {
            throw new ProviderError("Instantly key check failed: HTTP {$r['status']} ".SendingTools::errText($r['data']), $r['status'] < 500, $r['status']);
        }

        return 'API key accepted';
    }

    public function push(array $m): array
    {
        $found = SendingTools::request('GET', "{$this->base}/api/v2/accounts?limit=10&search=".rawurlencode($m['email']), $this->h(), null, 'Instantly', [$this->key]);
        $items = is_array($found['data']) ? ($found['data']['items'] ?? null) : null;
        if ($found['status'] < 300 && is_array($items)) {
            foreach ($items as $a) {
                $email = is_array($a) ? ($a['email'] ?? null) : null;
                if (is_scalar($email) && strtolower((string) $email) === strtolower($m['email'])) {
                    return ['status' => 'exists', 'remoteId' => $m['email'], 'message' => 'Already in Instantly'];
                }
            }
        }
        $body = [
            'email' => $m['email'], 'first_name' => $m['firstName'], 'last_name' => $m['lastName'], 'provider_code' => 1,
            'imap_username' => $m['username'], 'imap_password' => $m['password'], 'imap_host' => $m['imapHost'], 'imap_port' => $m['imapPort'],
            'smtp_username' => $m['username'], 'smtp_password' => $m['password'], 'smtp_host' => $m['smtpHost'], 'smtp_port' => $m['smtpPort'],
            'daily_limit' => $m['dailyLimit'],
        ];
        $r = SendingTools::request('POST', "{$this->base}/api/v2/accounts", $this->h(), $body, 'Instantly', [$this->key, $m['password']]);
        if ($r['status'] < 300) {
            $email = is_array($r['data']) ? ($r['data']['email'] ?? null) : null;

            return ['status' => 'pushed', 'remoteId' => (string) ($email ?? $m['email'])];
        }
        $msg = SendingTools::scrub(SendingTools::errText($r['data']), [$m['password'], $this->key]);
        if (preg_match('/already exists|already added|duplicate/i', $msg)) {
            return ['status' => 'exists', 'remoteId' => $m['email'], 'message' => $msg];
        }
        if ($r['status'] === 402) {
            throw new ProviderError('Instantly requires a paid plan for this (402)', true, 402);
        }
        throw new ProviderError("Instantly HTTP {$r['status']}: $msg", $r['status'] < 500, $r['status']);
    }
}
