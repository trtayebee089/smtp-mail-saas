<?php

namespace App\Http\Controllers;

use App\Services\Readiness;
use App\Services\Warmup;
use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Go-live checklist and warm-up ramp (apps/api/src/routes/golive.ts). Full mode only (see InsightsFullMode). */
class GoLiveController extends Controller
{
    private static function int(int $min, int $max): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) use ($min, $max) {
            if (! is_int($v) || $v < $min || $v > $max) {
                $fail("Expected a whole number from $min to $max");
            }
        };
    }

    public function golive(Request $request): array
    {
        return Readiness::goLiveReadiness($this->actor($request)->orgId);
    }

    public function warmup(Request $request): array
    {
        return Warmup::warmupOverview($this->actor($request)->orgId);
    }

    public function start(Request $request): array
    {
        $b = $this->body($request, [
            'mailboxIds' => 'sometimes|array|list|min:1|max:5000', 'mailboxIds.*' => 'uuid', 'providerId' => 'sometimes|uuid',
            'startLimit' => ['required', self::int(1, 2000)], 'increment' => ['required', self::int(1, 500)],
            'target' => ['required', self::int(1, 2000)], 'everyDays' => ['sometimes', self::int(1, 30)],
        ]);
        $actor = $this->actor($request);
        // Either explicit mailboxes, or every active mailbox of a provider that has no ramp yet.
        $ids = $b['mailboxIds'] ?? [];
        if (! $ids && ! empty($b['providerId'])) {
            $ids = DB::table('mailboxes')->where('org_id', $actor->orgId)->where('provider_id', $b['providerId'])->where('status', 'active')
                ->whereIn('warmup_status', ['none', 'stopped'])->pluck('id')->all();
            if (! $ids) {
                throw ApiError::badRequest('This provider has no active mailboxes without a ramp');
            }
        }

        return Warmup::startWarmup($actor, [...$b, 'everyDays' => $b['everyDays'] ?? 1, 'mailboxIds' => $ids]);
    }

    public function stop(Request $request): array
    {
        $b = $this->body($request, ['mailboxIds' => 'required|array|list|min:1|max:5000', 'mailboxIds.*' => 'uuid']);

        return Warmup::stopWarmup($this->actor($request), $b['mailboxIds']);
    }
}
