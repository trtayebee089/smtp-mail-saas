<?php

namespace App\Http\Controllers;

use App\Services\Analytics;
use App\Services\SendingIps;
use App\Support\Rows;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Dashboard numbers, the capacity report and the activity log (apps/api/src/routes/index.ts). */
class DashboardController extends Controller
{
    private const MAILBOX_STATUSES = ['pending', 'provisioning', 'active', 'testing', 'warning', 'failed', 'paused', 'disabled'];

    public function dashboard(Request $request): array
    {
        $f = Validator::make($request->query(), [
            'from' => 'sometimes|date', 'to' => 'sometimes|date', 'domainId' => 'sometimes|uuid', 'providerId' => 'sometimes|uuid',
            'mailboxStatus' => 'sometimes|in:'.implode(',', self::MAILBOX_STATUSES),
        ])->validate();
        $to = isset($f['to']) ? Carbon::parse($f['to'], 'UTC')->utc() : Carbon::now('UTC')->addSeconds(60);
        $from = isset($f['from']) ? Carbon::parse($f['from'], 'UTC')->utc() : $to->copy()->subDays(30);
        $a = $this->actor($request);
        // Paused sending IPs are an owner matter (mail servers are platform-only); nobody else sees them.
        $pausedIps = $a->role === 'owner' ? SendingIps::pausedSendingIps($a->orgId) : [];

        return [...Analytics::dashboard($a->orgId, [...$f, 'from' => $from, 'to' => $to]), 'pausedSendingIps' => $pausedIps];
    }

    public function capacity(Request $request): array
    {
        return Analytics::capacityReport($this->actor($request)->orgId);
    }

    public function auditLogs(Request $request): array
    {
        $f = Validator::make($request->query(), [
            'page' => 'sometimes|integer|min:1', 'pageSize' => 'sometimes|integer|min:1|max:200', 'sort' => 'sometimes|string',
            'dir' => 'sometimes|in:asc,desc', 'action' => 'sometimes|string|max:100', 'actor' => 'sometimes|string|max:200',
        ])->validate();
        $page = (int) ($f['page'] ?? 1);
        $pageSize = (int) ($f['pageSize'] ?? 50);
        $q = DB::table('audit_logs')->where('org_id', $this->actor($request)->orgId);
        if (! empty($f['action'])) {
            $q->where('action', 'like', $f['action'].'%');
        }
        if (! empty($f['actor'])) {
            $q->where('actor_label', 'like', '%'.$f['actor'].'%');
        }
        $total = (clone $q)->count();
        $items = $q->orderByDesc('created_at')->orderByDesc('id')->limit($pageSize)->offset(($page - 1) * $pageSize)
            ->get(['id', 'actor_label', 'action', 'target_type', 'target_id', 'metadata', 'ip', 'created_at'])
            ->map(fn ($r) => [
                'id' => (string) $r->id,                           // bigserial came out of Postgres as a string
                'actor_label' => $r->actor_label, 'action' => $r->action, 'target_type' => $r->target_type, 'target_id' => $r->target_id,
                'metadata' => json_decode((string) $r->metadata) ?? (object) [], 'ip' => $r->ip, 'created_at' => Rows::iso($r->created_at),
            ])->all();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'pageSize' => $pageSize];
    }
}
