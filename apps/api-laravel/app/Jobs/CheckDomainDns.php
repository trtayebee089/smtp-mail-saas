<?php

namespace App\Jobs;

use App\Services\Domains;
use App\Support\ApiError;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs the read-only DNS checks for one domain in the background (the "dns" queue job of the Node worker).
 * Idempotent: a repeat simply stores a newer result.
 */
class CheckDomainDns implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 60;

    public function __construct(public readonly string $orgId, public readonly string $domainId) {}

    public function handle(): void
    {
        try {
            Domains::runDnsCheck($this->orgId, $this->domainId);
        } catch (ApiError $e) {
            if ($e->status !== 404) {                              // the domain was deleted meanwhile: nothing to do
                throw $e;
            }
        }
    }
}
