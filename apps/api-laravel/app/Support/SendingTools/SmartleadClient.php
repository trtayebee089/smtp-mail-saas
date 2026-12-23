<?php

namespace App\Support\SendingTools;

use App\Providers\Mail\ProviderError;
use App\Support\SendingTools;

final class SmartleadClient implements SendingToolClient
{
    public function __construct(private readonly string $key, private readonly string $base = 'https://server.smartlead.ai') {}

    public function kind(): string
    {
        return 'smartlead';
    }

    private function url(string $path, string $extra = ''): string
    {
        return "{$this->base}{$path}?api_key=".rawurlencode($this->key).$extra;
    }

    public function verify(): string
    {
        $r = SendingTools::request('GET', $this->url('/api/v1/email-accounts/', '&offset=0&limit=1'), ['Accept' => 'application/json'], null, 'Smartlead', [$this->key]);
        if ($r['status'] === 401) {
            throw new ProviderError('Smartlead rejected the API key (401)', true, 401);
        }
        if ($r['status'] >= 400) {
            throw new ProviderError("Smartlead key check failed: HTTP {$r['status']} ".SendingTools::scrub(SendingTools::errText($r['data']), [$this->key]), $r['status'] < 500, $r['status']);
        }

        return 'API key accepted';
    }

    public function push(array $m): array
    {
        $body = [
            'from_name' => trim("{$m['firstName']} {$m['lastName']}"), 'from_email' => $m['email'], 'user_name' => $m['username'], 'password' => $m['password'],
            'smtp_host' => $m['smtpHost'], 'smtp_port' => $m['smtpPort'], 'imap_host' => $m['imapHost'], 'imap_port' => $m['imapPort'],
            'max_email_per_day' => $m['dailyLimit'], 'warmup_enabled' => false,
        ];
        $r = SendingTools::request('POST', $this->url('/api/v1/email-accounts/save'), ['Content-Type' => 'application/json', 'Accept' => 'application/json'], $body, 'Smartlead', [$this->key, $m['password']]);
        $d = is_array($r['data']) ? $r['data'] : [];
        if ($r['status'] < 300 && ($d['ok'] ?? null) !== false) {
            return ['status' => 'pushed', 'remoteId' => isset($d['emailAccountId']) ? (string) $d['emailAccountId'] : null];
        }
        $raw = (string) json_encode($r['data'] ?? (object) [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $msg = SendingTools::scrub(SendingTools::errText($r['data']), [$m['password'], $this->key]);
        if (preg_match('/ACCOUNT_ALREADY_EXIST/i', $raw) || preg_match('/already exist/i', $msg)) {
            $id = $d['emailAccountId'] ?? (is_array($d['error'] ?? null) ? ($d['error']['emailAccountId'] ?? null) : null) ?? (is_array($d['data'] ?? null) ? ($d['data']['emailAccountId'] ?? null) : null);

            return ['status' => 'exists', 'remoteId' => $id !== null ? (string) $id : null, 'message' => 'Already in Smartlead'];
        }
        if ($r['status'] === 406) {
            throw new ProviderError("Smartlead could not log in to the mailbox over SMTP/IMAP: $msg", true, 406);
        }
        throw new ProviderError("Smartlead HTTP {$r['status']}: $msg", $r['status'] < 500, $r['status']);
    }
}
