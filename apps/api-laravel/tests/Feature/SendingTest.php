<?php

namespace Tests\Feature;

use App\Jobs\PollMailboxBounces;
use App\Jobs\SendMessage;
use App\Jobs\SweepBouncePolls;
use App\Services\ImapPoller;
use App\Services\Inbound;
use App\Services\Sending;
use App\Services\Suppressions;
use App\Support\Actor;
use App\Support\ApiError;
use App\Support\Passwords;
use App\Support\Unsubscribe;
use App\Support\Vault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\FakeReportInbox;
use Tests\Support\FakeSmtpSender;
use Tests\TestCase;

/**
 * The sending engine and its routes: port of apps/api/test/sending.test.ts plus the route, role and product-mode
 * checks. Nothing is sent: the SMTP sender and the IMAP inbox are fakes, and the queue is faked (messages are
 * processed by calling the engine, as the Node test did).
 */
class SendingTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'correct horse battery staple';

    private const D = 'send-one.example';

    private const BASE = [
        'name' => 'Nov newsletter', 'fromName' => 'Acme Updates', 'subject' => 'Hello {{first_name}}', 'text' => "Hi {{first_name}},\nNews inside.",
        'physicalAddress' => '12 Example Street, Rajshahi 6000, Bangladesh', 'consentBasis' => 'Opted in via website newsletter form', 'consentConfirmed' => true,
    ];

    private string $orgId;

    private FakeSmtpSender $smtp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        config([
            'mailinfra.product_mode' => 'full',
            'mailinfra.unsubscribe_secret' => 'test-unsubscribe-secret-0123456789abcdef',
            'mailinfra.public_base_url' => 'https://unsub.test.example',
            'mailinfra.send.min_interval_seconds' => 0,
            'mailinfra.send.max_attempts' => 3,
            'mailinfra.mailbox_pause_after_rejections' => 3,
            'mailinfra.campaign.guard_min_sample' => 50,
            'mailinfra.campaign.max_hard_bounce_rate' => 0.05,
            'mailinfra.campaign.max_complaint_rate' => 0.003,
            'mailinfra.authorized_test_recipients' => ['seed@test.example'],
        ]);
        Queue::fake();
        DB::table('organizations')->insert(['name' => 'Test org']);
        $this->orgId = DB::table('organizations')->value('id');
        $this->smtp = new FakeSmtpSender;
        $this->app->instance('sending.smtp', $this->smtp);
    }

    private function owner(): Actor
    {
        return new Actor($this->orgId, 'owner@example.com', 'owner', 'system');
    }

    private function actingAsRole(string $role): static
    {
        $email = "$role@test.local";
        if (! DB::table('users')->where('email', $email)->exists()) {
            DB::table('users')->insert(['org_id' => $this->orgId, 'email' => $email, 'name' => ucfirst($role), 'role' => $role, 'password_hash' => Passwords::hash(self::PASSWORD)]);
        }
        $res = $this->postJson('/api/auth/login', ['email' => $email, 'password' => self::PASSWORD])->assertOk();

        return $this->withUnencryptedCookie('mi_session', $res->getCookie('mi_session', false)->getValue())
            ->withHeader('X-CSRF-Token', $res->json('csrfToken'));
    }

    /** @return array{mailboxIds: list<string>, domainId: string, providerId: string} */
    private function setUpSenders(int $mailboxes = 1, int $dailyLimit = 100, ?int $domainLimit = null): array
    {
        $providerId = (string) Str::uuid();
        DB::table('providers')->insert([
            'id' => $providerId, 'org_id' => $this->orgId, 'name' => 'Sandbox', 'kind' => 'manual', 'smtp_host' => '127.0.0.1', 'smtp_port' => 2525,
            'smtp_security' => 'starttls', 'max_mailboxes_per_domain' => 20,
        ]);
        $domainId = (string) Str::uuid();
        DB::table('domains')->insert(['id' => $domainId, 'org_id' => $this->orgId, 'name' => self::D, 'provider_id' => $providerId, 'mailbox_capacity' => 20, 'daily_limit' => $domainLimit]);
        $ids = [];
        for ($i = 0; $i < $mailboxes; $i++) {
            $email = "sender$i@".self::D;
            $this->smtp->users[$email] = "Pw-$i-correct-horse";
            $ids[] = $id = (string) Str::uuid();
            DB::table('mailboxes')->insert([
                'id' => $id, 'org_id' => $this->orgId, 'domain_id' => $domainId, 'provider_id' => $providerId, 'email' => $email, 'local_part' => "sender$i",
                'first_name' => 'Sam', 'last_name' => "Sender$i", 'smtp_host' => '127.0.0.1', 'smtp_port' => 2525, 'smtp_security' => 'starttls', 'smtp_username' => $email,
                'credential_id' => Vault::fromConfig()->store($this->orgId, 'smtp_password', $this->smtp->users[$email]),
                'status' => 'active', 'sending_status' => 'enabled', 'auth_status' => 'ok', 'daily_limit' => $dailyLimit,
            ]);
        }

        return ['mailboxIds' => $ids, 'domainId' => $domainId, 'providerId' => $providerId];
    }

    /** @param list<string> $names */
    private static function rcpts(array $names): array
    {
        return array_map(fn ($x) => ['email' => "$x@rcpt.example"], $names);
    }

    /** Processes due messages one by one, like the Node test's drain(). @return list<string> the outcomes */
    private function drain(int $max = 200): array
    {
        $outcomes = [];
        for ($i = 0; $i < $max; $i++) {
            $due = DB::selectOne("SELECT id FROM messages WHERE status IN ('queued','deferred') AND next_attempt_at <= UTC_TIMESTAMP(6) ORDER BY next_attempt_at, recipient LIMIT 1");
            if (! $due) {
                break;
            }
            $o = Sending::processMessage($due->id);
            $outcomes[] = $o['outcome'];
            if ($o['outcome'] === 'skipped') {
                break;
            }
        }

        return $outcomes;
    }

    private function campaignArray(string $id): array
    {
        return json_decode(json_encode(Sending::getCampaign($this->orgId, $id)), true);
    }

    // ---------------- campaign sending ----------------

    public function test_validates_recipients_sends_with_unsubscribe_headers_and_sender_identification_and_completes(): void
    {
        $s = $this->setUpSenders();
        Suppressions::addSuppressions($this->owner(), [['email' => 'gone@rcpt.example', 'reason' => 'unsubscribe']]);
        $res = Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => [
            ['email' => 'Ana@Rcpt.example', 'vars' => ['First_Name' => 'Ana']], ['email' => 'bo@rcpt.example', 'vars' => ['first_name' => 'Bo']], ['email' => 'ana@rcpt.example'],
            ['email' => 'gone@rcpt.example'], ['email' => 'not-an-email'], ['email' => 'cy@rcpt.example', 'name' => 'Cy'],
        ]]);
        $this->assertSame(['submitted' => 6, 'sendable' => 3, 'invalid' => 1, 'duplicates' => 1, 'suppressed' => 1], $res['validation']['summary']);
        $this->assertSame(['not-an-email'], $res['validation']['invalid']);
        $this->assertSame([['email' => 'gone@rcpt.example', 'reason' => 'unsubscribe']], $res['validation']['suppressed']);
        Queue::assertPushedOn('send', SendMessage::class);
        Queue::assertPushed(SendMessage::class, 3);

        $this->drain();
        $c = $this->campaignArray($res['campaign']['id']);
        $this->assertSame('completed', $c['status']);
        $this->assertSame(['accepted' => 3], $c['counts']);
        $this->assertSame(['accepted' => 3], $c['events']);
        $this->assertSame(['hardBounce' => 0, 'complaint' => 0, 'unsubscribe' => 0], $c['rates']);
        $this->assertSame(3, $c['mailboxes'][0]['accepted']);
        $this->assertSame(0, $c['mailboxes'][0]['pending']);
        $this->assertSame(3, $c['mailboxes'][0]['sent_today']);
        $this->assertCount(3, $this->smtp->received);

        $ana = collect($this->smtp->received)->first(fn ($r) => $r['mail']['to']['address'] === 'ana@rcpt.example');
        $mail = $ana['mail'];
        $this->assertSame(['name' => 'Acme Updates', 'address' => 'sender0@'.self::D], $mail['from']);
        $this->assertSame('Hello Ana', $mail['subject']);
        $this->assertMatchesRegularExpression('#^<https://unsub\.test\.example/u/[\w-]+\.[\w-]+>$#', $mail['headers']['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $mail['headers']['List-Unsubscribe-Post']);
        $messageId = DB::table('messages')->where('recipient', 'ana@rcpt.example')->value('id');
        $this->assertSame($messageId, $mail['headers']['X-MI-Message-Id']);
        $this->assertSame("<$messageId@".self::D.'>', $mail['messageId']);
        $this->assertStringContainsString("Hi Ana,\nNews inside.\n\n--\nAcme Updates · 12 Example Street, Rajshahi 6000, Bangladesh\nUnsubscribe: https://unsub.test.example/u/", $mail['text']);
        // The mailbox's own account is used, over TLS, with the password from the vault (the fake checks it).
        $this->assertSame(['smtp_host' => '127.0.0.1', 'smtp_port' => 2525, 'smtp_security' => 'starttls', 'username' => 'sender0@'.self::D], array_slice($ana['server'], 0, 4));
        $cy = collect($this->smtp->received)->first(fn ($r) => $r['mail']['to']['address'] === 'cy@rcpt.example');
        $this->assertSame(['name' => 'Cy', 'address' => 'cy@rcpt.example'], $cy['mail']['to']);

        $row = DB::table('messages')->where('id', $messageId)->first();
        $this->assertSame(['accepted', 250, "<$messageId@".self::D.'>', 1], [$row->status, $row->last_smtp_code, $row->message_id_header, $row->attempts]);
        $this->assertNotNull($row->sent_at);
        $audit = json_decode(DB::table('audit_logs')->where('action', 'campaign.create')->value('metadata'), true);
        $this->assertEquals(['name' => 'Nov newsletter', 'recipients' => 3, 'mailboxes' => 1, 'consentBasis' => 'Opted in via website newsletter form', 'started' => true], $audit);
    }

    public function test_consent_fields_are_required(): void
    {
        $s = $this->setUpSenders();
        $ok = [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'recipients' => self::rcpts(['a'])];
        $expect = function (array $input, string $message) {
            try {
                Sending::createCampaign($this->owner(), $input);
                $this->fail('expected a refusal');
            } catch (ApiError $e) {
                $this->assertSame([400, $message], [$e->status, $e->getMessage()]);
            }
        };
        $expect([...$ok, 'consentConfirmed' => false], 'You must confirm that every recipient has consented to receive this campaign');
        $expect([...$ok, 'consentConfirmed' => 'true'], 'You must confirm that every recipient has consented to receive this campaign');
        $expect([...$ok, 'mailboxIds' => []], 'Select at least one authorised sending mailbox');
        $expect([...$ok, 'recipients' => []], 'No recipients');
        $expect([...$ok, 'subject' => "Hi\nBcc: x"], 'Subject must be a single line');
        $expect([...$ok, 'text' => "  \n"], 'Text body is required');
        $this->assertSame(0, DB::table('campaigns')->count());

        // Over the route the consent basis, the postal address and the confirmation are checked first.
        $op = $this->actingAsRole('operator');
        $op->postJson('/api/v1/campaigns', [...$ok, 'consentConfirmed' => false])->assertStatus(400)
            ->assertJsonPath('error', 'validation_error')->assertJsonPath('message', 'consentConfirmed: You must confirm recipient consent');
        $missing = $ok;
        unset($missing['consentConfirmed']);
        $op->postJson('/api/v1/campaigns', $missing)->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/v1/campaigns', [...$ok, 'consentBasis' => 'yes'])->assertStatus(400)->assertJsonPath('message', 'consentBasis: Describe how recipients consented');
        $op->postJson('/api/v1/campaigns', [...$ok, 'physicalAddress' => 'n/a'])->assertStatus(400)
            ->assertJsonPath('message', 'physicalAddress: A real postal address is required (sender identification)');
        $withoutAddress = $ok;
        unset($withoutAddress['physicalAddress']);
        $op->postJson('/api/v1/campaigns', $withoutAddress)->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $this->assertSame(0, DB::table('campaigns')->count());
    }

    public function test_refuses_mailboxes_that_cannot_send(): void
    {
        $s = $this->setUpSenders(2);
        DB::table('mailboxes')->where('id', $s['mailboxIds'][1])->update(['sending_status' => 'paused']);
        $missing = (string) Str::uuid();
        try {
            Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => [...$s['mailboxIds'], $missing], 'recipients' => self::rcpts(['a'])]);
            $this->fail('expected a refusal');
        } catch (ApiError $e) {
            $this->assertSame("Some mailboxes cannot send: sender1@send-one.example: not active for sending (status active, sending paused); $missing: not found", $e->getMessage());
        }
        $this->assertSame(0, DB::table('campaigns')->count());                 // rolled back
        DB::table('mailboxes')->update(['sending_status' => 'enabled']);
        DB::table('domains')->update(['status' => 'suspended']);
        try {
            Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => [$s['mailboxIds'][0]], 'recipients' => self::rcpts(['a'])]);
            $this->fail('expected a refusal');
        } catch (ApiError $e) {
            $this->assertSame('Some mailboxes cannot send: sender0@send-one.example: domain suspended', $e->getMessage());
        }
    }

    public function test_enforces_the_per_mailbox_daily_limit_and_never_moves_messages_to_another_mailbox(): void
    {
        $s = $this->setUpSenders(2, 2);
        $res = Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => [$s['mailboxIds'][0]], 'start' => true, 'recipients' => self::rcpts(['a', 'b', 'c', 'd'])]);
        $this->drain();
        $c = $this->campaignArray($res['campaign']['id']);
        $this->assertEqualsCanonicalizing(['accepted' => 2, 'deferred' => 2], $c['counts']);
        $this->assertSame(2, $c['counts']['accepted']);
        $held = DB::table('messages')->where('status', 'deferred')->get(['mailbox_id', 'hold_reason', 'next_attempt_at', 'attempts']);
        $this->assertCount(2, $held);
        foreach ($held as $h) {
            $this->assertSame($s['mailboxIds'][0], $h->mailbox_id);
            $this->assertSame('Mailbox daily limit reached (2/day)', $h->hold_reason);
            $this->assertSame(gmdate('Y-m-d', time() + 86400).' 00:01:00.000000', $h->next_attempt_at);   // waits for the next UTC day
            $this->assertSame(0, $h->attempts);                                // waiting does not use up an attempt
        }
        $first = DB::table('mailboxes')->where('id', $s['mailboxIds'][0])->first(['sending_status', 'sent_today']);
        $this->assertSame(['limited', 2], [$first->sending_status, $first->sent_today]);
        $this->assertSame(0, DB::table('mailboxes')->where('id', $s['mailboxIds'][1])->value('sent_today'));
        $this->assertCount(2, $this->smtp->received);
        foreach ($this->smtp->received as $r) {
            $this->assertSame('sender0@'.self::D, $r['mail']['from']['address']);
        }

        // The limits endpoint shows nothing left for that mailbox today.
        $limits = collect(Sending::sendingLimits($this->orgId))->keyBy('email');
        $this->assertSame([2, 2, 0], [$limits['sender0@'.self::D]['daily_limit'], $limits['sender0@'.self::D]['mailbox_sent_today'], $limits['sender0@'.self::D]['remaining_today']]);
        $this->assertSame(2, $limits['sender1@'.self::D]['remaining_today']);

        // A count left over from yesterday does not block today.
        DB::table('mailboxes')->where('id', $s['mailboxIds'][0])->update(['sent_today_date' => gmdate('Y-m-d', time() - 86400)]);
        DB::update('UPDATE messages SET next_attempt_at = UTC_TIMESTAMP(6) WHERE status = ?', ['deferred']);
        $this->drain();
        $this->assertCount(4, $this->smtp->received);
        $first = DB::table('mailboxes')->where('id', $s['mailboxIds'][0])->first(['sending_status', 'sent_today', 'sent_today_date']);
        $this->assertSame(['enabled', 2, gmdate('Y-m-d')], [$first->sending_status, $first->sent_today, $first->sent_today_date]);
    }

    public function test_enforces_the_per_domain_daily_limit_across_mailboxes(): void
    {
        $s = $this->setUpSenders(2, 100, 1);
        $res = Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['a', 'b'])]);
        $this->drain();
        $c = $this->campaignArray($res['campaign']['id']);
        $this->assertEqualsCanonicalizing(['accepted' => 1, 'deferred' => 1], $c['counts']);
        $this->assertSame(1, $c['counts']['accepted']);
        $held = DB::table('messages')->where('status', 'deferred')->first();
        $this->assertSame('Domain daily limit reached (1/day)', $held->hold_reason);
        // The held message's mailbox did not keep a reservation it could not use.
        $this->assertSame(0, (int) DB::table('mailboxes')->where('id', $held->mailbox_id)->value('sent_today'));
        $this->assertSame(1, DB::table('domains')->value('sent_today'));
        $this->assertCount(1, $this->smtp->received);
    }

    public function test_spaces_sends_from_one_mailbox_and_gives_waiting_messages_sequential_slots(): void
    {
        config(['mailinfra.send.min_interval_seconds' => 30]);
        $s = $this->setUpSenders();
        $res = Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['a', 'b', 'c'])]);
        $slots = DB::table('messages')->where('campaign_id', $res['campaign']['id'])->orderBy('next_attempt_at')->pluck('next_attempt_at')
            ->map(fn ($t) => (float) Carbon::parse($t, 'UTC')->format('U.u'))->all();
        $this->assertSame(30, (int) round($slots[1] - $slots[0]));
        $this->assertSame(30, (int) round($slots[2] - $slots[1]));
        $this->drain();
        $this->assertCount(1, $this->smtp->received);                          // the others are not due yet

        // A message that comes due before the interval has passed is held for the mailbox's next free slot, not sent.
        $next = DB::table('messages')->where('status', 'queued')->orderBy('next_attempt_at')->first();
        DB::update('UPDATE messages SET next_attempt_at = UTC_TIMESTAMP(6) WHERE id = ?', [$next->id]);
        $o = Sending::processMessage($next->id);
        $this->assertSame(['held', 'Mailbox spacing interval'], [$o['outcome'], $o['reason']]);
        $this->assertCount(1, $this->smtp->received);
        $row = DB::table('messages')->where('id', $next->id)->first();
        $this->assertSame(['deferred', 'Mailbox spacing interval', 0], [$row->status, $row->hold_reason, $row->attempts]);
        $this->assertSame(DB::table('mailboxes')->value('next_send_at'), $row->next_attempt_at);
        $this->assertSame(1, DB::table('mailboxes')->value('sent_today'));
        // The one after it queues behind the first waiting message, one interval later.
        $third = DB::table('messages')->where('status', 'queued')->first();
        DB::update('UPDATE messages SET next_attempt_at = UTC_TIMESTAMP(6) WHERE id = ?', [$third->id]);
        $o2 = Sending::processMessage($third->id);
        $this->assertSame('held', $o2['outcome']);
        $this->assertSame(30, (int) round((float) $o2['until']->format('U.u') - (float) $o['until']->format('U.u')));
    }

    public function test_hard_bounce_suppresses_the_recipient_and_is_never_retried(): void
    {
        $s = $this->setUpSenders();
        $res = Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['unknown'])]);
        $this->assertSame(['final'], $this->drain());
        $m = DB::table('messages')->first();
        $this->assertSame(['bounced', 550], [$m->status, $m->last_smtp_code]);
        $sup = DB::table('suppressions')->where('email', 'unknown@rcpt.example')->first();
        $this->assertSame(['hard_bounce', 'smtp 550 5.1.1'], [$sup->reason, $sup->source]);
        $this->assertSame(['hard_bounce' => 1], $this->campaignArray($res['campaign']['id'])['events']);
        $this->assertSame(0, DB::table('mailboxes')->value('sent_today'));      // quota released
        $this->assertSame([], $this->drain());                                  // nothing left to try
        $this->assertSame(1, $this->smtp->rcptCalls);
        try {
            Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'recipients' => self::rcpts(['unknown'])]);
            $this->fail('expected a refusal');
        } catch (ApiError $e) {
            $this->assertSame('No sendable recipients after validation and suppression checks', $e->getMessage());
            $this->assertSame(['submitted' => 1, 'sendable' => 0, 'invalid' => 0, 'duplicates' => 0, 'suppressed' => 1], $e->details);
        }
    }

    public function test_retries_temporary_failures_with_backoff_and_gives_up_at_the_attempt_cap(): void
    {
        $s = $this->setUpSenders();
        Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['greylist'])]);
        $this->assertSame(['retry'], $this->drain());
        $m = DB::table('messages')->first();
        $this->assertSame(['deferred', 1, 'Temporary failure; retrying', 451], [$m->status, $m->attempts, $m->hold_reason, $m->last_smtp_code]);
        $this->assertSame(5, (int) round((Carbon::parse($m->next_attempt_at, 'UTC')->getTimestamp() - time()) / 60));
        for ($i = 0; $i < 5; $i++) {
            DB::update('UPDATE messages SET next_attempt_at = UTC_TIMESTAMP(6)');
            $this->drain(1);
        }
        $m = DB::table('messages')->first();
        $this->assertSame(['failed', 3, 'Max attempts reached'], [$m->status, $m->attempts, $m->hold_reason]);
        $this->assertSame(3, $this->smtp->rcptCalls);                           // no uncontrolled retry loop
        $this->assertSame(0, DB::table('mailboxes')->value('sent_today'));
        $this->assertSame(0, DB::table('suppressions')->count());
        $this->assertSame('completed', DB::table('campaigns')->value('status'));
    }

    public function test_policy_rejections_are_not_retried_and_pause_the_mailbox_after_three(): void
    {
        $s = $this->setUpSenders();
        Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['blocked1', 'blocked2', 'blocked3', 'ok'])]);
        $this->drain();
        $statuses = DB::table('messages')->orderBy('recipient')->pluck('status', 'recipient')->all();
        $this->assertSame(['blocked1@rcpt.example' => 'rejected', 'blocked2@rcpt.example' => 'rejected', 'blocked3@rcpt.example' => 'rejected', 'ok@rcpt.example' => 'deferred'], $statuses);
        $mb = DB::table('mailboxes')->first();
        $this->assertSame(['paused', 'paused', 3], [$mb->status, $mb->sending_status, $mb->consecutive_rejections]);
        $this->assertSame('Auto-paused after 3 consecutive policy rejections (last: 554 5.7.1 Message rejected as spam)', $mb->paused_reason);
        $this->assertStringStartsWith('Mailbox not available for sending', DB::table('messages')->where('recipient', 'ok@rcpt.example')->value('hold_reason'));   // held, not reassigned
        $this->assertSame(0, DB::table('suppressions')->count());              // policy blocks do not suppress the recipient
        $this->assertSame(3, $this->smtp->rcptCalls);
        $this->assertCount(0, $this->smtp->received);
    }

    public function test_an_accepted_message_resets_the_rejection_count(): void
    {
        config(['mailinfra.mailbox_pause_after_rejections' => 2]);
        $s = $this->setUpSenders();
        Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['blocked1', 'fine', 'blocked2'])]);
        foreach (['blocked1', 'fine', 'blocked2'] as $who) {
            Sending::processMessage(DB::table('messages')->where('recipient', "$who@rcpt.example")->value('id'));
        }
        $mb = DB::table('mailboxes')->first();
        $this->assertSame(['active', 'enabled', 1], [$mb->status, $mb->sending_status, $mb->consecutive_rejections]);
    }

    public function test_auth_failure_pauses_the_mailbox_and_holds_the_message_instead_of_failing_it(): void
    {
        $s = $this->setUpSenders();
        Vault::fromConfig()->replace(DB::table('mailboxes')->value('credential_id'), 'stale-password-123');
        Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['x'])]);
        $this->assertSame(['held'], $this->drain());
        $m = DB::table('messages')->first();
        $this->assertSame(['deferred', 0, 'Mailbox authentication failed; mailbox paused for investigation'], [$m->status, $m->attempts, $m->hold_reason]);
        $mb = DB::table('mailboxes')->first();
        $this->assertSame(['failed', 'paused', 'warning', 0], [$mb->auth_status, $mb->sending_status, $mb->status, $mb->sent_today]);   // quota released
        $this->assertSame('SMTP authentication failed while sending: 535 5.7.8 Authentication credentials invalid', $mb->last_error);
        $this->assertStringNotContainsString('stale-password-123', json_encode([$m, $mb, DB::table('audit_logs')->get()]));
    }

    public function test_unencrypted_smtp_is_never_used(): void
    {
        $s = $this->setUpSenders();
        DB::table('mailboxes')->update(['smtp_security' => 'none']);
        Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['x'])]);
        $this->assertSame(['retry'], $this->drain());
        $this->assertSame('Unencrypted SMTP is not allowed', DB::table('messages')->value('last_response'));
        $this->assertSame(0, $this->smtp->rcptCalls);
    }

    public function test_checks_suppression_again_at_send_time_and_honours_pause_resume_cancel(): void
    {
        $s = $this->setUpSenders();
        $res = Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => false, 'recipients' => self::rcpts(['a', 'b', 'c'])]);
        $id = $res['campaign']['id'];
        $this->assertSame('draft', $res['campaign']['status']);
        Queue::assertNothingPushed();
        $this->assertSame(['skipped'], $this->drain());                         // draft: nothing sent
        $this->assertSame(0, DB::table('messages')->sum('attempts'));
        Sending::setCampaignState($this->owner(), $id, 'start');
        Suppressions::addSuppressions($this->owner(), [['email' => 'b@rcpt.example', 'reason' => 'unsubscribe']]);   // after queuing
        $paused = Sending::setCampaignState($this->owner(), $id, 'pause');
        $this->assertSame(['paused', 'Paused by operator'], [$paused['status'], $paused['paused_reason']]);
        $this->assertSame(['skipped'], $this->drain());
        $this->assertCount(0, $this->smtp->received);
        Sending::setCampaignState($this->owner(), $id, 'resume');
        $this->drain();
        $c = $this->campaignArray($id);
        $this->assertEqualsCanonicalizing(['accepted' => 2, 'suppressed' => 1], $c['counts']);
        $this->assertSame(1, $c['counts']['suppressed']);
        $this->assertSame('Recipient suppressed (unsubscribe)', DB::table('messages')->where('recipient', 'b@rcpt.example')->value('hold_reason'));
        $got = $this->smtp->recipients();
        sort($got);
        $this->assertSame(['a@rcpt.example', 'c@rcpt.example'], $got);
        try {
            Sending::setCampaignState($this->owner(), $id, 'pause');
            $this->fail('expected a conflict');
        } catch (ApiError $e) {
            $this->assertSame([409, 'Cannot pause a completed campaign'], [$e->status, $e->getMessage()]);
        }

        // Cancel stops everything still waiting; a job that arrives later sends nothing.
        $second = Sending::createCampaign($this->owner(), [...self::BASE, 'name' => 'Second', 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['d', 'e'])]);
        $cancelled = Sending::setCampaignState($this->owner(), $second['campaign']['id'], 'cancel', 'wrong list');
        $this->assertSame('cancelled', $cancelled['status']);
        $this->assertSame(['cancelled' => 2], json_decode(json_encode($cancelled['counts']), true));
        $this->assertSame('skipped', Sending::processMessage(DB::table('messages')->where('recipient', 'd@rcpt.example')->value('id'))['outcome']);
        $this->assertCount(2, $this->smtp->received);
        $this->assertSame(['reason' => 'wrong list'], json_decode(DB::table('audit_logs')->where('action', 'campaign.cancel')->value('metadata'), true));
    }

    public function test_an_unsubscribed_or_suppressed_recipient_is_never_sent_to(): void
    {
        $s = $this->setUpSenders();
        foreach (['unsubscribe', 'hard_bounce', 'complaint', 'manual'] as $i => $reason) {
            Suppressions::addSuppressions($this->owner(), [['email' => "r$i@rcpt.example", 'reason' => $reason]]);
        }
        // Even a message row that was queued some other way is stopped by the check at send time.
        foreach ([0, 1, 2, 3] as $i) {
            DB::table('messages')->insert([
                'id' => (string) Str::uuid(), 'org_id' => $this->orgId, 'mailbox_id' => $s['mailboxIds'][0], 'domain_id' => $s['domainId'],
                'recipient' => "R$i@Rcpt.example", 'kind' => 'test', 'subject' => 'x', 'text_body' => 'y',
            ]);
        }
        $this->assertSame(['final', 'final', 'final', 'final'], $this->drain());
        $this->assertSame(4, DB::table('messages')->where('status', 'suppressed')->count());
        $this->assertSame(0, $this->smtp->rcptCalls);
        $this->assertSame(0, DB::table('mailboxes')->value('sent_today'));
    }

    public function test_auto_pauses_a_campaign_whose_hard_bounce_rate_crosses_the_guard(): void
    {
        config(['mailinfra.campaign.guard_min_sample' => 2]);
        $s = $this->setUpSenders();
        $res = Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['unknown1', 'unknown2', 'zok1', 'zok2', 'zok3'])]);
        $this->drain();
        $c = $this->campaignArray($res['campaign']['id']);
        $this->assertSame('paused', $c['status']);
        $this->assertSame('Hard-bounce rate 100.00% exceeds 5.00%: clean the list before resuming', $c['paused_reason']);
        $this->assertSame(3, $c['counts']['queued']);
        $this->assertCount(0, $this->smtp->received);
        $audit = DB::table('audit_logs')->where('action', 'campaign.auto_pause')->first();
        $this->assertSame(['system', $res['campaign']['id']], [$audit->actor_label, $audit->target_id]);
    }

    public function test_the_guard_waits_for_the_minimum_sample(): void
    {
        config(['mailinfra.campaign.guard_min_sample' => 3]);
        $s = $this->setUpSenders();
        $res = Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['unknown1', 'unknown2', 'zok1'])]);
        $this->drain(2);
        $this->assertSame('sending', DB::table('campaigns')->value('status'));   // two bounces, but below the sample of three
        $this->drain();
        $this->assertSame('completed', $this->campaignArray($res['campaign']['id'])['status']);
        $this->assertSame(200.0, (float) $this->campaignArray($res['campaign']['id'])['rates']['hardBounce']);
    }

    public function test_auto_pauses_a_campaign_on_complaints(): void
    {
        config(['mailinfra.campaign.guard_min_sample' => 2]);
        $s = $this->setUpSenders();
        $res = Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['a', 'b'])]);
        $more = Sending::createCampaign($this->owner(), [...self::BASE, 'name' => 'Later', 'mailboxIds' => $s['mailboxIds'], 'recipients' => self::rcpts(['z'])]);
        $this->drain();
        // Keep the campaign open with one more waiting message, then a complaint arrives.
        $m = DB::table('messages')->where('recipient', 'a@rcpt.example')->first();
        DB::table('campaigns')->where('id', $res['campaign']['id'])->update(['status' => 'sending']);
        $arf = implode("\r\n", ['From: fbl@isp.example', 'Subject: complaint', 'Content-Type: multipart/report; report-type=feedback-report; boundary="F"', '',
            '--F', 'Content-Type: message/feedback-report', '', 'Feedback-Type: abuse', '', '--F', 'Content-Type: message/rfc822', '',
            'From: sender0@send-one.example', 'To: a@rcpt.example', "Message-ID: <{$m->id}@send-one.example>", '', 'body', '--F--']);
        $r = Inbound::ingestRawReport($this->orgId, $arf, ['source' => 'api']);
        $this->assertSame('complaint a@rcpt.example → suppressed', $r['applied'][0]);
        $this->assertSame("campaign {$res['campaign']['id']} auto-paused: Complaint rate 50.00% exceeds 0.30%: review consent and content before resuming", $r['applied'][1]);
        $this->assertSame('paused', DB::table('campaigns')->where('id', $res['campaign']['id'])->value('status'));
        $this->assertSame('draft', DB::table('campaigns')->where('id', $more['campaign']['id'])->value('status'));
    }

    public function test_only_sends_test_messages_to_authorized_recipients_idempotently(): void
    {
        $s = $this->setUpSenders();
        try {
            Sending::submitTestMessage($this->owner(), ['mailboxId' => $s['mailboxIds'][0], 'to' => 'stranger@rcpt.example', 'subject' => 'x', 'text' => 'y']);
            $this->fail('expected a refusal');
        } catch (ApiError $e) {
            $this->assertSame([403, 'Test messages may only go to AUTHORIZED_TEST_RECIPIENTS. Use a campaign for real recipients.'], [$e->status, $e->getMessage()]);
        }
        $this->assertSame(0, DB::table('messages')->count());
        $one = Sending::submitTestMessage($this->owner(), ['mailboxId' => $s['mailboxIds'][0], 'to' => ' Seed@Test.example ', 'subject' => "Seed\r\nBcc: x", 'text' => 'hi', 'idempotencyKey' => 'k-1']);
        $two = Sending::submitTestMessage($this->owner(), ['mailboxId' => $s['mailboxIds'][0], 'to' => 'seed@test.example', 'subject' => 'Seed', 'text' => 'hi', 'idempotencyKey' => 'k-1']);
        $this->assertSame(['status' => 'queued', 'duplicate' => false], ['status' => $one['status'], 'duplicate' => $one['duplicate']]);
        $this->assertSame(['messageId' => $one['messageId'], 'status' => 'queued', 'duplicate' => true], $two);
        Queue::assertPushed(SendMessage::class, 1);
        $this->drain();
        $this->assertCount(1, $this->smtp->received);
        $mail = $this->smtp->received[0]['mail'];
        $this->assertArrayNotHasKey('List-Unsubscribe', $mail['headers']);
        $this->assertSame(['Sam Sender0', 'Seed Bcc: x', 'hi'], [$mail['from']['name'], $mail['subject'], $mail['text']]);

        DB::table('mailboxes')->update(['sending_status' => 'paused']);
        try {
            Sending::submitTestMessage($this->owner(), ['mailboxId' => $s['mailboxIds'][0], 'to' => 'seed@test.example', 'subject' => 'x', 'text' => 'y']);
            $this->fail('expected a refusal');
        } catch (ApiError $e) {
            $this->assertSame('Mailbox is not active for sending (status active)', $e->getMessage());
        }
    }

    public function test_a_seed_probe_carries_its_token_and_the_unsubscribe_footer_when_asked(): void
    {
        $s = $this->setUpSenders();
        $id = (string) Str::uuid();
        DB::table('messages')->insert([
            'id' => $id, 'org_id' => $this->orgId, 'mailbox_id' => $s['mailboxIds'][0], 'domain_id' => $s['domainId'], 'recipient' => 'seed1@inbox.example', 'kind' => 'seed',
            'subject' => 'Probe', 'text_body' => 'Body', 'meta' => json_encode(['seedToken' => 'tok-123', 'fromName' => 'Acme', 'includeUnsubscribe' => true, 'physicalAddress' => '1 Road']),
        ]);
        $this->assertSame('accepted', Sending::processMessage($id)['outcome']);
        $mail = $this->smtp->received[0]['mail'];
        $this->assertSame('tok-123', $mail['headers']['X-MI-Seed-Token']);
        $this->assertSame('Acme', $mail['from']['name']);
        $this->assertStringContainsString("Acme · 1 Road\nUnsubscribe: https://unsub.test.example/u/", $mail['text']);
        $token = substr($mail['headers']['List-Unsubscribe'], strlen('<https://unsub.test.example/u/'), -1);
        $this->assertSame(['o' => $this->orgId, 'e' => 'seed1@inbox.example', 'c' => null, 'm' => $id], Unsubscribe::verifyUnsubscribe($token));
    }

    // ---------------- queue ----------------

    public function test_the_send_job_reschedules_held_messages_and_does_nothing_in_mailbox_mode(): void
    {
        $s = $this->setUpSenders(1, 1);
        Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['a', 'b'])]);
        Queue::assertPushed(SendMessage::class, 2);
        [$first, $second] = DB::table('messages')->orderBy('recipient')->pluck('id')->all();

        config(['mailinfra.product_mode' => 'mailboxes']);
        (new SendMessage($first))->handle();
        $this->assertCount(0, $this->smtp->received);
        $this->assertSame('queued', DB::table('messages')->where('id', $first)->value('status'));

        config(['mailinfra.product_mode' => 'full']);
        (new SendMessage($first))->handle();
        (new SendMessage($first))->handle();                                    // a duplicate job does nothing
        $this->assertCount(1, $this->smtp->received);
        Queue::assertPushed(SendMessage::class, 2);
        (new SendMessage($second))->handle();                                   // daily limit of 1: held until tomorrow
        Queue::assertPushed(SendMessage::class, 3);
        Queue::assertPushed(SendMessage::class, fn (SendMessage $j) => $j->messageId === $second && $j->delay !== null && $j->queue === 'send');
        $this->assertCount(1, $this->smtp->received);
    }

    public function test_the_sweep_requeues_due_messages_of_running_campaigns_only(): void
    {
        $s = $this->setUpSenders();
        Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['a', 'b'])]);
        Sending::createCampaign($this->owner(), [...self::BASE, 'name' => 'Draft', 'mailboxIds' => $s['mailboxIds'], 'recipients' => self::rcpts(['c'])]);
        $paused = Sending::createCampaign($this->owner(), [...self::BASE, 'name' => 'Paused', 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['d'])]);
        Sending::setCampaignState($this->owner(), $paused['campaign']['id'], 'pause');
        Sending::submitTestMessage($this->owner(), ['mailboxId' => $s['mailboxIds'][0], 'to' => 'seed@test.example', 'subject' => 'x', 'text' => 'y']);

        Queue::fake();                                                          // the queue "lost" its jobs
        $this->assertSame(['requeued' => 3], Sending::sweepOrphanedMessages());
        Queue::assertPushed(SendMessage::class, 3);
        $this->assertSame(['skipped' => 'queue not empty'], Sending::sweepOrphanedMessages());
        Queue::assertPushed(SendMessage::class, 3);
    }

    public function test_the_bounce_sweep_queues_only_mailboxes_that_sent_recently_and_only_when_enabled(): void
    {
        $s = $this->setUpSenders(3);
        DB::table('mailboxes')->update(['imap_host' => 'imap.example', 'imap_port' => 993]);
        foreach ([0, 1] as $i) {
            DB::table('messages')->insert([
                'id' => (string) Str::uuid(), 'org_id' => $this->orgId, 'mailbox_id' => $s['mailboxIds'][$i], 'domain_id' => $s['domainId'], 'recipient' => "r$i@rcpt.example",
                'status' => 'accepted', 'sent_at' => DB::raw($i === 0 ? 'UTC_TIMESTAMP(6)' : 'UTC_TIMESTAMP(6) - INTERVAL 40 DAY'),
            ]);
        }
        (new SweepBouncePolls)->handle();
        Queue::assertNothingPushed();                                           // BOUNCE_POLLING_ENABLED is off by default
        config(['mailinfra.bounce.polling_enabled' => true]);
        (new SweepBouncePolls)->handle();
        Queue::assertPushed(PollMailboxBounces::class, 1);
        Queue::assertPushed(PollMailboxBounces::class, fn (PollMailboxBounces $j) => $j->mailboxId === $s['mailboxIds'][0] && $j->queue === 'bounce-poll');
    }

    // ---------------- unsubscribe endpoint ----------------

    public function test_get_shows_a_confirmation_without_side_effect_and_one_click_post_suppresses_and_stops_pending_mail(): void
    {
        config(['mailinfra.send.min_interval_seconds' => 3600]);
        $s = $this->setUpSenders();
        Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['first'])]);
        $this->drain();
        $this->assertSame(1, preg_match('#^<https://unsub\.test\.example(/u/[^>]+)>$#', $this->smtp->received[0]['mail']['headers']['List-Unsubscribe'], $m));
        $path = $m[1];
        // A second campaign queued for the same recipient (still waiting on spacing)
        Sending::createCampaign($this->owner(), [...self::BASE, 'name' => 'Second', 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['first'])]);

        // No session, no API token, no CSRF token: the signed link is all a recipient has.
        $get = $this->get($path);
        $get->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $this->assertStringContainsString('no-store', $get->headers->get('Cache-Control'));
        $this->assertStringContainsString('Stop all further emails to <b>first@rcpt.example</b>', $get->getContent());
        $this->assertStringContainsString('<form method="post"><input type="hidden" name="List-Unsubscribe" value="One-Click">', $get->getContent());
        $this->assertSame(0, DB::table('suppressions')->count());

        $oneClick = fn (string $url, string $body = 'List-Unsubscribe=One-Click') => $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $body);
        $post = $oneClick($path);
        $post->assertOk()->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $this->assertStringContainsString('You have been unsubscribed', $post->getContent());
        $this->assertStringContainsString('first@rcpt.example will not receive further emails from us.', $post->getContent());
        $sup = DB::table('suppressions')->where('email', 'first@rcpt.example')->first();
        $campaignId = DB::table('campaigns')->where('name', 'Nov newsletter')->value('id');
        $this->assertSame(['unsubscribe', "campaign:$campaignId"], [$sup->reason, $sup->source]);
        $this->assertSame(['suppressed'], DB::table('messages')->where('status', '<>', 'accepted')->pluck('status')->all());
        $this->assertSame('Recipient unsubscribed', DB::table('messages')->where('status', 'suppressed')->value('hold_reason'));
        $event = DB::table('email_events')->where('type', 'unsubscribe')->first();
        $sent = DB::table('messages')->where('status', 'accepted')->first();
        $this->assertSame([$sent->id, $campaignId, $sent->mailbox_id, 'unsubscribe_endpoint'], [$event->message_ref, $event->campaign_id, $event->mailbox_id, $event->source]);
        $audit = DB::table('audit_logs')->where('action', 'suppression.unsubscribe')->first();
        $this->assertSame('recipient', $audit->actor_label);
        $this->assertSame(['email' => 'first@rcpt.example', 'campaign' => $campaignId], json_decode($audit->metadata, true));

        $oneClick($path)->assertOk();
        $this->assertSame(1, DB::table('email_events')->where('type', 'unsubscribe')->count());   // idempotent
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'suppression.unsubscribe')->count());

        $bad = $oneClick(substr($path, 0, -3).'abc', 'x');
        $bad->assertStatus(400);
        $this->assertStringContainsString('This unsubscribe link is invalid', $bad->getContent());
        $badGet = $this->get('/u/not-a-token');
        $badGet->assertStatus(400)->assertHeader('Content-Type', 'text/html; charset=utf-8');
        $this->assertStringContainsString('Please reply to the email and ask to be removed', $badGet->getContent());

        // The campaign shows the unsubscribe, and later mail to this recipient is refused at creation.
        $this->assertSame(100.0, (float) $this->campaignArray($campaignId)['rates']['unsubscribe']);
    }

    public function test_a_link_signed_by_the_node_api_still_unsubscribes(): void
    {
        config(['mailinfra.unsubscribe_secret' => 'fixed-unsubscribe-secret-0123456789abcdef']);
        DB::table('organizations')->where('id', $this->orgId)->update(['id' => '11111111-2222-4333-8444-555555555555']);
        // Signed by apps/api/src/lib/unsubscribe.ts for org 1111…, seed@rcpt.example, no campaign, a message that no longer exists.
        $token = 'eyJvIjoiMTExMTExMTEtMjIyMi00MzMzLTg0NDQtNTU1NTU1NTU1NTU1IiwiZSI6InNlZWRAcmNwdC5leGFtcGxlIiwiYyI6bnVsbCwibSI6Ijk5OTk5OTk5LTg4ODgtNDc3Ny04NjY2LTU1NTU1NTU1NTU1NSJ9.ozEVN2TvsjM9DxcI8i7JMUow7SO-2T3DnY7x03fPMUQ';
        $this->call('POST', "/u/$token", [], [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], 'List-Unsubscribe=One-Click')->assertOk();
        $sup = DB::table('suppressions')->first();
        $this->assertSame(['11111111-2222-4333-8444-555555555555', 'seed@rcpt.example', 'unsubscribe', 'unsubscribe_link'], [$sup->org_id, $sup->email, $sup->reason, $sup->source]);
        $this->assertNull(DB::table('email_events')->where('type', 'unsubscribe')->value('message_ref'));
    }

    // ---------------- bounce and complaint ingestion ----------------

    private function sentMessage(): object
    {
        $s = $this->setUpSenders();
        Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['later'])]);
        $this->drain();

        return DB::table('messages')->where('status', 'accepted')->first();
    }

    private static function dsn(string $msgId, string $status, string $action = 'failed', string $diag = 'smtp; 550 5.1.1 User unknown'): string
    {
        return implode("\r\n", [
            'From: MAILER-DAEMON@mx.rcpt.example', 'To: sender0@send-one.example', 'Subject: Undelivered Mail Returned to Sender',
            'MIME-Version: 1.0', 'Content-Type: multipart/report; report-type=delivery-status; boundary="B"', '',
            '--B', 'Content-Type: text/plain', '', 'I could not deliver your message.', '',
            '--B', 'Content-Type: message/delivery-status', '', 'Reporting-MTA: dns; mx.rcpt.example', '',
            'Final-Recipient: rfc822; later@rcpt.example', "Action: $action", "Status: $status", "Diagnostic-Code: $diag", '',
            '--B', 'Content-Type: text/rfc822-headers', '', 'From: Acme Updates <sender0@send-one.example>', 'To: later@rcpt.example', "X-MI-Message-Id: $msgId", '',
            '--B--', '',
        ]);
    }

    public function test_async_hard_bounce_dsn_suppresses_and_re_ingest_is_a_no_op(): void
    {
        $m = $this->sentMessage();
        $r1 = Inbound::ingestRawReport($this->orgId, self::dsn($m->id, '5.1.1'), ['source' => 'api']);
        $this->assertSame(['duplicate' => false, 'kind' => 'dsn', 'applied' => ['hard_bounce later@rcpt.example → suppressed']], $r1);
        $row = DB::table('messages')->where('id', $m->id)->first();
        $this->assertSame(['bounced', 'Async bounce 5.1.1'], [$row->status, $row->last_response]);
        $sup = DB::table('suppressions')->first();
        $this->assertSame(['hard_bounce', 'dsn'], [$sup->reason, $sup->source]);
        $e = DB::table('email_events')->where('type', 'hard_bounce')->first();
        $this->assertSame([$m->campaign_id, $m->id, 550, '5.1.1 smtp; 550 5.1.1 User unknown', 'bounce_parser'], [$e->campaign_id, $e->message_ref, $e->smtp_code, $e->detail, $e->source]);
        $this->assertSame(['duplicate' => true, 'kind' => 'dsn', 'applied' => []], Inbound::ingestRawReport($this->orgId, self::dsn($m->id, '5.1.1'), ['source' => 'api']));
        $this->assertSame(1, DB::table('email_events')->where('type', 'hard_bounce')->count());
        $report = DB::table('inbound_reports')->first();
        $this->assertSame(['hard_bounce later@rcpt.example → suppressed'], json_decode($report->applied, true));
        $this->assertSame([$m->id], json_decode($report->parsed, true)['messageRefs']);
    }

    public function test_delayed_is_a_soft_bounce_and_a_policy_refusal_is_a_rejection_and_neither_suppresses(): void
    {
        $m = $this->sentMessage();
        $this->assertSame(['soft_bounce later@rcpt.example'], Inbound::ingestRawReport($this->orgId, self::dsn($m->id, '4.4.7', 'delayed', 'smtp; 451 try later'), ['source' => 'api'])['applied']);
        $this->assertSame(['rejected later@rcpt.example'], Inbound::ingestRawReport($this->orgId, self::dsn($m->id, '5.7.1', 'failed', 'smtp; 550 5.7.1 blocked by policy'), ['source' => 'api'])['applied']);
        $this->assertSame(0, DB::table('suppressions')->count());
        $this->assertSame('accepted', DB::table('messages')->where('id', $m->id)->value('status'));
        $this->assertSame([451, 550], DB::table('email_events')->whereIn('type', ['soft_bounce', 'rejected'])->orderBy('id')->pluck('smtp_code')->all());
        $this->assertSame(['duplicate' => false, 'kind' => 'unrecognised', 'applied' => []], Inbound::ingestRawReport($this->orgId, "From: a@b.c\nSubject: Re: hello\n\nThanks!", ['source' => 'api']));
    }

    public function test_arf_complaint_records_a_complaint_and_suppresses(): void
    {
        $m = $this->sentMessage();
        DB::table('suppressions')->insert(['org_id' => $this->orgId, 'email' => 'later@rcpt.example', 'reason' => 'manual', 'source' => 'manual']);
        $arf = implode("\r\n", ['From: fbl@isp.example', 'Subject: complaint', 'Content-Type: multipart/report; report-type=feedback-report; boundary="F"', '',
            '--F', 'Content-Type: text/plain', '', 'This is an abuse report', '', '--F', 'Content-Type: message/feedback-report', '',
            'Feedback-Type: abuse', 'User-Agent: ISP-FBL/1.0', 'Version: 1', 'Source-IP: 192.0.2.1', '',
            '--F', 'Content-Type: message/rfc822', '', 'From: sender0@send-one.example', 'To: later@rcpt.example', "Message-ID: <{$m->id}@send-one.example>", '', 'body', '--F--']);
        $r = Inbound::ingestRawReport($this->orgId, $arf, ['source' => 'api']);
        $this->assertSame(['complaint later@rcpt.example → suppressed'], $r['applied']);
        $sup = DB::table('suppressions')->get();
        $this->assertCount(1, $sup);
        $this->assertSame(['complaint', 'fbl'], [$sup[0]->reason, $sup[0]->source]);   // a complaint replaces a weaker reason
        $e = DB::table('email_events')->where('type', 'complaint')->first();
        $this->assertSame([$m->id, $m->campaign_id, 'Feedback-Type: abuse', 'fbl'], [$e->message_ref, $e->campaign_id, $e->detail, $e->source]);
    }

    public function test_polling_an_inbox_ingests_reports_only_and_remembers_where_it_stopped(): void
    {
        $m = $this->sentMessage();
        DB::table('mailboxes')->update(['imap_host' => 'imap.example', 'imap_port' => 993]);
        $inbox = new FakeReportInbox([4 => "From: a@b.c\nSubject: Re: hello\n\nThanks!", 7 => self::dsn($m->id, '5.1.1')], '77');
        $this->app->instance('sending.report_inbox', $inbox);

        $this->assertSame(['scanned' => 2, 'found' => 1], ImapPoller::pollMailboxForReports($m->mailbox_id));
        $this->assertSame(['host' => 'imap.example', 'port' => 993, 'user' => 'sender0@'.self::D, 'pass' => 'Pw-0-correct-horse'], $inbox->opened[0]);
        $this->assertSame([0], $inbox->readFrom);                               // first poll: the last 14 days
        $state = DB::table('mailbox_imap_state')->first();
        $this->assertSame(['77', 7, null, 1], [$state->uid_validity, $state->last_uid, $state->last_error, $state->reports_found]);
        $this->assertNotNull($state->last_polled_at);
        $this->assertSame('bounced', DB::table('messages')->where('id', $m->id)->value('status'));
        $report = DB::table('inbound_reports')->first();
        $this->assertSame(['imap', $m->mailbox_id, 'dsn'], [$report->source, $report->mailbox_id, $report->kind]);
        $this->assertSame(1, DB::table('inbound_reports')->count());            // the ordinary reply was not stored

        // Nothing new: the newest message comes back from the server but is not counted again.
        $this->assertSame(['scanned' => 0, 'found' => 0], ImapPoller::pollMailboxForReports($m->mailbox_id));
        $this->assertSame([0, 7], $inbox->readFrom);
        $inbox->messages[9] = self::dsn($m->id, '4.4.7', 'delayed', 'smtp; 451 try later');
        $this->assertSame(['scanned' => 1, 'found' => 1], ImapPoller::pollMailboxForReports($m->mailbox_id));
        $state = DB::table('mailbox_imap_state')->first();
        $this->assertSame([9, 2], [$state->last_uid, $state->reports_found]);

        // The mailbox was recreated (new UIDVALIDITY): start over; reports already seen are not applied twice.
        $inbox->validity = '78';
        $this->assertSame(['scanned' => 3, 'found' => 0], ImapPoller::pollMailboxForReports($m->mailbox_id));
        $this->assertSame('78', DB::table('mailbox_imap_state')->value('uid_validity'));

        // A failure is recorded (without the password) and passed on; the position is kept.
        $failing = new FakeReportInbox(failWith: 'Connection refused');
        $this->app->instance('sending.report_inbox', $failing);
        try {
            ImapPoller::pollMailboxForReports($m->mailbox_id);
            $this->fail('expected the error');
        } catch (RuntimeException $e) {
            $this->assertSame('Connection refused', $e->getMessage());
        }
        $state = DB::table('mailbox_imap_state')->first();
        $this->assertSame(['Connection refused', 9], [$state->last_error, $state->last_uid]);

        DB::table('mailboxes')->update(['imap_host' => null]);
        $this->assertSame(['skipped' => 'no IMAP settings or credential'], ImapPoller::pollMailboxForReports($m->mailbox_id));
    }

    // ---------------- routes ----------------

    public function test_the_campaign_api_over_http(): void
    {
        $s = $this->setUpSenders(2);
        $op = $this->actingAsRole('operator');

        $sendable = $op->getJson('/api/v1/mailboxes/sendable')->assertOk()->json();
        $this->assertSame(['sender0@'.self::D, 'sender1@'.self::D], array_column($sendable, 'email'));
        $this->assertSame([
            'id' => $s['mailboxIds'][0], 'email' => 'sender0@'.self::D, 'status' => 'active', 'sending_status' => 'enabled', 'daily_limit' => 100, 'mailbox_sent_today' => 0,
            'domain' => self::D, 'domain_daily_limit' => null, 'domain_sent_today' => 0, 'remaining_today' => 100, 'next_send_at' => null,
        ], $sendable[0]);
        DB::table('mailboxes')->where('id', $s['mailboxIds'][1])->update(['sending_status' => 'paused']);
        $this->assertCount(1, $op->getJson('/api/v1/mailboxes/sendable')->json());
        $this->assertCount(2, $op->getJson('/api/v1/limits')->assertOk()->json());
        $this->assertSame(['sender1@'.self::D], array_column($op->getJson('/api/v1/limits?mailboxIds='.$s['mailboxIds'][1].',')->json(), 'email'));
        $op->getJson('/api/v1/limits?mailboxIds=nope')->assertOk()->assertExactJson(['error' => 'mailboxIds must be UUIDs']);
        DB::table('mailboxes')->update(['sending_status' => 'enabled']);

        Suppressions::addSuppressions($this->owner(), [['email' => 'gone@rcpt.example']]);
        $op->postJson('/api/v1/recipients/validate', ['recipients' => [['email' => 'A@rcpt.example'], ['email' => 'a@rcpt.example'], ['email' => 'bad'], ['email' => 'gone@rcpt.example']]])
            ->assertOk()->assertExactJson([
                'summary' => ['submitted' => 4, 'sendable' => 1, 'invalid' => 1, 'duplicates' => 1, 'suppressed' => 1],
                'invalid' => ['bad'], 'suppressed' => [['email' => 'gone@rcpt.example', 'reason' => 'manual']],
            ]);
        $op->postJson('/api/v1/recipients/validate', ['recipients' => []])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/v1/recipients/validate', ['recipients' => [['email' => 5]]])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/v1/recipients/validate', ['recipients' => [['email' => 'a@b.example', 'vars' => ['n' => 5]]]])->assertStatus(400);

        $body = [...self::BASE, 'name' => '  Spring  ', 'mailboxIds' => $s['mailboxIds'], 'recipients' => [['email' => 'a@rcpt.example', 'name' => 'Ana', 'vars' => ['First_Name' => 'Ana']], ['email' => 'b@rcpt.example']]];
        $created = $op->postJson('/api/v1/campaigns', $body)->assertOk();
        $id = $created->json('campaign.id');
        $created->assertJsonPath('campaign.name', 'Spring')->assertJsonPath('campaign.status', 'draft')->assertJsonPath('campaign.total_recipients', 2)
            ->assertJsonPath('campaign.created_by_label', 'operator@test.local')->assertJsonPath('campaign.rates', ['hardBounce' => null, 'complaint' => null, 'unsubscribe' => null])
            ->assertJsonPath('campaign.note', '"accepted" = accepted by our SMTP submission server. Delivery and inbox placement are not measured here.')
            ->assertJsonPath('validation.summary.sendable', 2);
        $this->assertSame('{"queued":2}', json_encode($created->json('campaign.counts')));
        $this->assertStringContainsString('"events":{}', $created->getContent());   // an empty object, not a list
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $created->json('campaign.created_at'));
        $this->assertSame(DB::table('users')->where('email', 'operator@test.local')->value('id'), DB::table('campaigns')->value('consent_confirmed_by'));
        $this->assertSame('{"first_name":"Ana"}', str_replace(' ', '', DB::table('messages')->where('recipient', 'a@rcpt.example')->value('variables')));
        // Round-robin over the authorised mailboxes, fixed at creation.
        $this->assertSame(2, DB::table('messages')->distinct()->count('mailbox_id'));
        $op->postJson('/api/v1/campaigns', [...$body, 'mailboxIds' => ['nope']])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/v1/campaigns', [...$body, 'replyTo' => 'not an address'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $op->postJson('/api/v1/campaigns', [...$body, 'start' => 'yes'])->assertStatus(400)->assertJsonPath('error', 'validation_error');

        $list = $op->getJson('/api/v1/campaigns')->assertOk()->json();
        $this->assertCount(1, $list);
        $this->assertSame([$id, 'Spring', 'draft', 2, 0, 2, 0, 0], [$list[0]['id'], $list[0]['name'], $list[0]['status'], $list[0]['total_recipients'], $list[0]['accepted'], $list[0]['pending'], $list[0]['failed'], $list[0]['suppressed']]);
        $op->getJson("/api/v1/campaigns/$id")->assertOk()->assertJsonPath('id', $id)->assertJsonCount(2, 'mailboxes');
        $op->getJson('/api/v1/campaigns/'.Str::uuid())->assertStatus(404)->assertExactJson(['error' => 'not_found', 'message' => 'Campaign not found']);
        $op->getJson('/api/v1/campaigns/nope')->assertStatus(400)->assertJsonPath('error', 'validation_error');

        $op->postJson("/api/v1/campaigns/$id/pause")->assertStatus(409)->assertExactJson(['error' => 'conflict', 'message' => 'Cannot pause a draft campaign']);
        $op->postJson("/api/v1/campaigns/$id/start")->assertOk()->assertJsonPath('status', 'queued');
        $op->postJson("/api/v1/campaigns/$id/pause", ['reason' => 'checking the list'])->assertOk()->assertJsonPath('status', 'paused')->assertJsonPath('paused_reason', 'checking the list');
        $op->postJson("/api/v1/campaigns/$id/resume")->assertOk()->assertJsonPath('status', 'queued')->assertJsonPath('paused_reason', null);
        $op->postJson("/api/v1/campaigns/$id/explode")->assertStatus(404);
        $this->assertSame(['campaign.create', 'campaign.pause', 'campaign.resume', 'campaign.start'], DB::table('audit_logs')->where('action', 'like', 'campaign.%')->orderBy('action')->pluck('action')->all());
        $this->drain();
        $op->getJson("/api/v1/campaigns/$id")->assertJsonPath('status', 'completed')->assertJsonPath('counts', ['accepted' => 2]);

        $messages = $op->getJson("/api/v1/campaigns/$id/messages?pageSize=1")->assertOk();
        $messages->assertJsonPath('total', 2)->assertJsonPath('page', 1)->assertJsonPath('pageSize', 1)->assertJsonCount(1, 'items');
        $this->assertSame(['id', 'recipient', 'status', 'attempts', 'next_attempt_at', 'hold_reason', 'last_smtp_code', 'last_response', 'sent_at', 'mailbox'], array_keys($messages->json('items.0')));
        $op->getJson("/api/v1/campaigns/$id/messages?status=queued")->assertOk()->assertJsonPath('total', 0);
        $op->getJson("/api/v1/campaigns/$id/messages?page=0")->assertStatus(400)->assertJsonPath('error', 'validation_error');

        $messageId = $messages->json('items.0.id');
        $one = $op->getJson("/api/v1/messages/$messageId")->assertOk();
        $one->assertJsonPath('status', 'accepted')->assertJsonPath('kind', 'campaign')->assertJsonPath('campaign_id', $id)->assertJsonPath('events.0.type', 'accepted')
            ->assertJsonPath('events.0.smtp_code', 250)->assertJsonPath('events.0.source', 'smtp_session');
        $this->assertSame(['id', 'campaign_id', 'kind', 'recipient', 'status', 'attempts', 'next_attempt_at', 'hold_reason', 'last_smtp_code', 'last_response',
            'message_id_header', 'sent_at', 'created_at', 'mailbox', 'events'], array_keys($one->json()));
        $op->getJson('/api/v1/messages/'.Str::uuid())->assertStatus(404)->assertJsonPath('message', 'Message not found');

        // Test messages
        $op->postJson('/api/v1/send', ['mailboxId' => $s['mailboxIds'][0], 'to' => 'stranger@rcpt.example', 'subject' => 'x', 'text' => 'y'])->assertStatus(403)
            ->assertExactJson(['error' => 'forbidden', 'message' => 'Test messages may only go to AUTHORIZED_TEST_RECIPIENTS. Use a campaign for real recipients.']);
        $sent = $op->postJson('/api/v1/send', ['mailboxId' => $s['mailboxIds'][0], 'to' => 'seed@test.example', 'subject' => 'x', 'text' => 'y', 'idempotencyKey' => 'k'])->assertOk();
        $sent->assertJsonPath('status', 'queued')->assertJsonPath('duplicate', false);
        $op->postJson('/api/v1/send', ['mailboxId' => $s['mailboxIds'][0], 'to' => 'seed@test.example', 'subject' => 'x', 'text' => 'y', 'idempotencyKey' => 'k'])
            ->assertOk()->assertExactJson(['messageId' => $sent->json('messageId'), 'status' => 'queued', 'duplicate' => true]);
        $op->postJson('/api/v1/send', ['mailboxId' => (string) Str::uuid(), 'to' => 'seed@test.example', 'subject' => 'x', 'text' => 'y'])->assertStatus(404)->assertJsonPath('message', 'Mailbox not found');
        $op->postJson('/api/v1/send', ['mailboxId' => $s['mailboxIds'][0], 'to' => 'seed@test.example'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $this->assertEquals(['mailbox' => $s['mailboxIds'][0], 'to' => 'seed@test.example'], json_decode(DB::table('audit_logs')->where('action', 'message.test_submit')->value('metadata'), true));

        // Bounce ingestion and the report list
        $op->postJson('/api/v1/inbound/raw', ['raw' => self::dsn($messageId, '5.1.1')])->assertOk()->assertJsonPath('duplicate', false)->assertJsonPath('kind', 'dsn');
        $op->postJson('/api/v1/inbound/raw', ['raw' => 'too short'])->assertStatus(400)->assertJsonPath('error', 'validation_error');
        $reports = $op->getJson('/api/v1/inbound/reports')->assertOk()->json();
        $this->assertCount(1, $reports);
        $this->assertSame(['id', 'kind', 'parsed', 'applied', 'source', 'created_at', 'mailbox'], array_keys($reports[0]));
        $this->assertIsString($reports[0]['id']);
        $this->assertSame(['dsn', 'api', null, 'dsn'], [$reports[0]['kind'], $reports[0]['source'], $reports[0]['mailbox'], $reports[0]['parsed']['kind']]);
        $this->assertCount(1, $reports[0]['applied']);

        // Polling one mailbox on request
        $this->app->instance('sending.report_inbox', new FakeReportInbox);
        $op->postJson("/api/v1/mailboxes/{$s['mailboxIds'][0]}/poll-bounces")->assertOk()->assertExactJson(['skipped' => 'no IMAP settings or credential']);
        DB::table('mailboxes')->update(['imap_host' => 'imap.example', 'imap_port' => 993]);
        $op->postJson("/api/v1/mailboxes/{$s['mailboxIds'][0]}/poll-bounces")->assertOk()->assertExactJson(['scanned' => 0, 'found' => 0]);
        $op->postJson('/api/v1/mailboxes/'.Str::uuid().'/poll-bounces')->assertOk()->assertExactJson(['error' => 'not found']);
    }

    public function test_roles_viewers_read_and_operators_send(): void
    {
        $s = $this->setUpSenders();
        $id = Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'recipients' => self::rcpts(['a'])])['campaign']['id'];
        $messageId = DB::table('messages')->value('id');

        foreach (['/api/v1/campaigns', '/api/v1/limits', "/api/v1/campaigns/$id/start"] as $url) {
            $res = str_ends_with($url, '/start') ? $this->postJson($url) : $this->getJson($url);
            $res->assertStatus(401)->assertJsonPath('error', 'unauthorized');
        }

        $viewer = $this->actingAsRole('viewer');
        foreach (['/api/v1/mailboxes/sendable', '/api/v1/limits', '/api/v1/campaigns', "/api/v1/campaigns/$id", "/api/v1/campaigns/$id/messages", "/api/v1/messages/$messageId", '/api/v1/inbound/reports'] as $url) {
            $viewer->getJson($url)->assertOk();
        }
        $viewer->postJson('/api/v1/recipients/validate', ['recipients' => self::rcpts(['a'])])->assertOk();
        foreach (['/api/v1/campaigns', "/api/v1/campaigns/$id/start", "/api/v1/campaigns/$id/cancel", '/api/v1/send', '/api/v1/inbound/raw', "/api/v1/mailboxes/{$s['mailboxIds'][0]}/poll-bounces"] as $url) {
            $viewer->postJson($url, [])->assertStatus(403)->assertExactJson(['error' => 'forbidden', 'message' => 'Requires operator role']);
        }
        $this->assertSame('draft', DB::table('campaigns')->value('status'));

        // A session without the CSRF header cannot change anything.
        $this->actingAsRole('operator')->withHeader('X-CSRF-Token', 'wrong')->postJson("/api/v1/campaigns/$id/start")->assertStatus(403)->assertJsonPath('message', 'Missing or invalid CSRF token');

        // Another organization's campaign is not found.
        DB::table('organizations')->insert(['name' => 'Other org']);
        $other = DB::table('organizations')->where('name', 'Other org')->value('id');
        DB::table('users')->where('email', 'operator@test.local')->update(['org_id' => $other]);
        $this->actingAsRole('operator')->getJson("/api/v1/campaigns/$id")->assertStatus(404);
        $this->actingAsRole('operator')->postJson("/api/v1/campaigns/$id/start")->assertStatus(404);
        $this->actingAsRole('operator')->getJson("/api/v1/messages/$messageId")->assertStatus(404);
        $this->assertSame([], $this->actingAsRole('operator')->getJson('/api/v1/campaigns')->json());
    }

    public function test_an_api_token_can_run_a_campaign(): void
    {
        $s = $this->setUpSenders();
        $raw = 'mi_'.Passwords::randomToken(30);
        $tokenId = (string) Str::uuid();
        DB::table('api_tokens')->insert(['id' => $tokenId, 'org_id' => $this->orgId, 'name' => 'campaign tool', 'role' => 'operator', 'token_hash' => Passwords::sha256($raw), 'token_prefix' => substr($raw, 0, 8)]);
        $res = $this->withHeader('Authorization', "Bearer $raw")
            ->postJson('/api/v1/campaigns', [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'recipients' => self::rcpts(['a']), 'start' => true])->assertOk();
        $res->assertJsonPath('campaign.status', 'queued')->assertJsonPath('campaign.created_by_label', 'token:campaign tool');
        $row = DB::table('campaigns')->first();
        $this->assertSame([$tokenId, null], [$row->consent_confirmed_token, $row->consent_confirmed_by]);
    }

    public function test_mailbox_mode_hides_every_sending_route(): void
    {
        $s = $this->setUpSenders();
        $id = Sending::createCampaign($this->owner(), [...self::BASE, 'mailboxIds' => $s['mailboxIds'], 'start' => true, 'recipients' => self::rcpts(['a'])])['campaign']['id'];
        $this->drain();
        $this->assertSame(1, preg_match('#(/u/[^>]+)>$#', $this->smtp->received[0]['mail']['headers']['List-Unsubscribe'], $m));
        $messageId = DB::table('messages')->value('id');
        $get = ['/api/v1/mailboxes/sendable', '/api/v1/limits', '/api/v1/campaigns', "/api/v1/campaigns/$id", "/api/v1/campaigns/$id/messages", "/api/v1/messages/$messageId",
            '/api/v1/inbound/reports', '/api/suppressions', '/api/suppressions/export.csv', $m[1]];
        $post = ['/api/v1/recipients/validate', '/api/v1/campaigns', "/api/v1/campaigns/$id/start", "/api/v1/campaigns/$id/pause", "/api/v1/campaigns/$id/resume",
            "/api/v1/campaigns/$id/cancel", '/api/v1/send', '/api/v1/inbound/raw', "/api/v1/mailboxes/{$s['mailboxIds'][0]}/poll-bounces",
            '/api/suppressions', '/api/suppressions/import', '/api/suppressions/check', $m[1]];

        config(['mailinfra.product_mode' => 'mailboxes']);
        $notFound = ['error' => 'not_found', 'message' => 'Route not found'];
        // Without signing in: 404, not 401, exactly like a route that does not exist.
        $this->getJson('/api/v1/campaigns')->assertStatus(404)->assertExactJson($notFound);
        $owner = $this->actingAsRole('owner');
        foreach ($get as $url) {
            $owner->getJson($url)->assertStatus(404)->assertExactJson($notFound);
        }
        foreach ($post as $url) {
            $owner->postJson($url, [])->assertStatus(404)->assertExactJson($notFound);
        }
        $owner->deleteJson('/api/suppressions/1', ['justification' => 'no longer needed here'])->assertStatus(404)->assertExactJson($notFound);
        $this->assertSame(0, DB::table('suppressions')->count());              // the unsubscribe POST did nothing in this mode

        config(['mailinfra.product_mode' => 'full']);
        foreach ($get as $url) {
            $this->assertNotSame(404, $owner->get($url)->getStatusCode(), $url);
        }
        foreach ($post as $url) {
            $this->assertNotSame(404, $owner->postJson($url, [])->getStatusCode(), $url);
        }
    }
}
