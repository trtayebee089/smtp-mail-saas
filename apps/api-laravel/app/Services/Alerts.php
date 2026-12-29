<?php

namespace App\Services;

use App\Support\Actor;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Outbound alerts. Port of apps/api/src/services/alerts.ts.
 *
 * One channel: a webhook (ALERT_WEBHOOK_URL; empty = off). The body has a `text` key, so a Slack-style incoming
 * webhook shows it as a message. An alert never throws into its caller: a failure is logged as a warning and
 * recorded in the audit log, without the URL (it can carry a secret path).
 */
final class Alerts
{
    public const TIMEOUT_SECONDS = 5;

    /**
     * The webhook address, or '' when alerts are off.
     * TODO(shared config): add 'alert_webhook_url' => env('ALERT_WEBHOOK_URL', '') to config/mailinfra.php; the
     * env() fallback here does not work once the configuration is cached.
     */
    public static function webhookUrl(): string
    {
        return trim((string) (config('mailinfra.alert_webhook_url') ?? env('ALERT_WEBHOOK_URL', '')));
    }

    /**
     * Tell the owner that a sending IP was paused automatically. Called once per pause, by the code that did the
     * pause (SendingIps::autoPauseListedIp); it is not called when the IP was already paused.
     *
     * @param  array{id: string, ip: string, provider: ?string, listedOn: list<string>, pausedAt: string, pushed?: bool}  $p
     * @return 'off'|'sent'|'failed'
     */
    public static function sendingIpPaused(string $orgId, array $p): string
    {
        $lists = implode(', ', $p['listedOn']);
        $where = $p['provider'] !== null && $p['provider'] !== '' ? " on mail server {$p['provider']}" : '';
        $text = ($p['pushed'] ?? true)
            ? "Sending IP {$p['ip']}$where was paused automatically because it is listed on $lists; its mail waits in the queue until an owner resumes it."
            : "Sending IP {$p['ip']}$where is listed on $lists and was paused in the panel, but the mail server could not be reached: pause it again from the panel.";
        return self::deliver($orgId, [
            'event' => 'sending_ip.paused', 'ip' => $p['ip'], 'provider' => $p['provider'],
            'listedOn' => array_values($p['listedOn']), 'pausedAt' => $p['pausedAt'], 'text' => $text,
        ], $p['id']);
    }

    /**
     * Tell the owner that a sending IP is newly on a list that only alerts (Reputation::ALERT_ONLY_IP_LISTS). The
     * IP is not paused. Called once per check that finds new listings, with all of them.
     *
     * @param  array{id: string, ip: string, provider: ?string, listedOn: list<string>}  $p
     * @return 'off'|'sent'|'failed'
     */
    public static function sendingIpListed(string $orgId, array $p): string
    {
        $where = $p['provider'] !== null && $p['provider'] !== '' ? " on mail server {$p['provider']}" : '';
        $lists = implode(', ', $p['listedOn']);
        $text = "Sending IP {$p['ip']}$where is now listed on $lists. It was not paused and keeps sending: check the cause, and pause it from the panel if needed.";

        return self::deliver($orgId, [
            'event' => 'sending_ip.listed', 'ip' => $p['ip'], 'provider' => $p['provider'], 'listedOn' => array_values($p['listedOn']), 'text' => $text,
        ], $p['id']);
    }

    /**
     * One POST to the alert address. Never throws: the outcome goes to the audit log, without the address.
     *
     * @param  array<string, mixed>  $body  with `event` and `ip`
     * @return 'off'|'sent'|'failed'
     */
    private static function deliver(string $orgId, array $body, string $id): string
    {
        $url = self::webhookUrl();
        if ($url === '') {
            return 'off';
        }
        $target = ['type' => 'sending_ip', 'id' => $id];
        $meta = ['event' => $body['event'], 'ip' => $body['ip'], 'channel' => 'webhook'];
        $error = null;
        try {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            if (! in_array($scheme, ['http', 'https'], true) || ! parse_url($url, PHP_URL_HOST)) {
                $error = 'ALERT_WEBHOOK_URL is not a valid http(s) address';
            } else {
                $res = Http::timeout(self::TIMEOUT_SECONDS)->connectTimeout(self::TIMEOUT_SECONDS)->withoutRedirecting()->asJson()->post($url, $body);
                if (! $res->successful()) {
                    $error = 'HTTP '.$res->status();
                }
            }
        } catch (Throwable $e) {
            // The exception text can contain the URL: keep only its kind.
            $error = str_contains(strtolower($e->getMessage()), 'timed out') ? 'timeout' : 'request failed ('.class_basename($e).')';
        }
        try {
            if ($error === null) {
                Audit::log(Actor::system($orgId), 'sending_ip.alert_sent', $target, $meta);

                return 'sent';
            }
            Log::warning('Sending IP alert was not delivered', ['event' => $body['event'], 'ip' => $body['ip'], 'error' => $error]);
            Audit::log(Actor::system($orgId), 'sending_ip.alert_failed', $target, [...$meta, 'error' => $error]);
        } catch (Throwable $e) {
            Log::warning('Sending IP alert could not be recorded', ['event' => $body['event'], 'ip' => $body['ip'], 'error' => class_basename($e)]);
        }

        return $error === null ? 'sent' : 'failed';
    }
}
