<?php

/*
 * Mail-infra settings. Same variable names and defaults as apps/api/src/config.ts, so both APIs read the
 * same repo-root .env. Only what the ported routes use is here; the rest is added as modules are ported.
 */

$csv = fn (?string $s) => array_values(array_filter(array_map('trim', explode(',', (string) $s)), fn ($x) => $x !== ''));
$bool = fn (string $name, bool $default) => filter_var(env($name, $default ? 'true' : 'false'), FILTER_VALIDATE_BOOLEAN);

return [
    // 'mailboxes' = phase-1 Mailbox mode, 'full' = everything.
    'product_mode' => env('PRODUCT_MODE', 'full'),

    'credential_keys' => env('CREDENTIAL_KEYS', ''),
    'credential_active_key' => env('CREDENTIAL_ACTIVE_KEY', 'v1'),

    'session_ttl_hours' => (float) env('SESSION_TTL_HOURS', 12),
    'cookie_secure' => $bool('COOKIE_SECURE', false),

    'provisioning' => [
        'concurrency' => (int) env('PROVISIONING_CONCURRENCY', 3),
        'rate_per_minute' => (int) env('PROVISIONING_RATE_PER_MINUTE', 30),
        'max_attempts' => (int) env('PROVISIONING_MAX_ATTEMPTS', 3),
        'async_timeout_minutes' => (int) env('PROVISIONING_ASYNC_TIMEOUT_MINUTES', 180),
        'required_dns' => $csv(env('PROVISIONING_REQUIRED_DNS', 'mx,spf')),
    ],

    'smtp' => [
        'connect_timeout_ms' => (int) env('SMTP_CONNECT_TIMEOUT_MS', 10000),
        'auth_timeout_ms' => (int) env('SMTP_AUTH_TIMEOUT_MS', 10000),
        'test_concurrency' => (int) env('SMTP_TEST_CONCURRENCY', 5),
    ],

    'dns' => [
        'resolvers' => $csv(env('DNS_RESOLVERS', '1.1.1.1,8.8.8.8')),
        'interval_minutes' => (int) env('DNS_CHECK_INTERVAL_MINUTES', 360),
    ],

    'smtp_probe' => [
        'ehlo_name' => env('SMTP_PROBE_EHLO_NAME', 'probe.mailinfra.local'),
        // Dev only (local sandbox SMTP with a self-signed cert). Refused in production.
        'allow_invalid_certs' => $bool('SMTP_PROBE_ALLOW_INVALID_CERTS', false),
    ],

    // ---- Sending ----
    'public_base_url' => env('PUBLIC_BASE_URL', 'http://localhost:4100'),
    'unsubscribe_secret' => env('UNSUBSCRIBE_SECRET', ''),
    'send' => [
        'concurrency' => (int) env('SEND_CONCURRENCY', 5),
        'rate_per_minute' => (int) env('SEND_RATE_PER_MINUTE', 120),
        'min_interval_seconds' => (int) env('SEND_MIN_INTERVAL_SECONDS', 60),
        'max_attempts' => (int) env('SEND_MAX_ATTEMPTS', 5),
    ],
    'campaign' => [
        'max_hard_bounce_rate' => (float) env('CAMPAIGN_MAX_HARD_BOUNCE_RATE', 0.05),
        'max_complaint_rate' => (float) env('CAMPAIGN_MAX_COMPLAINT_RATE', 0.003),
        'guard_min_sample' => (int) env('CAMPAIGN_GUARD_MIN_SAMPLE', 50),
    ],
    'mailbox_pause_after_rejections' => (int) env('MAILBOX_PAUSE_AFTER_REJECTIONS', 3),
    'bounce' => [
        'polling_enabled' => $bool('BOUNCE_POLLING_ENABLED', false),
        'poll_minutes' => (int) env('BOUNCE_POLL_MINUTES', 15),
    ],

    // ---- Pilot go/no-go thresholds ----
    'pilot' => [
        'min_auth_success' => (float) env('PILOT_MIN_AUTH_SUCCESS', 0.98),
        'max_hard_bounce' => (float) env('PILOT_MAX_HARD_BOUNCE', 0.02),
        'max_complaint' => (float) env('PILOT_MAX_COMPLAINT', 0.001),
        'max_rejection' => (float) env('PILOT_MAX_REJECTION', 0.02),
        'min_inbox' => (float) env('PILOT_MIN_INBOX', 0.8),
        'min_dmarc_pass' => (float) env('PILOT_MIN_DMARC_PASS', 0.95),
        'min_readiness' => (float) env('PILOT_MIN_READINESS', 80),
        'min_sent_sample' => (int) env('PILOT_MIN_SENT_SAMPLE', 200),
        'min_placement_sample' => (int) env('PILOT_MIN_PLACEMENT_SAMPLE', 30),
        'min_auth_sample' => (int) env('PILOT_MIN_AUTH_SAMPLE', 20),
        'parity_points' => (float) env('PILOT_PARITY_POINTS', 5),
    ],

    // ---- Reputation ----
    'reputation' => [
        // Spamhaus refuses public resolvers (1.1.1.1/8.8.8.8): use your own resolver or a DQS key.
        'dnsbl_resolvers' => $csv(env('DNSBL_RESOLVERS', '')),
        'spamhaus_dqs_key' => env('SPAMHAUS_DQS_KEY', ''),
        'auto_pause' => $bool('REPUTATION_AUTO_PAUSE', true),
        'check_interval_minutes' => (int) env('REPUTATION_CHECK_INTERVAL_MINUTES', 360),
    ],

    // ---- Domain Connect (sync flow). Empty = not configured; see docs/DNS_CONNECT.md ----
    'domain_connect' => [
        'provider_id' => env('DOMAIN_CONNECT_PROVIDER_ID', ''),
        'provider_name' => env('DOMAIN_CONNECT_PROVIDER_NAME', 'MailInfra'),
        'service_id' => env('DOMAIN_CONNECT_SERVICE_ID', 'mailbox-auth'),
        'key_domain' => env('DOMAIN_CONNECT_KEY_DOMAIN', ''),
        'key_host' => env('DOMAIN_CONNECT_KEY_HOST', '_dck1'),
        'private_key' => env('DOMAIN_CONNECT_PRIVATE_KEY', ''),
        'private_key_file' => env('DOMAIN_CONNECT_PRIVATE_KEY_FILE', ''),
    ],

    'app_origin' => env('APP_ORIGIN', 'http://localhost:5180'),

    // Where an alert is POSTed when a sending IP is paused automatically. Empty = no alert.
    'alert_webhook_url' => env('ALERT_WEBHOOK_URL', ''),

    'authorized_test_recipients' => array_map('strtolower', $csv(env('AUTHORIZED_TEST_RECIPIENTS', ''))),
];
