<?php

namespace App\Support\DnsProviders;

use App\Providers\Mail\ProviderError;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** Small JSON-over-HTTPS helper shared by DNS adapters (port of lib/dnsProviders/http.ts). Never puts credentials in error text. */
final class JsonCall
{
    public const TIMEOUT_SECONDS = 20;

    /**
     * Sends the request through Laravel's Http client (so tests fake it) and returns the raw response.
     *
     * @param  array<string, string>  $headers
     */
    public static function send(string $label, string $method, string $url, array $headers, ?string $body = null): Response
    {
        try {
            return Http::withHeaders($headers)->timeout(self::TIMEOUT_SECONDS)->send($method, $url, $body === null ? [] : ['body' => $body]);
        } catch (ConnectionException $e) {
            $why = preg_match('/timed? ?out/i', $e->getMessage()) ? 'timeout' : $e->getMessage();
            throw new ProviderError("$label request failed: $why", false);
        }
    }

    public static function encode(mixed $body): string
    {
        return json_encode($body === [] ? (object) [] : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  array<string, string>  $headers
     * @return mixed the decoded JSON body (null when empty)
     */
    public static function call(string $label, string $url, string $method = 'GET', array $headers = [], mixed $body = null): mixed
    {
        $res = self::send($label, $method, $url, $headers, $body === null ? null : self::encode($body));
        $text = $res->body();
        $data = null;
        if ($text !== '') {
            $data = json_decode($text, true);
            if ($data === null && json_last_error() !== JSON_ERROR_NONE) {
                $data = ['message' => mb_substr($text, 0, 300)];
            }
        }
        if (! $res->successful()) {
            $status = $res->status();
            $d = is_array($data) ? $data : [];
            $errors = isset($d['errors']) && is_array($d['errors']) && array_is_list($d['errors'])
                ? implode('; ', array_map(fn ($e) => is_array($e) ? (string) ($e['message'] ?? json_encode($e)) : (string) $e, $d['errors']))
                : null;
            $msg = $d['message'] ?? (is_array($d['error'] ?? null) ? ($d['error']['message'] ?? null) : null) ?? $errors ?? $d['id'] ?? "HTTP $status";
            $code = is_string($d['code'] ?? null) ? $d['code'].': ' : '';
            $path = parse_url($url, PHP_URL_PATH) ?: '/';
            $msg = mb_substr($code.(is_scalar($msg) ? (string) $msg : json_encode($msg)), 0, 300);
            throw new ProviderError("$label $method $path failed ($status): $msg", $status < 500 && $status !== 429, $status);
        }

        return $data;
    }
}
