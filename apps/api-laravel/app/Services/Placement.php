<?php

namespace App\Services;

use App\Jobs\CheckPlacement;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Imap;
use App\Support\Pilot\ImapSeedInboxReader;
use App\Support\Pilot\SeedInboxReader;
use App\Support\Rows;
use App\Support\Validation;
use App\Support\Vault;
use ArrayObject;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use Webklex\PHPIMAP\Exceptions\AuthFailedException;

/**
 * Inbox-placement testing. Port of apps/api/src/services/placement.ts.
 *
 * We send one probe per (pilot mailbox × seed inbox) through the normal sending engine (limits, spacing and
 * suppression all apply), then read our own seed inboxes over IMAP and record where each probe landed:
 * INBOX, a spam/junk folder, or nowhere. We also record the receiving provider's SPF/DKIM/DMARC verdict
 * from its Authentication-Results header.
 * Limits: Gmail tabs (Promotions/Updates) are not visible over IMAP and count as "inbox".
 */
final class Placement
{
    public const LABELS = ['gmail', 'outlook', 'yahoo', 'other'];

    private const SEED_COLUMNS = ['id', 'email', 'provider_label', 'imap_host', 'imap_port', 'imap_username', 'spam_folders', 'enabled', 'last_checked_at', 'last_error', 'created_at'];

    /** The IMAP access. Tests bind 'pilot.seed_reader' to a fake so nothing leaves the machine. */
    public static function reader(): SeedInboxReader
    {
        return app()->bound('pilot.seed_reader') ? app('pilot.seed_reader') : new ImapSeedInboxReader;
    }

    // ---------------- Seeds ----------------

    /** @return list<array<string, mixed>> never the password or its reference */
    public static function listSeeds(string $orgId): array
    {
        return DB::table('seed_inboxes')->where('org_id', $orgId)->orderBy('provider_label')->orderBy('email')->get(self::SEED_COLUMNS)
            ->map(fn ($r) => Rows::normalize($r, ['spam_folders' => []], ['enabled'], ['last_checked_at', 'created_at']))->all();
    }

