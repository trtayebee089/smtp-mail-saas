<?php

namespace App\Http\Controllers;

use App\Jobs\TestMailbox;
use App\Services\Audit;
use App\Services\Mailboxes;
use App\Services\Provisioning;
use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use stdClass;

/**
 * Mailboxes. Port of the /api/mailboxes routes in apps/api/src/routes/index.ts (reading: viewer, registering,
 * importing, testing and pausing: operator, disabling, passwords and test messages: admin).
 * No route here returns a password except reveal-password (admin, audited, 60 per hour).
 */
class MailboxController extends Controller
{
    private static function text(int $max): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) use ($max) {
            if (! is_string($v) || mb_strlen($v) > $max) {
                $fail("Expected text of at most $max characters");
            }
        };
    }

    private static function int(int $min, int $max): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) use ($min, $max) {
            if (! is_int($v) || $v < $min || $v > $max) {
                $fail("Expected a whole number from $min to $max");
            }
        };
    }

    private static function bool(): Closure
    {
        return function (string $attr, mixed $v, Closure $fail) {
            if (! is_bool($v)) {
                $fail('Expected true or false');
            }
        };
    }

    /** @return array<string, mixed> the list filters of the query string, numbers as numbers */
    private function filters(Request $request): array
    {
        $f = Validator::make($request->query(), [
            'page' => 'sometimes|integer|min:1', 'pageSize' => 'sometimes|integer|min:1|max:200', 'sort' => 'sometimes|string',
            'dir' => 'sometimes|in:asc,desc', 'search' => 'sometimes|string|max:200',
            'status' => 'sometimes|in:'.implode(',', Mailboxes::MAILBOX_STATUSES), 'domainId' => 'sometimes|uuid',
            'providerId' => 'sometimes|uuid', 'authStatus' => 'sometimes|in:unknown,ok,failed',
        ])->validate();
        foreach (['page', 'pageSize'] as $k) {
            if (isset($f[$k])) {
                $f[$k] = (int) $f[$k];
            }
        }

        return $f;
    }

    public function index(Request $request): array
    {
        $f = $this->filters($request);

        return Mailboxes::listMailboxes($this->actor($request)->orgId, [...$f, 'page' => $f['page'] ?? 1, 'pageSize' => $f['pageSize'] ?? 50, 'dir' => $f['dir'] ?? 'desc']);
    }

    public function exportCsv(Request $request)
    {
        $f = $this->filters($request);
        $actor = $this->actor($request);
        $csv = Mailboxes::exportMailboxesCsv($actor->orgId, $f);
        Audit::log($actor, 'mailbox.export', ['type' => 'mailbox'], ['filters' => $f ?: new stdClass]);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="mailboxes-'.gmdate('Y-m-d').'.csv"',
        ]);
    }

    public function show(Request $request, string $id): array
    {
        return Mailboxes::getMailbox($this->actor($request)->orgId, $this->uuid($id));
    }

    /** Registers a mailbox that already exists at its provider, and (unless verify=false) queues its verification. */
    public function store(Request $request): array
    {
        $b = $this->body($request, [
            'email' => ['required', 'string', 'min:3', 'max:320'], 'providerId' => ['required', 'string', 'uuid'],
            'firstName' => ['sometimes', 'nullable', self::text(100)], 'lastName' => ['sometimes', 'nullable', self::text(100)],
            'externalId' => ['sometimes', 'nullable', self::text(200)], 'smtpHost' => ['sometimes', 'nullable', self::text(253)],
            'smtpPort' => ['sometimes', 'nullable', self::int(1, 65535)], 'smtpSecurity' => ['sometimes', 'nullable', 'string', 'in:ssl,starttls,none'],
            'smtpUsername' => ['sometimes', 'nullable', self::text(320)], 'smtpPassword' => ['required', 'string', 'min:1', 'max:500'],
            'imapHost' => ['sometimes', 'nullable', self::text(253)], 'imapPort' => ['sometimes', 'nullable', self::int(1, 65535)],
            'dailyLimit' => ['sometimes', 'nullable', self::int(0, 10000)], 'verify' => ['sometimes', self::bool()],
        ]);
        $actor = $this->actor($request);
        $m = Mailboxes::registerMailbox($actor, $b);
        $verify = ($b['verify'] ?? true) ? Provisioning::requestVerifyBatch($actor, ['mailboxIds' => [$m['id']], 'label' => "Verify {$m['email']}"]) : null;

        return ['mailbox' => $m, 'verifyBatch' => $verify];
    }

    /** CSV import of existing mailboxes with their credentials. dryRun = the same checks, nothing written. */
    public function import(Request $request): array
    {
        $b = $this->body($request, [
            'csv' => 'required|string|min:1|max:5000000', 'providerId' => ['required', 'string', 'uuid'],
            'createMissingDomains' => ['sometimes', self::bool()], 'verify' => ['sometimes', self::bool()], 'dryRun' => ['sometimes', self::bool()],
        ]);
        $actor = $this->actor($request);
        $dryRun = $b['dryRun'] ?? false;
        $res = Mailboxes::importMailboxesCsv($actor, $b['csv'], [
            'providerId' => $b['providerId'], 'createMissingDomains' => $b['createMissingDomains'] ?? false, 'dryRun' => $dryRun,
        ]);
        $verify = ! $dryRun && ($b['verify'] ?? true) && $res['createdIds']
            ? Provisioning::requestVerifyBatch($actor, ['mailboxIds' => $res['createdIds'], 'label' => 'Verify CSV import'])
            : null;

        return ['dryRun' => $res['dryRun'], 'columns' => $res['columns'], 'summary' => $res['summary'], 'results' => $res['results'], 'verifyBatch' => $verify];
    }

    public function update(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        $b = $this->body($request, [
            'firstName' => ['sometimes', 'nullable', self::text(100)], 'lastName' => ['sometimes', 'nullable', self::text(100)],
            'dailyLimit' => ['sometimes', self::int(0, 10000)], 'smtpHost' => ['sometimes', self::text(253)], 'smtpPort' => ['sometimes', self::int(1, 65535)],
            'smtpSecurity' => ['sometimes', 'string', 'in:ssl,starttls,none'], 'smtpUsername' => ['sometimes', self::text(320)],
            'imapHost' => ['sometimes', 'nullable', self::text(253)], 'imapPort' => ['sometimes', 'nullable', self::int(1, 65535)],
            'externalId' => ['sometimes', 'nullable', self::text(200)],
        ]);

        return Mailboxes::updateMailbox($this->actor($request), $id, $b);
    }

    public function password(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        $b = $this->body($request, ['password' => 'required|string|min:8|max:500']);
        Mailboxes::setMailboxPassword($this->actor($request), $id, $b['password']);

        return ['ok' => true];
    }

    /**
     * SMTP/IMAP settings for pasting into Instantly, Smartlead or any other tool. The password is decrypted for this
     * response only, never cached or logged; each reveal is audited and rate-limited.
     */
    public function revealPassword(Request $request, string $id): array
    {
        return Mailboxes::revealMailboxPassword($this->actor($request), $this->uuid($id));
    }

    public function test(Request $request, string $id): array
    {
        return Mailboxes::testMailbox($this->actor($request), $this->uuid($id));
    }

    public function testSend(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        $b = $this->body($request, ['recipient' => 'required|string|email']);

        return Mailboxes::testMailbox($this->actor($request), $id, ['sendTo' => $b['recipient']]);
    }

    /** What the mail server counted for this mailbox per UTC day. */
    public function volume(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        $q = Validator::make($request->query(), ['days' => 'sometimes|integer|min:1|max:90'])->validate();

        return Mailboxes::mailboxVolume($this->actor($request)->orgId, $id, (int) ($q['days'] ?? 14));
    }

    /** Mailboxes × days, with the search, domain filter and paging of the mailbox list. */
    public function volumeOverview(Request $request): array
    {
        $q = Validator::make($request->query(), [
            'days' => 'sometimes|integer|in:7,14,30', 'page' => 'sometimes|integer|min:1', 'pageSize' => 'sometimes|integer|min:1|max:200',
            'search' => 'sometimes|nullable|string|max:200', 'domainId' => 'sometimes|nullable|uuid',
        ])->validate();

        return Mailboxes::volumeOverview($this->actor($request)->orgId, [
            'days' => (int) ($q['days'] ?? 7), 'page' => (int) ($q['page'] ?? 1), 'pageSize' => (int) ($q['pageSize'] ?? 50),
            'search' => $q['search'] ?? null, 'domainId' => $q['domainId'] ?? null,
        ]);
    }

    /** Forward a copy of incoming mail to one address (null = off). */
    public function forwarding(Request $request, string $id): array
    {
        $id = $this->uuid($id);
        $b = $this->body($request, ['forwardTo' => ['present', 'nullable', 'string', 'max:254']]);

        return Mailboxes::setForwarding($this->actor($request), $id, $b['forwardTo']);
    }

    public function forwardingBulk(Request $request): array
    {
        $b = $this->body($request, [
            'ids' => 'required|array|list|min:1|max:500', 'ids.*' => 'string', 'forwardTo' => ['present', 'nullable', 'string', 'max:254'],
        ]);
        foreach ($b['ids'] as $id) {
            if (! Str::isUuid($id)) {
                $this->uuid($id, 'ids');
            }
        }

        return Mailboxes::setForwardingBulk($this->actor($request), $b['ids'], $b['forwardTo']);
    }

    public function testRecipients()
    {
        return response()->json(array_values(config('mailinfra.authorized_test_recipients')));
    }

    public function retry(Request $request, string $id): array
    {
        return Provisioning::retryMailbox($this->actor($request), $this->uuid($id));
    }

    public function bulk(Request $request): array
    {
        $b = $this->body($request, [
            'ids' => 'required|array|list|min:1|max:1000', 'ids.*' => 'string',
            'action' => ['required', 'string', 'in:pause,resume,disable,test,verify'], 'reason' => ['sometimes', self::text(500)],
        ]);
        foreach ($b['ids'] as $id) {
            if (! Str::isUuid($id)) {
                $this->uuid($id, 'ids');
            }
        }
        $actor = $this->actor($request);
        if ($b['action'] === 'disable' && ! $actor->atLeast('admin')) {
            throw ApiError::forbidden('Disabling mailboxes requires admin');
        }
        if ($b['action'] === 'test') {
            $ids = DB::table('mailboxes')->where('org_id', $actor->orgId)->whereIn('id', $b['ids'])->whereNotNull('credential_id')->pluck('id');
            Audit::log($actor, 'mailbox.bulk_test', ['type' => 'mailbox'], ['queued' => $ids->count()]);
            foreach ($ids as $id) {
                TestMailbox::dispatch($actor->orgId, $id);
            }

            return ['queued' => $ids->count()];
        }
        if ($b['action'] === 'verify') {
            return Provisioning::requestVerifyBatch($actor, ['mailboxIds' => $b['ids']]);
        }

        return Mailboxes::applyStatusAction($actor, $b['ids'], $b['action'], $b['reason'] ?? null);
    }
}
