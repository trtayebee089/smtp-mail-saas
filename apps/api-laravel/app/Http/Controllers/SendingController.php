<?php

namespace App\Http\Controllers;

use App\Services\ImapPoller;
use App\Services\Inbound;
use App\Services\Sending;
use App\Support\Rows;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Internal campaign API (v1). Port of apps/api/src/routes/sending.ts. Authenticate with a session (panel) or
 * `Authorization: Bearer mi_…` (campaign tools). Reading: viewer, sending and ingesting: operator. Full mode only.
 */
class SendingController extends Controller
{
    private static function text(int $min, int $max, ?string $tooShort = null): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) use ($min, $max, $tooShort) {
            if (! is_string($v)) {
                $fail('Expected text');
            } elseif (mb_strlen(trim($v)) < $min) {
                $fail($tooShort ?? "Must be at least $min characters");
            } elseif (mb_strlen(trim($v)) > $max) {
                $fail("Must be at most $max characters");
            }
        };
    }

    /**
     * The recipient list is checked by hand: up to 50,000 rows, which the validator's wildcard rules are too slow for.
     *
     * @return list<array{email: string, name?: ?string, vars?: array<string, string>}>
     */
    private static function recipients(mixed $list): array
    {
        $fail = fn (string $field, string $message) => throw ValidationException::withMessages([$field => $message]);
        if (! is_array($list) || ! array_is_list($list)) {
            $fail('recipients', 'Expected a list');
        }
        if (count($list) < 1) {
            $fail('recipients', 'At least one recipient is required');
        }
        if (count($list) > 50_000) {
            $fail('recipients', 'At most 50000 recipients');
        }
        $out = [];
        foreach ($list as $i => $r) {
            if (! is_array($r) || ! is_string($r['email'] ?? null) || mb_strlen($r['email']) > 320) {
                $fail("recipients.$i.email", 'Expected text of at most 320 characters');
            }
            $row = ['email' => $r['email']];
            if (array_key_exists('name', $r)) {
                if ($r['name'] !== null && (! is_string($r['name']) || mb_strlen($r['name']) > 200)) {
                    $fail("recipients.$i.name", 'Expected text of at most 200 characters');
                }
                $row['name'] = $r['name'];
            }
            if (array_key_exists('vars', $r)) {
                if (! is_array($r['vars'])) {
                    $fail("recipients.$i.vars", 'Expected an object of text values');
                }
                foreach ($r['vars'] as $k => $val) {
                    if (! is_string($val) || mb_strlen($val) > 500) {
                        $fail("recipients.$i.vars.$k", 'Expected text of at most 500 characters');
                    }
                }
                $row['vars'] = $r['vars'];
            }
            $out[] = $row;
        }

        return $out;
    }

    public function sendable(Request $request): array
    {
        $rows = Sending::sendingLimits($this->actor($request)->orgId);

        return array_values(array_filter($rows, fn ($r) => $r['status'] === 'active' && in_array($r['sending_status'], ['enabled', 'limited'], true)));
    }

    public function limits(Request $request): array
    {
        $q = Validator::make($request->query(), ['mailboxIds' => 'sometimes|string'])->validate();
        $ids = isset($q['mailboxIds']) ? array_values(array_filter(explode(',', $q['mailboxIds']), fn ($i) => $i !== '')) : null;
        foreach ($ids ?? [] as $id) {
            if (! Str::isUuid($id)) {
                return ['error' => 'mailboxIds must be UUIDs'];      // answered with 200, as the Node API did
            }
        }

        return Sending::sendingLimits($this->actor($request)->orgId, $ids);
    }

    public function validateRecipients(Request $request): array
    {
        $v = Sending::validateRecipients($this->actor($request)->orgId, self::recipients($request->json('recipients')));

        return ['summary' => $v['summary'], 'invalid' => $v['invalid'], 'suppressed' => $v['suppressed']];
    }

    public function createCampaign(Request $request): array
    {
        $b = $this->body($request, [
            'name' => ['required', self::text(2, 200)],
            'fromName' => ['required', self::text(1, 120)],
            'replyTo' => ['sometimes', 'nullable', 'string', 'email'],
            'subject' => ['required', self::text(1, 250)],
            'text' => ['required', 'string', 'min:1', 'max:100000'],
            'html' => ['sometimes', 'nullable', 'string', 'max:500000'],
            'physicalAddress' => ['required', self::text(10, 300, 'A real postal address is required (sender identification)')],
            'consentBasis' => ['required', self::text(10, 500, 'Describe how recipients consented')],
            'consentConfirmed' => ['present', function (string $attr, mixed $v, Closure $fail) {
                if ($v !== true) {
                    $fail('You must confirm recipient consent');
                }
            }],
            'mailboxIds' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'mailboxIds.*' => ['string', 'uuid'],
            'externalRef' => ['sometimes', 'nullable', 'string', 'max:200'],
            'start' => ['sometimes', function (string $attr, mixed $v, Closure $fail) {
                if (! is_bool($v)) {
                    $fail('Expected true or false');
                }
            }],
        ]);
        foreach (['name', 'fromName', 'subject', 'physicalAddress', 'consentBasis'] as $k) {
            $b[$k] = trim($b[$k]);
        }
        $b['recipients'] = self::recipients($request->json('recipients'));
        $b['start'] ??= false;

        return Sending::createCampaign($this->actor($request), $b);
    }

    public function campaigns(Request $request): array
    {
        return Sending::listCampaigns($this->actor($request)->orgId);
    }

    public function campaign(Request $request, string $id): array
    {
        return Sending::getCampaign($this->actor($request)->orgId, $this->uuid($id));
    }

    public function campaignMessages(Request $request, string $id): array
    {
        $f = Validator::make($request->query(), [
            'page' => 'sometimes|integer|min:1', 'pageSize' => 'sometimes|integer|min:1|max:200', 'sort' => 'sometimes|string',
            'dir' => 'sometimes|in:asc,desc', 'status' => 'sometimes|string',
        ])->validate();

        return Sending::listCampaignMessages($this->actor($request)->orgId, $this->uuid($id), [
            'page' => (int) ($f['page'] ?? 1), 'pageSize' => (int) ($f['pageSize'] ?? 50), 'status' => $f['status'] ?? null,
        ]);
    }

    /** start | pause | resume | cancel */
    public function campaignAction(Request $request, string $id, string $action): array
    {
        $b = $this->body($request, ['reason' => 'sometimes|string|max:500']);

        return Sending::setCampaignState($this->actor($request), $this->uuid($id), $action, $b['reason'] ?? null);
    }

    public function send(Request $request): array
    {
        $b = $this->body($request, [
            'mailboxId' => 'required|string|uuid', 'to' => 'required|string|email', 'subject' => 'required|string|min:1|max:250',
            'text' => 'required|string|min:1|max:50000', 'idempotencyKey' => 'sometimes|string|max:200',
        ]);

        return Sending::submitTestMessage($this->actor($request), $b);
    }

    public function message(Request $request, string $id): array
    {
        return Sending::getMessage($this->actor($request)->orgId, $this->uuid($id));
    }

    /** Bounce / complaint ingestion (an MTA pipe, a provider webhook relay, or a manual upload). */
    public function inboundRaw(Request $request): array
    {
        $b = $this->body($request, ['raw' => 'required|string|min:20|max:8000000', 'mailboxId' => 'sometimes|nullable|string|uuid']);

        return Inbound::ingestRawReport($this->actor($request)->orgId, $b['raw'], ['mailboxId' => $b['mailboxId'] ?? null, 'source' => 'api']);
    }

    public function pollBounces(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        if (! DB::table('mailboxes')->where('id', $id)->where('org_id', $this->actor($request)->orgId)->exists()) {
            return ['error' => 'not found'];                         // answered with 200, as the Node API did
        }

        return ImapPoller::pollMailboxForReports($id);
    }

    public function inboundReports(Request $request): array
    {
        return DB::table('inbound_reports as r')->leftJoin('mailboxes as m', 'm.id', '=', 'r.mailbox_id')
            ->where('r.org_id', $this->actor($request)->orgId)->orderByDesc('r.created_at')->orderByDesc('r.id')->limit(100)
            ->get(['r.id', 'r.kind', 'r.parsed', 'r.applied', 'r.source', 'r.created_at', 'm.email as mailbox'])
            // The id was a Postgres bigserial, which the Node API wrote as a string.
            ->map(fn ($r) => [...Rows::normalize($r, json: ['parsed' => null, 'applied' => []], dates: ['created_at']), 'id' => (string) $r->id])->all();
    }
}
