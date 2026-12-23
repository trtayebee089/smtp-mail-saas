<?php

namespace App\Support;

use App\Providers\Mail\ProviderError;
use App\Support\SendingTools\InstantlyClient;
use App\Support\SendingTools\SendingToolClient;
use App\Support\SendingTools\SmartleadClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Port of apps/api/src/lib/sendingTools.ts: clients for adding custom SMTP/IMAP mailboxes to sending tools,
 * server to server. Passwords travel only in the request body to the tool over HTTPS; they are never written
 * to a file, a log, an error message or an API response of ours (see scrub()).
 *
 * Instantly API v2 (developer.instantly.ai):
 *   GET  /api/v2/accounts?limit=1              key check (scope accounts:read)
 *   GET  /api/v2/accounts?search=<email>       duplicate check before create
 *   POST /api/v2/accounts                      provider_code 1 = custom IMAP/SMTP (scope accounts:create)
 *   Bearer auth. Body is strict. Warm-up is NOT enabled at creation.
 * Smartlead (api.smartlead.ai):
 *   GET  /api/v1/email-accounts/?api_key=&limit=1
 *   POST /api/v1/email-accounts/save?api_key=  → { ok, emailAccountId }; 400 ACCOUNT_ALREADY_EXIST; 406 ACCOUNT_VERIFICATION_FAILED
 *   warmup_enabled is required by the API; we always send false.
 */
final class SendingTools
{
    /** Remove any secret that might be echoed back inside a provider error. */
    public static function scrub(string $text, array $secrets): string
    {
        foreach ($secrets as $s) {
            if (is_string($s) && strlen($s) >= 4) {
                $text = str_replace($s, '[redacted]', $text);
            }
        }

        return mb_substr($text, 0, 500);
    }

    /**
     * One request to a tool, repeated after a 429 (at most $attempts tries in all).
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>|null  $body  sent as JSON
     * @param  list<string>  $secrets  never allowed into an error message (URLs may carry an API key)
     * @return array{status: int, data: mixed}
     */
    public static function request(string $method, string $url, array $headers, ?array $body, string $label, array $secrets = [], int $attempts = 3): array
    {
        for ($i = 1; ; $i++) {
            try {
                /** @var PendingRequest $req */
                $req = Http::withHeaders($headers)->timeout(30);
                $res = $body === null ? $req->send($method, $url) : $req->withBody(json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 'application/json')->send($method, $url);
            } catch (ConnectionException $e) {
                // URLs may carry an API key (Smartlead): never include them in errors.
                $msg = preg_match('/timed? ?out|cURL error 28/i', $e->getMessage()) ? 'timeout' : self::scrub(preg_replace('~https?://\S+~i', '[url]', $e->getMessage()), $secrets);
                throw new ProviderError("$label request failed: $msg", false);
            }
            $text = $res->body();
            $data = null;
            if ($text !== '') {
                $data = json_decode($text, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $data = ['message' => mb_substr($text, 0, 300)];
                }
            }
            if ($res->status() === 429 && $i < $attempts) {
                $wait = $res->header('Retry-After');
                $wait = $wait !== '' && $wait !== null ? $wait : (is_array($data) ? ($data['error']['retry_after_seconds'] ?? 5) : 5);
                $wait = is_numeric($wait) ? (float) $wait : 1;       // Number('x') is NaN, and Math.max(1, NaN) clamps to the floor here
                Sleep::for((int) round(min(60, max(1, $wait)) * 1000))->milliseconds();

                continue;
            }

            return ['status' => $res->status(), 'data' => $data];
        }
    }

    public static function errText(mixed $d): string
    {
        if (is_array($d) && is_string($d['message'] ?? null)) {
            return $d['message'];
        }
        $e = is_array($d) ? ($d['error'] ?? null) : null;
        $v = (is_array($e) ? ($e['message'] ?? null) : null) ?? $e ?? json_encode($d ?? (object) [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($v) ? $v : (is_scalar($v) ? (string) $v : (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public static function defaultToolFactory(string $kind, string $key): SendingToolClient
    {
        return match ($kind) {
            'instantly' => new InstantlyClient($key),
            'smartlead' => new SmartleadClient($key),
            default => throw new RuntimeException("Unknown sending tool $kind"),
        };
    }
}
