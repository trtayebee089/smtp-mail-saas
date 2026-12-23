<?php

namespace App\Services;

use App\Jobs\SendMessage;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Compose;
use App\Support\Mail\SmtpSender;
use App\Support\Mail\SmtpSendError;
use App\Support\Mail\SymfonySmtpSender;
use App\Support\Rows;
use App\Support\Smtp\SmtpClassify;
use App\Support\Unsubscribe;
use App\Support\Vault;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Sending engine. Port of apps/api/src/services/sending.ts.
 *
 * What it guarantees:
 *  - Suppression is checked immediately before every SMTP submission (not only at campaign creation).
 *  - Per-mailbox daily limit, per-domain daily limit and per-mailbox spacing are reserved atomically in the
 *    database before connecting, so concurrent workers can never overshoot.
 *  - A message is bound to the mailbox it was assigned to. When that mailbox is at its limit, paused or
 *    unhealthy, the message WAITS (deferred): it is never moved to another mailbox or domain to get around a limit.
 *  - Temporary failures retry with backoff up to SEND_MAX_ATTEMPTS; permanent failures, complaints and
 *    unsubscribes are never retried.
 *  - Campaigns need a consent basis, an explicit consent confirmation, a physical address, and they always
 *    include List-Unsubscribe (one-click) and a visible unsubscribe footer.
 *
 * Times are UTC everywhere (the connection time zone is +00:00); "today" is the UTC day.
 */
final class Sending
{
    public const QUEUE = 'send';

    private const NOW = 'UTC_TIMESTAMP(6)';

    private const TODAY = 'UTC_DATE()';

    private const EMAIL = '/^[^\s@<>()[\]\\\\,;:"]+@[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)+$/i';

    private const CAMPAIGN_DATES = ['created_at', 'started_at', 'completed_at', 'updated_at'];

    /** @var array{allowInvalidCerts?: bool} */
    private static array $overrides = [];

    private static function ts(DateTimeInterface $d): string
    {
        return Carbon::instance($d)->utc()->format('Y-m-d H:i:s.u');
    }

    private static function at(mixed $v): Carbon
    {
        return Carbon::parse($v, 'UTC');
    }

