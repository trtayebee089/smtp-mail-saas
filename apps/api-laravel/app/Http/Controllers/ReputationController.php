<?php

namespace App\Http\Controllers;

use App\Jobs\CheckReputation;
use App\Services\Reputation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Blocklist and reverse-DNS monitoring. Port of the reputation routes in apps/api/src/routes/scale.ts.
 * All three are full-mode routes (see routes/modules/mailops.php).
 */
class ReputationController extends Controller
{
    public function index(Request $request): array
    {
        return Reputation::reputationOverview($this->actor($request)->orgId);
    }

    /** An IP to monitor only (no name on a mail server, so it is never used for sending). */
    public function storeIp(Request $request): array
    {
        $b = $this->body($request, [
            'ip' => ['present', SendingIpController::text(1000)],
            'providerId' => ['sometimes', 'nullable', 'uuid'],
            'expectedPtr' => ['sometimes', 'nullable', SendingIpController::text(253)],
            'notes' => ['sometimes', 'nullable', SendingIpController::text(500)],
        ]);

        return Reputation::addSendingIp($this->actor($request), $b);
    }

    /** Up to 20 targets are checked right away; more are queued. No ids = everything of the organisation. */
    public function check(Request $request): array
    {
        $b = $this->body($request, [
            'domainIds' => ['sometimes', 'array', 'list', 'max:5000'], 'domainIds.*' => ['uuid'],
            'ipIds' => ['sometimes', 'array', 'list', 'max:1000'], 'ipIds.*' => ['uuid'],
        ]);
        $orgId = $this->actor($request)->orgId;
        $domainIds = array_values($b['domainIds'] ?? []);
        $ipIds = array_values($b['ipIds'] ?? []);
        if (! $domainIds && ! $ipIds) {
            $domainIds = DB::table('domains')->where('org_id', $orgId)->pluck('id')->all();
            $ipIds = DB::table('sending_ips')->where('org_id', $orgId)->pluck('id')->all();
        }
        if (count($domainIds) + count($ipIds) <= 20) {
            $domains = [];
            $ips = [];
            foreach ($domainIds as $id) {
                $domains[] = Reputation::checkDomainReputation($orgId, $id);
            }
            foreach ($ipIds as $id) {
                $ips[] = Reputation::checkIpReputation($orgId, $id);
            }

            return ['mode' => 'inline', 'domains' => $domains, 'ips' => $ips];
        }
        foreach ($domainIds as $id) {
            CheckReputation::dispatch($orgId, 'domain', $id);
        }
        foreach ($ipIds as $id) {
            CheckReputation::dispatch($orgId, 'ip', $id);
        }

        return ['mode' => 'queued', 'queued' => count($domainIds) + count($ipIds)];
    }
}
