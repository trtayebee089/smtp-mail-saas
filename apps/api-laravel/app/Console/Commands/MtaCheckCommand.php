<?php

namespace App\Console\Commands;

use App\Services\Reputation;
use App\Support\MtaCheck;
use Illuminate\Console\Command;

/**
 * Port of apps/api/src/cli/mta-check.ts. Deployment check for our own mail server: banner, STARTTLS and
 * certificate, open-relay test, TLS-before-AUTH, unauthenticated submission, IMAP TLS and PTR/FCrDNS.
 * Never sends a message (stops before DATA).
 *   php artisan mta:check --host=mail.example.com --ip=203.0.113.10
 * Exit code 0 = ready, 1 = at least one check failed, 2 = bad arguments.
 */
class MtaCheckCommand extends Command
{
    protected $signature = 'mta:check {--host= : Mail server to connect to} {--hostname= : Name it should present (default: host)}
        {--ip= : Sending IP, for the reverse DNS check} {--mx-port=25} {--submission-port=587 : 0 = skip} {--imap-port=993 : 0 = skip}';

    protected $description = 'Check a mail server before sending: open relay, TLS, AUTH, reverse DNS (never sends a message)';

    public function handle(): int
    {
        $host = trim((string) $this->option('host'));
        if ($host === '') {
            $this->error('--host <mail server> is required');

            return 2;
        }
        $r = MtaCheck::checkMailServer([
            'host' => $host, 'hostname' => $this->option('hostname') ?: null, 'ip' => $this->option('ip') ?: null,
            'mxPort' => (int) $this->option('mx-port'), 'submissionPort' => (int) $this->option('submission-port') ?: null,
            'imapPort' => (int) $this->option('imap-port') ?: null,
            'heloName' => (string) config('mailinfra.smtp_probe.ehlo_name'), 'lookup' => Reputation::systemLookup(),
        ]);
        $icon = ['pass' => 'PASS', 'warn' => 'WARN', 'fail' => 'FAIL', 'skip' => 'SKIP'];
        foreach ($r['checks'] as $c) {
            $this->line(str_pad($icon[$c['status']], 5)." {$c['label']}\n      {$c['detail']}");
        }
        $this->line("\n".($r['ready'] ? 'READY: no failing checks.' : 'NOT READY: fix the failing checks before sending.'));

        return $r['ready'] ? self::SUCCESS : self::FAILURE;
    }
}