    private static function json(array $value): string
    {
        return json_encode((object) $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** The SMTP sender. Tests bind 'sending.smtp' to a fake so nothing leaves the machine. */
    public static function sender(): SmtpSender
    {
        return app()->bound('sending.smtp') ? app('sending.smtp') : new SymfonySmtpSender;
    }

    // ---------------- Recipient validation ----------------

    /**
     * @param  list<array{email?: mixed, name?: ?string, vars?: array<string, mixed>}>  $list
     * @return array{sendable: list<array<string, mixed>>, summary: array<string, int>, invalid: list<mixed>, suppressed: list<array{email: string, reason: string}>}
     */
    public static function validateRecipients(string $orgId, array $list): array
    {
        $seen = [];
        $valid = [];
        $invalid = [];
        $duplicates = 0;
        foreach ($list as $r) {
            $given = $r['email'] ?? null;
            $email = strtolower(trim(is_string($given) ? $given : ''));
            if (! preg_match(self::EMAIL, $email) || strlen($email) > 254) {
                $invalid[] = $given;

                continue;
            }
            if (isset($seen[$email])) {
                $duplicates++;

                continue;
            }
            $seen[$email] = true;
            $valid[] = [...$r, 'email' => $email];
        }
        $suppressed = Suppressions::isSuppressed($orgId, array_column($valid, 'email'));
        $sendable = array_values(array_filter($valid, fn ($r) => ! isset($suppressed[$r['email']])));
        $suppressedList = [];
        foreach (array_slice($suppressed, 0, 500, true) as $email => $reason) {
            $suppressedList[] = ['email' => (string) $email, 'reason' => $reason];
        }

        return [
            'sendable' => $sendable,
            'summary' => ['submitted' => count($list), 'sendable' => count($sendable), 'invalid' => count($invalid), 'duplicates' => $duplicates, 'suppressed' => count($suppressed)],
            'invalid' => array_slice($invalid, 0, 500),
            'suppressed' => $suppressedList,
        ];
    }

    // ---------------- Campaigns ----------------

    /**
     * @param  list<string>  $ids
     * @return list<object> the mailboxes, in the order asked for
     */
    private static function sendableMailboxes(string $orgId, array $ids): array
    {
        $rows = $ids ? DB::table('mailboxes as m')->join('domains as d', 'd.id', '=', 'm.domain_id')
            ->where('m.org_id', $orgId)->whereIn('m.id', $ids)
            ->get(['m.id', 'm.email', 'm.domain_id', 'm.status', 'm.sending_status', 'm.daily_limit', 'd.status as domain_status'])->keyBy('id') : collect();
        $problems = [];
        $out = [];
        foreach ($ids as $id) {
            $m = $rows->get($id);
            if (! $m) {
                $problems[] = "$id: not found";
            } elseif ($m->status !== 'active' || ! in_array($m->sending_status, ['enabled', 'limited'], true)) {
                $problems[] = "{$m->email}: not active for sending (status {$m->status}, sending {$m->sending_status})";
            } elseif ($m->domain_status === 'suspended') {
                $problems[] = "{$m->email}: domain suspended";
            }
            if ($m) {
                $out[] = $m;
            }
        }
        if ($problems) {
            throw ApiError::badRequest('Some mailboxes cannot send: '.implode('; ', $problems));
        }

        return $out;
    }

    /**
     * @param  array{name: string, fromName: string, replyTo?: ?string, subject: string, text: string, html?: ?string, physicalAddress: string,
     *   consentBasis: string, consentConfirmed: bool, mailboxIds: list<string>, recipients: list<array<string, mixed>>, externalRef?: ?string, start?: bool}  $input
     * @return array{campaign: array<string, mixed>, validation: array<string, mixed>}
     */
    public static function createCampaign(Actor $actor, array $input): array
    {
        if (($input['consentConfirmed'] ?? null) !== true) {
            throw ApiError::badRequest('You must confirm that every recipient has consented to receive this campaign');
        }
        if (empty($input['mailboxIds'])) {
            throw ApiError::badRequest('Select at least one authorised sending mailbox');
        }
        if (empty($input['recipients'])) {
            throw ApiError::badRequest('No recipients');
        }
        if (count($input['recipients']) > 50_000) {
            throw ApiError::badRequest('At most 50,000 recipients per campaign');
        }
        if (preg_match('/[\r\n]/', (string) $input['subject'])) {
            throw ApiError::badRequest('Subject must be a single line');
        }
        if (trim((string) ($input['text'] ?? '')) === '') {
            throw ApiError::badRequest('Text body is required');
        }
        $v = self::validateRecipients($actor->orgId, $input['recipients']);
        if (! $v['sendable']) {
            throw ApiError::badRequest('No sendable recipients after validation and suppression checks', $v['summary']);
        }
        $start = (bool) ($input['start'] ?? false);

        $campaignId = DB::transaction(function () use ($actor, $input, $v, $start) {
            $boxes = self::sendableMailboxes($actor->orgId, array_values(array_unique($input['mailboxIds'])));
            $id = (string) Str::uuid();
            DB::table('campaigns')->insert([
                'id' => $id, 'org_id' => $actor->orgId, 'name' => $input['name'], 'status' => $start ? 'queued' : 'draft',
                'from_name' => $input['fromName'], 'reply_to' => $input['replyTo'] ?? null, 'subject' => $input['subject'],
                'text_body' => $input['text'], 'html_body' => $input['html'] ?? null, 'physical_address' => $input['physicalAddress'],
                'consent_basis' => $input['consentBasis'], 'consent_confirmed_by' => $actor->userId, 'consent_confirmed_token' => $actor->tokenId,
                'external_ref' => $input['externalRef'] ?? null, 'total_recipients' => count($v['sendable']), 'created_by_label' => $actor->label,
            ]);
            foreach ($boxes as $b) {
                DB::table('campaign_mailboxes')->insert(['campaign_id' => $id, 'mailbox_id' => $b->id]);
            }
            // Assignment is fixed at creation (round-robin over the authorised mailboxes) and never changes afterwards.
            foreach (array_chunk($v['sendable'], 1000, true) as $part) {
                $rows = [];
                foreach ($part as $i => $r) {
                    $b = $boxes[$i % count($boxes)];
                    $vars = [];
                    foreach ((array) ($r['vars'] ?? []) as $k => $val) {
                        $vars[strtolower((string) $k)] = (string) $val;
                    }
                    $rows[] = [
                        'id' => (string) Str::uuid(), 'org_id' => $actor->orgId, 'campaign_id' => $id, 'mailbox_id' => $b->id, 'domain_id' => $b->domain_id,
                        'recipient' => $r['email'], 'recipient_name' => $r['name'] ?? null, 'variables' => self::json($vars), 'status' => 'queued',
                    ];
                }
                DB::table('messages')->insertOrIgnore($rows);
            }
            Audit::log($actor, 'campaign.create', ['type' => 'campaign', 'id' => $id], [
                'name' => $input['name'], 'recipients' => count($v['sendable']), 'mailboxes' => count($boxes), 'consentBasis' => $input['consentBasis'], 'started' => $start,
            ]);

            return $id;
        });
        if ($start) {
            self::enqueueCampaign($campaignId);
        }

        return [
            'campaign' => self::getCampaign($actor->orgId, $campaignId),
            'validation' => ['summary' => $v['summary'], 'invalid' => $v['invalid'], 'suppressed' => $v['suppressed']],
        ];
    }

    /**
     * Schedules a campaign: due messages get staggered send slots per mailbox (rank × SEND_MIN_INTERVAL_SECONDS),
     * so workers do not wake thousands of jobs that would only wait for the same mailbox.
     */
    private static function enqueueCampaign(string $campaignId): void
    {
        $now = self::NOW;
        DB::update(
            "UPDATE messages x JOIN (
               SELECT id, ROW_NUMBER() OVER (PARTITION BY mailbox_id ORDER BY created_at, id) - 1 AS rn
               FROM messages WHERE campaign_id = ? AND status IN ('queued','deferred') AND next_attempt_at <= $now
             ) s ON s.id = x.id
             SET x.next_attempt_at = $now + INTERVAL (s.rn * ?) SECOND, x.updated_at = $now",
            [$campaignId, (int) config('mailinfra.send.min_interval_seconds')],
        );
        $rows = DB::table('messages')->where('campaign_id', $campaignId)->whereIn('status', ['queued', 'deferred'])->get(['id', 'attempts', 'next_attempt_at']);
        self::enqueueMessages($rows->map(fn ($r) => ['id' => $r->id, 'attempt' => (int) $r->attempts, 'at' => self::at($r->next_attempt_at)])->all());
    }

    /**
     * Queues message sends, delayed until each message's next_attempt_at (enqueueMessages in apps/api/src/queue/queues.ts).
     * Duplicate jobs for one message are harmless: the worker claims the message row atomically, so only one
     * delivery attempt happens.
     *
     * @param  list<array{id: string, attempt?: int, at: DateTimeInterface}>  $list
     */
    public static function enqueueMessages(array $list): void
    {
        foreach ($list as $m) {
            $at = Carbon::instance($m['at']);
            $job = SendMessage::dispatch($m['id'])->onQueue(self::QUEUE);
            if ($at->isFuture()) {
                $job->delay($at);
            }
        }
    }

    /**
     * Queues due messages that have no job (for example after the queue store lost its data). Runs only when
     * the send queue is empty, so it never duplicates a large healthy backlog.
     *
     * @return array{skipped: string}|array{requeued: int}
     */
    public static function sweepOrphanedMessages(): array
    {
        if (Queue::size(self::QUEUE) > 1) {
            return ['skipped' => 'queue not empty'];
        }
        $rows = DB::table('messages as x')->leftJoin('campaigns as c', 'c.id', '=', 'x.campaign_id')
            ->whereIn('x.status', ['queued', 'deferred'])
            ->where(fn ($q) => $q->whereNull('c.id')->orWhereIn('c.status', ['queued', 'sending']))
            ->limit(20000)->get(['x.id', 'x.next_attempt_at']);
        self::enqueueMessages($rows->map(fn ($r) => ['id' => $r->id, 'attempt' => 0, 'at' => self::at($r->next_attempt_at)])->all());

        return ['requeued' => $rows->count()];
    }

    /** @return array<string, mixed> */
    public static function setCampaignState(Actor $actor, string $id, string $action, ?string $reason = null): array
    {
        $c = DB::table('campaigns')->where('id', $id)->where('org_id', $actor->orgId)->first();
        if (! $c) {
            throw ApiError::notFound('Campaign');
        }
        $allowed = ['start' => ['draft'], 'pause' => ['queued', 'sending'], 'resume' => ['paused'], 'cancel' => ['draft', 'queued', 'sending', 'paused']];
        if (! isset($allowed[$action])) {
            throw ApiError::badRequest("Unknown campaign action $action");
        }
        if (! in_array($c->status, $allowed[$action], true)) {
            throw ApiError::conflict("Cannot $action a {$c->status} campaign");
        }
        $now = DB::raw(self::NOW);
        if ($action === 'start' || $action === 'resume') {
            // Re-check that the authorised mailboxes can still send.
            $boxes = DB::table('campaign_mailboxes')->where('campaign_id', $id)->pluck('mailbox_id')->all();
            try {
                self::sendableMailboxes($actor->orgId, $boxes);
            } catch (ApiError $e) {
                if ($action === 'start') {
                    throw $e;                                      // resume is allowed: messages on unavailable mailboxes simply wait
                }
            }
            DB::table('campaigns')->where('id', $id)->update(['status' => 'queued', 'paused_reason' => null, 'updated_at' => $now]);
            self::enqueueCampaign($id);
        } elseif ($action === 'pause') {
            DB::table('campaigns')->where('id', $id)->update(['status' => 'paused', 'paused_reason' => $reason ?? 'Paused by operator', 'updated_at' => $now]);
        } else {
            DB::transaction(function () use ($id, $now) {
                DB::table('campaigns')->where('id', $id)->update(['status' => 'cancelled', 'completed_at' => $now, 'updated_at' => $now]);
                DB::table('messages')->where('campaign_id', $id)->whereIn('status', ['queued', 'deferred'])
                    ->update(['status' => 'cancelled', 'hold_reason' => 'Campaign cancelled', 'updated_at' => $now]);
            });
        }
        Audit::log($actor, "campaign.$action", ['type' => 'campaign', 'id' => $id], $reason === null ? [] : ['reason' => $reason]);

        return self::getCampaign($actor->orgId, $id);
    }

    /** @return array<string, mixed> */
    public static function getCampaign(string $orgId, string $id): array
    {
        $c = DB::table('campaigns')->where('id', $id)->where('org_id', $orgId)->first();
        if (! $c) {
            throw ApiError::notFound('Campaign');
        }
        $counts = DB::table('messages')->where('campaign_id', $id)->groupBy('status')->selectRaw('status, COUNT(*) AS n')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
        $events = DB::table('email_events')->where('campaign_id', $id)->groupBy('type')->selectRaw('type, COUNT(*) AS n')->pluck('n', 'type')->map(fn ($n) => (int) $n)->all();
        $today = self::TODAY;
        $mailboxes = DB::select(
            "SELECT m.id, m.email, m.status, m.sending_status, m.daily_limit,
               CASE WHEN m.sent_today_date = $today THEN m.sent_today ELSE 0 END AS sent_today,
               COALESCE(SUM(x.status IN ('queued','deferred','sending')), 0) AS pending,
               COALESCE(SUM(x.status = 'accepted'), 0) AS accepted
             FROM campaign_mailboxes cm JOIN mailboxes m ON m.id = cm.mailbox_id
               LEFT JOIN messages x ON x.mailbox_id = m.id AND x.campaign_id = cm.campaign_id
             WHERE cm.campaign_id = ? GROUP BY m.id ORDER BY m.email", [$id]);
        $accepted = $counts['accepted'] ?? 0;
        $rate = fn (int $n) => $accepted ? round(($n / $accepted) * 10000) / 100 : null;

        return [
            ...Rows::normalize($c, dates: self::CAMPAIGN_DATES),
            'counts' => (object) $counts,
            'events' => (object) $events,
            'mailboxes' => array_map(fn ($m) => [...(array) $m, 'sent_today' => (int) $m->sent_today, 'pending' => (int) $m->pending, 'accepted' => (int) $m->accepted], $mailboxes),
            'rates' => ['hardBounce' => $rate($events['hard_bounce'] ?? 0), 'complaint' => $rate($events['complaint'] ?? 0), 'unsubscribe' => $rate($events['unsubscribe'] ?? 0)],
            'note' => '"accepted" = accepted by our SMTP submission server. Delivery and inbox placement are not measured here.',
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function listCampaigns(string $orgId, int $limit = 50): array
    {
        $rows = DB::select(
            "SELECT c.id, c.name, c.status, c.total_recipients, c.created_at, c.started_at, c.completed_at, c.paused_reason, c.created_by_label,
               COALESCE(SUM(m.status = 'accepted'), 0) AS accepted,
               COALESCE(SUM(m.status IN ('queued','deferred','sending')), 0) AS pending,
               COALESCE(SUM(m.status IN ('rejected','bounced','failed')), 0) AS failed,
               COALESCE(SUM(m.status = 'suppressed'), 0) AS suppressed
             FROM campaigns c LEFT JOIN messages m ON m.campaign_id = c.id
             WHERE c.org_id = ? GROUP BY c.id ORDER BY c.created_at DESC, c.id LIMIT ?", [$orgId, $limit]);

        return array_map(fn ($r) => [
            ...Rows::normalize($r, dates: ['created_at', 'started_at', 'completed_at']),
            'accepted' => (int) $r->accepted, 'pending' => (int) $r->pending, 'failed' => (int) $r->failed, 'suppressed' => (int) $r->suppressed,
        ], $rows);
    }

    /**
     * @param  array{page: int, pageSize: int, status?: ?string}  $f
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pageSize: int}
     */
    public static function listCampaignMessages(string $orgId, string $id, array $f): array
    {
        $filter = function ($q) use ($orgId, $id, $f) {
            $q->where('x.campaign_id', $id)->where('x.org_id', $orgId);
            if (! empty($f['status'])) {
                $q->where('x.status', $f['status']);
            }

            return $q;
        };
        $items = $filter(DB::table('messages as x'))->join('mailboxes as m', 'm.id', '=', 'x.mailbox_id')
            ->orderByDesc('x.updated_at')->orderBy('x.id')->limit($f['pageSize'])->offset(($f['page'] - 1) * $f['pageSize'])
            ->get(['x.id', 'x.recipient', 'x.status', 'x.attempts', 'x.next_attempt_at', 'x.hold_reason', 'x.last_smtp_code', 'x.last_response', 'x.sent_at', 'm.email as mailbox']);

        return [
            'items' => $items->map(fn ($r) => Rows::normalize($r, dates: ['next_attempt_at', 'sent_at']))->all(),
            'total' => $filter(DB::table('messages as x'))->count(),
            'page' => $f['page'], 'pageSize' => $f['pageSize'],
        ];
    }

    // ---------------- Test messages ----------------

    /**
     * Single test message, only to AUTHORIZED_TEST_RECIPIENTS. Real recipients go through campaigns (consent + unsubscribe).
     *
     * @param  array{mailboxId: string, to: string, subject: string, text: string, idempotencyKey?: ?string}  $input
     * @return array{messageId: string, status: string, duplicate: bool}
     */
    public static function submitTestMessage(Actor $actor, array $input): array
    {
        $to = strtolower(trim($input['to']));
        if (! in_array($to, (array) config('mailinfra.authorized_test_recipients'), true)) {
            throw ApiError::forbidden('Test messages may only go to AUTHORIZED_TEST_RECIPIENTS. Use a campaign for real recipients.');
        }
        $key = $input['idempotencyKey'] ?? null;
        $existing = fn () => DB::table('messages')->where('org_id', $actor->orgId)->where('idempotency_key', $key)->first(['id', 'status']);
        if ($key && ($ex = $existing())) {
            return ['messageId' => $ex->id, 'status' => $ex->status, 'duplicate' => true];
        }
        $m = DB::table('mailboxes')->where('id', $input['mailboxId'])->where('org_id', $actor->orgId)->first(['id', 'domain_id', 'status', 'sending_status']);
        if (! $m) {
            throw ApiError::notFound('Mailbox');
        }
        if ($m->status !== 'active' || ! in_array($m->sending_status, ['enabled', 'limited'], true)) {
            throw ApiError::badRequest("Mailbox is not active for sending (status {$m->status})");
        }
        $id = (string) Str::uuid();
        $inserted = DB::table('messages')->insertOrIgnore([
            'id' => $id, 'org_id' => $actor->orgId, 'mailbox_id' => $m->id, 'domain_id' => $m->domain_id, 'recipient' => $to, 'kind' => 'test',
            'subject' => preg_replace('/[\r\n]+/', ' ', $input['subject']), 'text_body' => $input['text'], 'idempotency_key' => $key,
        ]);
        if (! $inserted) {
            $ex = $existing();

            return ['messageId' => $ex->id, 'status' => $ex->status, 'duplicate' => true];
        }
        self::enqueueMessages([['id' => $id, 'attempt' => 0, 'at' => Carbon::now('UTC')]]);
        Audit::log($actor, 'message.test_submit', ['type' => 'message', 'id' => $id], ['mailbox' => $input['mailboxId'], 'to' => $to]);

        return ['messageId' => $id, 'status' => 'queued', 'duplicate' => false];
    }

    /** @return array<string, mixed> */
    public static function getMessage(string $orgId, string $id): array
    {
        $m = DB::table('messages as x')->join('mailboxes as mb', 'mb.id', '=', 'x.mailbox_id')->where('x.id', $id)->where('x.org_id', $orgId)
            ->first(['x.id', 'x.campaign_id', 'x.kind', 'x.recipient', 'x.status', 'x.attempts', 'x.next_attempt_at', 'x.hold_reason', 'x.last_smtp_code',
                'x.last_response', 'x.message_id_header', 'x.sent_at', 'x.created_at', 'mb.email as mailbox']);
        if (! $m) {
            throw ApiError::notFound('Message');
        }
        $events = DB::table('email_events')->where('message_ref', $id)->orderBy('occurred_at')->orderBy('id')->get(['type', 'smtp_code', 'detail', 'source', 'occurred_at']);

        return [
            ...Rows::normalize($m, dates: ['next_attempt_at', 'sent_at', 'created_at']),
            'events' => $events->map(fn ($e) => Rows::normalize($e, dates: ['occurred_at']))->all(),
        ];
    }

    /**
     * Remaining capacity today (UTC) per mailbox and its domain.
     *
     * @param  list<string>|null  $mailboxIds
     * @return list<array<string, mixed>>
     */
    public static function sendingLimits(string $orgId, ?array $mailboxIds = null): array
    {
        $today = self::TODAY;
        $params = [$orgId];
        $filter = '';
        if ($mailboxIds) {
            $filter = 'AND m.id IN ('.implode(',', array_fill(0, count($mailboxIds), '?')).')';
            $params = [...$params, ...array_values($mailboxIds)];
        }
        $rows = DB::select(
            "SELECT m.id, m.email, m.status, m.sending_status, m.daily_limit,
               CASE WHEN m.sent_today_date = $today THEN m.sent_today ELSE 0 END AS mailbox_sent_today,
               d.name AS domain, COALESCE(d.daily_limit, p.domain_daily_limit) AS domain_daily_limit,
               CASE WHEN d.sent_today_date = $today THEN d.sent_today ELSE 0 END AS domain_sent_today,
               GREATEST(0, LEAST(
                 m.daily_limit - CASE WHEN m.sent_today_date = $today THEN m.sent_today ELSE 0 END,
                 COALESCE(COALESCE(d.daily_limit, p.domain_daily_limit) - CASE WHEN d.sent_today_date = $today THEN d.sent_today ELSE 0 END, 2147483647)
               )) AS remaining_today,
               m.next_send_at
             FROM mailboxes m JOIN domains d ON d.id = m.domain_id JOIN providers p ON p.id = m.provider_id
             WHERE m.org_id = ? $filter ORDER BY m.email LIMIT 5000", $params);

        return array_map(fn ($r) => [
            ...Rows::normalize($r, dates: ['next_send_at']),
            'mailbox_sent_today' => (int) $r->mailbox_sent_today, 'domain_sent_today' => (int) $r->domain_sent_today, 'remaining_today' => (int) $r->remaining_today,
        ], $rows);
    }

    // ---------------- Worker: process one message ----------------

    /** Test hook of the Node API (kept for callers): allowInvalidCerts overrides the dev-only certificate setting. */
    public static function _setSendOverrides(array $o): void
    {
        self::$overrides = $o;
    }

    private static function nextUtcMidnight(): Carbon
    {
        return Carbon::now('UTC')->startOfDay()->addDay()->addMinute();
    }

    /** Next free send slot for a mailbox: after its next_send_at and after every message already waiting for spacing. */
    private static function spacingSlot(string $mailboxId, Carbon $nextSendAt): Carbon
    {
        $last = DB::table('messages')->where('mailbox_id', $mailboxId)->where('status', 'deferred')->where('hold_reason', 'Mailbox spacing interval')->max('next_attempt_at');
        if (! $last || self::at($last)->lt($nextSendAt)) {
            return $nextSendAt;
        }

        return self::at($last)->addSeconds((int) config('mailinfra.send.min_interval_seconds'));
    }

    /** @return array{outcome: 'held', until: Carbon, reason: string} */
    private static function hold(string $id, Carbon $until, string $reason, bool $attemptsBack = true): array
    {
        DB::update('UPDATE messages SET status = ?, next_attempt_at = ?, hold_reason = ?, attempts = attempts - ?, updated_at = '.self::NOW.' WHERE id = ?',
            ['deferred', self::ts($until), $reason, $attemptsBack ? 1 : 0, $id]);

        return ['outcome' => 'held', 'until' => $until, 'reason' => $reason];
    }

    private static function recordEvent(object $msg, string $type, ?int $code, ?string $detail, string $source): void
    {
        DB::table('email_events')->insert([
            'org_id' => $msg->org_id, 'mailbox_id' => $msg->mailbox_id, 'domain_id' => $msg->domain_id, 'message_ref' => $msg->id, 'campaign_id' => $msg->campaign_id,
            'recipient' => $msg->recipient, 'type' => $type, 'smtp_code' => $code, 'detail' => $detail === null ? null : mb_substr($detail, 0, 1000),
            'source' => $source, 'message_id' => $msg->message_id_header ?? null,
        ]);
    }

    private static function releaseQuota(object $msg): void
    {
        $today = self::TODAY;
        DB::update("UPDATE mailboxes SET sent_today = GREATEST(sent_today - 1, 0) WHERE id = ? AND sent_today_date = $today", [$msg->mailbox_id]);
        DB::update("UPDATE domains SET sent_today = GREATEST(sent_today - 1, 0) WHERE id = ? AND sent_today_date = $today", [$msg->domain_id]);
    }

    private static function setMessage(string $id, array $values): void
    {
        DB::table('messages')->where('id', $id)->update([...$values, 'updated_at' => DB::raw(self::NOW)]);
    }

    public static function maybeCompleteCampaign(?string $campaignId): void
    {
        if (! $campaignId) {
            return;
        }
        $now = self::NOW;
        DB::update(
            "UPDATE campaigns SET status = 'completed', completed_at = $now, updated_at = $now
             WHERE id = ? AND status IN ('queued','sending')
               AND NOT EXISTS (SELECT 1 FROM messages WHERE campaign_id = ? AND status IN ('queued','deferred','sending'))", [$campaignId, $campaignId]);
    }

    /** Auto-pauses a campaign whose bounce or complaint rate crosses the configured guard. Returns the reason when it did. */
    public static function evaluateCampaignGuards(?string $campaignId): ?string
    {
        if (! $campaignId) {
            return null;
        }
        $attempted = DB::table('messages')->where('campaign_id', $campaignId)->whereIn('status', ['accepted', 'bounced'])->count();
        if ($attempted < (int) config('mailinfra.campaign.guard_min_sample')) {
            return null;
        }
        $hard = DB::table('email_events')->where('campaign_id', $campaignId)->where('type', 'hard_bounce')->count();
        $complaints = DB::table('email_events')->where('campaign_id', $campaignId)->where('type', 'complaint')->count();
        $maxHard = (float) config('mailinfra.campaign.max_hard_bounce_rate');
        $maxComplaint = (float) config('mailinfra.campaign.max_complaint_rate');
        $pct = fn (float $x) => number_format(100 * $x, 2, '.', '');
        $reason = null;
        if ($hard / $attempted > $maxHard) {
            $reason = "Hard-bounce rate {$pct($hard / $attempted)}% exceeds {$pct($maxHard)}%: clean the list before resuming";
        } elseif ($complaints / $attempted > $maxComplaint) {
            $reason = "Complaint rate {$pct($complaints / $attempted)}% exceeds {$pct($maxComplaint)}%: review consent and content before resuming";
        }
        if (! $reason) {
            return null;
        }
        $paused = DB::table('campaigns')->where('id', $campaignId)->whereIn('status', ['queued', 'sending'])
            ->update(['status' => 'paused', 'paused_reason' => $reason, 'updated_at' => DB::raw(self::NOW)]);
        if ($paused) {
            $orgId = DB::table('campaigns')->where('id', $campaignId)->value('org_id');
            Audit::log(Actor::system($orgId), 'campaign.auto_pause', ['type' => 'campaign', 'id' => $campaignId], ['reason' => $reason]);
        }

        return $reason;
    }

    /**
     * Claims one message and tries to send it once.
     *
     * @return array{outcome: 'accepted'}|array{outcome: 'skipped', reason: string}|array{outcome: 'held'|'retry', until: Carbon, reason: string}|array{outcome: 'final', status: string, reason: string}
     */
    public static function processMessage(string $messageId): array
    {
        $now = self::NOW;
        $today = self::TODAY;
        // Atomic claim: of several workers holding a job for this message, only one changes the row.
        $claimed = DB::update(
            "UPDATE messages SET status = 'sending', attempts = attempts + 1, updated_at = $now
             WHERE id = ? AND (status IN ('queued','deferred') OR (status = 'sending' AND updated_at < $now - INTERVAL 10 MINUTE))
               AND next_attempt_at <= $now + INTERVAL 2 SECOND", [$messageId]);
        if (! $claimed) {
            return ['outcome' => 'skipped', 'reason' => 'not due or already handled'];
        }
        $msg = DB::table('messages')->where('id', $messageId)->first();

        // Campaign gate
        $campaign = null;
        if ($msg->campaign_id) {
            $campaign = DB::table('campaigns')->where('id', $msg->campaign_id)->first();
            if (! $campaign || $campaign->status === 'cancelled') {
                self::setMessage($msg->id, ['status' => 'cancelled', 'hold_reason' => 'Campaign cancelled']);

                return ['outcome' => 'final', 'status' => 'cancelled', 'reason' => 'campaign cancelled'];
            }
            if ($campaign->status === 'paused' || $campaign->status === 'draft') {
                self::setMessage($msg->id, ['status' => 'queued', 'attempts' => DB::raw('attempts - 1'), 'hold_reason' => "Campaign {$campaign->status}"]);

                return ['outcome' => 'skipped', 'reason' => "campaign {$campaign->status}"];
            }
            if ($campaign->status === 'queued') {
                DB::update("UPDATE campaigns SET status = 'sending', started_at = COALESCE(started_at, $now), updated_at = $now WHERE id = ? AND status = 'queued'", [$campaign->id]);
            }
        }

        // Suppression gate: checked at send time, every time.
        $sup = Suppressions::isSuppressed($msg->org_id, [$msg->recipient]);
        if ($sup) {
            self::setMessage($msg->id, ['status' => 'suppressed', 'hold_reason' => 'Recipient suppressed ('.array_values($sup)[0].')']);
            self::maybeCompleteCampaign($msg->campaign_id);

            return ['outcome' => 'final', 'status' => 'suppressed', 'reason' => 'recipient suppressed'];
        }

        $mb = DB::table('mailboxes as m')->join('domains as d', 'd.id', '=', 'm.domain_id')->join('providers as p', 'p.id', '=', 'm.provider_id')
            ->where('m.id', $msg->mailbox_id)
            ->selectRaw('m.*, d.name AS domain_name, d.status AS domain_status, COALESCE(d.daily_limit, p.domain_daily_limit) AS domain_limit, p.connect_timeout_ms, p.auth_timeout_ms')
            ->first();
        $inAnHour = fn () => Carbon::now('UTC')->addHour();
        // Health gate: the message waits for ITS mailbox; it is never reassigned.
        if ($mb->status !== 'active' || ! in_array($mb->sending_status, ['enabled', 'limited'], true) || ! $mb->credential_id) {
            return self::hold($msg->id, $inAnHour(), "Mailbox not available for sending (status {$mb->status}, sending {$mb->sending_status})");
        }
        if ($mb->domain_status === 'suspended') {
            return self::hold($msg->id, $inAnHour(), 'Domain suspended');
        }
        if ($mb->next_send_at && self::at($mb->next_send_at)->isFuture()) {
            return self::hold($msg->id, self::spacingSlot($mb->id, self::at($mb->next_send_at)), 'Mailbox spacing interval');
        }

        // Atomic reservation of mailbox + domain quota and spacing. (MySQL applies SET left to right, so
        // sent_today is computed from the old sent_today_date before that column is changed.)
        try {
            $reserved = DB::transaction(function () use ($mb, $now, $today) {
                $m2 = DB::update(
                    "UPDATE mailboxes SET
                       sent_today = CASE WHEN sent_today_date = $today THEN sent_today + 1 ELSE 1 END, sent_today_date = $today,
                       next_send_at = $now + INTERVAL ? SECOND, sending_status = 'enabled'
                     WHERE id = ? AND (next_send_at IS NULL OR next_send_at <= $now)
                       AND (NOT (sent_today_date <=> $today) OR sent_today < daily_limit)",
                    [(int) config('mailinfra.send.min_interval_seconds'), $mb->id]);
                if (! $m2) {
                    return 'mailbox';
                }
                $bump = "UPDATE domains SET sent_today = CASE WHEN sent_today_date = $today THEN sent_today + 1 ELSE 1 END, sent_today_date = $today WHERE id = ?";
                if ($mb->domain_limit !== null) {
                    if (! DB::update("$bump AND (NOT (sent_today_date <=> $today) OR sent_today < ?)", [$mb->domain_id, (int) $mb->domain_limit])) {
                        throw new DomainLimitReached;              // rolls the mailbox reservation back
                    }
                } else {
                    DB::update($bump, [$mb->domain_id]);
                }

                return 'ok';
            });
        } catch (DomainLimitReached) {
            $reserved = 'domain';
        }

        if ($reserved !== 'ok') {
            $fresh = DB::selectOne("SELECT next_send_at, sent_today, (sent_today_date <=> $today) AS today FROM mailboxes WHERE id = ?", [$mb->id]);
            if ($reserved === 'mailbox' && $fresh->next_send_at && self::at($fresh->next_send_at)->isFuture() && (! $fresh->today || $fresh->sent_today < $mb->daily_limit)) {
                return self::hold($msg->id, self::spacingSlot($mb->id, self::at($fresh->next_send_at)), 'Mailbox spacing interval');
            }
            if ($reserved === 'mailbox') {
                DB::table('mailboxes')->where('id', $mb->id)->where('sending_status', 'enabled')->update(['sending_status' => 'limited']);
            }

            return self::hold($msg->id, self::nextUtcMidnight(), $reserved === 'mailbox'
                ? "Mailbox daily limit reached ({$mb->daily_limit}/day)" : "Domain daily limit reached ({$mb->domain_limit}/day)");
        }

        // Compose
        $vars = (array) (json_decode((string) ($msg->variables ?? ''), true) ?: []);
        if ($msg->kind === 'seed') {
            // Inbox-placement probe to one of OUR seed inboxes. Mirrors real campaign mail (unsubscribe + footer) when requested.
            $meta = (array) (json_decode((string) ($msg->meta ?? ''), true) ?: []);
            $url = ! empty($meta['includeUnsubscribe'])
                ? Unsubscribe::unsubscribeUrl(Unsubscribe::signUnsubscribe(['o' => $msg->org_id, 'e' => $msg->recipient, 'c' => null, 'm' => $msg->id])) : null;
            if ($url) {
                $vars['unsubscribe_url'] = $url;
            }
            $mail = Compose::composeMessage([
                'messageId' => $msg->id, 'from' => ['name' => $meta['fromName'] ?? $mb->email, 'address' => $mb->email], 'to' => ['address' => $msg->recipient],
                'subject' => (string) $msg->subject, 'text' => (string) $msg->text_body, 'vars' => $vars, 'unsubscribeUrl' => $url,
                'physicalAddress' => $meta['physicalAddress'] ?? null, 'extraHeaders' => ['X-MI-Seed-Token' => (string) ($meta['seedToken'] ?? '')],
            ]);
        } elseif ($msg->kind === 'test') {
            $mail = Compose::composeMessage([
                'messageId' => $msg->id, 'from' => ['name' => $mb->first_name ? trim("{$mb->first_name} ".($mb->last_name ?? '')) : $mb->email, 'address' => $mb->email],
                'to' => ['address' => $msg->recipient], 'subject' => (string) $msg->subject, 'text' => (string) $msg->text_body, 'vars' => $vars,
            ]);
        } else {
            $url = Unsubscribe::unsubscribeUrl(Unsubscribe::signUnsubscribe(['o' => $msg->org_id, 'e' => $msg->recipient, 'c' => $msg->campaign_id, 'm' => $msg->id]));
            $vars['unsubscribe_url'] = $url;
            $mail = Compose::composeMessage([
                'messageId' => $msg->id, 'from' => ['name' => $campaign->from_name, 'address' => $mb->email], 'to' => ['name' => $msg->recipient_name, 'address' => $msg->recipient],
                'replyTo' => $campaign->reply_to, 'subject' => $campaign->subject, 'text' => $campaign->text_body, 'html' => $campaign->html_body, 'vars' => $vars,
                'unsubscribeUrl' => $url, 'physicalAddress' => $campaign->physical_address,
            ]);
        }
        $msg->message_id_header = $mail['messageId'];
        DB::table('messages')->where('id', $msg->id)->update(['message_id_header' => $mail['messageId']]);

        // Submit
        try {
            if ($mb->smtp_security === 'none') {
                throw new SmtpSendError('Unencrypted SMTP is not allowed', 'ECONFIG');
            }
            $allowInvalid = self::$overrides['allowInvalidCerts']
                ?? ((bool) config('mailinfra.smtp_probe.allow_invalid_certs') && ! app()->environment('production'));
            $response = self::sender()->send([
                'smtp_host' => (string) $mb->smtp_host, 'smtp_port' => (int) $mb->smtp_port, 'smtp_security' => (string) $mb->smtp_security,
                'username' => $mb->smtp_username ?: $mb->email, 'connect_timeout_ms' => (int) $mb->connect_timeout_ms, 'auth_timeout_ms' => (int) $mb->auth_timeout_ms,
                'allow_invalid_certs' => $allowInvalid,
            ], Vault::fromConfig()->reveal($mb->credential_id), $mail);
        } catch (SmtpSendError $err) {
            return self::failed($msg, $mb, SmtpClassify::classifySmtpError($err->toClassifierInput()));
        }
        $code = preg_match('/^\d{3}/', $response, $m) ? (int) $m[0] : 250;
        DB::transaction(function () use ($msg, $mb, $code, $response, $now) {
            self::setMessage($msg->id, ['status' => 'accepted', 'sent_at' => DB::raw($now), 'last_smtp_code' => $code, 'last_response' => mb_substr($response, 0, 1000) ?: null, 'hold_reason' => null]);
            DB::table('mailboxes')->where('id', $mb->id)->update(['consecutive_rejections' => 0]);
            self::recordEvent($msg, 'accepted', $code, $response ?: null, 'smtp_session');
        });
        self::maybeCompleteCampaign($msg->campaign_id);

        return ['outcome' => 'accepted'];
    }

    /**
     * What happens after a failed submission, by the classifier's verdict.
     *
     * @param  array{kind: string, code: ?int, text: string, enhanced?: ?string}  $o
     */
    private static function failed(object $msg, object $mb, array $o): array
    {
        $now = DB::raw(self::NOW);
        if ($o['kind'] === 'auth') {
            DB::transaction(function () use ($msg, $mb, $o, $now) {
                self::releaseQuota($msg);
                $why = 'SMTP authentication failed while sending: '.mb_substr($o['text'], 0, 300);
                DB::table('mailboxes')->where('id', $mb->id)->update([
                    'auth_status' => 'failed', 'status' => 'warning', 'sending_status' => 'paused', 'paused_reason' => $why, 'last_error' => $why, 'updated_at' => $now,
                ]);
            });

            return self::hold($msg->id, Carbon::now('UTC')->addHour(), 'Mailbox authentication failed; mailbox paused for investigation');
        }
        if ($o['kind'] === 'temporary') {
            self::releaseQuota($msg);
            if ($o['code']) {
                self::recordEvent($msg, 'deferred', $o['code'], $o['text'], 'smtp_session');
            }
            if ($msg->attempts >= (int) config('mailinfra.send.max_attempts')) {
                self::setMessage($msg->id, ['status' => 'failed', 'last_smtp_code' => $o['code'], 'last_response' => $o['text'], 'hold_reason' => 'Max attempts reached']);
                self::maybeCompleteCampaign($msg->campaign_id);

                return ['outcome' => 'final', 'status' => 'failed', 'reason' => "gave up after {$msg->attempts} attempts: {$o['text']}"];
            }
            $until = Carbon::now('UTC')->addMilliseconds(SmtpClassify::backoffMs((int) $msg->attempts));
            self::setMessage($msg->id, [
                'status' => 'deferred', 'next_attempt_at' => self::ts($until), 'last_smtp_code' => $o['code'], 'last_response' => $o['text'], 'hold_reason' => 'Temporary failure; retrying',
            ]);

            return ['outcome' => 'retry', 'until' => $until, 'reason' => $o['text']];
        }
        // Permanent: never retried.
        DB::transaction(function () use ($msg, $mb, $o, $now) {
            self::releaseQuota($msg);
            if ($o['kind'] === 'hard_bounce') {
                self::setMessage($msg->id, ['status' => 'bounced', 'last_smtp_code' => $o['code'], 'last_response' => $o['text'], 'hold_reason' => null]);
                self::recordEvent($msg, 'hard_bounce', $o['code'], $o['text'], 'smtp_session');
                DB::table('suppressions')->insertOrIgnore([
                    'org_id' => $msg->org_id, 'email' => $msg->recipient, 'reason' => 'hard_bounce', 'source' => trim("smtp {$o['code']} ".($o['enhanced'] ?? '')),
                ]);
            } else {
                self::setMessage($msg->id, ['status' => 'rejected', 'last_smtp_code' => $o['code'], 'last_response' => $o['text'], 'hold_reason' => null]);
                self::recordEvent($msg, 'rejected', $o['code'], $o['text'], 'smtp_session');
                DB::table('mailboxes')->where('id', $mb->id)->increment('consecutive_rejections');
                $n = (int) DB::table('mailboxes')->where('id', $mb->id)->value('consecutive_rejections');
                if ($n >= (int) config('mailinfra.mailbox_pause_after_rejections')) {
                    DB::table('mailboxes')->where('id', $mb->id)->update([
                        'sending_status' => 'paused', 'status' => 'paused', 'updated_at' => $now,
                        'paused_reason' => "Auto-paused after $n consecutive policy rejections (last: ".mb_substr($o['text'], 0, 200).')',
                    ]);
                }
            }
        });
        self::evaluateCampaignGuards($msg->campaign_id);
        self::maybeCompleteCampaign($msg->campaign_id);

        return ['outcome' => 'final', 'status' => $o['kind'] === 'hard_bounce' ? 'bounced' : 'rejected', 'reason' => $o['text']];
    }
}

/** Thrown inside the reservation transaction so the mailbox's reservation is rolled back with it. */
final class DomainLimitReached extends RuntimeException {}
