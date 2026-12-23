<?php

namespace App\Console\Commands;

use App\Services\ServerLimits;
use Illuminate\Console\Command;
use Throwable;

/**
 * Writes every own-server mailbox's daily limit to the mail server, which enforces it at submission.
 * Run once after upgrading a mail server that had no limits, and whenever the two may have drifted.
 * Same as `npm run limits:sync -w apps/api`.
 */
class LimitsSync extends Command
{
    protected $signature = 'limits:sync';

    protected $description = 'Write every own-server mailbox\'s daily limit to the mail server';

    public function handle(): int
    {
        try {
            $r = ServerLimits::pushDailyLimits(null, null);
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->line("Daily limits written to the mail server: {$r['pushed']}. Failed: {$r['failed']}.");

        return $r['failed'] ? self::FAILURE : self::SUCCESS;
    }
}
