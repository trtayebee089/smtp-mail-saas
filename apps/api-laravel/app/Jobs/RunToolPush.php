<?php

namespace App\Jobs;

use App\Services\ToolExport;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends the mailboxes of one push run to Instantly or Smartlead in the background (the "tool-push" job of the
 * Node worker: 3 attempts, exponential backoff from 30 seconds). Safe to repeat: only rows still pending are sent.
 */
class RunToolPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 60, 120];

    public int $timeout = 3600;

    public function __construct(public readonly string $runId) {}

    public function handle(): void
    {
        ToolExport::runPush($this->runId);
    }
}
