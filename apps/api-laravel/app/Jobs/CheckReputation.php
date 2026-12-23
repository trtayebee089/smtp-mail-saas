<?php

namespace App\Jobs;

use App\Services\Reputation;
use App\Support\ApiError;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Blocklist check of one domain, or blocklist + PTR check of one sending IP (the "rep-domain" and "rep-ip" jobs
 * of the Node worker). A newly listed IP is paused where it is; nothing is re-routed and nothing is resumed here.
 * At most one job per target per minute, like the Node job ids.
 */
class CheckReputation implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 60;

    public int $uniqueFor = 60;

    /** @param 'domain'|'ip' $type */
    public function __construct(public readonly string $orgId, public readonly string $type, public readonly string $id) {}

    public function uniqueId(): string
    {
        return "rep-{$this->type}-{$this->id}";
    }

    public function handle(): void
    {
        try {
            $this->type === 'ip'
                ? Reputation::checkIpReputation($this->orgId, $this->id)
                : Reputation::checkDomainReputation($this->orgId, $this->id);
        } catch (ApiError $e) {
            if ($e->status !== 404) {                              // deleted meanwhile: nothing to do
                throw $e;
            }
        }
    }
}