    /**
     * @param  array{email: string, providerLabel: string, imapHost: string, imapPort: int, imapUsername?: ?string, password: string, spamFolders?: list<string>}  $s
     * @return array{id: string}
     */
    public static function createSeed(Actor $actor, array $s): array
    {
        if (! in_array($s['providerLabel'], self::LABELS, true)) {
            throw ApiError::badRequest('providerLabel must be one of '.implode(', ', self::LABELS));
        }
        if (! Validation::isValidHostname($s['imapHost'])) {
            throw ApiError::badRequest('Invalid IMAP host');
        }
        $email = strtolower(trim($s['email']));

        return DB::transaction(function () use ($actor, $s, $email) {
            if (DB::table('seed_inboxes')->where('org_id', $actor->orgId)->where('email', $email)->exists()) {
                throw ApiError::conflict('Seed inbox already exists');
            }
            $cred = Vault::fromConfig()->store($actor->orgId, 'imap_password', $s['password']);
            $id = (string) Str::uuid();
            DB::table('seed_inboxes')->insert([
                'id' => $id, 'org_id' => $actor->orgId, 'email' => $email, 'provider_label' => $s['providerLabel'],
                'imap_host' => $s['imapHost'], 'imap_port' => $s['imapPort'], 'imap_username' => ($s['imapUsername'] ?? null) ?: $email,
                'credential_id' => $cred, 'spam_folders' => json_encode(array_values($s['spamFolders'] ?? []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]);
            Audit::log($actor, 'seed.create', ['type' => 'seed', 'id' => $id], ['email' => $email, 'provider' => $s['providerLabel']]);

            return ['id' => $id];
        });
    }

    /** @param array{enabled?: bool, spamFolders?: list<string>, password?: string, providerLabel?: string} $patch */
    public static function updateSeed(Actor $actor, string $id, array $patch): void
    {
        $s = DB::table('seed_inboxes')->where('id', $id)->where('org_id', $actor->orgId)->first();
        if (! $s) {
            throw ApiError::notFound('Seed inbox');
        }
        if (! empty($patch['providerLabel']) && ! in_array($patch['providerLabel'], self::LABELS, true)) {
            throw ApiError::badRequest('Invalid provider label');
        }
        if (isset($patch['password']) && $patch['password'] !== '') {
            Vault::fromConfig()->replace($s->credential_id, $patch['password']);
        }
        $set = [];
        if (isset($patch['enabled'])) {
            $set['enabled'] = (bool) $patch['enabled'];
        }
        if (isset($patch['spamFolders'])) {
            $set['spam_folders'] = json_encode(array_values($patch['spamFolders']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if (isset($patch['providerLabel'])) {
            $set['provider_label'] = $patch['providerLabel'];
        }
        if ($set) {
            DB::table('seed_inboxes')->where('id', $id)->update($set);
        }
        Audit::log($actor, 'seed.update', ['type' => 'seed', 'id' => $id], $patch);   // the password is redacted by Audit
    }

    /**
     * Connects to the seed inbox and reports which folders would be checked. Read-only.
     *
     * @return array<string, mixed>
     */
    public static function checkSeedConnection(Actor $actor, string $id): array
    {
        $s = DB::table('seed_inboxes')->where('id', $id)->where('org_id', $actor->orgId)->first();
        if (! $s) {
            throw ApiError::notFound('Seed inbox');
        }
        $pass = Vault::fromConfig()->reveal($s->credential_id);
        $extra = self::spamFolders($s);
        $session = null;
        try {
            $session = self::reader()->connect(['host' => $s->imap_host, 'port' => (int) $s->imap_port, 'user' => $s->imap_username, 'pass' => $pass]);
            $boxes = $session->list();
            $session->logout();
            $spam = array_values(array_map(fn ($b) => $b['path'], array_filter($boxes, fn ($b) => Imap::isSpamFolder($b['path'], $b['specialUse'], $extra))));
            DB::table('seed_inboxes')->where('id', $id)->update([
                'last_checked_at' => now(), 'last_error' => $spam ? null : 'No spam/junk folder detected; add its name to spam folders',
            ]);

            return ['ok' => true, 'inbox' => 'INBOX', 'spamFolders' => $spam, 'allFolders' => array_map(fn ($b) => $b['path'], $boxes)];
        } catch (Throwable $e) {
            $session?->close();
            $message = self::errorMessage($e, $pass);
            DB::table('seed_inboxes')->where('id', $id)->update(['last_checked_at' => now(), 'last_error' => mb_substr($message, 0, 500)]);

            return ['ok' => false, 'error' => $message];
        }
    }

    // ---------------- Tests ----------------

    /**
     * @param  array{name: string, mailboxIds: list<string>, seedIds: list<string>, fromName: string, subject: string, text: string,
     *     includeUnsubscribe?: bool, physicalAddress?: ?string, waitMinutes?: int, timeoutMinutes?: int}  $input
     * @return array<string, mixed>
     */
    public static function createPlacementTest(Actor $actor, array $input): array
    {
        $pairs = count($input['mailboxIds']) * count($input['seedIds']);
        if (! $pairs) {
            throw ApiError::badRequest('Choose at least one mailbox and one seed inbox');
        }
        if ($pairs > 2000) {
            throw ApiError::badRequest('At most 2000 probes per test (mailboxes × seeds)');
        }
        $includeUnsubscribe = ($input['includeUnsubscribe'] ?? true) !== false;
        if ($includeUnsubscribe && mb_strlen(trim($input['physicalAddress'] ?? '')) < 10) {
            throw ApiError::badRequest('A postal address is required when the probe mirrors campaign mail (unsubscribe footer)');
        }
        $waitMinutes = (int) ($input['waitMinutes'] ?? 5);
        $enqueueMessages = self::messageQueue();
        $spacing = (int) config('mailinfra.send.min_interval_seconds');

        [$testId, $messages] = DB::transaction(function () use ($actor, $input, $includeUnsubscribe, $waitMinutes, $spacing) {
            $boxes = DB::table('mailboxes')->where('org_id', $actor->orgId)->whereIn('id', $input['mailboxIds'])
                ->get(['id', 'email', 'domain_id', 'status', 'sending_status']);
            $bad = $boxes->filter(fn ($b) => $b->status !== 'active' || ! in_array($b->sending_status, ['enabled', 'limited'], true));
            if ($boxes->count() !== count($input['mailboxIds']) || $bad->isNotEmpty()) {
                throw ApiError::badRequest('Mailboxes must be active for sending: '.($bad->pluck('email')->implode(', ') ?: 'unknown id'));
            }
            $seeds = DB::table('seed_inboxes')->where('org_id', $actor->orgId)->whereIn('id', $input['seedIds'])->where('enabled', true)->get(['id', 'email']);
            if ($seeds->count() !== count($input['seedIds'])) {
                throw ApiError::badRequest('Unknown or disabled seed inbox');
            }
            $testId = (string) Str::uuid();
            $subject = preg_replace('/[\r\n]+/', ' ', $input['subject']);
            $physicalAddress = $input['physicalAddress'] ?? null;
            DB::table('placement_tests')->insert([
                'id' => $testId, 'org_id' => $actor->orgId, 'name' => $input['name'], 'from_name' => $input['fromName'], 'subject' => $subject,
                'text_body' => $input['text'], 'include_unsubscribe' => $includeUnsubscribe, 'physical_address' => $physicalAddress,
                'wait_minutes' => $waitMinutes, 'timeout_minutes' => (int) ($input['timeoutMinutes'] ?? 60), 'created_by_label' => $actor->label,
            ]);
            $now = now();
            $messages = [];
            foreach ($boxes as $b) {
                foreach ($seeds->values() as $i => $s) {
                    $token = rtrim(strtr(base64_encode(random_bytes(12)), '+/', '-_'), '=');
                    $messageId = (string) Str::uuid();
                    // Stagger probes per mailbox by the normal spacing interval.
                    $at = $now->copy()->addSeconds($i * $spacing);
                    DB::table('messages')->insert([
                        'id' => $messageId, 'org_id' => $actor->orgId, 'mailbox_id' => $b->id, 'domain_id' => $b->domain_id, 'recipient' => $s->email,
                        'kind' => 'seed', 'subject' => $subject, 'text_body' => $input['text'],
                        'meta' => json_encode([
                            'seedToken' => $token, 'fromName' => $input['fromName'], 'includeUnsubscribe' => $includeUnsubscribe,
                            'physicalAddress' => $physicalAddress, 'placementTest' => $testId,
                        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        'next_attempt_at' => $at,
                    ]);
                    DB::table('placement_results')->insert(['test_id' => $testId, 'mailbox_id' => $b->id, 'seed_id' => $s->id, 'token' => $token, 'message_ref' => $messageId]);
                    $messages[] = ['id' => $messageId, 'attempt' => 0, 'at' => $at];
                }
            }
            Audit::log($actor, 'placement.create', ['type' => 'placement_test', 'id' => $testId], ['mailboxes' => $boxes->count(), 'seeds' => $seeds->count()]);

            return [$testId, $messages];
        });

        $enqueueMessages($messages);
        self::enqueuePlacementCheck($testId, $waitMinutes * 60_000);

        return self::getPlacementTest($actor->orgId, $testId);
    }

    /**
     * The sending engine's queue (enqueueMessages in apps/api/src/queue/queues.ts, ported by the sending module
     * as App\Services\Sending::enqueueMessages). The probes are ordinary rows of `messages`, so the engine's
     * limits, spacing and suppression apply to them like to any other mail. Tests bind 'sending.enqueue_messages'.
     * Without a sending engine no probe could ever leave, so the test is refused instead of being created.
     *
     * @return callable(list<array{id: string, attempt: int, at: Carbon}>): mixed
     */
    private static function messageQueue(): callable
    {
        if (app()->bound('sending.enqueue_messages')) {
            return app('sending.enqueue_messages');
        }
        $sending = ['\\App\\Services\\Sending', 'enqueueMessages'];
        if (is_callable($sending)) {
            return $sending;
        }
        throw new ApiError(501, 'not_implemented', 'Sending is not available on this API yet, so placement probes cannot be sent');
    }

    /** Queues one read of the seed inboxes for this test, after the delay. */
    public static function enqueuePlacementCheck(string $testId, int $delayMs): void
    {
        CheckPlacement::dispatch($testId)->delay(now()->addMilliseconds($delayMs));
    }

    /**
     * Reads each seed inbox once (INBOX + spam folders) and resolves pending probes.
     * Returns how many are still pending so the caller can schedule another pass.
     *
     * @return array{pending: int, done: bool, timedOut?: bool}
     */
    public static function checkPlacement(string $testId, ?DateTimeInterface $now = null): array
    {
        $now = Carbon::instance($now ?? now())->utc();
        $t = DB::table('placement_tests')->where('id', $testId)->first();
        if (! $t || $t->status !== 'running') {
            return ['pending' => 0, 'done' => true];
        }
        $createdAt = Carbon::parse($t->created_at, 'UTC');
        $seeds = DB::table('seed_inboxes')->whereIn('id', DB::table('placement_results')->where('test_id', $testId)->where('placement', 'pending')->select('seed_id'))->get();
        $since = $createdAt->copy()->subDay();
        $vault = Vault::fromConfig();
        foreach ($seeds as $s) {
            $pending = array_flip(DB::table('placement_results')->where('test_id', $testId)->where('seed_id', $s->id)->where('placement', 'pending')->pluck('token')->all());
            $pass = $vault->reveal($s->credential_id);
            $extra = self::spamFolders($s);
            $session = null;
            try {
                $session = self::reader()->connect(['host' => $s->imap_host, 'port' => (int) $s->imap_port, 'user' => $s->imap_username, 'pass' => $pass]);
                $folders = [['path' => 'INBOX', 'kind' => 'inbox']];
                foreach ($session->list() as $b) {
                    if (Imap::isSpamFolder($b['path'], $b['specialUse'], $extra)) {
                        $folders[] = ['path' => $b['path'], 'kind' => 'spam'];
                    }
                }
                foreach ($folders as $f) {
                    if (! $pending) {
                        break;
                    }
                    foreach ($session->headers($f['path'], $since) as $hdr) {
                        $token = Imap::headerValue($hdr, 'X-MI-Seed-Token');
                        if (! $token || ! isset($pending[$token])) {
                            continue;
                        }
                        $auth = Imap::parseAuthResults($hdr);
                        $at = now();
                        DB::table('placement_results')->where('token', $token)->where('placement', 'pending')->update([
                            'placement' => $f['kind'], 'folder' => $f['path'], 'found_at' => $at, 'checked_at' => $at,
                            'auth_spf' => $auth['spf'], 'auth_dkim' => $auth['dkim'], 'auth_dmarc' => $auth['dmarc'], 'auth_raw' => $auth['raw'],
                        ]);
                        unset($pending[$token]);
                    }
                }
                $session->logout();
                DB::table('seed_inboxes')->where('id', $s->id)->update(['last_checked_at' => now(), 'last_error' => null]);
            } catch (Throwable $e) {
                $session?->close();
                DB::table('seed_inboxes')->where('id', $s->id)->update(['last_checked_at' => now(), 'last_error' => mb_substr(self::errorMessage($e, $pass), 0, 500)]);
            }
        }
        // Probes whose send failed permanently will never arrive.
        DB::update(
            "UPDATE placement_results r JOIN messages m ON m.id = r.message_ref
             SET r.placement = 'send_failed', r.note = CONCAT('Message ', m.status, COALESCE(CONCAT(': ', m.last_response), '')), r.checked_at = ?
             WHERE r.test_id = ? AND r.placement = 'pending' AND m.status IN ('bounced','rejected','failed','suppressed','cancelled')",
            [now(), $testId]);
        $timedOut = $now->getTimestampMs() > $createdAt->getTimestampMs() + ((int) $t->timeout_minutes) * 60_000;
        if ($timedOut) {
            // note first: it does not depend on r.placement, and MySQL applies SET left to right.
            DB::update(
                "UPDATE placement_results r JOIN messages m ON m.id = r.message_ref
                 SET r.note = CASE WHEN m.status = 'accepted' THEN 'Accepted for delivery but not found in INBOX or spam within the timeout'
                                   ELSE CONCAT('Not sent before timeout (status ', m.status, COALESCE(CONCAT(', ', m.hold_reason), ''), ')') END,
                     r.placement = CASE WHEN m.status = 'accepted' THEN 'missing' ELSE 'send_failed' END, r.checked_at = ?
                 WHERE r.test_id = ? AND r.placement = 'pending'",
                [now(), $testId]);
        }
        $n = DB::table('placement_results')->where('test_id', $testId)->where('placement', 'pending')->count();
        if (! $n) {
            DB::table('placement_tests')->where('id', $testId)->where('status', 'running')->update(['status' => 'completed', 'completed_at' => now()]);
        }

        return ['pending' => $n, 'done' => $n === 0, 'timedOut' => $timedOut];
    }

    /** @return array<string, mixed> */
    public static function getPlacementTest(string $orgId, string $id): array
    {
        $t = DB::table('placement_tests')->where('id', $id)->where('org_id', $orgId)->first();
        if (! $t) {
            throw ApiError::notFound('Placement test');
        }
        $results = DB::table('placement_results as r')
            ->join('mailboxes as m', 'm.id', '=', 'r.mailbox_id')->join('providers as p', 'p.id', '=', 'm.provider_id')
            ->join('seed_inboxes as s', 's.id', '=', 'r.seed_id')->leftJoin('messages as x', 'x.id', '=', 'r.message_ref')
            ->where('r.test_id', $id)->orderBy('m.email')->orderBy('s.provider_label')->orderBy('s.email')
            ->get(['r.id', 'r.placement', 'r.folder', 'r.found_at', 'r.auth_spf', 'r.auth_dkim', 'r.auth_dmarc', 'r.note', 'm.email as mailbox',
                'm.id as mailbox_id', 'p.name as provider', 's.email as seed', 's.provider_label', 'x.status as message_status'])
            ->map(fn ($r) => Rows::normalize($r, [], [], ['found_at']))->all();
        $bySeedLabel = [];
        foreach ($results as $r) {
            $bySeedLabel[$r['provider_label']] ??= ['inbox' => 0, 'spam' => 0, 'missing' => 0, 'send_failed' => 0, 'pending' => 0];
            $bySeedLabel[$r['provider_label']][$r['placement']] = ($bySeedLabel[$r['provider_label']][$r['placement']] ?? 0) + 1;
        }

        return [
            ...Rows::normalize($t, [], ['include_unsubscribe'], ['created_at', 'completed_at']),
            'results' => $results,
            'bySeedLabel' => $bySeedLabel ?: new ArrayObject,           // {} when empty, as before
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function listPlacementTests(string $orgId): array
    {
        $rows = DB::select(
            "SELECT t.id, t.name, t.status, t.created_at, t.completed_at, t.created_by_label,
               COUNT(r.id) AS total, COALESCE(SUM(r.placement = 'inbox'), 0) AS inbox, COALESCE(SUM(r.placement = 'spam'), 0) AS spam,
               COALESCE(SUM(r.placement = 'missing'), 0) AS missing, COALESCE(SUM(r.placement = 'send_failed'), 0) AS send_failed,
               COALESCE(SUM(r.placement = 'pending'), 0) AS pending
             FROM placement_tests t LEFT JOIN placement_results r ON r.test_id = t.id WHERE t.org_id = ?
             GROUP BY t.id, t.name, t.status, t.created_at, t.completed_at, t.created_by_label ORDER BY t.created_at DESC LIMIT 50", [$orgId]);

        return array_map(function ($r) {
            $r = Rows::normalize($r, [], [], ['created_at', 'completed_at']);
            foreach (['total', 'inbox', 'spam', 'missing', 'send_failed', 'pending'] as $k) {
                $r[$k] = (int) $r[$k];
            }

            return $r;
        }, $rows);
    }

    public static function cancelPlacementTest(Actor $actor, string $id): void
    {
        $changed = DB::table('placement_tests')->where('id', $id)->where('org_id', $actor->orgId)->where('status', 'running')
            ->update(['status' => 'cancelled', 'completed_at' => now()]);
        if (! $changed) {
            throw ApiError::conflict('Only running tests can be cancelled');
        }
        DB::table('messages')->whereIn('id', DB::table('placement_results')->where('test_id', $id)->select('message_ref'))
            ->whereIn('status', ['queued', 'deferred'])
            ->update(['status' => 'cancelled', 'hold_reason' => 'Placement test cancelled', 'updated_at' => now()]);
        Audit::log($actor, 'placement.cancel', ['type' => 'placement_test', 'id' => $id]);
    }

    /** @return list<string> */
    private static function spamFolders(object $seed): array
    {
        $v = is_string($seed->spam_folders) ? json_decode($seed->spam_folders, true) : $seed->spam_folders;

        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }

    /** The reason an IMAP session failed, for the operator. Never holds the password. */
    private static function errorMessage(Throwable $e, string $password): string
    {
        $message = $e->getMessage();
        if ($e instanceof AuthFailedException && $message === '') {
            $message = 'Authentication failed';
        }
        $cause = $e->getPrevious()?->getMessage();
        if ($cause !== null && $cause !== '' && ! str_contains($message, $cause)) {
            $message = $message === '' ? $cause : "$message: $cause";
        }
        if ($message === '') {
            $message = 'IMAP error';
        }

        return $password !== '' ? str_replace($password, '[redacted]', $message) : $message;
    }
}
