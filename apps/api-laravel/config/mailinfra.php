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

    'authorized_test_recipients' => array_map('strtolower', $csv(env('AUTHORIZED_TEST_RECIPIENTS', ''))),
];
