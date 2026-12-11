<?php

namespace App\Http\Controllers;

/** Settings → System configuration (read-only, from the environment). */
class SystemController extends Controller
{
    public function show(): array
    {
        $c = config('mailinfra');

        return [
            'requiredDnsChecks' => $c['provisioning']['required_dns'],
            'provisioning' => [
                'concurrency' => $c['provisioning']['concurrency'],
                'ratePerMinute' => $c['provisioning']['rate_per_minute'],
                'maxAttempts' => $c['provisioning']['max_attempts'],
                'asyncTimeoutMinutes' => $c['provisioning']['async_timeout_minutes'],
            ],
            'smtp' => [
                'connectTimeoutMs' => $c['smtp']['connect_timeout_ms'],
                'authTimeoutMs' => $c['smtp']['auth_timeout_ms'],
                'testConcurrency' => $c['smtp']['test_concurrency'],
            ],
            'dns' => ['resolvers' => $c['dns']['resolvers'], 'intervalMinutes' => $c['dns']['interval_minutes']],
            'authorizedTestRecipients' => count($c['authorized_test_recipients']),
        ];
    }
}
